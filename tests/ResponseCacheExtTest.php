<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Cache\ResponseCache;
use Relay\Contracts\Guard;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Observability\CallTrace;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class ResponseCacheExtTest extends TestCase
{
    public function testChatJsonCacheHitSkipsProviderAndGuards(): void
    {
        $provider = new ExtCacheProvider([
            new ChatResponse('{"ok":true,"n":1}', 'm1', 'primary', new Usage(10, 5, 15)),
        ]);
        $logger = new ExtCacheLogger();
        $cache = new ResponseCache(new ArrayCache(), ['chat_json' => true]);
        $relay = (new Relay(0, 0, $logger))
            ->addProvider($provider)
            ->responseCache($cache);
        $request = new ChatRequest('m1', [Message::user('extract ok')], 0.0);
        $schema = [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean'], 'n' => ['type' => 'integer']],
            'required' => ['ok', 'n'],
        ];

        $first = $relay->chatJson(['primary'], $request, $schema);
        self::assertSame(['ok' => true, 'n' => 1], $first);
        self::assertCount(1, $provider->requests);

        $trace = new CallTrace();
        $second = $relay->chatJson(['primary'], $request, $schema, $trace);
        self::assertSame(['ok' => true, 'n' => 1], $second);
        self::assertCount(1, $provider->requests, 'cached chatJson must not reach the provider');
        self::assertTrue($trace->wasCacheHit());
        self::assertTrue($trace->wasClean());
        self::assertSame('cache', $trace->providerUsed);
        self::assertNull($trace->usage);

        self::assertNotNull($cache->getJson(['primary'], $this->withSchema($request, $schema)));
        self::assertContains('relay.cache.hit', $logger->messages());
    }

    public function testChatJsonCacheIsDisabledByDefaultAndHonoursTemperature(): void
    {
        $provider = new ExtCacheProvider([
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
            new ChatResponse('{"ok":true}', 'm1', 'primary'),
        ]);
        $schema = [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean']],
            'required' => ['ok'],
        ];

        // Default: chat_json is off.
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache()));
        $cold = new ChatRequest('m1', [Message::user('q')], 0.0);
        $relay->chatJson(['primary'], $cold, $schema);
        $relay->chatJson(['primary'], $cold, $schema);
        self::assertCount(2, $provider->requests, 'chat_json must stay off by default');

        // Enabled: temperature 0.7 still bypasses, 0.0 is cached.
        $relay2 = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache(), ['chat_json' => true]));
        $warm = new ChatRequest('m1', [Message::user('q')], 0.7);
        $relay2->chatJson(['primary'], $warm, $schema);
        $relay2->chatJson(['primary'], $warm, $schema);
        self::assertCount(4, $provider->requests, 'temperature 0.7 bypasses the cache');

        $relay2->chatJson(['primary'], $cold, $schema);
        $relay2->chatJson(['primary'], $cold, $schema);
        self::assertCount(5, $provider->requests, 'temperature 0.0 should be served from cache once');
    }

    public function testPutJsonAndGetJsonRoundTripPreservesUsageAndRejectsCorruptEntries(): void
    {
        $store = new ArrayCache();
        $cache = new ResponseCache($store, ['chat_json' => true]);
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);
        $response = new ChatResponse('raw', 'm1', 'primary', new Usage(11, 7, 18, 2, 3, 4), 'req-9', [], 'stop');

        $cache->putJson(['primary'], $request, ['a' => [1, 2]], $response);
        $hit = $cache->getJson(['primary'], $request);
        self::assertNotNull($hit);
        self::assertSame(['a' => [1, 2]], $hit['data']);
        self::assertSame(11, $hit['response']->usage->promptTokens);
        self::assertSame(7, $hit['response']->usage->completionTokens);
        self::assertSame(4, $hit['response']->usage->reasoningTokens);
        self::assertSame('req-9', $hit['response']->requestId);

        $store->set($cache->chatJsonKey(['primary'], $request), ['data' => 'not-an-array', 'response' => []]);
        self::assertNull($cache->getJson(['primary'], $request));

        $store->set($cache->chatJsonKey(['primary'], $request), ['data' => ['x' => 1], 'response' => ['garbage' => true]]);
        self::assertNull($cache->getJson(['primary'], $request));
    }

    public function testStreamCacheHitReplaysContentReasoningToolCallsAndUsage(): void
    {
        $streamDeltas = [
            new StreamDelta(null, 'assistant', null, null, 'primary', null, 'think '),
            new StreamDelta('Hello ', null, null, null, 'primary'),
            new StreamDelta('world', null, null, null, 'primary', [
                ['index' => 0, 'id' => 'call_1', 'type' => 'function', 'function' => ['name' => 'weather', 'arguments' => '{"city":']],
            ]),
            new StreamDelta(null, null, null, null, 'primary', [
                ['index' => 0, 'function' => ['arguments' => '"北京"}']],
            ]),
            new StreamDelta(null, null, 'tool_calls', new Usage(6, 4, 10), 'primary'),
        ];
        $provider = new ExtCacheProvider([], [$streamDeltas]);
        $cache = new ResponseCache(new ArrayCache(), [
            'stream' => true,
            'stream_replay_chunk_size' => 4,
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->responseCache($cache);
        $request = new ChatRequest('m1', [Message::user('stream me')], 0.0);

        $gen = $relay->streamResponse(['primary'], $request);
        foreach ($gen as $ignored) {
            // consume
        }
        $first = $gen->getReturn();
        self::assertCount(1, $provider->requests);
        self::assertSame('Hello world', $first->content);
        self::assertSame('think ', $first->reasoning);
        self::assertCount(1, $first->toolCalls);
        self::assertSame('call_1', $first->toolCalls[0]->id);
        self::assertSame('weather', $first->toolCalls[0]->name);
        self::assertSame('{"city":"北京"}', $first->toolCalls[0]->arguments);
        self::assertSame('tool_calls', $first->finishReason);

        $trace = new CallTrace();
        $gen2 = $relay->streamResponse(['primary'], $request, $trace);
        $contentChunks = [];
        $reasoningChunks = [];
        $toolDeltaCount = 0;
        $finalDelta = null;
        foreach ($gen2 as $delta) {
            if ($delta->content !== null) {
                $contentChunks[] = $delta->content;
            }
            if ($delta->reasoning !== null) {
                $reasoningChunks[] = $delta->reasoning;
            }
            if ($delta->toolCallDeltas !== null) {
                $toolDeltaCount += count($delta->toolCallDeltas);
            }
            if ($delta->finishReason !== null) {
                $finalDelta = $delta;
            }
        }
        $second = $gen2->getReturn();

        self::assertCount(1, $provider->requests, 'replay must not call the provider');
        self::assertSame(['Hell', 'o wo', 'rld'], $contentChunks);
        self::assertSame(['thin', 'k '], $reasoningChunks);
        self::assertSame(1, $toolDeltaCount);
        self::assertNotNull($finalDelta);
        self::assertSame('tool_calls', $finalDelta->finishReason);
        self::assertNotNull($finalDelta->usage);
        self::assertSame(10, $finalDelta->usage->totalTokens);
        self::assertSame('primary', $finalDelta->provider);

        self::assertSame('Hello world', $second->content);
        self::assertSame('think ', $second->reasoning);
        self::assertCount(1, $second->toolCalls);
        self::assertSame('{"city":"北京"}', $second->toolCalls[0]->arguments);
        self::assertSame('tool_calls', $second->finishReason);
        self::assertSame(10, $second->usage->totalTokens);
        self::assertSame('primary', $second->provider);

        self::assertTrue($trace->wasCacheHit());
        self::assertSame('cache', $trace->providerUsed);
    }

    public function testStreamCacheIsWrittenOnlyWhenFullyConsumed(): void
    {
        $provider = new ExtCacheProvider([], [
            [
                new StreamDelta('one', 'assistant', null, null, 'primary'),
                new StreamDelta('two', null, 'stop', new Usage(1, 2, 3), 'primary'),
            ],
            [
                new StreamDelta('fresh', 'assistant', 'stop', new Usage(1, 1, 2), 'primary'),
            ],
        ]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache(), ['stream' => true]));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        foreach ($relay->stream(['primary'], $request) as $delta) {
            break; // abandon mid-stream: must not cache a partial result
        }

        $text = '';
        foreach ($relay->stream(['primary'], $request) as $delta) {
            $text .= (string) $delta->content;
        }
        self::assertSame('fresh', $text);
        self::assertCount(2, $provider->requests, 'abandoned stream must not have cached');
    }

    public function testChatAndStreamShareCacheEntries(): void
    {
        // chat first, stream replays.
        $provider = new ExtCacheProvider([
            new ChatResponse('shared answer', 'm1', 'primary', new Usage(2, 3, 5), null, [], 'stop'),
        ]);
        $relay = (new Relay(0, 0))
            ->addProvider($provider)
            ->responseCache(new ResponseCache(new ArrayCache(), ['stream' => true]));
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);

        self::assertSame('shared answer', $relay->chat(['primary'], $request)->content);
        $gen = $relay->streamResponse(['primary'], $request);
        $text = '';
        foreach ($gen as $delta) {
            $text .= (string) $delta->content;
        }
        $replayed = $gen->getReturn();
        self::assertSame('shared answer', $text);
        self::assertSame('shared answer', $replayed->content);
        self::assertCount(1, $provider->requests, 'stream must replay the chat() cache entry');
        self::assertSame(5, $replayed->usage->totalTokens);

        // stream first, chat reuses it.
        $provider2 = new ExtCacheProvider([], [[
            new StreamDelta('from stream', 'assistant', null, null, 'primary'),
            new StreamDelta(null, null, 'stop', new Usage(4, 6, 10), 'primary'),
        ]]);
        $relay2 = (new Relay(0, 0))
            ->addProvider($provider2)
            ->responseCache(new ResponseCache(new ArrayCache(), ['stream' => true]));
        foreach ($relay2->stream(['primary'], $request) as $ignored) {
        }
        $fromChat = $relay2->chat(['primary'], $request);
        self::assertSame('from stream', $fromChat->content);
        self::assertSame(10, $fromChat->usage->totalTokens);
        self::assertCount(1, $provider2->requests, 'chat must reuse the stream-written entry');
    }

    public function testForgetAndBatchInvalidation(): void
    {
        $cache = new ResponseCache(new ArrayCache(), ['prefix' => 'ext.prefix.', 'chat_json' => true]);
        self::assertSame('ext.prefix.', $cache->prefix());

        $r1 = new ChatRequest('m1', [Message::user('one')], 0.0);
        $r2 = new ChatRequest('m2', [Message::user('two')], 0.0);
        $r3 = new ChatRequest('m1', [Message::user('three')], 0.0);

        $cache->put(['primary'], $r1, new ChatResponse('a', 'm1', 'primary'));
        $cache->put(['primary'], $r2, new ChatResponse('b', 'm2', 'primary'));
        $cache->put(['primary', 'backup'], $r3, new ChatResponse('c', 'm1', 'primary', null, null, [], 'stop'));
        $cache->putJson(['primary'], $r1, ['ok' => true], new ChatResponse('{"ok":true}', 'm1', 'primary'));

        self::assertSame(3, $cache->forgetModel('m1'));
        self::assertNull($cache->get(['primary'], $r1));
        self::assertNull($cache->get(['primary', 'backup'], $r3));
        self::assertNull($cache->getJson(['primary'], $r1));
        self::assertNotNull($cache->get(['primary'], $r2));

        self::assertSame(1, $cache->forgetChain(['primary']));
        self::assertNull($cache->get(['primary'], $r2));

        $cache->put(['primary'], $r1, new ChatResponse('a', 'm1', 'primary'));
        $cache->put(['primary'], $r2, new ChatResponse('b', 'm2', 'primary'));
        self::assertSame(2, $cache->forgetAll());
        self::assertNull($cache->get(['primary'], $r1));
        self::assertNull($cache->get(['primary'], $r2));
        self::assertSame(0, $cache->forgetAll(), 'second forgetAll has nothing left to remove');
    }

    public function testForgetRemovesBothChatAndChatJsonKeys(): void
    {
        $cache = new ResponseCache(new ArrayCache(), ['chat_json' => true]);
        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);
        $cache->put(['primary'], $request, new ChatResponse('x', 'm1', 'primary'));
        $cache->putJson(['primary'], $request, ['ok' => true], new ChatResponse('{"ok":true}', 'm1', 'primary'));

        self::assertNotNull($cache->get(['primary'], $request));
        self::assertNotNull($cache->getJson(['primary'], $request));

        $cache->forget(['primary'], $request);
        self::assertNull($cache->get(['primary'], $request));
        self::assertNull($cache->getJson(['primary'], $request));
    }

    public function testCorruptIndexIsTolerated(): void
    {
        $store = new ArrayCache();
        $cache = new ResponseCache($store, ['prefix' => 'bad.']);
        $store->set('bad.__index', 'not-an-array');

        self::assertSame(0, $cache->forgetAll());
        self::assertSame(0, $cache->forgetModel('m1'));
        self::assertSame(0, $cache->forgetChain(['primary']));

        $request = new ChatRequest('m1', [Message::user('hi')], 0.0);
        $cache->put(['primary'], $request, new ChatResponse('ok', 'm1', 'primary'));
        self::assertNotNull($cache->get(['primary'], $request));
    }

    public function testRelayFactoryWiresChatJsonAndStreamOptions(): void
    {
        $history = new \ArrayObject();
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"hi\"},\"finish_reason\":null}]}\n\n"
            ."data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}],\"usage\":{\"prompt_tokens\":1,\"completion_tokens\":1,\"total_tokens\":2}}\n\n"
            ."data: [DONE]\n\n";
        $mock = new MockHandler([
            new GuzzleResponse(200, [], json_encode([
                'model' => 'm1',
                'choices' => [['message' => ['role' => 'assistant', 'content' => '{"ok":true}'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
            ])),
            new GuzzleResponse(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($sse)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'primary',
                'api_key' => 'sk-test',
                'base_uri' => 'https://api.example.com/v1',
                'client' => new Client(['handler' => $stack]),
            ]],
            'response_cache' => [
                'store' => 'array',
                'chat_json' => true,
                'stream' => true,
                'stream_replay_chunk_size' => 1,
            ],
        ]);

        $schema = [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean']],
            'required' => ['ok'],
        ];
        $jsonRequest = new ChatRequest('m1', [Message::user('extract')], 0.0);
        self::assertSame(['ok' => true], $relay->chatJson(['primary'], $jsonRequest, $schema));
        self::assertSame(['ok' => true], $relay->chatJson(['primary'], $jsonRequest, $schema));

        $streamRequest = new ChatRequest('m1', [Message::user('stream')], 0.0);
        $gen = $relay->streamResponse(['primary'], $streamRequest);
        $chunks = [];
        foreach ($gen as $delta) {
            if ($delta->content !== null) {
                $chunks[] = $delta->content;
            }
        }
        self::assertSame(['hi'], $chunks);
        self::assertSame('hi', $gen->getReturn()->content);
        $gen2 = $relay->streamResponse(['primary'], $streamRequest);
        $replayedChunks = [];
        foreach ($gen2 as $delta) {
            if ($delta->content !== null) {
                $replayedChunks[] = $delta->content;
            }
        }
        self::assertSame(['h', 'i'], $replayedChunks, 'replay honours stream_replay_chunk_size');
        self::assertSame('hi', $gen2->getReturn()->content);

        self::assertCount(2, $history, 'one chatJson + one stream upstream call; replays are cached');
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function withSchema(ChatRequest $request, array $schema): ChatRequest
    {
        // Mirrors Relay::withJsonSchema(): the key is computed over the request
        // as sent, which includes response_format.
        return new ChatRequest(
            $request->model,
            $request->messages,
            $request->temperature,
            $request->maxTokens,
            $request->extra,
            new JsonSchema('response', $schema)
        );
    }
}

final class ExtCacheProvider implements Provider
{
    /** @var list<ChatRequest> */
    public array $requests = [];

    /** @var list<ChatResponse> */
    private array $chatScript;

    /** @var list<list<StreamDelta>> */
    private array $streamScript;

    /**
     * @param list<ChatResponse> $chatScript
     * @param list<list<StreamDelta>> $streamScript
     */
    public function __construct(array $chatScript = [], array $streamScript = [], string $name = 'primary')
    {
        $this->chatScript = array_values($chatScript);
        $this->streamScript = array_values($streamScript);
        $this->providerName = $name;
    }

    private string $providerName;

    public function name(): string
    {
        return $this->providerName;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->chatScript === []) {
            throw new \RuntimeException('ExtCacheProvider chat script exhausted.');
        }

        return array_shift($this->chatScript);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $this->requests[] = $request;
        if ($this->streamScript === []) {
            throw new \RuntimeException('ExtCacheProvider stream script exhausted.');
        }
        $deltas = array_shift($this->streamScript);
        foreach ($deltas as $delta) {
            yield $delta;
        }
    }
}

final class ExtCountingGuard implements Guard
{
    public int $before = 0;

    public int $after = 0;

    public function beforeCall(string $provider, ChatRequest $request): void
    {
        $this->before++;
    }

    public function afterCall(string $provider, string $model, ?Usage $usage): void
    {
        $this->after++;
    }
}

final class ExtCacheLogger extends AbstractLogger
{
    /** @var list<string> */
    public array $records = [];

    /**
     * @param mixed $level
     * @param mixed $message
     * @param array<string, mixed> $context
     */
    public function log($level, $message, array $context = []): void
    {
        $this->records[] = (string) $message;
    }

    /**
     * @return list<string>
     */
    public function messages(): array
    {
        return $this->records;
    }
}
