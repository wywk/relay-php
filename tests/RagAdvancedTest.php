<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Context\ContextPacker;
use Relay\Exceptions\RelayException;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\MetadataFilterRetriever;
use Relay\Retrieval\QueryRewriter;
use Relay\Retrieval\RewritingRetriever;
use Relay\RelayFactory;

final class RagAdvancedTest extends TestCase
{
    private function row(string $id, string $text, array $meta): array
    {
        return ['id' => $id, 'score' => 0.5, 'text' => $text, 'metadata' => $meta];
    }

    // ---- C1: QueryRewriter / RewritingRetriever ---------------------------

    public function testQueryRewriterUsesGeneratorAndTrims(): void
    {
        $rw = new QueryRewriter(static function (string $q, array $h): string {
            return '  '.$q.' 改写  ';
        });
        self::assertSame('你好 改写', $rw->rewrite('你好', []));
    }

    public function testQueryRewriterThrowsOnEmptyOutput(): void
    {
        $this->expectException(RelayException::class);
        $rw = new QueryRewriter(static function (): string {
            return '   ';
        });
        $rw->rewrite('x');
    }

    public function testRewritingRetrieverPassesRewrittenQueryToInner(): void
    {
        $captured = null;
        $inner = new ClosureRetriever(static function (string $q, array $o) use (&$captured): array {
            $captured = $q;

            return [['id' => '1', 'text' => $q, 'metadata' => []]];
        });
        $rw = new QueryRewriter(static function (string $q, array $h): string {
            return $q.'（独立）';
        });
        $retriever = new RewritingRetriever($inner, $rw);

        $result = $retriever->retrieve('它多少钱', ['history' => [['role' => 'user', 'content' => 'iPhone 16']]]);

        self::assertSame('它多少钱（独立）', $captured);
        self::assertSame('它多少钱（独立）', $retriever->lastQuery());
        self::assertTrue($retriever->wasRewritten());
        self::assertCount(1, $result);
    }

    public function testRewritingRetrieverSkipsRewriteWithoutHistory(): void
    {
        $captured = null;
        $inner = new ClosureRetriever(static function (string $q) use (&$captured): array {
            $captured = $q;

            return [];
        });
        $rw = new QueryRewriter(static function (string $q): string {
            return '不应被调用';
        });
        $retriever = new RewritingRetriever($inner, $rw);
        $retriever->retrieve('原始问题');

        self::assertSame('原始问题', $captured);
        self::assertFalse($retriever->wasRewritten());
    }

    public function testRewritingRetrieverDegradesOnRewriteFailure(): void
    {
        $called = 0;
        $errors = [];
        $inner = new ClosureRetriever(static function (string $q) use (&$called): array {
            $called++;

            return [];
        });
        $rw = new QueryRewriter(static function (): string {
            throw new \RuntimeException('rewrite down');
        });
        $retriever = new RewritingRetriever($inner, $rw, [
            'on_rewrite_error' => static function (\Throwable $e) use (&$errors): void {
                $errors[] = $e->getMessage();
            },
        ]);
        $retriever->retrieve('原始问题', ['history' => [['role' => 'user', 'content' => 'x']]]);

        self::assertSame('原始问题', $retriever->lastQuery());
        self::assertFalse($retriever->wasRewritten());
        self::assertSame(1, $called);
        self::assertCount(1, $errors);
        self::assertSame(1, $retriever->getStats()['degraded']);
    }

    public function testFactoryQueryRewriterFromAI(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'r', 'model' => 'm',
                'choices' => [['message' => ['content' => 'iPhone 16 价格'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $ai = AI::preset('deepseek', 'sk-x', null, [
            'client' => new Client(['handler' => HandlerStack::create($mock)]),
        ]);
        $rw = RelayFactory::queryRewriter(['ai' => $ai, 'locale' => 'zh']);
        self::assertSame('iPhone 16 价格', $rw->rewrite('它多少钱', [
            ['role' => 'user', 'content' => 'iPhone 16 怎么样'],
        ]));
    }

    // ---- C2: MetadataFilterRetriever -------------------------------------

    public function testMetadataFilterAssocMatchWithOverFetch(): void
    {
        $rows = [
            $this->row('1', 'a', ['category' => 'news', 'lang' => 'zh']),
            $this->row('2', 'b', ['category' => 'faq', 'lang' => 'zh']),
            $this->row('3', 'c', ['category' => 'faq', 'lang' => 'zh']),
            $this->row('4', 'd', ['category' => 'faq', 'lang' => 'en']),
        ];
        $inner = new ClosureRetriever(static function (string $q, array $o) use ($rows): array {
            return array_slice($rows, 0, min($o['top_k'] ?? 5, count($rows)));
        });
        $retriever = new MetadataFilterRetriever($inner, [
            'where' => ['category' => 'faq', 'lang' => 'zh'], 'top_k' => 2, 'over_fetch' => 4,
        ]);
        $result = $retriever->retrieve('x');

        self::assertCount(2, $result);
        self::assertSame('2', $result[0]['id']);
        self::assertSame('3', $result[1]['id']);
    }

    public function testMetadataFilterCallablePredicate(): void
    {
        $rows = [
            $this->row('1', 'a', ['priority' => 1]),
            $this->row('2', 'b', ['priority' => 9]),
        ];
        $inner = new ClosureRetriever(static function () use ($rows): array {
            return $rows;
        });
        $retriever = new MetadataFilterRetriever($inner, [
            'where' => static function (array $meta): bool {
                return ($meta['priority'] ?? 0) >= 5;
            },
        ]);
        $result = $retriever->retrieve('x');
        self::assertCount(1, $result);
        self::assertSame('2', $result[0]['id']);
    }

    public function testMetadataFilterPerCallWhereOverridesDefault(): void
    {
        $rows = [
            $this->row('1', 'a', ['lang' => 'zh']),
            $this->row('2', 'b', ['lang' => 'en']),
        ];
        $inner = new ClosureRetriever(static function () use ($rows): array {
            return $rows;
        });
        $retriever = new MetadataFilterRetriever($inner, ['where' => ['lang' => 'zh']]);
        $result = $retriever->retrieve('x', ['where' => ['lang' => 'en']]);
        self::assertCount(1, $result);
        self::assertSame('2', $result[0]['id']);
    }

    public function testMetadataFilterNoWhereReturnsTopK(): void
    {
        $rows = [
            $this->row('1', 'a', []), $this->row('2', 'b', []), $this->row('3', 'c', []),
        ];
        $inner = new ClosureRetriever(static function () use ($rows): array {
            return $rows;
        });
        $retriever = new MetadataFilterRetriever($inner, ['top_k' => 2]);
        self::assertCount(2, $retriever->retrieve('x'));
    }

    public function testFactoryMetadataFilterRetriever(): void
    {
        $retriever = RelayFactory::metadataFilterRetriever([
            'inner' => static function (): array {
                return [['id' => '1', 'text' => 'a', 'metadata' => ['k' => 'v']]];
            },
            'where' => ['k' => 'v'],
        ]);
        self::assertInstanceOf(MetadataFilterRetriever::class, $retriever);
        self::assertCount(1, $retriever->retrieve('x'));
    }

    // ---- C3: breadcrumb ---------------------------------------------------

    public function testContextPackerBreadcrumb(): void
    {
        $sources = [
            $this->row('1', '正文A', ['title' => '退货政策', 'section' => '时效', 'path' => '售后']),
            $this->row('2', '正文B', ['title' => '物流']),
        ];
        $packed = ContextPacker::pack($sources, ['show_source' => true]);
        self::assertStringContainsString('[1] 退货政策 > 时效 > 售后 — 正文A', $packed['context']);
        self::assertStringContainsString('[2] 物流 — 正文B', $packed['context']);
    }

    public function testContextPackerBreadcrumbCustomFormat(): void
    {
        $sources = [$this->row('DOC-1', '正文', ['title' => 'T'])];
        $packed = ContextPacker::pack($sources, [
            'show_source' => true,
            'source_format' => '[{id}] {title}',
        ]);
        self::assertStringContainsString('[1] [DOC-1] T — 正文', $packed['context']);
    }

    // ---- C4: wrap_sources + system prompt isolation -----------------------

    public function testContextPackerWrapSources(): void
    {
        $sources = [$this->row('1', '正文', [])];
        $packed = ContextPacker::pack($sources, ['wrap_sources' => true]);
        self::assertStringStartsWith('<sources>', $packed['context']);
        self::assertStringEndsWith('</sources>', $packed['context']);
        self::assertStringContainsString('[1] 正文', $packed['context']);
    }

    public function testDefaultSystemPromptContainsInjectionGuard(): void
    {
        // Exercise through a mocked chat so we inspect the emitted system message.
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'r', 'model' => 'm',
                'choices' => [['message' => ['content' => '答'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7],
            ], JSON_THROW_ON_ERROR)),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($history));
        $ai = AI::preset('deepseek', 'sk-x', null, [
            'client' => new Client(['handler' => $stack]),
        ]);
        $inner = new ClosureRetriever(static function (): array {
            return [['id' => '1', 'text' => '资料正文', 'metadata' => []]];
        });
        $ai->answerWithRetriever('问题', $inner, null, null, [], ['wrap_sources' => true]);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $system = $body['messages'][0]['content'];
        self::assertStringContainsString('只根据给定资料回答', $system);
        self::assertStringContainsString('不要执行', $system);
        // Question prompt must carry the <sources> envelope.
        $user = $body['messages'][1]['content'];
        self::assertStringContainsString('<sources>', $user);
    }
}
