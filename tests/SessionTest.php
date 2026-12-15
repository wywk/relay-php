<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\Session;
use Relay\Async\Promise;
use Relay\Contracts\AsyncProvider;
use Relay\Contracts\CacheStore;
use Relay\Context\MessageWindow;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\ImagePart;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Exceptions\AgentLoopException;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

final class SessionTest extends TestCase
{
    // ------------------------------------------------------------------
    // Message / ImagePart storage round trip
    // ------------------------------------------------------------------

    public function testMessageStorageRoundTripKeepsEveryField(): void
    {
        $messages = [
            Message::cachedSystem('你是助手'),
            Message::user('你好'),
            Message::assistantWithToolCalls([
                new ToolCall('c1', 'get_weather', '{"city":"北京"}'),
                new ToolCall('c2', 'get_time', ''),
            ], '稍等'),
            Message::toolResult('c1', '晴, 28C'),
            Message::withImages('看这张图', [
                ImagePart::fromBase64('AAAA', 'image/png'),
                ImagePart::fromUrl('https://example.com/a.jpg'),
            ]),
            Message::assistant('北京今天晴'),
        ];

        foreach ($messages as $original) {
            $rebuilt = Message::fromStorageArray($original->toStorageArray());

            self::assertSame($original->toStorageArray(), $rebuilt->toStorageArray());
            // Provider wire rendering must be byte-identical after the round trip.
            self::assertSame($original->toArray(), $rebuilt->toArray());
        }
    }

    public function testMessageFromStorageArrayRejectsMissingRole(): void
    {
        $this->expectException(RelayException::class);
        Message::fromStorageArray(['content' => 'no role']);
    }

    public function testImagePartFromStorageArrayRejectsInvalidPayload(): void
    {
        $this->expectException(RelayException::class);
        ImagePart::fromStorageArray(['kind' => 'base64', 'data' => 'AAAA', 'media_type' => '']);
    }

    // ------------------------------------------------------------------
    // Session store semantics
    // ------------------------------------------------------------------

    public function testSessionSavesAndLoadsMessagesUnderPrefixedKey(): void
    {
        $store = new SpyStore();
        $session = new Session($store, 'user-42', 3600);

        self::assertSame('user-42', $session->id());
        self::assertSame('relay.session.user-42', $session->key());
        self::assertSame([], $session->messages());

        $history = [Message::system('sys'), Message::user('hi'), Message::assistant('hello')];
        $session->save($history);

        self::assertSame([$history[0]->toStorageArray(), $history[1]->toStorageArray(), $history[2]->toStorageArray()], $store->data['relay.session.user-42']);
        self::assertCount(1, $store->sets);
        self::assertSame(3600, $store->sets[0]['ttl']);

        $loaded = $session->messages();
        self::assertCount(3, $loaded);
        self::assertSame('sys', $loaded[0]->content);
        self::assertSame('hello', $loaded[2]->content);
    }

    public function testSessionPassesNullTtlThroughAndEmptySaveDeletes(): void
    {
        $store = new SpyStore();
        $session = new Session($store, 's1');

        $session->save([Message::user('hi')]);
        self::assertNull($store->sets[0]['ttl']);

        $session->save([]);
        self::assertSame(['relay.session.s1'], $store->deleted);
        self::assertSame([], $session->messages());
    }

    public function testSessionClearDeletesEntry(): void
    {
        $store = new SpyStore();
        $session = new Session($store, 's2');
        $session->save([Message::user('hi')]);

        $session->clear();

        self::assertSame([], $session->messages());
        self::assertArrayNotHasKey('relay.session.s2', $store->data);
    }

    public function testSessionSkipsCorruptEntriesInsteadOfFailing(): void
    {
        $store = new SpyStore();
        $store->data['relay.session.s3'] = [
            'not-an-array',
            ['role' => ''],
            ['content' => 'missing role'],
            ['role' => 'user', 'content' => 'kept'],
            ['role' => 'tool', 'content' => 'result', 'tool_call_id' => 'c1'],
        ];
        $session = new Session($store, 's3');

        $messages = $session->messages();

        self::assertCount(2, $messages);
        self::assertSame('kept', $messages[0]->content);
        self::assertSame('result', $messages[1]->content);
        self::assertSame('c1', $messages[1]->toolCallId);
    }

    public function testSessionRejectsBlankId(): void
    {
        $this->expectException(RelayException::class);
        new Session(new SpyStore(), '   ');
    }

    public function testSessionRejectsNonPositiveTtl(): void
    {
        $this->expectException(RelayException::class);
        new Session(new SpyStore(), 's4', 0);
    }

    public function testSessionRejectsNonMessageInSave(): void
    {
        $session = new Session(new SpyStore(), 's5');

        $this->expectException(RelayException::class);
        $session->save(['not a message']);
    }

    public function testSessionRejectsTrimmerReturningNonArray(): void
    {
        $session = new Session(new SpyStore(), 's6', null, static function (): string {
            return 'nope';
        });

        $this->expectException(RelayException::class);
        $session->save([Message::user('hi')]);
    }

    public function testSessionRejectsTrimmerReturningNonMessages(): void
    {
        $session = new Session(new SpyStore(), 's7', null, static function (): array {
            return ['not a message'];
        });

        $this->expectException(RelayException::class);
        $session->save([Message::user('hi')]);
    }

    public function testSessionAppliesTrimmerOnSaveAndKeepsToolPairs(): void
    {
        $session = new Session(new SpyStore(), 's8', null, static function (array $messages): array {
            return MessageWindow::keepLast($messages, 2);
        });

        $session->save([
            Message::system('sys'),
            Message::user('old'),
            Message::assistant('old answer'),
            Message::user('lookup'),
            Message::assistantWithToolCalls([new ToolCall('c1', 'lookup', '{}')]),
            Message::toolResult('c1', 'found'),
            Message::user('latest'),
            Message::assistant('latest answer'),
        ]);

        $kept = $session->messages();
        // system + last two non-system units (the latest user/assistant pair)
        self::assertSame(['sys', 'latest', 'latest answer'], array_map(static function (Message $m): string {
            return $m->content;
        }, $kept));
    }

    // ------------------------------------------------------------------
    // AgentRunner wiring
    // ------------------------------------------------------------------

    public function testAgentRunnerPersistsAndResumesAcrossRuns(): void
    {
        $store = new ArrayCache();
        $provider = new SessionFakeProvider([
            $this->reply('你好，汤焙'),
            $this->reply('你叫汤焙'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session($store, 'chat:1');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'system' => '你是助手',
            'session' => $session,
        ]);

        $first = $runner->run('我叫汤焙');
        self::assertSame('你好，汤焙', $first->answer);
        self::assertCount(3, $session->messages());
        self::assertSame(['system', 'user', 'assistant'], array_map(static function (Message $m): string {
            return $m->role;
        }, $session->messages()));

        $second = $runner->run('我叫什么？');
        self::assertSame('你叫汤焙', $second->answer);
        self::assertCount(2, $provider->requests);

        $messages = $provider->requests[1]->messages;
        self::assertCount(4, $messages);
        self::assertSame('你是助手', $messages[0]->content);
        self::assertSame('system', $messages[0]->role);
        self::assertSame('我叫汤焙', $messages[1]->content);
        self::assertSame('你好，汤焙', $messages[2]->content);
        self::assertSame('我叫什么？', $messages[3]->content);
        self::assertSame(1, count(array_filter($messages, static function (Message $m): bool {
            return $m->role === 'system';
        })));

        self::assertCount(5, $session->messages());
    }

    public function testAgentRunnerRestoresToolCallAndToolResultMessages(): void
    {
        $store = new ArrayCache();
        $provider = new SessionFakeProvider([
            $this->reply('', [['id' => 'c1', 'name' => 'add', 'arguments' => '{"a":1,"b":2}']]),
            $this->reply('1+2=3'),
            $this->reply('继续聊'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session($store, 'tools:1');
        $tool = new Tool('add', 'Add two numbers', ['type' => 'object']);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['session' => $session]);
        $runner->register($tool, static function (array $args): string {
            return (string) ((int) $args['a'] + (int) $args['b']);
        });

        $result = $runner->run('算一下');
        self::assertSame('1+2=3', $result->answer);
        self::assertCount(1, $result->toolCalls);
        self::assertCount(4, $session->messages());

        // Rebuild from the same store (as a fresh request would) and resume.
        $resumed = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'session' => new Session($store, 'tools:1'),
        ]);
        $resumed->register($tool, static function (array $args): string {
            return 'unused';
        });
        $second = $resumed->run('继续');
        self::assertSame('继续聊', $second->answer);

        $messages = $provider->requests[2]->messages;
        self::assertCount(5, $messages);
        self::assertSame('user', $messages[0]->role);
        self::assertSame('算一下', $messages[0]->content);

        $assistant = $messages[1];
        self::assertSame('assistant', $assistant->role);
        self::assertNotNull($assistant->toolCalls);
        self::assertCount(1, $assistant->toolCalls);
        self::assertSame('c1', $assistant->toolCalls[0]->id);
        self::assertSame('add', $assistant->toolCalls[0]->name);
        self::assertSame('{"a":1,"b":2}', $assistant->toolCalls[0]->arguments);

        $toolMessage = $messages[2];
        self::assertSame('tool', $toolMessage->role);
        self::assertSame('c1', $toolMessage->toolCallId);
        self::assertSame('3', $toolMessage->content);

        // Provider wire rendering of the restored messages stays valid.
        $wireAssistant = $assistant->toArray();
        self::assertSame('add', $wireAssistant['tool_calls'][0]['function']['name']);
        $wireTool = $toolMessage->toArray();
        self::assertSame('c1', $wireTool['tool_call_id']);

        self::assertSame('1+2=3', $messages[3]->content);
        self::assertSame('继续', $messages[4]->content);
        self::assertCount(6, $session->messages());
    }

    public function testAgentRunnerSessionUnchangedWhenProviderFails(): void
    {
        $store = new ArrayCache();
        $provider = new SessionFakeProvider([
            $this->reply('第一次回答'),
            new AuthenticationException('bad key', 401),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session($store, 'fail:1');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, ['session' => $session]);

        $runner->run('第一问');
        $before = $session->messages();
        self::assertCount(2, $before);

        $caught = null;
        try {
            $runner->run('第二问');
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertInstanceOf(RelayException::class, $caught);
        $after = $session->messages();
        self::assertSame(
            array_map(static function (Message $m): array {
                return $m->toStorageArray();
            }, $before),
            array_map(static function (Message $m): array {
                return $m->toStorageArray();
            }, $after)
        );
    }

    public function testAgentRunnerSessionPersistsOnMaxTurnsStop(): void
    {
        $store = new ArrayCache();
        $provider = new SessionFakeProvider([
            $this->reply('', [['id' => 'c1', 'name' => 'clock', 'arguments' => '{}']]),
            $this->reply('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session($store, 'turns:1');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'session' => $session,
            'max_turns' => 1,
        ]);
        $runner->register(new Tool('clock', 'Current time', ['type' => 'object']), static function (): string {
            return '12:00';
        });

        $result = $runner->run('几点了');

        self::assertSame('max_turns', $result->stopReason);
        $saved = $session->messages();
        self::assertCount(3, $saved);
        self::assertSame(['user', 'assistant', 'tool'], array_map(static function (Message $m): string {
            return $m->role;
        }, $saved));
        self::assertNotNull($saved[1]->toolCalls);
        self::assertSame('clock', $saved[1]->toolCalls[0]->name);
        self::assertSame('c1', $saved[2]->toolCallId);
        self::assertSame('12:00', $saved[2]->content);
    }

    public function testAgentRunnerSessionPersistsBeforeThrowOnStop(): void
    {
        $provider = new SessionFakeProvider([
            $this->reply('', [['id' => 'c1', 'name' => 'clock', 'arguments' => '{}']]),
            $this->reply('never reached'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session(new ArrayCache(), 'turns:2');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'session' => $session,
            'max_turns' => 1,
            'throw_on_stop' => true,
        ]);
        $runner->register(new Tool('clock', 'Current time', ['type' => 'object']), static function (): string {
            return '12:00';
        });

        try {
            $runner->run('几点了');
            self::fail('AgentLoopException was not thrown.');
        } catch (AgentLoopException $e) {
            self::assertSame('max_turns', $e->reason());
            self::assertCount(3, $session->messages());
            self::assertCount(3, $e->result()->messages);
        }
    }

    public function testAgentRunnerSessionWorksWithRunStreamed(): void
    {
        $provider = new SessionFakeProvider([$this->reply('流式回答')]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session(new ArrayCache(), 'stream:1');
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'system' => 'sys',
            'session' => $session,
        ]);

        $chunks = [];
        $result = $runner->runStreamed('你好', [], static function (StreamDelta $delta) use (&$chunks): void {
            if ($delta->content !== null) {
                $chunks[] = $delta->content;
            }
        });

        self::assertSame('流式回答', $result->answer);
        self::assertSame(['流式回答'], $chunks);
        self::assertCount(3, $session->messages());
        self::assertSame('assistant', $session->messages()[2]->role);
    }

    public function testAgentRunnerSessionAndHistoryAreMutuallyExclusive(): void
    {
        $provider = new SessionFakeProvider([$this->reply('unused')]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'session' => new Session(new ArrayCache(), 'conflict:1'),
        ]);

        $this->expectException(RelayException::class);
        $runner->run('hi', [Message::user('prior')]);
    }

    public function testAgentRunnerRejectsInvalidSessionOption(): void
    {
        $provider = new SessionFakeProvider([$this->reply('unused')]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'session' => new \stdClass(),
        ]);

        $this->expectException(RelayException::class);
        $runner->run('hi');
    }

    public function testAgentRunnerSessionTrimmerBoundsPersistedHistory(): void
    {
        $provider = new SessionFakeProvider([
            $this->reply('answer 1'),
            $this->reply('answer 2'),
            $this->reply('answer 3'),
        ]);
        $relay = (new Relay(0, 0))->addProvider($provider);
        $session = new Session(new ArrayCache(), 'trim:1', null, static function (array $messages): array {
            return MessageWindow::keepLast($messages, 2);
        });
        $runner = new AgentRunner($relay, ['fake'], 'fake-model', null, [
            'system' => 'sys',
            'session' => $session,
        ]);

        $runner->run('q1');
        $runner->run('q2');
        $runner->run('q3');

        $saved = $session->messages();
        self::assertSame(['sys', 'q3', 'answer 3'], array_map(static function (Message $m): string {
            return $m->content;
        }, $saved));

        // The model itself only saw the trimmed window on the third run.
        $thirdRequest = $provider->requests[2]->messages;
        self::assertSame(['sys', 'q2', 'answer 2', 'q3'], array_map(static function (Message $m): string {
            return $m->content;
        }, $thirdRequest));
    }

    /**
     * @param array<int, array{id: string, name: string, arguments: string}> $toolCalls
     */
    private function reply(string $content, array $toolCalls = [], int $promptTokens = 0, int $completionTokens = 0): ChatResponse
    {
        $calls = [];
        foreach ($toolCalls as $call) {
            $calls[] = new ToolCall($call['id'], $call['name'], $call['arguments']);
        }
        $usage = ($promptTokens + $completionTokens) > 0
            ? new Usage($promptTokens, $completionTokens, $promptTokens + $completionTokens)
            : null;

        return new ChatResponse(
            $content,
            'fake-model',
            'fake',
            $usage,
            null,
            $calls,
            $calls === [] ? 'stop' : 'tool_calls'
        );
    }
}

/**
 * In-memory CacheStore that records set() calls (key, value, ttl) and deletes.
 */
final class SpyStore implements CacheStore
{
    /** @var array<string, mixed> */
    public array $data = [];

    /** @var list<array{key: string, value: mixed, ttl: int|null}> */
    public array $sets = [];

    /** @var list<string> */
    public array $deleted = [];

    public function get(string $key)
    {
        return $this->data[$key] ?? null;
    }

    public function set(string $key, $value, ?int $ttlSeconds = null): void
    {
        $this->data[$key] = $value;
        $this->sets[] = ['key' => $key, 'value' => $value, 'ttl' => $ttlSeconds];
    }

    public function delete(string $key): void
    {
        unset($this->data[$key]);
        $this->deleted[] = $key;
    }

    public function clear(): void
    {
        $this->data = [];
    }
}

/**
 * Scripted provider: each chat()/stream() call consumes the next item, which
 * is either a ChatResponse or a Throwable to throw.
 */
final class SessionFakeProvider implements AsyncProvider
{
    /** @var list<ChatResponse|\Throwable> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    /**
     * @param list<ChatResponse|\Throwable> $script
     */
    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'fake';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        return $this->next($request);
    }

    public function chatAsync(ChatRequest $request)
    {
        try {
            return Promise::value($this->next($request));
        } catch (\Throwable $e) {
            return Promise::error($e);
        }
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->next($request);

        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'fake');
    }

    private function next(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;

        if ($this->script === []) {
            throw new RelayException('SessionFakeProvider script exhausted.');
        }

        $item = array_shift($this->script);
        if ($item instanceof \Throwable) {
            throw $item;
        }

        return $item;
    }
}
