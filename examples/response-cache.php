<?php

declare(strict_types=1);

/**
 * Conversation-level response cache example — fully offline, no API key.
 *
 * The first deterministic request (temperature = 0) hits the fake provider.
 * An identical second request is served from the cache: no provider call, no
 * guard, zero token spend, and the trace shows a cache_hit event. A request
 * with temperature = 0.7 bypasses the cache by default (non-deterministic).
 *
 * Run with: php examples/response-cache.php
 *
 * Production wiring:
 *   'response_cache' => [
 *       'store' => 'redis',              // any CacheStoreFactory spec
 *       'ttl'   => 3600,
 *       'allow_any_temperature' => false, // default: only explicit temperature <= 0
 *   ],
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\Cache\ResponseCache;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
        'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// 1. Fake provider with two scripted answers:
//    one for the deterministic (temperature 0) path, one for the sampled path.
$history = new ArrayObject();
$mock = new MockHandler([
    reply('退货流程：登录账户后联系客服，寄回后 3 天内退款。'),
    reply('（采样回答）也可以直接联系在线客服。'),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));

$relay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client(['handler' => $stack]))
);
$relay->responseCache(new ResponseCache(new ArrayCache(), ['ttl' => 3600]));

$deterministic = new ChatRequest('deepseek-chat', [
    Message::system('只根据已知政策回答。'),
    Message::user('怎么退货？'),
], 0.0);

// 2. First call: cache miss -> provider is called.
$trace1 = new CallTrace();
$first = $relay->chat(['deepseek'], $deterministic, $trace1);
echo "call 1: {$first->content}\n";
echo '  provider_used='.($trace1->providerUsed ?? 'null').', cache_hit='.($trace1->wasCacheHit() ? 'yes' : 'no')
    .', provider calls so far='.count($history)."\n";

// 3. Identical second call: cache hit -> no provider call, no tokens.
$trace2 = new CallTrace();
$second = $relay->chat(['deepseek'], $deterministic, $trace2);
echo "\ncall 2: {$second->content}\n";
echo '  provider_used='.($trace2->providerUsed ?? 'null').', cache_hit='.($trace2->wasCacheHit() ? 'yes' : 'no')
    .', usage='.($trace2->usage === null ? 'null (zero spend)' : $trace2->usage->totalTokens)
    .', provider calls so far='.count($history)."\n";

foreach ($trace2->events as $event) {
    if ($event['type'] === 'cache_hit') {
        echo "  cache_hit event: provider={$event['provider']} model={$event['model']}\n";
    }
}

// 4. temperature = 0.7 is not cached by default -> provider is called again.
$sampled = new ChatRequest('deepseek-chat', [
    Message::system('只根据已知政策回答。'),
    Message::user('怎么退货？'),
], 0.7);
$third = $relay->chat(['deepseek'], $sampled);
echo "\ncall 3 (temperature 0.7): {$third->content}\n";
echo '  provider calls so far='.count($history)."\n";

echo "\nNote: temperature unset (null = provider default) also bypasses the cache unless\n";
echo "allow_any_temperature => true. Cache hits skip Guards (zero spend) and are fail-open:\n";
echo "a broken cache store is logged (relay.cache.error) and the request still reaches the provider.\n";
