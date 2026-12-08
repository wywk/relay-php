<?php

declare(strict_types=1);

/**
 * 可观测性三件套（完全离线，无需 API key）：
 *  1. onTrace 钩子 + JsonlTraceSink 落盘
 *  2. CostEstimator 成本估算
 *  3. UsageMeter 指标聚合
 *
 * 用 Guzzle MockHandler 模拟一次带降级的调用，跑完观察三个组件的产物。
 * 运行：php examples/observability.php
 */
require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Observability\CallTrace;
use Relay\Observability\CostEstimator;
use Relay\Observability\JsonlTraceSink;
use Relay\Observability\UsageMeter;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

echo "== 可观测性三件套（离线）==\n\n";

// 1) 造一个网关：第一个 provider 500 失败，第二个成功 → 触发降级
$okBody = json_encode([
    'id' => 'r-1',
    'model' => 'gpt-4o-mini',
    'choices' => [['message' => ['content' => '好的'], 'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 1200, 'completion_tokens' => 300, 'total_tokens' => 1500,
                'prompt_tokens_details' => ['cached_tokens' => 800]],
], JSON_THROW_ON_ERROR);
$failClient = new Client(['handler' => HandlerStack::create(new MockHandler([
    new Response(500, [], '{"error":{"message":"boom"}}'),   // primary 失败
]))]);
$okClient = new Client(['handler' => HandlerStack::create(new MockHandler([
    new Response(200, [], $okBody),                           // backup 成功
]))]);
$relay = (new Relay(0, 0))
    ->addProvider(new OpenAICompatibleProvider('primary', 'sk-x', 'https://a.example.com/v1', $failClient))
    ->addProvider(new OpenAICompatibleProvider('backup', 'sk-x', 'https://b.example.com/v1', $okClient));

// 2) 注册 sink：落盘 + 指标聚合
$logDir = sys_get_temp_dir().'/relay-observability-demo';
$meter = new UsageMeter(null, 'relay:demo:metrics');
$relay->onTrace(new JsonlTraceSink($logDir));
$relay->onTrace($meter);

// 3) 也可以传自己的 trace 拿完整时间线
$trace = new CallTrace();
$relay->chat(['primary', 'backup'], new ChatRequest('gpt-4o-mini', [Message::user('你好')]), $trace);

echo "1) Trace 时间线\n";
echo '   status='.$trace->status.'  provider='.$trace->providerUsed
    .'  fellBack='.($trace->fellBack() ? 'yes' : 'no')."\n";
foreach ($trace->events as $e) {
    echo '   - '.$e['type'].' '.($e['provider'] ?? '')."\n";
}

echo "\n2) JSONL 落盘\n";
$files = glob($logDir.'/relay-*.jsonl');
echo '   文件：'.($files[0] ?? '(无)')."\n";
if (isset($files[0])) {
    echo '   首行：'.substr(trim((string) file_get_contents($files[0])), 0, 120)."...\n";
    @unlink($files[0]);
    @rmdir($logDir);
}

echo "\n3) 成本估算（价格为示例值）\n";
$est = new CostEstimator([
    'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60, 'cached_input' => 0.015, 'protocol' => 'openai'],
]);
$cost = $est->estimate('gpt-4o-mini', $trace->usage ?? new \Relay\DTO\Usage(0, 0, 0), 'openai');
printf("   input=%.6f output=%.6f cache=%.6f total=%.6f USD (节省 %.6f)\n",
    $cost['input_cost'], $cost['output_cost'], $cost['cache_cost'], $cost['total'], $cost['cache_savings']);

echo "\n4) 指标聚合\n";
foreach ($meter->snapshot() as $group => $row) {
    printf("   %s: calls=%d tokens=%d fallbacks=%d p95=%dms\n",
        $group, $row['calls'], $row['total_tokens'], $row['fallbacks'], $row['p95_latency_ms']);
}

echo "\n完成。生产用法见 docs/observability.md。\n";
