<?php

declare(strict_types=1);

/**
 * Circuit breaker example.
 *
 * With failureThreshold > 0, a provider that keeps failing is skipped
 * entirely (breaker "open") instead of eating retries on every request.
 * After a cooldown the breaker goes "half-open" and lets one request
 * through to probe whether the upstream recovered.
 *
 * The breaker lives inside Relay — you enable it via constructor args and
 * watch it through structured logs; no external bookkeeping needed.
 *
 * Run with: php examples/circuit-breaker.php
 * Requires DEEPSEEK_API_KEY / DASHSCOPE_API_KEY in the environment (or
 * adjust the providers). Point the primary at a bogus key to see it trip.
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Psr\Log\AbstractLogger;

// Minimal echo logger so you can watch relay.chat.* events, including the
// circuit breaker transitions.
final class EchoLogger extends AbstractLogger
{
    public function log($level, $message, array $context = []): void
    {
        echo '[log '.$level.'] '.$message.' '.json_encode($context, JSON_UNESCAPED_SLASHES).PHP_EOL;
    }
}

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = new Relay(
    1,       // maxRetries per provider
    200,     // retryDelayMs
    new EchoLogger(),
    2,       // failureThreshold: trip the breaker after 2 consecutive failures
    10000    // resetTimeoutMs: probe the provider again after 10 seconds
);

// Deliberately bogus key on the primary; the fallback (qwen) has a real one.
// After two consecutive failures on "primary", the breaker opens and chat()
// stops even attempting it — requests go straight to the fallback.
$relay
    ->addProvider(new OpenAICompatibleProvider(
        'primary',
        'sk-deliberately-wrong',
        'https://api.deepseek.com/v1',
        $http,
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'fallback',
        getenv('DASHSCOPE_API_KEY') ?: 'sk-xxx',
        'https://dashscope.aliyuncs.com/compatible-mode/v1',
        $http,
    ));

$request = new ChatRequest('deepseek-chat', [Message::user('Say hi in three words.')]);

for ($i = 1; $i <= 4; $i++) {
    echo PHP_EOL.'=== round '.$i.' ==='.PHP_EOL;
    $response = $relay->chat(['primary', 'fallback'], $request);
    echo 'answered via '.$response->provider.': '.$response->content.PHP_EOL;
}
