<?php

declare(strict_types=1);

/**
 * Token 用量统计与成本估算。
 *
 * 覆盖三种调用形态的用量采集，并在结尾汇总成账单：
 *  1. 单次 chat —— ChatResponse::$usage
 *  2. 流式 stream —— usage 在最后一个 delta 上
 *  3. 并发 batch —— 每个 BatchResult 的 response 里各带一份
 *
 * 用量数据是官方计费口径（relay 只做搬运）；下面的单价表是示例值，
 * 上线前请按各厂商官网的定价页更新，或接你自己的计费系统。
 *
 * 运行：php examples/usage-cost.php
 * 需要 DEEPSEEK_API_KEY 环境变量。
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

// ---------------------------------------------------------------------------
// 单价表：[输入价格, 输出价格] 单位 = 元 / 1M tokens。
// 以 DeepSeek 官网定价为准，其他厂商同理维护自己的表。
// ---------------------------------------------------------------------------
$pricing = [
    'deepseek' => [
        'model'  => 'deepseek-chat',
        'input'  => 2.0,     // 元 / 1M 输入 tokens（示例值，请核对官网）
        'output' => 8.0,     // 元 / 1M 输出 tokens（示例值，请核对官网）
    ],
];

$provider = 'deepseek';
$currency = 'CNY';

// null = Relay's built-in cURL transport; the trailing 120.0 is the timeout.
$http = null;
$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        $provider, getenv('DEEPSEEK_API_KEY') ?: 'sk-xxx',
        'https://api.deepseek.com/v1', $http, 120.0,
    ));

// 汇总器：provider => [requests, promptTokens, completionTokens]
$ledger = [];

/**
 * 记一笔用量。
 *
 * @param string $name 调用形态标签（chat / stream / batch#key）
 */
function record(array &$ledger, string $provider, string $name, int $prompt, int $completion): void
{
    if (! isset($ledger[$provider])) {
        $ledger[$provider] = ['requests' => 0, 'prompt' => 0, 'completion' => 0];
    }
    $ledger[$provider]['requests']++;
    $ledger[$provider]['prompt'] += $prompt;
    $ledger[$provider]['completion'] += $completion;
    printf("  [%s] prompt=%d completion=%d\n", $name, $prompt, $completion);
}

echo "=== 1) 单次 chat ===\n";
$response = $relay->chat([$provider], new ChatRequest('deepseek-chat', [
    Message::user('用一句话解释什么是 token'),
]));
record($ledger, $provider, 'chat', $response->usage->promptTokens, $response->usage->completionTokens);
echo '  回答：'.$response->content."\n";

echo "\n=== 2) 流式 stream ===\n";
// usage 出现在最后一个 delta（OpenAI 协议 stream_options 的行为，relay 已统一处理）。
$prompt = 0;
$completion = 0;
echo '  回答：';
foreach ($relay->stream([$provider], new ChatRequest('deepseek-chat', [
    Message::user('用一句话解释什么是 embedding'),
])) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
    if ($delta->usage !== null) {
        $prompt = $delta->usage->promptTokens;
        $completion = $delta->usage->completionTokens;
    }
}
echo "\n";
record($ledger, $provider, 'stream', $prompt, $completion);

echo "\n=== 3) 并发 batch ===\n";
$batch = $relay->batch([$provider], [
    'q1' => new ChatRequest('deepseek-chat', [Message::user('1+1=?只回答数字')]),
    'q2' => new ChatRequest('deepseek-chat', [Message::user('2+2=?只回答数字')]),
    'q3' => new ChatRequest('deepseek-chat', [Message::user('3+3=?只回答数字')]),
]);
foreach ($batch as $key => $result) {
    // batch 的错误隔离：失败项不携带 usage，正常项照常记账。
    if ($result->ok) {
        $u = $result->response->usage;
        record($ledger, $provider, 'batch#'.$key, $u->promptTokens, $u->completionTokens);
        printf("    %s => %s\n", $key, $result->response->content);
    } else {
        printf("    %s => 失败（无用量）：%s\n", $key, $result->error->getMessage());
    }
}

// ---------------------------------------------------------------------------
// 汇总账单：tokens -> 按单价表换算金额
// ---------------------------------------------------------------------------
echo "\n=== 账单汇总（{$currency}，单价为示例值） ===\n";
printf("%-12s %9s %12s %12s %10s\n", 'provider', 'requests', 'prompt', 'completion', 'cost');

$totalCost = 0.0;
foreach ($ledger as $providerName => $row) {
    $price = $pricing[$providerName] ?? null;
    if ($price === null) {
        printf("%-12s %9d %12d %12d %10s\n", $providerName, $row['requests'],
            $row['prompt'], $row['completion'], '(无单价)');
        continue;
    }

    $cost = $row['prompt'] / 1e6 * $price['input']
          + $row['completion'] / 1e6 * $price['output'];
    $totalCost += $cost;
    printf("%-12s %9d %12d %12s %10.6f\n", $providerName, $row['requests'],
        $row['prompt'], $row['completion'], $cost);
}
printf("合计约 %.6f %s\n", $totalCost, $currency);

// 生产建议：
//  - 把 record() 换成写数据库/消息队列的记账器，按 user/tenant 维度归集
//  - 用 onRetry 钩子同时记失败重试的消耗（重试也计费）
//  - 单价放进配置中心，厂商调价时不用改代码
