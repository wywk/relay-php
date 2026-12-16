<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Observability\CallTrace;
use Relay\Observability\OtlpTraceSink;
use Relay\RelayFactory;

final class OtlpTraceSinkTest extends TestCase
{
    public function testCallTraceGeneratesStableOtlpIds(): void
    {
        $trace = new CallTrace();
        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $trace->traceId);
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $trace->spanId);

        $traceId = $trace->traceId;
        $spanId = $trace->spanId;
        $trace->start('chat', ['p']);
        self::assertSame($traceId, $trace->traceId);
        self::assertSame($spanId, $trace->spanId);

        $snapshot = $trace->toArray();
        self::assertSame($traceId, $snapshot['trace_id']);
        self::assertSame($spanId, $snapshot['span_id']);

        $other = new CallTrace();
        self::assertNotSame($trace->traceId, $other->traceId);
        self::assertNotSame($trace->spanId, $other->spanId);
    }

    public function testWriteSendsOtlpJsonSpanWithAttributesAndEvents(): void
    {
        $transport = new OtlpFakeTransport([new HttpResponse(200, [], '{"partialSuccess":{}}')]);
        $logger = $this->recordingLogger();
        $sink = new OtlpTraceSink('http://collector:4318', [
            'service_name' => 'my-app',
            'headers' => ['Authorization' => 'Bearer t0k', 'X-Custom' => 'yes'],
            'resource' => ['deployment.environment' => 'test'],
            'timeout' => 3.5,
            'client' => $transport,
            'logger' => $logger,
        ]);

        $usage = new Usage(10, 5, 15, 2, 4, 1);
        $trace = new CallTrace();
        $trace->start('chat', ['deepseek', 'qwen']);
        $trace->recordAttemptFailed('deepseek', 1, new \RuntimeException('down'), 300);
        $trace->recordFallback('deepseek', 'qwen', new \RuntimeException('down'));
        $trace->recordAttemptOk('qwen', 2, 120, $usage, 'qwen-plus');
        $trace->finishOk('qwen', 'stop', $usage, 'qwen-plus');

        $sink->write($trace);

        self::assertCount(1, $transport->requests);
        self::assertSame([], $logger->records);

        $request = $transport->requests[0];
        self::assertSame('POST', $request->method());
        self::assertSame('http://collector:4318/v1/traces', $request->uri());
        self::assertSame('Bearer t0k', $request->header('authorization'));
        self::assertSame('yes', $request->header('x-custom'));
        self::assertSame('application/json', $request->header('content-type'));
        self::assertSame(3.5, $request->timeout());

        $body = json_decode((string) $request->body(), true);
        self::assertIsArray($body);
        self::assertCount(1, $body['resourceSpans']);

        $resourceAttrs = $this->attrsToMap($body['resourceSpans'][0]['resource']['attributes']);
        self::assertSame(['stringValue' => 'my-app'], $resourceAttrs['service.name']);
        self::assertSame(['stringValue' => 'relay-php'], $resourceAttrs['telemetry.sdk.name']);
        self::assertSame(['stringValue' => 'php'], $resourceAttrs['telemetry.sdk.language']);
        self::assertSame(['stringValue' => 'test'], $resourceAttrs['deployment.environment']);

        $scopeSpan = $body['resourceSpans'][0]['scopeSpans'][0];
        self::assertSame('relay-php', $scopeSpan['scope']['name']);
        $span = $scopeSpan['spans'][0];

        self::assertSame($trace->traceId, $span['traceId']);
        self::assertSame($trace->spanId, $span['spanId']);
        self::assertSame('relay.chat', $span['name']);
        self::assertSame(1, $span['kind']);
        self::assertMatchesRegularExpression('/^\d+$/', $span['startTimeUnixNano']);
        self::assertMatchesRegularExpression('/^\d+$/', $span['endTimeUnixNano']);
        self::assertTrue((int) $span['startTimeUnixNano'] <= (int) $span['endTimeUnixNano']);
        self::assertSame(['code' => 1], $span['status']);

        $attrs = $this->attrsToMap($span['attributes']);
        self::assertSame(['stringValue' => 'chat'], $attrs['relay.operation']);
        self::assertSame(['stringValue' => 'ok'], $attrs['relay.status']);
        self::assertSame(['stringValue' => 'qwen'], $attrs['relay.provider_used']);
        self::assertSame(['stringValue' => 'qwen-plus'], $attrs['relay.model']);
        self::assertSame(['stringValue' => 'stop'], $attrs['relay.finish_reason']);
        self::assertSame(['boolValue' => true], $attrs['relay.fell_back']);
        self::assertSame(['intValue' => '1'], $attrs['relay.failure_count']);
        self::assertSame(['intValue' => '0'], $attrs['relay.circuit_skip_count']);
        self::assertMatchesRegularExpression('/^\d+$/', $attrs['relay.total_ms']['intValue']);
        self::assertSame(
            [
                'arrayValue' => ['values' => [
                    ['stringValue' => 'deepseek'],
                    ['stringValue' => 'qwen'],
                ]],
            ],
            $attrs['relay.chain']
        );
        self::assertSame(['intValue' => '10'], $attrs['relay.usage.prompt_tokens']);
        self::assertSame(['intValue' => '5'], $attrs['relay.usage.completion_tokens']);
        self::assertSame(['intValue' => '15'], $attrs['relay.usage.total_tokens']);
        self::assertSame(['intValue' => '2'], $attrs['relay.usage.cached_tokens']);
        self::assertSame(['intValue' => '1'], $attrs['relay.usage.reasoning_tokens']);

        self::assertCount(3, $span['events']);
        self::assertSame('relay.attempt_failed', $span['events'][0]['name']);
        self::assertMatchesRegularExpression('/^\d+$/', $span['events'][0]['timeUnixNano']);
        $failedAttrs = $this->attrsToMap($span['events'][0]['attributes']);
        self::assertSame(['stringValue' => 'deepseek'], $failedAttrs['relay.event.provider']);
        self::assertSame(['intValue' => '1'], $failedAttrs['relay.event.attempt']);
        self::assertSame(['stringValue' => 'down'], $failedAttrs['relay.event.error']);
        self::assertSame(['intValue' => '300'], $failedAttrs['relay.event.delay_ms']);

        self::assertSame('relay.fallback', $span['events'][1]['name']);
        $fallbackAttrs = $this->attrsToMap($span['events'][1]['attributes']);
        self::assertSame(['stringValue' => 'deepseek'], $fallbackAttrs['relay.event.from']);
        self::assertSame(['stringValue' => 'qwen'], $fallbackAttrs['relay.event.to']);

        self::assertSame('relay.attempt_ok', $span['events'][2]['name']);
        $okAttrs = $this->attrsToMap($span['events'][2]['attributes']);
        self::assertSame(['intValue' => '120'], $okAttrs['relay.event.duration_ms']);
        self::assertSame(['intValue' => '15'], $okAttrs['relay.event.usage_total_tokens']);
    }

    public function testFailedTraceMapsErrorStatusAndEndpointVariants(): void
    {
        $transport = new OtlpFakeTransport([
            new HttpResponse(200, [], '{}'),
            new HttpResponse(200, [], '{}'),
        ]);
        $trace = new CallTrace();
        $trace->start('stream', ['a', 'b']);
        $trace->recordCircuitSkip('b');
        $trace->recordAttemptFailed('a', 1, new \RuntimeException('all down'), 0);
        $trace->recordFallback('a', null, new \RuntimeException('all down'));
        $trace->finishError(new RelayException('All providers failed.'));

        $baseSink = new OtlpTraceSink('http://collector:4318/v1', ['client' => $transport]);
        $baseSink->write($trace);

        $fullSink = new OtlpTraceSink('http://collector:4318/v1/traces/', ['client' => $transport]);
        $fullSink->write($trace);

        self::assertSame('http://collector:4318/v1/traces', $transport->requests[0]->uri());
        self::assertSame('http://collector:4318/v1/traces', $transport->requests[1]->uri());

        $body = json_decode((string) $transport->requests[0]->body(), true);
        $span = $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        self::assertSame('relay.stream', $span['name']);
        self::assertSame('relay.stream', $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0]['name']);
        self::assertSame(['code' => 2, 'message' => 'All providers failed.'], $span['status']);
        $attrs = $this->attrsToMap($span['attributes']);
        self::assertSame(['stringValue' => 'failed'], $attrs['relay.status']);
        self::assertSame(['stringValue' => 'All providers failed.'], $attrs['relay.error']);
        self::assertSame(['intValue' => '1'], $attrs['relay.circuit_skip_count']);
        self::assertSame('relay.circuit_skip', $span['events'][0]['name']);
    }

    public function testFailureIsSwallowedAndLoggedAndNon2xxIsLogged(): void
    {
        $logger = $this->recordingLogger();
        $down = new OtlpFakeTransport([TransportException::fromStatus(503, [], 'unavailable')]);
        $sink = new OtlpTraceSink('http://collector:4318', ['client' => $down, 'logger' => $logger]);

        $trace = new CallTrace();
        $trace->start('chat', ['p']);
        $trace->finishOk('p', 'stop', null, 'm');

        $sink->write($trace);

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('relay.trace_sink.error', $logger->records[0]['message']);
        self::assertSame('otlp', $logger->records[0]['context']['sink']);
        self::assertStringContainsString('503', $logger->records[0]['context']['error']);

        $non2xx = new OtlpFakeTransport([new HttpResponse(500, [], 'oops')]);
        $sink2 = new OtlpTraceSink('http://collector:4318', ['client' => $non2xx, 'logger' => $logger]);
        $sink2->write($trace);

        self::assertCount(2, $logger->records);
        self::assertStringContainsString('HTTP 500', $logger->records[1]['context']['error']);
    }

    public function testOptionsValidationAndFactoryWiring(): void
    {
        try {
            new OtlpTraceSink('   ');
            self::fail('Expected endpoint validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('endpoint', $e->getMessage());
        }
        try {
            new OtlpTraceSink('http://collector:4318', ['timeout' => 0]);
            self::fail('Expected timeout validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('timeout', $e->getMessage());
        }

        $otlpTransport = new OtlpFakeTransport([new HttpResponse(200, [], '{}')]);
        $guzzleMock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'factory otlp ok']]],
                'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $config = [
            'providers' => [[
                'name' => 'p',
                'api_key' => 'k',
                'base_uri' => 'https://api.example.com/v1',
                'client' => new Client(['handler' => HandlerStack::create($guzzleMock)]),
            ]],
            'trace_sinks' => [[
                'type' => 'otlp',
                'endpoint' => 'http://collector:4318',
                'service_name' => 'factory-app',
                'headers' => ['X-Token' => 'abc'],
                'client' => $otlpTransport,
            ]],
        ];
        $relay = RelayFactory::fromArray($config);
        $relay->chat(['p'], new ChatRequest('deepseek-chat', [Message::user('hi')]));

        self::assertCount(1, $otlpTransport->requests);
        $request = $otlpTransport->requests[0];
        self::assertSame('http://collector:4318/v1/traces', $request->uri());
        self::assertSame('abc', $request->header('x-token'));
        $body = json_decode((string) $request->body(), true);
        $span = $body['resourceSpans'][0]['scopeSpans'][0]['spans'][0];
        self::assertSame('relay.chat', $span['name']);
        $attrs = $this->attrsToMap($span['attributes']);
        self::assertSame(['stringValue' => 'p'], $attrs['relay.provider_used']);
        self::assertSame(['intValue' => '5'], $attrs['relay.usage.total_tokens']);
        $resourceAttrs = $this->attrsToMap($body['resourceSpans'][0]['resource']['attributes']);
        self::assertSame(['stringValue' => 'factory-app'], $resourceAttrs['service.name']);

        try {
            RelayFactory::fromArray([
                'providers' => [['name' => 'p', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1']],
                'trace_sinks' => [['type' => 'otlp']],
            ]);
            self::fail('Expected otlp endpoint config validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('endpoint', $e->getMessage());
        }
    }

    /**
     * @param list<array{key: string, value: array<string, mixed>}> $attributes
     * @return array<string, array<string, mixed>>
     */
    private function attrsToMap(array $attributes): array
    {
        $map = [];
        foreach ($attributes as $attribute) {
            $map[$attribute['key']] = $attribute['value'];
        }

        return $map;
    }

    private function recordingLogger(): AbstractLogger
    {
        return new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: mixed, context: array<string, mixed>}> */
            public array $records = [];

            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
    }
}

/**
 * Capturing HTTP transport for OTLP tests.
 */
final class OtlpFakeTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<HttpResponse|\Throwable> */
    private array $responses;

    /**
     * @param list<HttpResponse|\Throwable> $responses
     */
    public function __construct(array $responses)
    {
        $this->responses = array_values($responses);
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        if ($this->responses === []) {
            throw new \RuntimeException('OtlpFakeTransport script exhausted.');
        }
        $response = array_shift($this->responses);
        if ($response instanceof \Throwable) {
            throw $response;
        }

        return $response;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        throw new \LogicException('not supported');
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        return Promise::error(new \LogicException('not supported'));
    }
}
