<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response as PsrResponse;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Relay\Async\Promise;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Http\CurlTransport;
use Relay\Http\GuzzleTransport;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\Psr18Transport;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;
use Relay\Providers\OpenAICompatibleProvider;

/**
 * Transport-level tests.
 *
 * CurlTransport is exercised against real sockets: streaming and concurrency
 * cannot be verified with a mock handler, and those two properties are the
 * whole reason for having an in-house transport instead of a PSR-18 client.
 * GuzzleTransport and Psr18Transport are adapters, so they are tested with
 * Guzzle's MockHandler.
 */
final class HttpTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string empty when the fixture server is available */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init')) {
            self::$unavailable = 'the curl extension is not loaded';

            return;
        }

        $port = self::freePort();

        if ($port === 0) {
            self::$unavailable = 'could not reserve a local port';

            return;
        }

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-http-server.log', 'a'],
        ];

        $process = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/http-router.php'],
            $descriptors,
            $pipes
        );

        if (! is_resource($process)) {
            self::$unavailable = 'the PHP built-in server could not be started';

            return;
        }

        self::$server = $process;

        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }
            usleep(50000);
        }

        self::$unavailable = 'the PHP built-in server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }

        self::$server = null;
    }

    protected function setUp(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }
    }

    // ---- TransportResolver ------------------------------------------------

    public function testResolveReturnsAnInjectedTransportAsIs(): void
    {
        $transport = new CurlTransport(1.0);
        self::assertSame($transport, TransportResolver::resolve($transport));
    }

    public function testResolveWrapsAGuzzleClient(): void
    {
        $resolved = TransportResolver::resolve(new Client(['http_errors' => false]));

        self::assertInstanceOf(GuzzleTransport::class, $resolved);
    }

    public function testResolveFallsBackToCurlWhenGivenNull(): void
    {
        self::assertInstanceOf(CurlTransport::class, TransportResolver::resolve(null));
    }

    public function testResolveRejectsAnythingElse(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a Relay\Http\Transport');

        TransportResolver::resolve(new \stdClass());
    }

    // ---- CurlTransport: blocking send --------------------------------------

    public function testSendReturnsStatusHeadersAndBody(): void
    {
        $transport = new CurlTransport(5.0);
        $response = $transport->send(new HttpRequest('GET', self::$base.'/echo'));

        self::assertSame(200, $response->status());
        self::assertSame('GET', $response->json()['method']);
        self::assertStringContainsString('application/json', (string) $response->header('content-type'));
    }

    public function testSendKeepsUnicodeRequestBodyAndContentType(): void
    {
        $transport = new CurlTransport(5.0);
        $response = $transport->send(HttpRequest::json('POST', self::$base.'/echo', ['hello' => '世界']));

        $payload = $response->json();
        self::assertStringContainsString('世界', $payload['body']);
        self::assertSame('application/json', $payload['content_type']);
    }

    public function testSendRaisesTransportExceptionWithStatusHeadersAndBody(): void
    {
        $transport = new CurlTransport(5.0);

        try {
            $transport->send(new HttpRequest('GET', self::$base.'/fail'));
            self::fail('a 429 response must raise');
        } catch (TransportException $e) {
            self::assertSame(429, $e->status());
            self::assertTrue($e->isHttpError());
            self::assertSame('2', $e->header('retry-after'));
            self::assertSame('req_abc123', $e->header('x-request-id'));
            self::assertStringContainsString('rate limited', $e->responseBody());
        }
    }

    // ---- CurlTransport: streaming ----------------------------------------

    public function testStreamYieldsLinesWhileTheBodyIsStillArriving(): void
    {
        $transport = new CurlTransport(5.0);
        $streaming = $transport->stream(new HttpRequest('POST', self::$base.'/sse'));

        $lines = [];
        $firstLineAt = null;
        $started = microtime(true);

        foreach ($streaming->lines() as $line) {
            if ($line === '') {
                continue;
            }
            if ($firstLineAt === null) {
                $firstLineAt = microtime(true) - $started;
            }
            $lines[] = $line;
        }

        $total = microtime(true) - $started;

        self::assertSame('data: {"i":0,"word":"one"}', $lines[0]);
        self::assertSame('data: [DONE]', $lines[3]);
        self::assertCount(4, $lines);
        self::assertSame(200, $streaming->status());
        // The router sends three chunks 40ms apart: yielding the first line
        // before the transfer ends is what "streaming" means here.
        self::assertNotNull($firstLineAt);
        self::assertLessThan($total * 0.8, (float) $firstLineAt);
    }

    public function testStreamRaisesWithBufferedBodyOnErrorStatus(): void
    {
        $transport = new CurlTransport(5.0);
        $streaming = $transport->stream(new HttpRequest('GET', self::$base.'/fail'));

        try {
            foreach ($streaming->lines() as $line) {
                self::fail('an error response must not yield body lines, got: '.$line);
            }
            self::fail('a 429 stream must raise');
        } catch (TransportException $e) {
            self::assertSame(429, $e->status());
            self::assertStringContainsString('rate limited', $e->responseBody());
            self::assertSame('req_abc123', $e->header('x-request-id'));
        }
    }

    // ---- CurlTransport: concurrency --------------------------------------

    public function testAsyncRequestsAreActuallyConcurrent(): void
    {
        $server = $this->startConcurrentServer(300, 2);

        try {
            $transport = new CurlTransport(5.0, 2.0);
            $started = microtime(true);

            $responses = Promise::all([
                'a' => $transport->sendAsync(new HttpRequest('GET', $server['base'].'/one')),
                'b' => $transport->sendAsync(new HttpRequest('GET', $server['base'].'/two')),
            ])->wait();

            $elapsed = microtime(true) - $started;

            $first = $responses['a']->json();
            $second = $responses['b']->json();

            // The server only answers after both connections are open, so a
            // serial client would never get a response at all.
            self::assertCount(2, [$first['accepted'], $second['accepted']]);
            self::assertNotSame($first['accepted'], $second['accepted']);
            self::assertLessThan(0.6, $elapsed, sprintf('two 300ms transfers took %.3fs', $elapsed));
        } finally {
            $this->stopConcurrentServer($server);
        }
    }

    public function testAsyncRejectsOnErrorStatus(): void
    {
        $transport = new CurlTransport(5.0);

        try {
            $transport->sendAsync(new HttpRequest('GET', self::$base.'/fail'))->wait();
            self::fail('a 429 response must reject');
        } catch (TransportException $e) {
            self::assertSame(429, $e->status());
            self::assertSame('2', $e->header('retry-after'));
        }
    }

    // ---- GuzzleTransport adapter -----------------------------------------

    public function testGuzzleTransportKeepsErrorContextInsteadOfLettingGuzzleThrow(): void
    {
        $mock = new MockHandler([
            new PsrResponse(429, ['Retry-After' => '7', 'X-Request-Id' => 'req_g'], '{"error":"slow down"}'),
        ]);

        $transport = new GuzzleTransport(new Client(['handler' => HandlerStack::create($mock)]));

        try {
            $transport->send(new HttpRequest('POST', 'https://api.example.com/v1/chat/completions'));
            self::fail('expected a TransportException');
        } catch (TransportException $e) {
            self::assertSame(429, $e->status());
            self::assertSame('7', $e->header('retry-after'));
            self::assertSame('req_g', $e->header('x-request-id'));
            self::assertStringContainsString('slow down', $e->responseBody());
        }
    }

    public function testGuzzleTransportStreamsLineByLine(): void
    {
        $mock = new MockHandler([
            new PsrResponse(200, ['Content-Type' => 'text/event-stream'], "data: one\n\ndata: two\n\ndata: [DONE]\n\n"),
        ]);

        $transport = new GuzzleTransport(new Client(['handler' => HandlerStack::create($mock)]));
        $lines = [];

        foreach ($transport->stream(new HttpRequest('GET', 'https://api.example.com/v1/stream'))->lines() as $line) {
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        self::assertSame(['data: one', 'data: two', 'data: [DONE]'], $lines);
    }

    // ---- Psr18Transport --------------------------------------------------

    public function testPsr18TransportSendsThroughAnyPsr18Client(): void
    {
        $mock = new MockHandler([new PsrResponse(200, ['X-Test' => 'yes'], '{"ok":true}')]);
        $psr18 = new Client(['handler' => HandlerStack::create($mock)]);

        $transport = new Psr18Transport($psr18);
        $response = $transport->send(new HttpRequest('GET', 'https://api.example.com/v1/echo'));

        self::assertSame(200, $response->status());
        self::assertSame('yes', $response->header('x-test'));
        self::assertTrue($response->json()['ok']);
    }

    public function testPsr18TransportBuffersStreamButStillParsesLines(): void
    {
        $mock = new MockHandler([new PsrResponse(200, [], "data: alpha\n\ndata: [DONE]\n\n")]);
        $psr18 = new Client(['handler' => HandlerStack::create($mock)]);

        $lines = [];
        foreach ((new Psr18Transport($psr18))->stream(new HttpRequest('GET', 'https://x.test'))->lines() as $line) {
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        self::assertSame(['data: alpha', 'data: [DONE]'], $lines);
    }

    public function testPsr18TransportRejectsANonPsr18Client(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Psr18Transport expects a Psr\Http\Client\ClientInterface');

        new Psr18Transport(new \stdClass());
    }

    // ---- provider level: transport injection ------------------------------

    public function testProviderChatsAndStreamsThroughAnInjectedTransport(): void
    {
        $transport = new class implements Transport {
            /** @var HttpRequest|null */
            public $lastRequest;

            public function send(HttpRequest $request): HttpResponse
            {
                $this->lastRequest = $request;

                return new HttpResponse(200, ['content-type' => 'application/json'], json_encode([
                    'id' => 'chatcmpl-1',
                    'model' => 'test-model',
                    'choices' => [[
                        'index' => 0,
                        'message' => ['role' => 'assistant', 'content' => 'hi from a fake transport'],
                        'finish_reason' => 'stop',
                    ]],
                    'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
                ]));
            }

            public function stream(HttpRequest $request): StreamingResponse
            {
                $this->lastRequest = $request;
                $state = new \stdClass();
                $state->status = 200;
                $state->headers = ['content-type' => 'text/event-stream'];

                $factory = static function (): \Generator {
                    yield 'data: '.json_encode([
                        'id' => 'c1',
                        'model' => 'test-model',
                        'choices' => [['index' => 0, 'delta' => ['content' => 'Hel'], 'finish_reason' => null]],
                    ]);
                    yield 'data: '.json_encode([
                        'id' => 'c1',
                        'model' => 'test-model',
                        'choices' => [['index' => 0, 'delta' => ['content' => 'lo'], 'finish_reason' => 'stop']],
                    ]);
                    yield 'data: [DONE]';
                };

                return new StreamingResponse($factory, $state);
            }

            public function sendAsync(HttpRequest $request): Promise
            {
                return Promise::value($this->send($request));
            }
        };

        $provider = new OpenAICompatibleProvider('fake', 'sk-test', 'https://api.example.com/v1', $transport);
        $request = new ChatRequest('test-model', [Message::user('hello')]);

        $response = $provider->chat($request);

        self::assertSame('hi from a fake transport', $response->content);
        self::assertInstanceOf(HttpRequest::class, $transport->lastRequest);
        self::assertSame('https://api.example.com/v1/chat/completions', $transport->lastRequest->uri());
        self::assertSame('Bearer sk-test', $transport->lastRequest->header('authorization'));

        $text = '';
        foreach ($provider->stream($request) as $delta) {
            $text .= (string) $delta->content;
        }

        self::assertSame('Hello', $text);
        $streamed = json_decode((string) $transport->lastRequest->body(), true);
        self::assertTrue($streamed['stream'] ?? false);
        self::assertSame('text/event-stream', $transport->lastRequest->header('accept'));
    }

    // ---- helpers ---------------------------------------------------------

    /**
     * @return array{process: resource, base: string}
     */
    private function startConcurrentServer(int $delayMs, int $connections): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-concurrent-server.log', 'a'],
        ];

        $process = @proc_open(
            [PHP_BINARY, __DIR__.'/fixtures/concurrent-server.php', (string) $delayMs, (string) $connections],
            $descriptors,
            $pipes
        );

        if (! is_resource($process)) {
            self::markTestSkipped('could not start the concurrent fixture server');
        }

        stream_set_blocking($pipes[1], false);
        $line = '';
        $deadline = microtime(true) + 5.0;

        while (microtime(true) < $deadline) {
            $line .= (string) fgets($pipes[1]);
            if (strpos($line, 'READY ') === 0) {
                break;
            }
            usleep(20000);
        }

        if (strpos($line, 'READY ') !== 0) {
            proc_terminate($process);
            proc_close($process);
            self::markTestSkipped('the concurrent fixture server never became ready');
        }

        $port = (int) trim(substr(trim($line), 6));

        return ['process' => $process, 'base' => 'http://127.0.0.1:'.$port];
    }

    /**
     * @param  array{process: resource, base: string}  $server
     */
    private function stopConcurrentServer(array $server): void
    {
        if (is_resource($server['process'])) {
            proc_terminate($server['process']);
            proc_close($server['process']);
        }
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($socket === false) {
            return 0;
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
