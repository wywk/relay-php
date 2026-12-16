<?php

declare(strict_types=1);

namespace Relay\Observability;

use Psr\Log\LoggerInterface;
use Relay\Contracts\TraceSink;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\Transport;
use Relay\Http\TransportResolver;

/**
 * Export finished CallTrace objects as OpenTelemetry OTLP/HTTP JSON spans.
 *
 * Zero new dependencies: the payload is plain JSON posted through Relay's
 * HTTP transport (default built-in cURL) to `<endpoint>/v1/traces`. This
 * speaks the OTLP/HTTP JSON protocol understood by the OpenTelemetry
 * Collector, Jaeger, Tempo, Datadog Agent, etc. — no protobuf/gRPC or
 * open-telemetry/sdk required.
 *
 * Behaviour:
 *  - one Relay call becomes one INTERNAL span named `relay.<operation>`;
 *  - trace events (attempt_failed / fallback / circuit_skip / context_trim /
 *    cache_hit / guard_block / ...) become OTLP span events;
 *  - usage tokens, provider/model, chain and failure counters become span
 *    attributes; failed calls get status ERROR with the error message;
 *  - failures are swallowed and logged (`relay.trace_sink.error`) so a down
 *    collector never breaks an LLM request. Sending is synchronous with a
 *    short timeout; keep the collector nearby or wrap in a queue later.
 *
 * Options:
 *   'service_name' => 'relay',
 *   'resource'     => ['deployment.environment' => 'prod', ...], // extra resource attrs
 *   'headers'      => ['Authorization' => 'Bearer ...'],
 *   'timeout'      => 5.0,
 *   'client'       => ?Relay\Http\Transport,
 *   'logger'       => ?LoggerInterface,
 */
final class OtlpTraceSink implements TraceSink
{
    private string $endpoint;

    private string $serviceName;

    /** @var array<string, mixed> */
    private array $resourceAttributes;

    /** @var array<string, string> */
    private array $headers;

    private float $timeout;

    private Transport $transport;

    private ?LoggerInterface $logger;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(string $endpoint, array $options = [])
    {
        $endpoint = trim($endpoint);
        if ($endpoint === '') {
            throw new RelayException('OtlpTraceSink requires a non-empty "endpoint".');
        }
        $endpoint = rtrim($endpoint, '/');
        if (preg_match('#/v1/traces$#', $endpoint) !== 1) {
            if (preg_match('#/v1$#', $endpoint) === 1) {
                $endpoint .= '/traces';
            } else {
                $endpoint .= '/v1/traces';
            }
        }
        $this->endpoint = $endpoint;

        $this->serviceName = isset($options['service_name']) && is_string($options['service_name']) && $options['service_name'] !== ''
            ? $options['service_name']
            : 'relay';
        $this->resourceAttributes = isset($options['resource']) && is_array($options['resource'])
            ? $options['resource']
            : [];
        $headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_string($name) && (is_string($value) || is_numeric($value))) {
                    $headers[$name] = (string) $value;
                }
            }
        }
        $this->headers = $headers;
        $this->timeout = isset($options['timeout']) ? (float) $options['timeout'] : 5.0;
        if ($this->timeout <= 0) {
            throw new RelayException('OtlpTraceSink: "timeout" must be a positive number of seconds.');
        }
        $logger = $options['logger'] ?? null;
        $this->logger = $logger instanceof LoggerInterface ? $logger : null;
        $this->transport = TransportResolver::resolve($options['client'] ?? null, $this->timeout);
    }

    public function write(CallTrace $trace): void
    {
        try {
            $payload = $this->toPayload($trace);
            $headers = array_merge(['Accept' => 'application/json'], $this->headers);
            $request = HttpRequest::json('POST', $this->endpoint, $payload, $headers, $this->timeout);
            $response = $this->transport->send($request);
            if (! $response->isSuccessful()) {
                throw new RelayException('OTLP collector returned HTTP '.$response->status());
            }
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('relay.trace_sink.error', [
                    'sink' => 'otlp',
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Build the OTLP/HTTP JSON request body for one trace. Public so tests and
     * custom pipelines can inspect or batch the payload themselves.
     *
     * @return array<string, mixed>
     */
    public function toPayload(CallTrace $trace): array
    {
        $trace->ensureIds();

        $start = $trace->startedAt ?? $trace->finishedAt ?? microtime(true);
        $end = $trace->finishedAt ?? $trace->startedAt ?? microtime(true);
        if ($end < $start) {
            $end = $start;
        }

        $attributes = [];
        $attributes[] = self::attr('relay.operation', $trace->operation !== '' ? $trace->operation : 'call');
        $attributes[] = self::attr('relay.status', $trace->status);
        $attributes[] = self::attr('relay.chain', array_values($trace->chain));
        $attributes[] = self::attr('relay.total_ms', $trace->totalMs());
        $attributes[] = self::attr('relay.fell_back', $trace->fellBack());
        $attributes[] = self::attr('relay.failure_count', $trace->failureCount());
        $attributes[] = self::attr('relay.circuit_skip_count', $trace->circuitSkipCount());

        if ($trace->providerUsed !== null) {
            $attributes[] = self::attr('relay.provider_used', $trace->providerUsed);
        }
        if ($trace->model !== null) {
            $attributes[] = self::attr('relay.model', $trace->model);
        }
        if ($trace->finishReason !== null) {
            $attributes[] = self::attr('relay.finish_reason', $trace->finishReason);
        }
        if ($trace->error !== null) {
            $attributes[] = self::attr('relay.error', $trace->error);
        }
        if ($trace->usage !== null) {
            $attributes[] = self::attr('relay.usage.prompt_tokens', $trace->usage->promptTokens);
            $attributes[] = self::attr('relay.usage.completion_tokens', $trace->usage->completionTokens);
            $attributes[] = self::attr('relay.usage.total_tokens', $trace->usage->totalTokens);
            $attributes[] = self::attr('relay.usage.cached_tokens', $trace->usage->cachedTokens);
            $attributes[] = self::attr('relay.usage.reasoning_tokens', $trace->usage->reasoningTokens);
        }

        $events = [];
        foreach ($trace->events as $event) {
            if (! is_array($event)) {
                continue;
            }
            $type = isset($event['type']) && is_string($event['type']) ? $event['type'] : 'event';
            $eventTime = isset($event['ts']) && is_numeric($event['ts']) ? (float) $event['ts'] : $end;

            $eventAttributes = [];
            foreach ($event as $key => $value) {
                if ($key === 'type' || $key === 'ts' || $value === null) {
                    continue;
                }
                $encoded = self::value($value);
                if ($encoded !== null) {
                    $eventAttributes[] = ['key' => 'relay.event.'.$key, 'value' => $encoded];
                }
            }

            $events[] = [
                'timeUnixNano' => self::nanos($eventTime),
                'name' => 'relay.'.$type,
                'attributes' => $eventAttributes,
            ];
        }

        $status = [
            'code' => $trace->status === 'failed' ? 2 : ($trace->status === 'ok' ? 1 : 0),
        ];
        if ($trace->status === 'failed' && $trace->error !== null) {
            $status['message'] = $trace->error;
        }

        $span = [
            'traceId' => $trace->traceId,
            'spanId' => $trace->spanId,
            'name' => 'relay.'.($trace->operation !== '' ? $trace->operation : 'call'),
            'kind' => 1,
            'startTimeUnixNano' => self::nanos($start),
            'endTimeUnixNano' => self::nanos($end),
            'attributes' => $attributes,
            'events' => $events,
            'status' => $status,
        ];

        $resourceAttributes = [
            self::attr('service.name', $this->serviceName),
            self::attr('telemetry.sdk.name', 'relay-php'),
            self::attr('telemetry.sdk.language', 'php'),
        ];
        foreach ($this->resourceAttributes as $key => $value) {
            if (! is_string($key) || $key === '' || $value === null) {
                continue;
            }
            $encoded = self::value($value);
            if ($encoded !== null) {
                $resourceAttributes[] = ['key' => $key, 'value' => $encoded];
            }
        }

        return [
            'resourceSpans' => [[
                'resource' => [
                    'attributes' => $resourceAttributes,
                ],
                'scopeSpans' => [[
                    'scope' => [
                        'name' => 'relay-php',
                    ],
                    'spans' => [$span],
                ]],
            ]],
        ];
    }

    /**
     * @param mixed $value
     * @return array{key: string, value: array<string, mixed>}
     */
    private static function attr(string $key, $value): array
    {
        $encoded = self::value($value);
        if ($encoded === null) {
            $encoded = ['stringValue' => ''];
        }

        return ['key' => $key, 'value' => $encoded];
    }

    /**
     * Encode a PHP value as an OTLP AnyValue.
     *
     * @param mixed $value
     * @return array<string, mixed>|null
     */
    private static function value($value): ?array
    {
        if ($value === null) {
            return null;
        }
        if (is_bool($value)) {
            return ['boolValue' => $value];
        }
        if (is_int($value)) {
            return ['intValue' => (string) $value];
        }
        if (is_float($value)) {
            return ['doubleValue' => $value];
        }
        if (is_string($value)) {
            return ['stringValue' => $value];
        }
        if (is_array($value)) {
            $values = [];
            foreach ($value as $item) {
                $encoded = self::value($item);
                if ($encoded !== null) {
                    $values[] = $encoded;
                }
            }

            return ['arrayValue' => ['values' => $values]];
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : ['stringValue' => $encoded];
    }

    private static function nanos(float $seconds): string
    {
        return sprintf('%.0f', max(0.0, $seconds) * 1000000000.0);
    }
}
