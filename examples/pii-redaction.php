<?php

declare(strict_types=1);

/**
 * PII 脱敏联动（完全离线，无需 API key）。
 *
 * 演示同一份规则如何同时管住两条出口：
 *  1. 出站：RedactionMiddleware 在请求离开进程前擦掉手机 / 邮箱 / 证件 / 银行卡
 *  2. 落盘：RedactingTraceSink 让 trace（含事件里的 error）与出站口径一致
 *  3. 接线：trace_sinks 的 redact 选项，一行配置完成第 2 步
 *
 * 运行：php examples/pii-redaction.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as HttpMiddleware;
use GuzzleHttp\Psr7\Response;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Middleware\PiiRules;
use Relay\Middleware\RedactionMiddleware;
use Relay\Observability\CallTrace;
use Relay\Observability\RedactingTraceSink;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

echo "== PII 脱敏联动（离线）==\n\n";

$userText = '我的手机号 13812345678，邮箱 foo.bar@example.com，'
    .'身份证 110101199003071234，银行卡 6222021234567890123。';

$okBody = json_encode([
    'id' => 'r-1',
    'model' => 'gpt-4o-mini',
    'choices' => [['message' => ['content' => '已收到'], 'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 5, 'total_tokens' => 35],
], JSON_THROW_ON_ERROR);

// ---------------------------------------------------------------- 1. 出站脱敏
// history 中间件把真正发出去的请求留一份，用来核对 body。
$sent = [];
$stack = HandlerStack::create(new MockHandler([new Response(200, [], $okBody)]));
$stack->push(HttpMiddleware::history($sent), 'history');

$relay = (new Relay(0, 0))
    ->addProvider(new OpenAICompatibleProvider(
        'mock',
        'sk-x',
        'https://mock.example.com/v1',
        new Client(['handler' => $stack])
    ))
    // piiRules() = commonRules()（手机/邮箱/18 位身份证）+ 银行卡 + 15 位老身份证
    ->addMiddleware(new RedactionMiddleware(PiiRules::piiRules()));

$relay->chat(['mock'], new ChatRequest('gpt-4o-mini', [Message::user($userText)]));

$outbound = json_decode((string) $sent[0]['request']->getBody(), true);
echo "1) 出站请求体（已脱敏）\n";
echo '   '.$outbound['messages'][0]['content']."\n\n";

// ------------------------------------------------------------ 2. 落盘同步脱敏
// 真实网关在校验失败时常把出问题的输入回显在 message 里，于是异常消息
// 会带着原文进入 trace。这里用一个 400 模拟这种回显。
$leakyBody = json_encode([
    'error' => ['message' => 'invalid input: 13812345678 / foo.bar@example.com is not allowed'],
], JSON_THROW_ON_ERROR);

$failing = (new Relay(0, 0))->addProvider(new OpenAICompatibleProvider(
    'mock',
    'sk-x',
    'https://mock.example.com/v1',
    new Client(['handler' => HandlerStack::create(new MockHandler([
        new Response(400, ['Content-Type' => 'application/json'], $leakyBody),
    ]))])
));

$live = new CallTrace();
$persisted = null;

// 给 sink 套一层装饰器：它把 trace 复制一份、擦掉 error 再交出去。
$failing->onTrace(new RedactingTraceSink(function (CallTrace $trace) use (&$persisted): void {
    $persisted = $trace;
}, PiiRules::piiRules()));

try {
    $failing->chat(['mock'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]), $live);
} catch (\Throwable $e) {
    // 调用方仍然拿到原始异常，排障不受影响
}

$liveAttempt = isset($live->events[0]['error']) ? (string) $live->events[0]['error'] : '';
$sinkAttempt = isset($persisted->events[0]['error']) ? (string) $persisted->events[0]['error'] : '';

echo "2) 尝试失败事件里的 error（终态 error 只是汇总，原文在这里）\n";
echo "   调用方看到的（原文，便于排障）：\n     ".$liveAttempt."\n";
echo "   sink 收到的（已脱敏）：\n     ".$sinkAttempt."\n";
echo '   原始 trace 未被修改：'.($liveAttempt !== $sinkAttempt ? '是（good）' : '否（bad）')."\n\n";

// -------------------------------------------------------------- 3. 配置接线
// 单文件应用里不必手动 new，给 trace_sinks 加 redact 就行。
$dir = sys_get_temp_dir().'/relay-pii-demo';
$ai = AI::make([
    'providers' => [[
        'name' => 'mock',
        'api_key' => 'sk-x',
        'base_uri' => 'https://mock.example.com/v1',
        'client' => new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(400, ['Content-Type' => 'application/json'], $leakyBody),
        ]))]),
    ]],
    'chain' => ['mock'],
    'model' => 'gpt-4o-mini',
    'max_retries' => 0,
    'failure_threshold' => 0,
    'trace_sinks' => [
        // redact => true 用 PiiRules::piiRules()；也可以给一份自定义规则数组
        ['type' => 'jsonl', 'directory' => $dir, 'prefix' => 'relay', 'redact' => true],
    ],
]);

try {
    $ai->relay()->chat(['mock'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));
} catch (\Throwable $e) {
    // 忽略：这里只关心落盘内容
}

$files = glob($dir.'/relay-*.jsonl');
$raw = $files !== [] ? trim((string) file_get_contents($files[0])) : '';
$row = $raw !== '' ? json_decode($raw, true) : [];

echo "3) JSONL 落盘（redact => true）\n";
echo '   文件：'.($files[0] ?? '(无)')."\n";
echo '   error：'.(isset($row['error']) ? $row['error'] : '(空)')."\n";
echo '   事件 error：'.(isset($row['events'][0]['error']) ? $row['events'][0]['error'] : '(空)')."\n";
echo '   整行是否还含手机号：'.($raw !== '' && strpos($raw, '13812345678') !== false ? '是（bad）' : '否（good）')."\n";

foreach ($files as $file) {
    @unlink($file);
}
@rmdir($dir);

echo "\n完成。规则以 PiiRules 为单一来源，生产可按域自行扩展；详见 docs/observability.md。\n";
