<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\Exceptions\ContextLengthException;
use Relay\Exceptions\InvalidRequestException;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Relay;
use Relay\RelayFactory;

final class AutoTrimTest extends TestCase
{
    // ------------------------------------------------------------------
    // Error classification
    // ------------------------------------------------------------------

    public function testProviderErrorMapperRecognizesContextOverflowBodies(): void
    {
        $cases = [
            [400, '{"error":{"message":"This model\'s maximum context length is 8192 tokens. However, your messages resulted in 9000 tokens.","code":"context_length_exceeded"}}'],
            [400, '{"type":"error","error":{"type":"invalid_request_error","message":"prompt is too long: 250000 tokens > 200000 maximum"}}'],
            [400, '{"error":{"message":"input is too long for this model"}}'],
            [400, '{"error":{"message":"Please reduce the length of the messages."}}'],
            [413, '{"error":{"message":"Request too large: exceeds the model\'s maximum context window"}}'],
            [422, '{"error":{"message":"上下文长度超限，请缩短输入"}}'],
        ];

        foreach ($cases as $case) {
            $exception = ProviderErrorMapper::fromStatus('p', $case[0], [], $case[1]);
            self::assertInstanceOf(ContextLengthException::class, $exception, 'body: '.$case[1]);
            self::assertInstanceOf(ProviderException::class, $exception);
            self::assertSame($case[0], $exception->statusCode);
        }
    }

    public function testNonOverflowErrorsKeepTheirOriginalTypes(): void
    {
        $plain = ProviderErrorMapper::fromStatus('p', 400, [], '{"error":{"message":"invalid parameter temperature"}}');
        self::assertInstanceOf(InvalidRequestException::class, $plain);
        self::assertNotInstanceOf(ContextLengthException::class, $plain);

        // 429 quota messages mentioning tokens must remain rate limits.
        $quota = ProviderErrorMapper::fromStatus('p', 429, [], '{"error":{"message":"too many tokens per minute"}}');
        self::assertInstanceOf(RateLimitException::class, $quota);
        self::assertNotInstanceOf(ContextLengthException::class, $quota);
    }

    // ------------------------------------------------------------------
    // Auto-trim behaviour inside Relay
    // ------------------------------------------------------------------

    public function testAutoTrimShrinksHistoryAndRetriesSameProvider(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('context too long', 400),
            $this->reply('trimmed answer'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(true);

        $messages = [
            Message::system('sys'),
            Message::user('u1'),
            Message::assistant('a1'),
            Message::user('u2'),
            Message::assistant('a2'),
            Message::user('u3'),
        ];
        $trace = new CallTrace();
        $response = $relay->chat(['primary'], new ChatRequest('test-model', $messages, 0.0), $trace);

        self::assertSame('trimmed answer', $response->content);
        self::assertCount(2, $provider->requests);
        self::assertCount(6, $provider->requests[0]->messages);

        $second = $provider->requests[1]->messages;
        self::assertSame(['system', 'assistant', 'user'], array_map(static function (Message $m): string {
            return $m->role;
        }, $second));
        self::assertSame(['sys', 'a2', 'u3'], array_map(static function (Message $m): string {
            return $m->content;
        }, $second));

        self::assertTrue($trace->wasClean());
        $trimEvent = $this->findEvent($trace, 'context_trim');
        self::assertNotNull($trimEvent);
        self::assertSame('primary', $trimEvent['provider']);
        self::assertSame(1, $trimEvent['round']);
        self::assertSame(6, $trimEvent['messages_before']);
        self::assertSame(3, $trimEvent['messages_after']);
    }

    public function testAutoTrimPreservesToolCallAndResultPairs(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('context too long', 400),
            $this->reply('ok'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(true);

        $messages = [
            Message::system('sys'),
            Message::user('old question'),
            Message::assistantWithToolCalls([new ToolCall('c1', 'weather', '{}')]),
            Message::toolResult('c1', 'sunny'),
            Message::user('new question'),
        ];
        $relay->chat(['primary'], new ChatRequest('test-model', $messages, 0.0));

        self::assertCount(2, $provider->requests);
        $trimmed = $provider->requests[1]->messages;
        self::assertSame(['system', 'assistant', 'tool', 'user'], array_map(static function (Message $m): string {
            return $m->role;
        }, $trimmed));
        self::assertSame('sys', $trimmed[0]->content);
        self::assertNotNull($trimmed[1]->toolCalls);
        self::assertSame('c1', $trimmed[1]->toolCalls[0]->id);
        self::assertSame('c1', $trimmed[2]->toolCallId);
        self::assertSame('new question', $trimmed[3]->content);
    }

    public function testAutoTrimGivesUpWhenOnlyTheCurrentPromptRemains(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('context too long', 400),
            $this->reply('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(true);

        try {
            $relay->chat(['primary'], new ChatRequest('test-model', [Message::system('sys'), Message::user('huge prompt')], 0.0));
            self::fail('RelayException was not thrown.');
        } catch (RelayException $e) {
            self::assertInstanceOf(ContextLengthException::class, $e->getPrevious());
        }

        // Nothing to trim -> the oversized request is NOT retried.
        self::assertCount(1, $provider->requests);
    }

    public function testAutoTrimRespectsMaxAttempts(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long 1', 400),
            new ContextLengthException('too long 2', 400),
            new ContextLengthException('too long 3', 400),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(['max_attempts' => 2]);

        $messages = [Message::system('sys')];
        foreach (['u1', 'a1', 'u2', 'a2', 'u3', 'a3', 'u4'] as $text) {
            $messages[] = $text[0] === 'u' ? Message::user($text) : Message::assistant($text);
        }

        try {
            $relay->chat(['primary'], new ChatRequest('test-model', $messages, 0.0));
            self::fail('RelayException was not thrown.');
        } catch (RelayException $e) {
            self::assertInstanceOf(ContextLengthException::class, $e->getPrevious());
        }

        self::assertCount(3, $provider->requests);
        self::assertSame([8, 4, 2], array_map(static function (ChatRequest $r): int {
            return count($r->messages);
        }, $provider->requests));
    }

    public function testAutoTrimCustomTrimmerReceivesRoundAndControlsMessages(): void
    {
        $rounds = [];
        $trimmer = static function (array $messages, int $round) use (&$rounds): array {
            $rounds[] = $round;

            return [$messages[0], $messages[count($messages) - 1]];
        };
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long', 400),
            $this->reply('custom ok'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(['trimmer' => $trimmer]);

        $messages = [Message::system('sys'), Message::user('old'), Message::assistant('a'), Message::user('current')];
        $response = $relay->chat(['primary'], new ChatRequest('test-model', $messages, 0.0));

        self::assertSame('custom ok', $response->content);
        self::assertSame([1], $rounds);
        self::assertCount(2, $provider->requests[1]->messages);
        self::assertSame('sys', $provider->requests[1]->messages[0]->content);
        self::assertSame('current', $provider->requests[1]->messages[1]->content);
    }

    public function testAutoTrimStopsWhenCustomTrimmerMakesNoProgress(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long', 400),
            $this->reply('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim([
            'trimmer' => static function (array $messages): array {
                return $messages;
            },
        ]);

        $this->expectException(RelayException::class);
        try {
            $relay->chat(['primary'], new ChatRequest('test-model', [Message::user('old'), Message::user('current')], 0.0));
        } finally {
            self::assertCount(1, $provider->requests);
        }
    }

    public function testAutoTrimWorksForStreamBeforeFirstChunk(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long', 400),
            $this->reply('streamed after trim'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(true);

        $messages = [
            Message::system('sys'),
            Message::user('u1'),
            Message::assistant('a1'),
            Message::user('u2'),
            Message::assistant('a2'),
            Message::user('u3'),
        ];
        $trace = new CallTrace();
        $text = '';
        foreach ($relay->stream(['primary'], new ChatRequest('test-model', $messages, 0.0), $trace) as $delta) {
            $text .= (string) $delta->content;
        }

        self::assertSame('streamed after trim', $text);
        self::assertCount(2, $provider->requests);
        self::assertCount(3, $provider->requests[1]->messages);
        self::assertNotNull($this->findEvent($trace, 'context_trim'));
        self::assertSame('ok', $trace->status);
    }

    public function testAutoTrimWorksForChatJson(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long', 400),
            $this->reply('{"ok":true}'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider)->autoTrim(true);

        $messages = [
            Message::system('sys'),
            Message::user('u1'),
            Message::assistant('a1'),
            Message::user('u2'),
            Message::assistant('a2'),
            Message::user('u3'),
        ];
        $schema = [
            'type' => 'object',
            'properties' => ['ok' => ['type' => 'boolean']],
            'required' => ['ok'],
        ];
        $data = $relay->chatJson(['primary'], new ChatRequest('test-model', $messages, 0.0), $schema);

        self::assertSame(['ok' => true], $data);
        self::assertCount(2, $provider->requests);
        self::assertCount(3, $provider->requests[1]->messages);
        self::assertNotNull($provider->requests[1]->jsonSchema, 'trimmed request keeps the JSON schema');
    }

    public function testOverflowFallsBackToNextProviderWhenTrimmingIsDisabled(): void
    {
        $primary = new AutoTrimFakeProvider([new ContextLengthException('too long', 400)], 'primary');
        $backup = new AutoTrimFakeProvider([$this->reply('from backup')], 'backup');
        $relay = (new Relay(2, 0))->addProvider($primary)->addProvider($backup);

        $fallback = null;
        $relay->onFallback(static function (string $from, ?string $to, \Throwable $error) use (&$fallback): void {
            $fallback = [$from, $to, get_class($error)];
        });

        $response = $relay->chat(['primary', 'backup'], new ChatRequest('test-model', [Message::user('hi')], 0.0));

        self::assertSame('from backup', $response->content);
        self::assertCount(1, $primary->requests, 'oversized request is not blindly retried');
        self::assertCount(1, $backup->requests);
        self::assertSame(['primary', 'backup', ContextLengthException::class], $fallback);
    }

    public function testContextOverflowDoesNotTripCircuitBreaker(): void
    {
        $provider = new AutoTrimFakeProvider([
            new ContextLengthException('too long', 400),
            $this->reply('next call works'),
        ]);
        $relay = (new Relay(0, 0, null, 1))->addProvider($provider);

        try {
            $relay->chat(['primary'], new ChatRequest('test-model', [Message::user('huge')], 0.0));
            self::fail('First call should fail.');
        } catch (RelayException $e) {
            self::assertInstanceOf(ContextLengthException::class, $e->getPrevious());
        }

        // failure_threshold = 1: if the overflow had counted, the breaker would
        // now be open and skip the provider entirely.
        $response = $relay->chat(['primary'], new ChatRequest('test-model', [Message::user('small')], 0.0));
        self::assertSame('next call works', $response->content);
        self::assertCount(2, $provider->requests);
    }

    public function testAutoTrimRejectsInvalidConfig(): void
    {
        $relay = new Relay();

        foreach ([
            'string' => static function () use ($relay): void { $relay->autoTrim('yes'); },
            'zero attempts' => static function () use ($relay): void { $relay->autoTrim(['max_attempts' => 0]); },
            'bad trimmer' => static function () use ($relay): void { $relay->autoTrim(['trimmer' => 'not_a_function']); },
        ] as $label => $callback) {
            try {
                $callback();
                self::fail('Expected RelayException for '.$label);
            } catch (RelayException $e) {
                self::assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testRelayFactoryWiresAutoTrimFromConfigAndDetectsRealHttpOverflow(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            new Response(400, [], json_encode([
                'error' => [
                    'message' => "This model's maximum context length is 8192 tokens.",
                    'code' => 'context_length_exceeded',
                ],
            ])),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'retried after trim']]],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'deepseek',
                'api_key' => 'sk-test',
                'base_uri' => 'https://api.deepseek.com/v1',
                'client' => new Client(['handler' => $stack]),
            ]],
            'max_retries' => 0,
            'auto_trim' => true,
        ]);

        $messages = [
            Message::system('sys'),
            Message::user('u1'),
            Message::assistant('a1'),
            Message::user('u2'),
            Message::assistant('a2'),
            Message::user('u3'),
        ];
        $response = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', $messages, 0.0));

        self::assertSame('retried after trim', $response->content);
        self::assertCount(2, $history);
        $first = json_decode((string) $history[0]['request']->getBody(), true);
        $second = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertCount(6, $first['messages']);
        self::assertCount(3, $second['messages']);
    }

    /**
     * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
     */
    private function reply(string $content, array $toolCalls = []): ChatResponse
    {
        $calls = [];
        foreach ($toolCalls as $call) {
            $calls[] = new ToolCall($call['id'], $call['name'], $call['arguments']);
        }

        return new ChatResponse($content, 'test-model', 'primary', null, null, $calls, $calls === [] ? 'stop' : 'tool_calls');
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findEvent(CallTrace $trace, string $type): ?array
    {
        foreach ($trace->events as $event) {
            if (($event['type'] ?? '') === $type) {
                return $event;
            }
        }

        return null;
    }
}

/**
 * Scripted provider: each chat()/stream() call consumes the next item, which is
 * either a ChatResponse or a Throwable to throw.
 */
final class AutoTrimFakeProvider implements Provider
{
    /** @var list<ChatResponse|\Throwable> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    private string $providerName;

    /**
     * @param list<ChatResponse|\Throwable> $script
     */
    public function __construct(array $script, string $name = 'primary')
    {
        $this->script = array_values($script);
        $this->providerName = $name;
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        return $this->next($request);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->next($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, $this->providerName);
    }

    private function next(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('AutoTrimFakeProvider script exhausted.');
        }
        $item = array_shift($this->script);
        if ($item instanceof \Throwable) {
            throw $item;
        }

        return $item;
    }
}
