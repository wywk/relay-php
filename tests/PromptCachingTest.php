<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\DTO\Usage;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

/**
 * Offline tests for prompt-caching support: unified cache metrics on Usage,
 * Message::cachedSystem() mapping to Anthropic cache_control, and per-provider
 * request shapes staying untouched.
 */
final class PromptCachingTest extends TestCase
{
    // -----------------------------------------------------------------
    // Usage: unified cache metrics
    // -----------------------------------------------------------------

    public function testUsageFromOpenAIArrayReadsPromptTokensDetails(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 2000,
            'completion_tokens' => 100,
            'total_tokens' => 2100,
            'prompt_tokens_details' => ['cached_tokens' => 1500],
        ]);

        self::assertSame(2000, $usage->promptTokens);
        self::assertSame(1500, $usage->cachedTokens, 'OpenAI cached_tokens maps to cachedTokens');
        self::assertSame(0, $usage->cacheWriteTokens, 'auto-caching providers never report cache writes');
        self::assertTrue($usage->hasCacheMetrics());
    }

    public function testUsageFromDeepSeekArrayReadsCacheHitTokens(): void
    {
        $usage = Usage::fromArray([
            'prompt_tokens' => 1800,
            'completion_tokens' => 60,
            'total_tokens' => 1860,
            'prompt_cache_hit_tokens' => 1024,
            'prompt_cache_miss_tokens' => 776,
        ]);

        self::assertSame(1024, $usage->cachedTokens, 'DeepSeek prompt_cache_hit_tokens maps to cachedTokens');
        self::assertSame(0, $usage->cacheWriteTokens);
        self::assertTrue($usage->hasCacheMetrics());
    }

    public function testUsageFromAnthropicArrayReadsReadAndWrite(): void
    {
        $usage = Usage::fromArray([
            'input_tokens' => 200,
            'output_tokens' => 50,
            'cache_read_input_tokens' => 1500,
            'cache_creation_input_tokens' => 900,
        ]);

        self::assertSame(0, $usage->promptTokens, 'fromArray expects OpenAI keys; provider maps Anthropic ones itself');
        self::assertSame(1500, $usage->cachedTokens);
        self::assertSame(900, $usage->cacheWriteTokens);
    }

    public function testUsageWithoutCacheFieldsStaysBackwardCompatible(): void
    {
        $usage = Usage::fromArray(['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15]);

        self::assertSame(0, $usage->cachedTokens);
        self::assertSame(0, $usage->cacheWriteTokens);
        self::assertFalse($usage->hasCacheMetrics());

        $legacy = new Usage(1, 2, 3);
        self::assertSame(0, $legacy->cachedTokens);
        self::assertSame(0, $legacy->cacheWriteTokens);
    }

    // -----------------------------------------------------------------
    // OpenAI-compatible provider: usage flows through with cache fields
    // -----------------------------------------------------------------

    public function testOpenAIProviderSurfacesCachedTokens(): void
    {
        $requests = [];
        $provider = $this->openAIProvider([
            'usage' => [
                'prompt_tokens' => 2000,
                'completion_tokens' => 100,
                'total_tokens' => 2100,
                'prompt_tokens_details' => ['cached_tokens' => 1500],
            ],
        ], $requests);

        $response = $provider->chat(new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertNotNull($response->usage);
        self::assertSame(1500, $response->usage->cachedTokens);
        self::assertSame(2000, $response->usage->promptTokens, 'OpenAI prompt tokens INCLUDE cached tokens');
    }

    public function testOpenAIRequestIgnoresCacheableMarker(): void
    {
        $requests = [];
        $provider = $this->openAIProvider(['choices' => [['message' => ['content' => 'ok']]]], $requests);

        $provider->chat(new ChatRequest('deepseek-chat', [
            Message::cachedSystem('Long stable system prompt.'),
            Message::user('hi'),
        ]));

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame(
            ['role' => 'system', 'content' => 'Long stable system prompt.'],
            $body['messages'][0],
            'no cache_control leakage into the OpenAI wire format'
        );
    }

    // -----------------------------------------------------------------
    // Anthropic provider: cache_control breakpoints + cache usage
    // -----------------------------------------------------------------

    public function testCachedSystemEmitsCacheControlBlock(): void
    {
        $requests = [];
        $provider = $this->anthropicProvider([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ], $requests);

        $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [
            Message::cachedSystem('You are a support agent for ACME.'),
            Message::user('hi'),
        ]));

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame([
            [
                'type' => 'text',
                'text' => 'You are a support agent for ACME.',
                'cache_control' => ['type' => 'ephemeral'],
            ],
        ], $body['system']);
    }

    public function testPlainSystemStaysAString(): void
    {
        $requests = [];
        $provider = $this->anthropicProvider([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ], $requests);

        $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [
            Message::system('Be concise.'),
            Message::user('hi'),
        ]));

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame('Be concise.', $body['system'], 'no cacheable marker → unchanged string payload');
    }

    public function testCachedSystemWithMultipleSystemMessagesMergesIntoOneBreakpoint(): void
    {
        $requests = [];
        $provider = $this->anthropicProvider([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ], $requests);

        $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [
            Message::cachedSystem('Part one.'),
            Message::system('Part two.'),
            Message::user('hi'),
        ]));

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertSame([[
            'type' => 'text',
            'text' => "Part one.\n\nPart two.",
            'cache_control' => ['type' => 'ephemeral'],
        ]], $body['system']);
    }

    public function testJsonSchemaInstructionAppendsAfterCacheBreakpoint(): void
    {
        $requests = [];
        $provider = $this->anthropicProvider([
            'content' => [['type' => 'text', 'text' => '{"ok":true}']],
            'usage' => ['input_tokens' => 100, 'output_tokens' => 10],
        ], $requests);

        $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [
            Message::cachedSystem('Stable system prompt.'),
            Message::user('hi'),
        ], null, null, null, new JsonSchema('answer', ['type' => 'object'])));

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertCount(2, $body['system'], 'cached block + appended instruction block');
        self::assertSame('Stable system prompt.', $body['system'][0]['text']);
        self::assertSame(['type' => 'ephemeral'], $body['system'][0]['cache_control'], 'breakpoint stays on the stable prefix');
        self::assertArrayNotHasKey('cache_control', $body['system'][1], 'instruction block is outside the cache point');
        self::assertStringContainsString('JSON schema', (string) $body['system'][1]['text']);
    }

    public function testAnthropicResponseSurfacesCacheUsage(): void
    {
        $requests = [];
        $provider = $this->anthropicProvider([
            'content' => [['type' => 'text', 'text' => 'ok']],
            'usage' => [
                'input_tokens' => 200,
                'output_tokens' => 50,
                'cache_read_input_tokens' => 1500,
                'cache_creation_input_tokens' => 900,
            ],
        ], $requests);

        $response = $provider->chat(new ChatRequest('claude-3-5-haiku-20241022', [Message::user('hi')]));

        self::assertNotNull($response->usage);
        self::assertSame(1500, $response->usage->cachedTokens);
        self::assertSame(900, $response->usage->cacheWriteTokens);
        self::assertSame(200, $response->usage->promptTokens, 'Anthropic input_tokens EXCLUDES cache tokens');
    }

    public function testAnthropicStreamMessageStartCarriesCacheUsage(): void
    {
        $provider = $this->anthropicStreamProvider([
            ['type' => 'message_start', 'message' => [
                'usage' => [
                    'input_tokens' => 200,
                    'cache_read_input_tokens' => 1500,
                    'cache_creation_input_tokens' => 900,
                ],
            ]],
            ['type' => 'content_block_delta', 'delta' => ['type' => 'text_delta', 'text' => 'hi']],
            ['type' => 'message_delta', 'delta' => ['stop_reason' => 'end_turn'], 'usage' => ['output_tokens' => 7]],
        ]);

        $deltas = iterator_to_array($provider->stream(new ChatRequest('claude-3-5-haiku-20241022', [Message::user('hi')])));
        $start = $deltas[0]->usage;
        self::assertNotNull($start);
        self::assertSame(200, $start->promptTokens);
        self::assertSame(1500, $start->cachedTokens);
        self::assertSame(900, $start->cacheWriteTokens);
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    /**
     * @param array<string, mixed> $responseBody
     * @param array<int, array<string, mixed>> $requests history sink (by reference)
     */
    private function openAIProvider(array $responseBody, array &$requests): OpenAICompatibleProvider
    {
        $requests = [];
        $mock = new MockHandler([new Response(200, [], json_encode($responseBody, JSON_THROW_ON_ERROR))]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        return new OpenAICompatibleProvider(
            'deepseek',
            'sk-test',
            'https://api.deepseek.com/v1',
            new Client(['handler' => $stack])
        );
    }

    /**
     * @param array<string, mixed> $responseBody
     * @param array<int, array<string, mixed>> $requests history sink (by reference)
     */
    private function anthropicProvider(array $responseBody, array &$requests): AnthropicProvider
    {
        $requests = [];
        $mock = new MockHandler([new Response(200, [], json_encode($responseBody, JSON_THROW_ON_ERROR))]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        return new AnthropicProvider(
            'anthropic',
            'sk-ant-test',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack])
        );
    }

    /**
     * @param list<array<string, mixed>> $events
     */
    private function anthropicStreamProvider(array $events): AnthropicProvider
    {
        $lines = ["event: stream"];
        foreach ($events as $event) {
            $lines[] = 'data: '.json_encode($event, JSON_THROW_ON_ERROR);
        }
        $lines[] = 'data: [DONE]';
        $body = implode("\n\n", $lines)."\n\n";

        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], $body)]);

        return new AnthropicProvider(
            'anthropic',
            'sk-ant-test',
            'https://api.anthropic.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
