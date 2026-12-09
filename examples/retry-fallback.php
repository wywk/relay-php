<?php

declare(strict_types=1);

/**
 * Retry strategies, typed exceptions and event hooks.
 *
 * Shows how to:
 *  - switch from the default linear backoff to exponential + jitter
 *  - observe retries / provider fallbacks via onRetry / onFallback hooks
 *  - catch the typed ProviderException subtypes (429, auth, timeout, 5xx)
 *
 * Run with: php examples/retry-fallback.php
 * Requires DEEPSEEK_API_KEY in the environment (or adjust the provider).
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\TimeoutException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retry\ExponentialRetryStrategy;

// null = Relay's built-in cURL transport, so nothing extra has to be installed.
$http = null;

$relay = new Relay(
    3,      // maxRetries per provider
    300,    // retryDelayMs (used by the default linear strategy)
    null,
    0,
    30000,
    // Pluggable retry strategy: base 500ms, doubles each attempt, capped at
    // 5s, with +/-20% jitter to spread retries across client instances.
    new ExponentialRetryStrategy(500, 2.0, 5000, 0.2)
);

$relay
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek',
        getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
        'https://api.deepseek.com/v1',
        $http,
    ))
    ->onRetry(function (string $provider, int $attempt, Throwable $e, int $delayMs): void {
        // Hooks never break the request flow — throw inside them and Relay
        // just logs and continues. A 429's server-provided Retry-After shows
        // up in $delayMs when the upstream sent the header.
        echo "[retry] provider={$provider} attempt={$attempt} delay={$delayMs}ms error=".$e->getMessage().PHP_EOL;
    })
    ->onFallback(function (string $from, ?string $to, ?Throwable $e): void {
        echo "[fallback] {$from} -> ".($to ?? '(none)').': '.$e->getMessage().PHP_EOL;
    });

$request = new ChatRequest('deepseek-chat', [Message::user('Say hi in five words.')]);

try {
    $response = $relay->chat(['deepseek'], $request);
    echo $response->content.PHP_EOL;
    echo '[usage] '.$response->usage->totalTokens.' tokens'.PHP_EOL;
} catch (RateLimitException $e) {
    // All retries exhausted while still rate-limited.
    echo 'rate limited; server suggested waiting '.$e->retryAfterMs.'ms'.PHP_EOL;
} catch (AuthenticationException $e) {
    echo 'bad key: '.$e->getMessage().' (request id: '.$e->requestId.')'.PHP_EOL;
} catch (TimeoutException $e) {
    echo 'upstream timed out: '.$e->getMessage().PHP_EOL;
} catch (\Relay\Exceptions\ProviderException $e) {
    // Everything else (5xx, invalid JSON, transport errors...). The base
    // class carries status code, request id and the raw body.
    echo 'provider failed ['.$e->statusCode.']: '.$e->getMessage().PHP_EOL;
}
