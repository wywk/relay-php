<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class RelayTraceTest extends TestCase
{
    private function openAiProvider(MockHandler $mock, string $name = 'p'): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'sk-test',
            'https://example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }

    private function okResponse(string $content = 'final', array $usage = [3, 5, 8]): Response
    {
        return new Response(200, [], json_encode([
            'id' => 'r-1',
            'model' => 'm-1',
            'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => $usage[0],
                'completion_tokens' => $usage[1],
                'total_tokens' => $usage[2],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    public function testCleanCallRecordsSingleAttemptOk(): void
    {
        $relay = new Relay(1, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([$this->okResponse()])));

        $trace = new CallTrace();
        $response = $relay->chat(['p'], new ChatRequest('m-1', [Message::user('hi')]), $trace);

        self::assertSame('final', $response->content);
        self::assertSame('ok', $trace->status);
        self::assertSame('chat', $trace->operation);
        self::assertSame(['p'], $trace->chain);
        self::assertSame('p', $trace->providerUsed);
        self::assertSame('stop', $trace->finishReason);
        self::assertSame('m-1', $trace->model);
        self::assertSame(8, $trace->usage !== null ? $trace->usage->totalTokens : null);
        self::assertSame(0, $trace->failureCount());
        self::assertSame(0, $trace->circuitSkipCount());
        self::assertFalse($trace->fellBack());
        self::assertTrue($trace->wasClean());
        self::assertGreaterThanOrEqual(0, $trace->totalMs());

        // Event timeline: exactly one attempt_ok.
        $okEvents = array_values(array_filter($trace->events, static function (array $e): bool {
            return ($e['type'] ?? '') === 'attempt_ok';
        }));
        self::assertCount(1, $okEvents);
        self::assertSame('p', $okEvents[0]['provider']);
        self::assertSame(1, $okEvents[0]['attempt']);
        self::assertArrayHasKey('duration_ms', $okEvents[0]);
        self::assertSame(8, $okEvents[0]['usage_total_tokens']);
    }

    public function testRetryThenSuccessRecordsFailureAndOk(): void
    {
        $relay = new Relay(1, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([
            new Response(500, [], 'down'),
            $this->okResponse(),
        ])));

        $trace = new CallTrace();
        $relay->chat(['p'], new ChatRequest('m-1', [Message::user('hi')]), $trace);

        self::assertSame('ok', $trace->status);
        self::assertSame('p', $trace->providerUsed);
        self::assertSame(1, $trace->failureCount());
        self::assertFalse($trace->wasClean());

        $types = array_map(static function (array $e): string {
            return (string) ($e['type'] ?? '');
        }, $trace->events);
        self::assertSame(['attempt_failed', 'attempt_ok'], $types);

        $failed = $trace->events[0];
        self::assertSame('p', $failed['provider']);
        self::assertSame(1, $failed['attempt']);
        self::assertSame(0, $failed['delay_ms']);
        self::assertStringContainsString('500', $failed['error']);
    }

    public function testFallbackRecordsFallbackEvent(): void
    {
        $relay = new Relay(0, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([
            new Response(500, [], 'primary down'),
        ]), 'primary'));
        $relay->addProvider($this->openAiProvider(new MockHandler([
            $this->okResponse('from fallback'),
        ]), 'backup'));

        $trace = new CallTrace();
        $response = $relay->chat(['primary', 'backup'], new ChatRequest('m-1', [Message::user('hi')]), $trace);

        self::assertSame('from fallback', $response->content);
        self::assertSame('backup', $trace->providerUsed);
        self::assertTrue($trace->fellBack());
        self::assertFalse($trace->wasClean());

        $fallbackEvents = array_values(array_filter($trace->events, static function (array $e): bool {
            return ($e['type'] ?? '') === 'fallback';
        }));
        self::assertCount(1, $fallbackEvents);
        self::assertSame('primary', $fallbackEvents[0]['from']);
        self::assertSame('backup', $fallbackEvents[0]['to']);
        self::assertStringContainsString('primary down', $fallbackEvents[0]['error'] ?? '');
    }

    public function testAllProvidersFailTraceStillComplete(): void
    {
        $relay = new Relay(0, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([
            new Response(500, [], 'down'),
        ])));

        $trace = new CallTrace();
        try {
            $relay->chat(['p'], new ChatRequest('m-1', [Message::user('hi')]), $trace);
            self::fail('Expected RelayException.');
        } catch (RelayException $e) {
            // Trace must remain inspectable after the rethrow.
            self::assertSame('failed', $trace->status);
            self::assertSame(1, $trace->failureCount());
            self::assertNull($trace->providerUsed);
            self::assertNotNull($trace->finishedAt);
            self::assertGreaterThanOrEqual(0, $trace->totalMs());
            self::assertNotNull($trace->error);
            $snapshot = $trace->toArray();
            self::assertSame('failed', $snapshot['status']);
            self::assertCount(2, $snapshot['events']);
            self::assertSame('attempt_failed', $snapshot['events'][0]['type']);
            self::assertSame('fallback', $snapshot['events'][1]['type']);
            self::assertNull($snapshot['events'][1]['to']);
        }
    }

    public function testCircuitSkipRecorded(): void
    {
        // Trip the breaker first: threshold 1 means one failure opens it.
        $relay = new Relay(0, 0, null, 1, 60000);
        $relay->addProvider($this->openAiProvider(new MockHandler([
            new Response(500, [], 'down'),
        ]), 'primary'));
        $relay->addProvider($this->openAiProvider(new MockHandler([
            $this->okResponse('via backup'),
            $this->okResponse('via backup'),
        ]), 'backup'));

        // First call: primary fails, breaker opens, chain falls to backup.
        $relay->chat(['primary', 'backup'], new ChatRequest('m-1', [Message::user('a')]));

        // Second call: primary is circuit-broken and skipped.
        $trace = new CallTrace();
        $relay->chat(['primary', 'backup'], new ChatRequest('m-1', [Message::user('b')]), $trace);

        self::assertSame('backup', $trace->providerUsed);
        self::assertSame(1, $trace->circuitSkipCount());
        self::assertSame('circuit_skip', $trace->events[0]['type']);
        self::assertSame('primary', $trace->events[0]['provider']);
    }

    public function testChatJsonTrace(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'm-1',
                'choices' => [['message' => ['content' => '{"city":"Hangzhou","temp":22}']]],
                'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 9, 'total_tokens' => 13],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $relay = new Relay(1, 0);
        $relay->addProvider($this->openAiProvider($mock));

        $trace = new CallTrace();
        $data = $relay->chatJson(
            ['p'],
            new ChatRequest('m-1', [Message::user('weather')]),
            ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]],
            $trace
        );

        self::assertSame(['city' => 'Hangzhou', 'temp' => 22], $data);
        self::assertSame('chat_json', $trace->operation);
        self::assertSame('ok', $trace->status);
        self::assertSame('p', $trace->providerUsed);
        self::assertSame(13, $trace->usage !== null ? $trace->usage->totalTokens : null);
        self::assertTrue($trace->wasClean());
    }

    public function testStreamTraceCapturesTtfbUsageAndFinishReason(): void
    {
        $sse = "data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"hello\"}}]}\n\n"
            ."data: {\"choices\":[{\"delta\":{\"content\":\" world\"}}]}\n\n"
            ."data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\n"
            ."data: {\"choices\":[],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":4,\"total_tokens\":6}}\n\n"
            ."data: [DONE]\n\n";
        $relay = new Relay(1, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([new Response(200, [], $sse)])));

        $trace = new CallTrace();
        $chunks = [];
        foreach ($relay->stream(['p'], new ChatRequest('m-1', [Message::user('hi')]), $trace) as $delta) {
            $chunks[] = $delta;
        }

        self::assertCount(4, $chunks);
        self::assertSame('stream', $trace->operation);
        self::assertSame('ok', $trace->status);
        self::assertSame('p', $trace->providerUsed);
        self::assertSame('stop', $trace->finishReason);
        self::assertSame(6, $trace->usage !== null ? $trace->usage->totalTokens : null);
        self::assertSame('m-1', $trace->model);
        self::assertSame('hello', $chunks[0]->content);
        self::assertSame(' world', $chunks[1]->content);
        self::assertSame('stop', $chunks[2]->finishReason);

        $okEvents = array_values(array_filter($trace->events, static function (array $e): bool {
            return ($e['type'] ?? '') === 'attempt_ok';
        }));
        self::assertCount(1, $okEvents);
        self::assertArrayHasKey('ttfb_ms', $okEvents[0]);
    }

    public function testCallTraceToArrayIsJsonSerializable(): void
    {
        $relay = new Relay(0, 0);
        $relay->addProvider($this->openAiProvider(new MockHandler([$this->okResponse()])));

        $trace = new CallTrace();
        $relay->chat(['p'], new ChatRequest('m-1', [Message::user('hi')]), $trace);

        $json = json_encode($trace->toArray(), JSON_THROW_ON_ERROR);
        $decoded = json_decode($json, true);
        self::assertSame('chat', $decoded['operation']);
        self::assertSame('ok', $decoded['status']);
        self::assertSame('p', $decoded['provider_used']);
        self::assertSame(8, $decoded['usage']['total_tokens']);
        self::assertSame(0, $decoded['usage']['reasoning_tokens']);
        self::assertFalse($decoded['fell_back']);
    }

    // ---- AI facade -----------------------------------------------------------

    public function testAskWithTraceAndSendWithTrace(): void
    {
        $client = new Client(['handler' => HandlerStack::create(new MockHandler([
            $this->okResponse('answer text'),
            $this->okResponse('answer text'),
        ]))]);
        $ai = AI::make([
            'providers' => [
                ['name' => 'demo', 'api_key' => 'sk-test', 'base_uri' => 'https://example.com/v1', 'client' => $client],
            ],
            'model' => 'm-1',
        ]);

        $ask = $ai->askWithTrace('hello');
        self::assertSame('answer text', $ask['answer']);
        self::assertInstanceOf(CallTrace::class, $ask['trace']);
        self::assertSame('ok', $ask['trace']->status);
        self::assertSame('demo', $ask['trace']->providerUsed);
        self::assertTrue($ask['trace']->wasClean());

        $send = $ai->sendWithTrace(new ChatRequest('m-1', [Message::user('x')]));
        self::assertSame('answer text', $send['response']->content);
        self::assertSame('demo', $send['trace']->providerUsed);
    }
}
