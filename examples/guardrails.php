<?php

declare(strict_types=1);

/**
 * Rate limiting and spend caps (fully offline).
 *
 * Three things this demonstrates, each one a real failure mode:
 *
 *  1. A token bucket keeps you *under* the quota, instead of learning about it
 *     from a 429 after the request was already sent.
 *  2. A throttled provider falls through to the next one — a local throttle is
 *     per-provider, so a different provider still has quota.
 *  3. A budget, by contrast, is global: once it is exhausted nothing is sent
 *     at all, not even to the backup.
 *
 * Run with: php examples/guardrails.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\BudgetExceededException;
use Relay\Exceptions\ThrottledException;
use Relay\Guard\BudgetGuard;
use Relay\Guard\RateLimitGuard;
use Relay\Observability\CostEstimator;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

function okBody(string $content, int $promptTokens = 1000, int $completionTokens = 500): string
{
    return json_encode([
        'id' => 'chatcmpl-'.substr(md5($content), 0, 8),
        'object' => 'chat.completion',
        'model' => 'gpt-4o',
        'choices' => [[
            'index' => 0,
            'message' => ['role' => 'assistant', 'content' => $content],
            'finish_reason' => 'stop',
        ]],
        'usage' => [
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
        ],
    ], JSON_THROW_ON_ERROR);
}

/**
 * @param list<Response> $responses
 * @param list<array{request: \Psr\Http\Message\RequestInterface}> $history
 */
function provider(string $name, array $responses, array &$history = null): OpenAICompatibleProvider
{
    $stack = HandlerStack::create(new MockHandler($responses));
    if ($history !== null) {
        $stack->push(Middleware::history($history));
    }

    return new OpenAICompatibleProvider($name, 'sk-x', 'https://'.$name.'.example.com/v1', new Client([
        'handler' => $stack,
    ]));
}

$request = new ChatRequest('gpt-4o', [Message::user('你好')]);

// ---------------------------------------------------------------------------
echo "1) 令牌桶：3 个令牌，用完之后本地直接拒绝\n";
// ---------------------------------------------------------------------------

$sentToPrimary = [];
$relay = (new Relay(0, 0))
    ->addProvider(provider('primary', [
        new Response(200, [], okBody('第一次')),
        new Response(200, [], okBody('第二次')),
        new Response(200, [], okBody('第三次')),
    ], $sentToPrimary));

// capacity 2, refillInterval 60s → 2 次突发，之后要等一分钟
$limiter = new RateLimitGuard(2, 1 / 60);
$relay->addGuard($limiter);

foreach ([1, 2, 3] as $n) {
    try {
        $response = $relay->chat(['primary'], $request);
        printf("   第 %d 次：通过 → %s\n", $n, $response->content);
    } catch (ThrottledException $e) {
        printf("   第 %d 次：本地拦截 → 需等待 %d ms（provider=%s）\n", $n, $e->retryAfterMs, $e->provider);
    }
}
printf("   实际发出的 HTTP 请求数：%d（第 3 次没有发出去）\n\n", count($sentToPrimary));

// ---------------------------------------------------------------------------
echo "2) 被节流的 provider 降级到下一个，而不是整体失败\n";
// ---------------------------------------------------------------------------

$relay = (new Relay(0, 0))
    ->addProvider(provider('primary', [new Response(200, [], okBody('primary 第一次正常回答'))]))
    ->addProvider(provider('backup', [
        new Response(200, [], okBody('backup 兜住了')),
        new Response(200, [], okBody('backup 第二次')),
    ]));

$throttled = new RateLimitGuard(1, 1 / 60);
$relay->addGuard($throttled);

// 第一次走 primary，耗尽它的令牌
$first = $relay->chat(['primary', 'backup'], $request);
echo '   第 1 次：'.$first->provider.' → '.$first->content."\n";

// 第二次 primary 被节流 → 自动落到 backup
$second = $relay->chat(['primary', 'backup'], $request);
echo '   第 2 次：'.$second->provider.' → '.$second->content."\n";
echo "   注意：ThrottledException::allowsFallback() 为 true，所以链条继续\n\n";

// ---------------------------------------------------------------------------
echo "3) 预算：全局花费上限，超了之后一个请求都不发\n";
// ---------------------------------------------------------------------------

$sentToAny = [];
$relay = (new Relay(0, 0))
    ->addProvider(provider('primary', [
        new Response(200, [], okBody('付费回答 A')),
        new Response(200, [], okBody('付费回答 B')),
        new Response(200, [], okBody('不该出现的 C')),
    ], $sentToAny))
    ->addProvider(provider('backup', [
        new Response(200, [], okBody('不该出现的 backup')),
    ], $sentToAny));

// 价格表：gpt-4o 输入 $2.50/1M、输出 $10/1M
$prices = ['gpt-4o' => ['input' => 2.50, 'output' => 10.00, 'protocol' => 'openai']];

// 上限 $0.01：每次调用约 (1000*2.50 + 500*10)/1e6 = $0.0075
$budget = new BudgetGuard(0.01, new CostEstimator($prices), new ArrayCache(), 'total');
$relay->addGuard($budget);

for ($n = 1; $n <= 3; $n++) {
    try {
        $response = $relay->chat(['primary', 'backup'], $request);
        printf(
            "   第 %d 次：通过 → %s（已花 \$%.4f / 上限 \$%.2f）\n",
            $n,
            $response->content,
            $budget->spent(),
            $budget->limit()
        );
    } catch (BudgetExceededException $e) {
        printf(
            "   第 %d 次：拒绝 → 已花 \$%.4f / 上限 \$%.2f，还差 \$%.4f\n",
            $n,
            $e->spent,
            $e->limit,
            $e->remaining()
        );
        echo "   注意：allowsFallback() 为 false，所以 backup 也不会被尝试\n";
    }
}
printf("   实际发出的 HTTP 请求数：%d\n\n", count($sentToAny));

// ---------------------------------------------------------------------------
echo "4) 买入成本只看得到「超了」是不够的——提前一步看余量\n";
// ---------------------------------------------------------------------------

$budget = new BudgetGuard(0.02, new CostEstimator($prices), new ArrayCache(), 'total');
$budget->addSpend(0.012);

printf("   已花 \$%.4f，剩余 \$%.4f\n", $budget->spent(), $budget->remaining());
echo "   下一次调用约需 \$0.0075 → ";
echo $budget->remaining() >= 0.0075 ? "仍然负担得起\n" : "负担不起\n";
echo "   预算守卫自己不做这个预估（输出长度无法预知），\n";
echo "   但 spent()/remaining() 足以让你在业务层提前降级到便宜模型。\n\n";

// ---------------------------------------------------------------------------
echo "5) 配置式接线（RelayFactory）\n";
// ---------------------------------------------------------------------------

$relay = RelayFactory::fromArray([
    'providers' => [
        [
            'name' => 'mock',
            'api_key' => 'sk-test',
            'base_uri' => 'https://mock.example.com/v1',
            'model' => 'gpt-4o',
        ],
    ],
    'default' => ['mock'],
    'guards' => [
        ['type' => 'rate_limit', 'capacity' => 60, 'refill_per_second' => 1.0],
        ['type' => 'budget', 'limit' => 5.0, 'period' => 'day', 'prices' => $prices],
    ],
]);

echo "   已注册 guard 数：".count((function (Relay $relay): array {
    $property = new ReflectionProperty(Relay::class, 'guards');
    $property->setAccessible(true);

    return $property->getValue($relay);
})($relay))."（rate_limit + budget）\n";
echo "   period=day 时计数器按 UTC 自然日归零，无需手动重置。\n";
