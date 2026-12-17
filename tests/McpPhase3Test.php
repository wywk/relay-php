<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\HttpTransport;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\McpTransport;

final class McpPhase3Test extends TestCase
{
    public function testOnRequestHandlesRootsPingErrorsAndUnsupported(): void
    {
        $transport = new Phase3FakeTransport([
            $this->initResponse(1),
            ['jsonrpc' => '2.0', 'id' => 99, 'method' => 'roots/list', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 100, 'method' => 'ping', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 101, 'method' => 'custom/fail', 'params' => ['x' => 1]],
            ['jsonrpc' => '2.0', 'id' => 102, 'method' => 'custom/boom', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 103, 'method' => 'unknown/method', 'params' => []],
            ['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [['name' => 'real']]]],
        ]);
        $client = new McpClient($transport, ['timeout' => 5.0]);

        $client->onRequest('roots/list', static function (array $params): array {
            return ['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]];
        });
        $client->onRequest('custom/fail', static function (): array {
            throw new McpException('handler rejected', -32000, ['field' => 'x']);
        });
        $client->onRequest('custom/boom', static function (): array {
            throw new \RuntimeException('kaput');
        });

        $tools = $client->listTools();
        self::assertCount(1, $tools);
        self::assertSame('real', $tools[0]->name);

        $replies = [];
        foreach ($transport->sent as $message) {
            if (isset($message['id']) && is_int($message['id']) && $message['id'] >= 99 && $message['id'] <= 103) {
                $replies[$message['id']] = $message;
            }
        }

        self::assertSame(['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]], $replies[99]['result']);
        self::assertInstanceOf(\stdClass::class, $replies[100]['result'], 'ping defaults to {}');
        self::assertSame('{}', json_encode($replies[100]['result']));
        self::assertSame(-32000, $replies[101]['error']['code']);
        self::assertSame('handler rejected', $replies[101]['error']['message']);
        self::assertSame(['field' => 'x'], $replies[101]['error']['data']);
        self::assertSame(-32603, $replies[102]['error']['code']);
        self::assertStringContainsString('kaput', $replies[102]['error']['message']);
        self::assertSame(-32601, $replies[103]['error']['code']);
        self::assertStringContainsString('unknown/method', $replies[103]['error']['message']);

        self::assertSame($client, $client->onRequest('ping', static function (): array {
            return ['pong' => true];
        }));
        try {
            $client->onRequest('  ', static function (): array {
                return [];
            });
            self::fail('Expected blank method validation.');
        } catch (McpException $e) {
            self::assertStringContainsString('must not be empty', $e->getMessage());
        }
    }

    public function testTimeoutSendsCancelledNotificationAndCanBeDisabled(): void
    {
        $transport = new Phase3FakeTransport([$this->initResponse(1)]);
        $client = new McpClient($transport, ['timeout' => 0.05]);

        try {
            $client->listTools();
            self::fail('Expected timeout.');
        } catch (McpException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }

        $cancelled = null;
        foreach ($transport->sent as $message) {
            if (($message['method'] ?? '') === 'notifications/cancelled') {
                $cancelled = $message;
            }
        }
        self::assertNotNull($cancelled, 'timeout must send notifications/cancelled');
        self::assertSame(2, $cancelled['params']['requestId'], 'initialize was id 1, listTools is id 2');
        self::assertStringContainsString('timed out', $cancelled['params']['reason']);

        $client->cancel(42, 'user aborted');
        $last = end($transport->sent);
        self::assertSame('notifications/cancelled', $last['method']);
        self::assertSame(['requestId' => 42, 'reason' => 'user aborted'], $last['params']);

        // Disabled: no automatic cancellation, but manual cancel() still works.
        $disabledTransport = new Phase3FakeTransport([$this->initResponse(1)]);
        $quiet = new McpClient($disabledTransport, ['timeout' => 0.05, 'cancel_on_timeout' => false]);
        try {
            $quiet->listTools();
            self::fail('Expected timeout.');
        } catch (McpException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }
        foreach ($disabledTransport->sent as $message) {
            self::assertNotSame('notifications/cancelled', $message['method'] ?? '');
        }
        $quiet->cancel(7);
        $lastDisabled = end($disabledTransport->sent);
        self::assertSame(['requestId' => 7], $lastDisabled['params']);
    }

    public function testHttpTransportPollSendsGetHeadersLastEventIdAndReconnects(): void
    {
        $fake = new Phase3HttpFakeTransport([
            // POST initialize response (HttpTransport::send uses stream for requests)
            new Phase3HttpResponse(200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess-9'], [
                json_encode([
                    'jsonrpc' => '2.0',
                    'id' => 1,
                    'result' => [
                        'protocolVersion' => '2025-06-18',
                        'capabilities' => ['tools' => new \stdClass()],
                        'serverInfo' => ['name' => 'fake', 'version' => '1.0'],
                    ],
                ]),
            ]),
            // GET SSE poll #1: notification with id 7
            new Phase3HttpResponse(200, ['Content-Type' => 'text/event-stream'], [
                ': keepalive',
                'id: 7',
                'data: {"jsonrpc":"2.0","method":"notifications/message","params":{"level":"info","data":"hi"}}',
                '',
            ]),
            // GET SSE poll #2: server request roots/list with id 8
            new Phase3HttpResponse(200, ['Content-Type' => 'text/event-stream'], [
                'id: 8',
                'data: {"jsonrpc":"2.0","id":77,"method":"roots/list","params":{}}',
                '',
            ]),
            // GET SSE poll #3: dropped connection / timeout
            new TransportException('cURL error 28: Operation timed out', 28),
            // GET SSE poll #4: HTTP 401
            new Phase3HttpResponse(401, ['Content-Type' => 'application/json'], ['unauthorized']),
        ]);

        $transport = new HttpTransport('https://mcp.test/mcp', [
            'headers' => ['Authorization' => 'Bearer t0k'],
            'timeout' => 2.0,
            'transport' => $fake,
        ]);

        $transport->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []]);
        self::assertNotNull($transport->receive(0.0), 'initialize response is queued');
        self::assertSame('sess-9', $transport->sessionId());

        $first = $transport->poll(1.0);
        self::assertIsArray($first);
        self::assertSame('notifications/message', $first['method']);
        self::assertSame('hi', $first['params']['data']);
        self::assertSame('7', $transport->lastEventId());

        $get1 = $fake->streamRequests[1];
        self::assertSame('GET', $get1->method());
        self::assertSame('https://mcp.test/mcp', $get1->uri());
        self::assertSame('text/event-stream', $get1->header('accept'));
        self::assertSame('Bearer t0k', $get1->header('authorization'));
        self::assertSame('sess-9', $get1->header('mcp-session-id'));
        self::assertSame('2025-06-18', $get1->header('mcp-protocol-version'));
        self::assertNull($get1->header('last-event-id'));

        $second = $transport->poll(1.0);
        self::assertIsArray($second);
        self::assertSame(77, $second['id']);
        self::assertSame('roots/list', $second['method']);
        self::assertSame('8', $transport->lastEventId());
        self::assertSame('7', $fake->streamRequests[2]->header('last-event-id'), 'reconnect echoes Last-Event-ID');

        self::assertNull($transport->poll(1.0));
        self::assertSame(1, $transport->reconnectCount());
        self::assertStringContainsString('timed out', (string) $transport->lastPollError());
        self::assertSame('8', $transport->lastEventId());

        try {
            $transport->poll(1.0);
            self::fail('Expected HTTP 401 to surface as McpException.');
        } catch (McpException $e) {
            self::assertSame(401, $e->rpcCode());
            self::assertStringContainsString('401', $e->getMessage());
        }

        // Replying to a server-initiated request is a POST without a method:
        // HttpTransport sends it like a notification and accepts 202.
        $streamCount = count($fake->streamRequests);
        $sendCount = count($fake->sendRequests);
        $responseCount = count($fake->sendResponses);
        $transport->send([
            'jsonrpc' => '2.0',
            'id' => 77,
            'result' => ['roots' => [['uri' => 'file:///workspace']]],
        ]);
        self::assertCount($sendCount + 1, $fake->sendRequests);
        self::assertCount($streamCount, $fake->streamRequests, 'a response is not sent via stream()');
        self::assertCount($responseCount + 1, $fake->sendResponses);
        self::assertSame(202, $fake->sendResponses[$responseCount]->status());
    }

    public function testPollNotificationsUsesPollAndDispatchesServerRequests(): void
    {
        $transport = new Phase3PollingMcpTransport([
            ['jsonrpc' => '2.0', 'id' => 88, 'method' => 'roots/list', 'params' => []],
            ['jsonrpc' => '2.0', 'method' => 'notifications/message', 'params' => ['level' => 'info', 'data' => 'pushed']],
        ]);
        $client = new McpClient($transport, ['timeout' => 1.0]);
        $client->onRequest('roots/list', static function (): array {
            return ['roots' => [['uri' => 'file:///p']]];
        });

        $found = $client->pollNotifications(0.5);

        self::assertCount(1, $found);
        self::assertSame('pushed', $found[0]['params']['data']);
        self::assertGreaterThanOrEqual(2, $transport->pollCalls);

        $reply = null;
        foreach ($transport->sent as $message) {
            if (($message['id'] ?? null) === 88) {
                $reply = $message;
            }
        }
        self::assertNotNull($reply, 'server request arriving through poll() must be answered');
        self::assertSame(['roots' => [['uri' => 'file:///p']]], $reply['result']);

        self::assertSame([], $client->pollNotifications(0.0));
    }

    /**
     * @return array<string, mixed>
     */
    private function initResponse(int $id): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0'],
            ],
        ];
    }
}

/**
 * In-memory transport for Phase 3 unit tests.
 */
final class Phase3FakeTransport implements McpTransport
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $incoming;

    /**
     * @param list<array<string, mixed>> $incoming
     */
    public function __construct(array $incoming = [])
    {
        $this->incoming = array_values($incoming);
    }

    public function send(array $message): void
    {
        $this->sent[] = $message;
    }

    public function receive(float $timeoutSeconds): ?array
    {
        if ($this->incoming === []) {
            return null;
        }

        return array_shift($this->incoming);
    }

    public function close(): void
    {
    }
}

/**
 * Transport exposing a poll() method to test McpClient notification polling.
 */
final class Phase3PollingMcpTransport implements McpTransport
{
    /** @var list<array<string, mixed>> */
    public array $sent = [];

    /** @var list<array<string, mixed>> */
    private array $incoming;

    public int $pollCalls = 0;

    /**
     * @param list<array<string, mixed>> $incoming
     */
    public function __construct(array $incoming)
    {
        $this->incoming = array_values($incoming);
    }

    public function send(array $message): void
    {
        $this->sent[] = $message;
    }

    public function receive(float $timeoutSeconds): ?array
    {
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function poll(float $timeoutSeconds): ?array
    {
        $this->pollCalls++;
        if ($this->incoming === []) {
            return null;
        }

        return array_shift($this->incoming);
    }

    public function close(): void
    {
    }
}

final class Phase3HttpResponse
{
    public int $status;

    /** @var array<string, string> */
    public array $headers;

    /** @var list<string> */
    public array $lines;

    /**
     * @param array<string, string> $headers
     * @param list<string>          $lines
     */
    public function __construct(int $status, array $headers, array $lines)
    {
        $this->status = $status;
        $this->headers = $headers;
        $this->lines = $lines;
    }
}

/**
 * Relay\Http\Transport stub supporting buffered send() and stream() for
 * HttpTransport tests (including GET SSE polling).
 */
final class Phase3HttpFakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $streamRequests = [];

    /** @var list<HttpRequest> */
    public array $sendRequests = [];

    /** @var list<HttpResponse> */
    public array $sendResponses = [];

    /** @var list<Phase3HttpResponse|HttpResponse|\Throwable> */
    public array $sendQueue = [];

    /** @var list<Phase3HttpResponse|\Throwable> */
    private array $streamQueue;

    /**
     * @param list<Phase3HttpResponse|\Throwable> $streamQueue
     */
    public function __construct(array $streamQueue)
    {
        $this->streamQueue = array_values($streamQueue);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->sendRequests[] = $request;
        $next = array_shift($this->sendQueue);
        if ($next instanceof HttpResponse) {
            $this->sendResponses[] = $next;

            return $next;
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }

        $response = new HttpResponse(202, [], '');
        $this->sendResponses[] = $response;

        return $response;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $this->streamRequests[] = $request;
        if ($this->streamQueue === []) {
            throw new \RuntimeException('Phase3HttpFakeTransport stream queue exhausted.');
        }
        $next = array_shift($this->streamQueue);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if (! $next instanceof Phase3HttpResponse) {
            throw new \RuntimeException('Unexpected stream response type.');
        }

        $state = new \stdClass();
        $state->status = $next->status;
        $state->headers = [];
        foreach ($next->headers as $name => $value) {
            $state->headers[strtolower($name)] = $value;
        }
        $lines = $next->lines;
        $factory = static function () use ($lines): \Generator {
            foreach ($lines as $line) {
                yield $line;
            }
        };

        // State needs to expose status()/header() used by StreamingResponse;
        // StreamingResponse reads public props from $state cast to array.
        return new StreamingResponse($factory, $state);
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return Promise::error(new \LogicException('not supported'));
    }
}
