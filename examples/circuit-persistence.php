<?php

declare(strict_types=1);

/**
 * Circuit-breaker state persistence (fully offline).
 *
 * Shows why a breaker must outlive a single Relay instance: in PHP-FPM a new
 * Relay is built per request, so an in-memory breaker resets every time and
 * cannot protect an already-failing upstream. Sharing a CacheStore persists
 * the open/closed state across instances (here ArrayCache; use Redis in prod).
 *
 * Also shows the Retry-After clamp via max_retry_after_ms.
 *
 * Run with: php examples/circuit-persistence.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\CircuitBreaker;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

function okBody(string $content): string
{
    return json_encode([
        'model' => 'deepseek-chat',
        'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
    ], JSON_THROW_ON_ERROR);
}

function provider(MockHandler $mock): OpenAICompatibleProvider
{
    return new OpenAICompatibleProvider(
        'primary',
        'sk-x',
        'https://a.example.com/v1',
        new Client(['handler' => HandlerStack::create($mock)])
    );
}

$request = new ChatRequest('deepseek-chat', [Message::user('hi')]);

// One store shared by every "request" (in prod: a Redis-backed CacheStore).
$store = new ArrayCache();

echo "=== 1. Without a shared store: breaker resets per instance ===\n";
$noStoreA = new Relay(0, 0, null, 1, 60000);
$noStoreA->addProvider(provider(new MockHandler([
    new Response(500, [], '{"error":{"message":"down"}}'),
])));
try {
    $noStoreA->chat(['primary'], $request);
} catch (RelayException $e) {
    echo "request A: provider failed, breaker tripped in-memory\n";
}
$noStoreB = new Relay(0, 0, null, 1, 60000);
$noStoreB->addProvider(provider(new MockHandler([
    new Response(200, [], okBody('recovered?')),
])));
// Fresh instance = fresh breaker = provider attempted again (mock is consumed).
$resp = $noStoreB->chat(['primary'], $request);
echo "request B: provider attempted again -> ".$resp->content."\n";

echo "\n=== 2. With a shared store: breaker survives the rebuild ===\n";
$withStoreA = new Relay(0, 0, null, 1, 60000, null, $store);
$withStoreA->addProvider(provider(new MockHandler([
    new Response(500, [], '{"error":{"message":"down"}}'),
])));
try {
    $withStoreA->chat(['primary'], $request);
} catch (RelayException $e) {
    echo "request A: provider failed, breaker tripped and PERSISTED\n";
}
echo "stored state: ".json_encode($store->get('relay:breaker:primary'))."\n";

$withStoreB = new Relay(0, 0, null, 1, 60000, null, $store);
$withStoreB->addProvider(provider(new MockHandler([
    new Response(200, [], okBody('should never be called')),
])));
try {
    $withStoreB->chat(['primary'], $request);
    echo "request B: UNEXPECTED — provider was called\n";
} catch (RelayException $e) {
    echo "request B: provider was circuit-skipped (no network call made)\n";
}

echo "\n=== 3. Direct snapshot / restore ===\n";
$breaker = new CircuitBreaker(2, 30000);
$breaker->restore(['failures' => 2, 'opened_at_ms' => microtime(true) * 1000]);
echo "restored snapshot: ".json_encode($breaker->snapshot())."\n";
echo "isOpen: ".($breaker->isOpen() ? 'yes' : 'no')."\n";

echo "\n=== 4. Retry-After clamp ===\n";
$delays = [];
$mock = new MockHandler([
    new Response(429, ['Retry-After' => '3600'], 'limited'),
    new Response(200, [], okBody('ok')),
]);
$clamped = new Relay(1, 100, null, 0, 30000, null, null, 50);
$clamped->onRetry(function (string $p, int $a, \Throwable $e, int $d) use (&$delays): void {
    $delays[] = $d;
});
$clamped->addProvider(provider($mock));
$clamped->chat(['primary'], $request);
echo "server asked for 3600s, waited (ms): ".json_encode($delays)."\n";

echo "\nDone.\n";
