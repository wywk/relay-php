<?php

declare(strict_types=1);

/**
 * Automatic context trimming example — fully offline, no API key required.
 *
 * A fake model first rejects the request with HTTP 400
 * `context_length_exceeded`; Relay maps that to ContextLengthException, sees
 * `auto_trim` is enabled, drops older history (keeping the system prompt and
 * tool call/result pairs) and retries the same provider. The second request
 * succeeds — the trace records a `context_trim` event with message counts.
 *
 * Run with: php examples/auto-trim.php
 *
 * Wire it in production via config:
 *   'auto_trim' => true,                         // defaults: max_attempts 2
 *   // 'auto_trim' => ['max_attempts' => 3, 'trimmer' => fn($msgs, $round) => ...],
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
        'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 20, 'total_tokens' => 1220],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function overflow(): Response
{
    return new Response(400, [], json_encode([
        'error' => [
            'message' => "This model's maximum context length is 8192 tokens. However, your messages resulted in 9400 tokens.",
            'type' => 'invalid_request_error',
            'code' => 'context_length_exceeded',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// 1. Fake provider: first call is rejected as too long, second call succeeds.
$history = new ArrayObject();
$mock = new MockHandler([overflow(), reply('好的，总结一下：你之前问的是退货政策。')]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));

$relay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client(['handler' => $stack]))
);
$relay->autoTrim(true);

// 2. A long conversation that would overflow the model's window.
$messages = [Message::system('你是一名耐心的客服助手。')];
for ($i = 1; $i <= 6; $i++) {
    $messages[] = Message::user("第 {$i} 个问题：请问退货流程是什么？");
    $messages[] = Message::assistant("第 {$i} 次回答：登录账户后联系客服，寄回后 3 天内退款。");
}
$messages[] = Message::user('帮我总结一下上面的对话。');

echo 'before: '.count($messages)." messages\n";
foreach ($messages as $m) {
    echo "  - {$m->role}\n";
}

// 3. Call with a trace to see the trim event.
$trace = new CallTrace();
$response = $relay->chat(['deepseek'], new ChatRequest('deepseek-chat', $messages, 0.0), $trace);

echo "\nanswer: {$response->content}\n";
echo 'provider calls: '.count($history)."\n";

foreach ($trace->events as $event) {
    if ($event['type'] === 'context_trim') {
        echo sprintf(
            "context_trim: provider=%s attempt=%d round=%d messages %d -> %d\n",
            $event['provider'],
            $event['attempt'],
            $event['round'],
            $event['messages_before'],
            $event['messages_after']
        );
    }
}

// 4. Show what the second (successful) request actually contained.
$secondRequest = json_decode((string) $history[1]['request']->getBody(), true);
echo "\nmessages sent after trimming (".count($secondRequest['messages'])."):\n";
foreach ($secondRequest['messages'] as $i => $m) {
    echo "  [{$i}] {$m['role']}: {$m['content']}\n";
}

echo "\nNote: with auto_trim disabled an oversized prompt is never retried blindly — Relay falls\n";
echo "through to the next provider in the chain (and does not count it toward the circuit breaker).\n";
