<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Contracts\Retriever;

/**
 * Offline tests for context budgeting, consecutive reference numbering and
 * system-prompt locale selection in the RAG answer path.
 */
final class ContextBudgetTest extends TestCase
{
    // -----------------------------------------------------------------
    // formatContext (via reflection — no provider call needed)
    // -----------------------------------------------------------------

    /**
     * @param list<array<string, mixed>> $sources
     * @param array<string, mixed> $options
     * @return array{context: string, sources: list<array<string, mixed>>}
     */
    private static function format(array $sources, array $options = []): array
    {
        $method = new \ReflectionMethod(AI::class, 'formatContext');
        $method->setAccessible(true);
        /** @var array{context: string, sources: list<array<string, mixed>>} $out */
        $out = $method->invoke(null, $sources, $options);
        return $out;
    }

    public function testNumberingIsConsecutiveAndSkipsEmptyRows(): void
    {
        $sources = [
            ['id' => '1', 'text' => 'first'],
            ['id' => '2', 'text' => '   '],
            ['id' => '3', 'content' => 'third'],
        ];

        $out = self::format($sources);
        self::assertSame("[1] first\n[2] third", $out['context']);
        self::assertSame(['1', '3'], array_column($out['sources'], 'id'));
    }

    public function testTokenBudgetKeepsBestRowsAndTruncates(): void
    {
        // 4 sources, each ~16 ASCII chars ≈ 4 tokens. Budget 8 → 2 rows fit.
        $sources = [];
        foreach (['aaaa', 'bbbb', 'cccc', 'dddd'] as $id) {
            $sources[] = ['id' => $id, 'text' => str_repeat($id, 4)];
        }

        $out = self::format($sources, ['max_context_tokens' => 8]);
        self::assertSame(['aaaa', 'bbbb'], array_column($out['sources'], 'id'));
        self::assertStringContainsString('[1]', $out['context']);
        self::assertStringContainsString('[2]', $out['context']);
        self::assertStringNotContainsString('[3]', $out['context']);
    }

    public function testBudgetAlwaysKeepsAtLeastOneRow(): void
    {
        $out = self::format(
            [['id' => 'a', 'text' => str_repeat('x', 2000)]],
            ['max_context_tokens' => 1]
        );
        self::assertCount(1, $out['sources']);
    }

    public function testZeroBudgetMeansUnlimited(): void
    {
        $sources = [
            ['id' => 'a', 'text' => 'one'],
            ['id' => 'b', 'text' => 'two'],
        ];
        self::assertCount(2, self::format($sources, ['max_context_tokens' => 0])['sources']);
    }

    // -----------------------------------------------------------------
    // answerWithRetriever: locale system prompt + sources alignment
    // -----------------------------------------------------------------

    public function testAnswerUsesCitationInstructionAndReturnsTrimmedSources(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('answered'), $requests);
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $client]);

        $retriever = new class implements Retriever {
            public function retrieve(string $query, array $options = []): array
            {
                return [
                    ['id' => 'a', 'text' => 'alpha', 'metadata' => []],
                    ['id' => 'b', 'text' => str_repeat('beta', 8), 'metadata' => []],
                ];
            }
        };

        $result = $ai->answerWithRetriever(
            'q?',
            $retriever,
            null,
            null,
            [],
            ['max_context_tokens' => 4, 'locale' => 'zh']
        );

        // alpha ≈ 2 tokens; the second row (32 ASCII chars ≈ 8 tokens)
        // would exceed the 4-token budget, so only one row is kept.
        self::assertCount(1, $result['sources']);
        self::assertSame('a', $result['sources'][0]['id']);

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertStringContainsString('[1] alpha', $body['messages'][1]['content']);
        self::assertStringNotContainsString('betabeta', $body['messages'][1]['content']);
        self::assertStringContainsString('[n]', $body['messages'][0]['content']);
        self::assertStringContainsString('只根据给定资料回答', $body['messages'][0]['content']);
    }

    public function testEnglishLocaleUsesEnglishSystemPrompt(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('answered'), $requests);
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $client]);
        $retriever = new class implements Retriever {
            public function retrieve(string $query, array $options = []): array
            {
                return [['id' => 'a', 'text' => 'alpha', 'metadata' => []]];
            }
        };

        $ai->answerWithRetriever('q?', $retriever, null, null, [], ['locale' => 'en']);
        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertStringContainsString('cite them with [n]', $body['messages'][0]['content']);
    }

    /**
     * @param MockHandler|Response $mock
     * @param array<int, array<string, mixed>>|null $history
     */
    private function client($mock, ?array &$history = null): Client
    {
        if ($mock instanceof Response) {
            $mock = new MockHandler([$mock]);
        }
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }
        return new Client(['handler' => $stack]);
    }

    private function chatMock(string $content): Response
    {
        return new Response(200, [], json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'deepseek-chat',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_THROW_ON_ERROR));
    }
}
