<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\Reranker;
use Relay\Contracts\Retriever;
use Relay\RelayFactory;
use Relay\Retrieval\CohereReranker;
use Relay\Retrieval\KeywordReranker;
use Relay\Retrieval\RerankingRetriever;

final class RerankTest extends TestCase
{
    // ---------- KeywordReranker (offline, zero-dependency) ----------

    public function testKeywordRerankerReordersByCoverageAndPreservesFields(): void
    {
        $rows = [
            ['id' => 'irrelevant', 'score' => 0.95, 'text' => '完全无关的内容', 'metadata' => ['src' => 'a']],
            ['id' => 'relevant', 'score' => 0.40, 'text' => '北京天气 晴 28度', 'metadata' => ['src' => 'b']],
        ];

        $out = (new KeywordReranker())->rerank('北京天气', $rows);

        self::assertSame('relevant', $out[0]['id']);
        self::assertSame('irrelevant', $out[1]['id']);
        self::assertGreaterThan($out[1]['score'], $out[0]['score']);
        // Original vector score preserved, all fields intact.
        self::assertSame(0.40, $out[0]['metadata']['vector_score']);
        self::assertSame('b', $out[0]['metadata']['src']);
        self::assertSame('irrelevant', $out[1]['id']);
        self::assertSame('a', $out[1]['metadata']['src']);
    }

    public function testKeywordRerankerFrequencyBonusAndStableTieBreak(): void
    {
        $rows = [
            ['id' => 'a', 'score' => 0.5, 'text' => 'redis 缓存', 'metadata' => []],
            ['id' => 'b', 'score' => 0.5, 'text' => 'redis redis redis 缓存 教程', 'metadata' => []],
            ['id' => 'c', 'score' => 0.5, 'text' => 'redis 缓存', 'metadata' => []],
        ];
        $out = (new KeywordReranker())->rerank('redis', $rows);

        // All cover the keyword; b repeats it most and ranks first.
        self::assertSame('b', $out[0]['id']);
        // a and c tie → original order preserved.
        self::assertSame('a', $out[1]['id']);
        self::assertSame('c', $out[2]['id']);
    }

    public function testKeywordRerankerNoTokensReturnsInputUnchanged(): void
    {
        $rows = [['id' => 'x', 'score' => 0.7, 'text' => 'anything', 'metadata' => []]];
        self::assertSame($rows, (new KeywordReranker())->rerank('###', $rows));
    }

    // ---------- CohereReranker ----------

    public function testCohereRerankerRequestFormatAndReordering(): void
    {
        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'results' => [
                    ['index' => 1, 'document' => 'doc b', 'relevance_score' => 0.92],
                    ['index' => 0, 'document' => 'doc a', 'relevance_score' => 0.31],
                ],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(GuzzleMiddleware::history($history));
        $client = new Client(['handler' => $stack]);

        $rows = [
            ['id' => 'a', 'score' => 0.8, 'text' => 'doc a', 'metadata' => ['src' => 'x']],
            ['id' => 'b', 'score' => 0.6, 'text' => 'doc b', 'metadata' => ['src' => 'y']],
        ];
        $reranker = new CohereReranker('cohere', 'sk-test', 'https://api.cohere.com/v2', 'rerank-v3.5', $client);
        $out = $reranker->rerank('query', $rows);

        // Reordered by relevance: b first.
        self::assertSame('b', $out[0]['id']);
        self::assertEqualsWithDelta(0.92, $out[0]['score'], 0.0001);
        self::assertEqualsWithDelta(0.6, $out[0]['metadata']['vector_score'], 0.0001);
        self::assertSame('y', $out[0]['metadata']['src']);
        self::assertSame('a', $out[1]['id']);
        self::assertEqualsWithDelta(0.31, $out[1]['score'], 0.0001);

        // Request body + headers.
        self::assertCount(1, $history);
        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.cohere.com/v2/rerank', (string) $request->getUri());
        self::assertSame('Bearer sk-test', $request->getHeaderLine('Authorization'));
        $body = json_decode((string) $request->getBody(), true);
        self::assertSame('rerank-v3.5', $body['model']);
        self::assertSame('query', $body['query']);
        self::assertSame(['doc a', 'doc b'], $body['documents']);
        self::assertSame(2, $body['top_n']);
    }

    public function testCohereRerankerKeepsOmittedRowsAtTail(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'results' => [['index' => 1, 'relevance_score' => 0.9]],
            ])),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $rows = [
            ['id' => 'a', 'score' => 0.8, 'text' => 'a', 'metadata' => []],
            ['id' => 'b', 'score' => 0.6, 'text' => 'b', 'metadata' => []],
            ['id' => 'c', 'score' => 0.5, 'text' => 'c', 'metadata' => []],
        ];
        $out = (new CohereReranker('cohere', 'k', 'https://x/v2', 'm', $client))->rerank('q', $rows);

        self::assertSame(['b', 'a', 'c'], array_column($out, 'id'));
        // Omitted rows keep their original score (not overwritten).
        self::assertEqualsWithDelta(0.8, $out[1]['score'], 0.0001);
    }

    public function testCohereRerankerThrowsOnInvalidResponse(): void
    {
        $mock = new MockHandler([new Response(200, [], '{"unexpected":true}')]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $this->expectException(\Relay\Exceptions\ProviderException::class);

        (new CohereReranker('cohere', 'k', 'https://x/v2', 'm', $client))->rerank('q', [
            ['id' => 'a', 'score' => 0.8, 'text' => 'a', 'metadata' => []],
        ]);
    }

    // ---------- RerankingRetriever (decorator) ----------

    public function testDecoratorOverFetchesReranksAndCutsTopK(): void
    {
        $seenTopK = [];
        $inner = new class($seenTopK) implements Retriever {
            private array $seen;
            public function __construct(array &$seen) { $this->seen = &$seen; }
            public function retrieve(string $query, array $options = []): array
            {
                $this->seen[] = $options['top_k'] ?? null;
                return [
                    ['id' => '1', 'score' => 0.9, 'text' => '无关', 'metadata' => []],
                    ['id' => '2', 'score' => 0.5, 'text' => '北京天气', 'metadata' => []],
                    ['id' => '3', 'score' => 0.4, 'text' => '北京 晴', 'metadata' => []],
                ];
            }
        };

        $rr = new RerankingRetriever($inner, new KeywordReranker(), ['top_k' => 2, 'over_fetch' => 4]);
        $out = $rr->retrieve('北京天气');

        self::assertSame(8, $seenTopK[0]);          // over-fetch = top_k(2) * 4
        self::assertCount(2, $out);                  // cut back to top_k
        self::assertSame('2', $out[0]['id']);        // reranked to the top
        self::assertSame(1, $rr->getStats()['reranks']);
    }

    public function testDecoratorRespectsRuntimeTopKOverride(): void
    {
        $seenTopK = [];
        $inner = new class($seenTopK) implements Retriever {
            private array $seen;
            public function __construct(array &$seen) { $this->seen = &$seen; }
            public function retrieve(string $query, array $options = []): array
            {
                $this->seen[] = $options['top_k'] ?? null;
                return [
                    ['id' => '1', 'score' => 0.9, 'text' => 'x', 'metadata' => []],
                    ['id' => '2', 'score' => 0.5, 'text' => '北京', 'metadata' => []],
                ];
            }
        };
        $rr = new RerankingRetriever($inner, new KeywordReranker(), ['top_k' => 5, 'over_fetch' => 2]);
        $out = $rr->retrieve('北京', ['top_k' => 1]);

        self::assertSame(2, $seenTopK[0]);          // 1 * over_fetch(2)
        self::assertCount(1, $out);
    }

    public function testDecoratorDegradesToVectorRankingOnRerankerError(): void
    {
        $inner = $this->fixedRetriever();
        $errors = [];
        $failing = new class implements Reranker {
            public function rerank(string $query, array $results): array { throw new \RuntimeException('boom'); }
        };
        $rr = new RerankingRetriever($inner, $failing, [
            'top_k' => 1,
            'on_rerank_error' => static function (\Throwable $e) use (&$errors): void { $errors[] = $e->getMessage(); },
        ]);

        $out = $rr->retrieve('q');

        self::assertCount(1, $out);
        self::assertSame('1', $out[0]['id']); // original first candidate
        self::assertSame(['boom'], $errors);
        self::assertSame(1, $rr->getStats()['degraded']);
    }

    public function testDecoratorDegradesWhenRerankerReturnsEmpty(): void
    {
        $inner = $this->fixedRetriever();
        $empty = new class implements Reranker {
            public function rerank(string $query, array $results): array { return []; }
        };
        $rr = new RerankingRetriever($inner, $empty, ['top_k' => 1]);

        self::assertSame('1', $rr->retrieve('q')[0]['id']);
        self::assertSame(1, $rr->getStats()['degraded']);
    }

    public function testDecoratorReturnsEmptyWhenInnerIsEmpty(): void
    {
        $inner = new class implements Retriever {
            public function retrieve(string $query, array $options = []): array { return []; }
        };
        $rr = new RerankingRetriever($inner, new KeywordReranker());
        self::assertSame([], $rr->retrieve('q'));
        self::assertSame(0, $rr->getStats()['reranks']);
    }

    // ---------- Factory ----------

    public function testFactoryBuildsKeywordAndCohereRerankers(): void
    {
        $inner = $this->fixedRetriever();

        $kw = RelayFactory::rerankingRetriever([
            'inner' => $inner,
            'reranker' => ['type' => 'keyword'],
            'top_k' => 1,
            'over_fetch' => 1,
        ]);
        self::assertSame('1', $kw->retrieve('q')[0]['id']);

        $history = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'results' => [['index' => 1, 'relevance_score' => 0.99], ['index' => 0, 'relevance_score' => 0.1]],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(GuzzleMiddleware::history($history));
        $client = new Client(['handler' => $stack]);

        $co = RelayFactory::rerankingRetriever([
            'inner' => $inner,
            'reranker' => [
                'type' => 'cohere', 'api_key' => 'sk-test', 'base_uri' => 'https://api.cohere.com/v2',
                'model' => 'rerank-v3.5', 'client' => $client,
            ],
            'top_k' => 2,
            'over_fetch' => 1,
        ]);
        $out = $co->retrieve('q');
        self::assertSame('2', $out[0]['id']); // index 1 scored higher
        self::assertCount(1, $history);
    }

    public function testFactoryRejectsInvalidRerankerType(): void
    {
        $this->expectException(\Relay\Exceptions\RelayException::class);
        RelayFactory::rerankingRetriever([
            'inner' => $this->fixedRetriever(),
            'reranker' => ['type' => 'unknown'],
        ]);
    }

    // ---------- helpers ----------

    private function fixedRetriever(): Retriever
    {
        return new \Relay\Retrieval\ClosureRetriever(static function (string $query, array $options): array {
            return [
                ['id' => '1', 'score' => 0.9, 'text' => 'first', 'metadata' => []],
                ['id' => '2', 'score' => 0.5, 'text' => 'second', 'metadata' => []],
            ];
        });
    }
}
