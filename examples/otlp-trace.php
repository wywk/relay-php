<?php

declare(strict_types=1);

/**
 * OTLP/OpenTelemetry trace payload preview — fully offline, no collector needed.
 *
 * Builds a CallTrace, then prints the OTLP/HTTP JSON payload that
 * OtlpTraceSink::write() would POST to <endpoint>/v1/traces.
 *
 * Real usage:
 *   $relay->onTrace(new OtlpTraceSink('http://127.0.0.1:4318', [
 *       'service_name' => 'my-app',
 *       'headers' => ['Authorization' => 'Bearer ...'],
 *   ]));
 * or in RelayFactory config:
 *   'trace_sinks' => [['type' => 'otlp', 'endpoint' => 'http://127.0.0.1:4318']]
 *
 * Run with: php examples/otlp-trace.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\Usage;
use Relay\Observability\CallTrace;
use Relay\Observability\OtlpTraceSink;

$trace = new CallTrace();
$trace->start('chat', ['deepseek', 'qwen']);
$trace->recordAttemptFailed('deepseek', 1, new RuntimeException('HTTP 503 upstream'), 300);
$trace->recordFallback('deepseek', 'qwen', new RuntimeException('HTTP 503 upstream'));
$trace->recordAttemptOk('qwen', 2, 180, new Usage(120, 48, 168, 20, 0, 0), 'qwen-plus');
$trace->finishOk('qwen', 'stop', new Usage(120, 48, 168, 20, 0, 0), 'qwen-plus');

$sink = new OtlpTraceSink('http://127.0.0.1:4318', [
    'service_name' => 'demo-app',
    'resource' => ['deployment.environment' => 'local'],
]);
$payload = $sink->toPayload($trace);

$span = $payload['resourceSpans'][0]['scopeSpans'][0]['spans'][0];

echo "OTLP endpoint: http://127.0.0.1:4318/v1/traces\n";
echo 'traceId: '.$span['traceId'].' | spanId: '.$span['spanId']."\n";
echo 'name: '.$span['name'].' | kind: '.$span['kind'].' | status.code: '.$span['status']['code']."\n";
echo "span attributes:\n";
foreach ($span['attributes'] as $attribute) {
    $value = $attribute['value'];
    $key = array_key_first($value);
    $raw = $value[$key];
    echo '  - '.$attribute['key'].' = '.($key === 'arrayValue' ? json_encode($raw, JSON_UNESCAPED_UNICODE) : var_export($raw, true))." ($key)\n";
}
echo "span events:\n";
foreach ($span['events'] as $event) {
    echo '  - '.$event['name'].' @'.$event['timeUnixNano']."\n";
}
echo "\nfull OTLP JSON (pretty):\n";
echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)."\n";
