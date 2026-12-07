<?php

declare(strict_types=1);

/**
 * Request-level trace — fully offline demo.
 *
 * Shows how CallTrace captures the full gateway timeline for one call:
 * clean calls, retries, fallbacks, circuit skips, stream TTFB, and the
 * failed-call case (trace stays complete after the exception).
 *
 * Usage: php examples/trace.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function section(string $title): void
{
    echo "\n=== {$title} ===\n";
}

function okResponse(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'm-1',
        'choices' => [['message' => ['content' => $content], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => 3, 'completion_tokens' => 5, 'total_tokens' => 8],
    ], JSON_THROW_ON_ERROR));
}

function provider(MockHandler $mock, string $name): OpenAICompatibleProvider
{
    return new OpenAICompatibleProvider(
        $name, 'sk-demo', 'https://example.com/v1',
        new Client(['handler' => HandlerStack::create($mock)])
    );
}

section('1. AI 门面：一次干净调用');
$ai = AI::make([
    'providers' => [
        ['name' => 'demo', 'api_key' => 'sk-demo', 'base_uri' => 'https://example.com/v1',
         'client' => new Client(['handler' => HandlerStack::create(new MockHandler([
             okResponse('你好！有什么可以帮你？'),
         ]))])],
    ],
    'model' => 'm-1',
]);
$ask = $ai->askWithTrace('打个招呼');
echo '答案: ', $ask['answer'], "\n";
echo 'provider: ', $ask['trace']->providerUsed, ' | 状态: ', $ask['trace']->status,
    ' | 干净: ', $ask['trace']->wasClean() ? 'yes' : 'no', ' | 耗时: ', $ask['trace']->totalMs(), "ms\n";

section('2. 降级链：主 provider 挂了，重试后走备用');
$relay = new Relay(1, 0); // 1 次重试，0 退避
$relay->addProvider(provider(new MockHandler([
    new Response(500, [], 'primary down'),
    new Response(500, [], 'primary down again'),
]), 'primary'));
$relay->addProvider(provider(new MockHandler([
    okResponse('（备用）我来接手了'),
]), 'backup'));

$trace = new CallTrace();
$response = $relay->chat(['primary', 'backup'], new ChatRequest('m-1', [Message::user('hi')]), $trace);
echo '答案: ', $response->content, "\n";
echo '实际接住: ', $trace->providerUsed, ' | 降级: ', $trace->fellBack() ? 'yes' : 'no',
    ' | 失败尝试: ', $trace->failureCount(), " 次\n";
foreach ($trace->events as $event) {
    switch ($event['type']) {
        case 'attempt_failed':
            $summary = sprintf('第 %d 次尝试失败（%s），退避 %dms', $event['attempt'], $event['provider'], $event['delay_ms']);
            break;
        case 'fallback':
            $summary = sprintf('降级：%s → %s', $event['from'], $event['to'] ?? '（无）');
            break;
        case 'attempt_ok':
            $summary = sprintf('%s 第 %d 次尝试成功，耗时 %dms', $event['provider'], $event['attempt'], $event['duration_ms']);
            break;
        default:
            $summary = '';
    }
    echo '  [', $event['type'], '] ', $summary, "\n";
}

section('3. 流式：TTFB 与流内 usage/finishReason 捕获');
$sse = "data: {\"choices\":[{\"delta\":{\"role\":\"assistant\",\"content\":\"你好\"}}]}\n\n"
    ."data: {\"choices\":[{\"delta\":{\"content\":\"，世界\"}}]}\n\n"
    ."data: {\"choices\":[{\"delta\":{},\"finish_reason\":\"stop\"}]}\n\n"
    ."data: {\"choices\":[],\"usage\":{\"prompt_tokens\":2,\"completion_tokens\":4,\"total_tokens\":6}}\n\n"
    ."data: [DONE]\n\n";
$relay2 = new Relay(0, 0);
$relay2->addProvider(provider(new MockHandler([new Response(200, [], $sse)]), 'streamer'));

$trace2 = new CallTrace();
foreach ($relay2->stream(['streamer'], new ChatRequest('m-1', [Message::user('hi')]), $trace2) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
}
echo "\n";
echo '首块延迟(TTFB): ', $trace2->events[0]['ttfb_ms'], "ms\n";
echo 'finishReason: ', $trace2->finishReason, ' | 总 token: ', $trace2->usage !== null ? $trace2->usage->totalTokens : 0, "\n";

section('4. 全部失败：异常抛出后 trace 依然完整');
$relay3 = new Relay(0, 0);
$relay3->addProvider(provider(new MockHandler([
    new Response(500, [], 'dead'),
]), 'only'));

$trace3 = new CallTrace();
try {
    $relay3->chat(['only'], new ChatRequest('m-1', [Message::user('hi')]), $trace3);
} catch (RelayException $e) {
    echo '捕获异常: ', $e->getMessage(), "\n";
    echo 'trace 状态: ', $trace3->status, ' | 失败原因: ', $trace3->error, "\n";
    echo '可整包序列化: ', substr(json_encode($trace3->toArray(), JSON_UNESCAPED_UNICODE), 0, 120), "...\n";
}
