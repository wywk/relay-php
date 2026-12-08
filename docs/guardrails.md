# 限流与预算护栏

> 适用版本：v1.32.0+ · 示例：`examples/guardrails.php` · 相关：[异常与重试](./reliability.md)、[可观测性](./observability.md)

生产环境里有两种「花太多钱」的方式，都不是 provider 报错：

1. **发得太快** —— 撞上上游 429。`RateLimitException` 与 `Retry-After` 只处理「已经被拒之后怎么办」，请求本身已经发出去了。
2. **花得太多** —— 慢性的、合法的、每次都很正常的调用，累计起来超预算。`CostEstimator` 能算出每次花了多少，但它只算不管。

`Guard` 补的就是这两处：在请求**离开发送之前**做决定。

## 一、Guard 是什么

```php
interface Guard
{
    public function beforeCall(string $provider, ChatRequest $request): void;  // 抛异常即拦截
    public function afterCall(string $provider, string $model, ?Usage $usage): void;
}
```

它和 `Middleware` 的区别不是风格，是能力边界：

| | Middleware | Guard |
|---|---|---|
| 能拿到 provider 名 | 否（只有 ChatRequest） | 是 |
| 能看到响应 / usage | **否** | 是 |
| 能拦截调用 | 只能改请求 | 抛异常直接拦 |

所以「按 provider 限速」「按 token 计费」这两类需求只能做成 Guard——中间件根本不知道这次会落到哪个 provider，也看不到花了多少 token。

注册方式与中间件一致：

```php
$relay->addGuard(new RateLimitGuard(10, 1.0));   // 先注册的先判定
$relay->addGuard(new BudgetGuard(5.00));
```

`chat()` / `stream()` / `streamResponse()` / `chatJson()` / `AgentRunner` 全部自动生效，无需逐个改调用点。

## 二、RateLimitGuard：令牌桶

```php
use Relay\Guard\RateLimitGuard;

// 桶容量 10（突发），每秒补 1 个 → 长期 60 次/分钟
$relay->addGuard(new RateLimitGuard(10, 1.0));

// 900 次/分钟，匀速 15/秒，按 model 分别计量
$relay->addGuard(new RateLimitGuard(900, 15.0, $redisStore, 'relay:rl:', true));
```

构造参数：`(int $capacity, float $refillPerSecond, ?CacheStore $store, string $keyPrefix, bool $perModel, ?callable $clock)`。

**每次尝试消耗一个令牌，重试也算。** 这不是苛刻，是事实——重试真的会打到上游。所以 `maxRetries = 2` 的一次失败调用会消耗 3 个令牌。

桶空了抛 `ThrottledException`：

```php
try {
    $relay->chat(['deepseek'], $request);
} catch (ThrottledException $e) {
    // $e->provider     哪个桶空了
    // $e->retryAfterMs 还差多少毫秒能补出一个令牌
}
```

### 关键语义：被节流可以降级

`ThrottledException::allowsFallback()` 返回 `true`。桶是**按 provider 分的**，A 没额度不代表 B 没有，所以链条会继续往下走。这是限流和预算最重要的行为差异。

全部 provider 都被节流时，抛出的是 `ThrottledException` 本身，而不是笼统的「All providers failed」——调用方需要知道该等多久。

### 跨进程

传一个共享 `CacheStore`（Redis 等），多个 worker 共用同一个桶。`CacheStore` 契约只有 `get`/`set`，**读-改-写不是原子的**，高并发下实际速率可能超出配置值，粗算每个 worker 约一个在途请求的偏差。

这是 `get`/`set` 的能力上限，不是实现偷懒。要精确就下沉到后端（Redis `INCR` + `EXPIRE`），包一个自己的 `Guard` 实现。文档在这里写清楚，比让你以为它是精确的好。

store 抛异常时 fail-open：调用放行，不因为缓存挂了把业务打停。下一个 worker 从满桶重新开始。

## 三、BudgetGuard：花费上限

```php
use Relay\Guard\BudgetGuard;
use Relay\Observability\CostEstimator;

$guard = new BudgetGuard(
    5.00,                                    // 上限 5 美元
    new CostEstimator($myPrices),            // 价格表，强烈建议显式传
    $store,                                  // 共享计数器（可不传）
    'day',                                   // 'total' | 'day' | 'month'
    $logger
);
$relay->addGuard($guard);
```

构造参数：`(float $limit, ?CostEstimator $estimator, ?CacheStore $store, string $period, ?LoggerInterface $logger, string $keyPrefix, ?callable $clock)`。

计费复用 `CostEstimator`——同一套价格表、同一套按协议区分缓存计费的逻辑，没有第二套实现。

### 关键语义：超限直接中止

`BudgetExceededException::allowsFallback()` 返回 `false`。预算是**全局**的，不是 per-provider 的；换 provider 花的是同一笔钱，降级毫无意义。所以一个被预算拦下的调用，连 backup 都不会尝试。

```php
try {
    $relay->chat(['primary', 'backup'], $request);
} catch (BudgetExceededException $e) {
    $e->spent;       // 已花
    $e->limit;       // 上限
    $e->remaining(); // 余额，负数表示上一次调用已透支
}
```

### 会透支，且这是设计

检查在调用**前**，记账在调用**后**。输出多长事先无法知道，所以单次调用可以超出上限一个身位的成本——守卫的职责是**拦住下一次**，不是中断正在进行的这一次。

判断用的是 `>=` 而不是 `>`：余额刚好归零时就该停，等到「严格大于」只会让账户继续花。

### 周期滚动

`period = 'day'` / `'month'` 时按 **UTC** 自然日 / 自然月自动归零。状态里存了它属于哪个窗口，读到过期窗口就当 0，不需要定时任务去重置。用 UTC 是因为计费周期不是本地时区概念。

### 未知模型是陷阱

价格表里没有的模型，估算结果是 0，等于**免费**。守卫会打一条 `relay.guard.budget.unknown_model` 警告，但不会替你猜——去把模型加进价格表，否则上限形同虚设。

### 主动查余额

```php
$budget->spent();      // 当前周期已花
$budget->remaining();  // 还剩多少
$budget->limit();      // 上限
$budget->addSpend(0.3); // 记一笔账外开销（批量任务、人工修正）
$budget->reset();       // 清零当前周期
```

守卫自己不做「这次调用大概要花多少」的预估——输出长度未知，任何预估都是编的。把 `remaining()` 交给业务层，你可以据此提前降级到便宜模型。

## 四、配置式接线

```php
'guards' => [
    ['type' => 'rate_limit', 'capacity' => 60, 'refill_per_second' => 1.0,
     'store' => ['type' => 'redis', ...], 'per_model' => false],
    ['type' => 'budget', 'limit' => 5.0, 'period' => 'day', 'prices' => [...]],
    $guardInstance,   // 也可直接传实现
],
```

未知 `type` 会被静默跳过（与 `trace_sinks` 的处理一致），不抛错。

## 五、几处边界

- **护栏在每次尝试前运行。** 一次 `maxRetries = 2` 的失败调用，`beforeCall` 会被调用 3 次，`afterCall` 只在成功那次调用。写自定义 Guard 时别假设「一次 chat 一次 beforeCall」。
- **修复轮次同样过护栏。** `chatJson` 的 repair prompt 是真实的付费调用，会经过同一套 Guard，不会在预算统计里漏账。
- **`afterCall` 抛异常会被吞掉并记日志**，不会把成功的响应变成异常——钱已经花了，响应是有效的。
- **自建 Guard** 只需实现两个方法。想做租户配额、并发上限、按小时计费，直接实现 `Guard` 即可，不需要改 Relay。

## 六、和既有能力的关系

| 能力 | 位置 | 时机 |
|---|---|---|
| `RateLimitException` + `Retry-After` | 已有（重试体系） | 上游 429 **之后** |
| `CostEstimator` | 已有（可观测性） | 调用**之后**，只算不管 |
| `RateLimitGuard` | 本版 | 调用**之前**，本地拦截 |
| `BudgetGuard` | 本版 | 调用**前后**，硬上限 |

前者是「被动应对 + 事后统计」，后者是「主动拦截」。两组都要有，缺一个都会在生产上疼。
