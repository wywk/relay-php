# 异常处理、重试与降级

Relay 把 provider 层的失败统一映射成一套细分异常体系，并用可插拔的 `RetryStrategy` 决定重试等待时间。目标是：**既能一把梭捕获，也能按类型精确处理**，同时把服务端给出的 `Retry-After`、`request id` 透传出来。

> **两条铁律**：
> 1. 任何 provider 失败都会先重试、再切下一个——细分异常类型只为**可观测性与调用方决策**服务，不改变编排逻辑。**唯一例外是上下文超长（`ContextLengthException`）**：同一份超长请求重试没有意义，Relay 会按 `auto_trim` 裁剪历史或直接切下一个 provider，且不计入熔断（见第九节）。
> 2. HTTP 429 且带 `Retry-After` 时，服务端指定的时间**永远优先**于重试策略——服务端最清楚何时能再接收请求。策略只作用于其他失败。

## 一、异常体系

```
RelayException (RuntimeException)
├── ProviderException          —— 所有 provider 失败的基类
│   ├── AuthenticationException —— 401 / 403
│   ├── RateLimitException      —— 429（带 retryAfterMs / requestId）
│   ├── ContextLengthException  —— 400 / 413 / 422 且响应体命中上下文超长文案
│   ├── InvalidRequestException —— 其他 4xx
│   ├── TimeoutException        —— 传输层超时 / 408 / 504
│   └── ServerException         —— 其他 5xx
└── SchemaViolationException    —— JSON Schema 校验失败
```

所有 provider 子类都继承 `ProviderException`，因此已有的 `catch (ProviderException $e)` 完全兼容。`ProviderException` 携带三个通用字段：

- `statusCode`：HTTP 状态码（传输层错误为 0）
- `requestId`：上游 request id，取自 `x-request-id` / `x-requestid` / `request-id` / `cf-ray` 响应头，或响应体的 `id` / `request_id` 字段；没有则为 `null`
- `responseBody`：原始响应体（用于排查，消息里的 body 被截断到 500 字符）

分类规则：

| HTTP 状态 | 异常类型 |
| --- | --- |
| 401 / 403 | `AuthenticationException` |
| 408 / 504 | `TimeoutException` |
| 429 | `RateLimitException` |
| 400 / 413 / 422 且 body 命中上下文超长文案（`context_length_exceeded`、`maximum context length`、`prompt is too long`、`上下文长度` 等） | `ContextLengthException` |
| 其他 4xx | `InvalidRequestException` |
| 其他 5xx | `ServerException` |

传输层（网络错误、连接失败）：Guzzle 抛出的异常若携带响应，会按上表分类；纯网络超时归类为 `TimeoutException`；其余归类为 `ProviderException` 基类。

## 二、捕获方式

### 一把梭

```php
use Relay\Exceptions\ProviderException;

try {
    $response = $relay->chat($chain, $request);
} catch (ProviderException $e) {
    error_log(sprintf(
        'provider failure: %s | status=%d | request=%s',
        get_class($e), $e->statusCode, $e->requestId ?? '-'
    ));
}
```

Relay 在所有 provider 都失败后，会在最外层抛出 `RelayException('All providers failed.')`，原异常放在 `getPrevious()` 里。想拿到最后一次的具体异常类型：

```php
use Relay\Exceptions\RelayException;
use Relay\Exceptions\ProviderException;

try {
    $relay->chat($chain, $request);
} catch (RelayException $e) {
    $last = $e->getPrevious();          // 最后一次 provider 失败（可能是 ProviderException 子类）
    if ($last instanceof ProviderException) {
        error_log(get_class($last).' | status='.$last->statusCode);
    }
}
```

### 精确处理

```php
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\TimeoutException;

try {
    $response = $relay->chat($chain, $request);
} catch (RateLimitException $e) {
    // 限流：用 retryAfterMs 决定何时再发起新一轮请求
    error_log('rate limited, retry after '.$e->retryAfterMs.'ms');
} catch (AuthenticationException $e) {
    // 凭证错误：重试无意义，应告警或更换密钥
    error_log('bad credentials');
} catch (TimeoutException $e) {
    // 超时：通常值得重试
    error_log('upstream timed out');
}
```

## 三、内置重试策略

### LinearRetryStrategy（默认）

固定延迟，每次重试等待相同时间——这是 Relay 一直以来的历史行为，因此**默认仍是线性**，老项目升级后时序完全不变。

```php
use Relay\Relay;
use Relay\Retry\LinearRetryStrategy;

// 构造函数的 retry_delay_ms 会自动包成 LinearRetryStrategy
$relay = new Relay(2, 300);

// 等价的显式写法
$relay = new Relay(2, 300, null, 0, 30000, new LinearRetryStrategy(300));
```

### ExponentialRetryStrategy

指数退避 + 抖动（jitter）：`delay = min(base × multiplier^attempt, maxDelayMs)`，再叠加 ±`jitterRatio` 的随机扰动。抖动让多个客户端实例的重试时间散开，避免上游恢复瞬间被同一波重试打爆（thundering herd）。

```php
use Relay\Relay;
use Relay\Retry\ExponentialRetryStrategy;

// base=300ms, multiplier=2, 上限 30s, 抖动 ±20%
// 理论序列：300 / 600 / 1200 / 2400 ...（实际带随机扰动）
$strategy = new ExponentialRetryStrategy(300, 2.0, 30000, 0.2);
$relay = new Relay(2, 300, null, 0, 30000, $strategy);
```

构造函数签名（PHP 7.4 兼容，用位置参数）：

```php
new ExponentialRetryStrategy(
    int $baseDelayMs = 300,
    float $multiplier = 2.0,
    int $maxDelayMs = 30000,
    float $jitterRatio = 0.2,
    ?callable $random = null   // fn(int $min, int $max): int，仅测试用
);
```

- `jitterRatio` 被限制在 `[0, 1]`；设为 `0` 可得确定性的纯指数序列（便于测试）；
- `random` 可注入随机源，用于确定性测试，生产环境留空则用 `random_int()`。

## 四、自定义策略

实现 `Relay\Contracts\RetryStrategy` 接口即可，可读取触发重试的异常做决策：

```php
use Relay\Contracts\RetryStrategy;
use Relay\Exceptions\ServerException;

final class MyStrategy implements RetryStrategy
{
    public function delayMs(int $attempt, ?\Throwable $error = null): int
    {
        // 服务端错误多等一会儿，其他错误快速重试
        if ($error instanceof ServerException) {
            return 1000 * ($attempt + 1);
        }

        return 200;
    }
}

$relay = new Relay(2, 300, null, 0, 30000, new MyStrategy());
```

`$attempt` 从 0 开始（0 = 初次调用失败后的第一次重试）。返回毫秒数；返回 0 表示不等待。

## 五、数组配置（RelayFactory / Laravel / Symfony）

`retry_strategy` 支持字符串、配置数组、或策略实例三种形式：

```php
use Relay\RelayFactory;

// 1) 字符串：'linear'（默认）或 'exponential'
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'retry_strategy' => 'exponential',
    'retry_delay_ms' => 300,   // 作为指数 base
]);

// 2) 配置数组：细调参数
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'retry_strategy' => [
        'type' => 'exponential',
        'base_delay_ms' => 300,
        'multiplier' => 2.0,
        'max_delay_ms' => 30000,
        'jitter_ratio' => 0.2,
    ],
]);

// 3) 策略实例（如自定义策略）
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'retry_strategy' => new MyStrategy(),
]);
```

`config/relay.php` 模板里也附了注释示例。未知类型会抛 `RelayException`，配置错误会在构建时立即暴露。

## 六、Retry-After（429 优先级）

429 响应若带 `Retry-After` 头，Relay 会把它解析成毫秒并用于**下一次重试前的等待**，替代策略算出的延迟：

- 支持 delta-seconds：`Retry-After: 2` → 2000ms
- 支持 HTTP 日期：`Retry-After: Wed, 21 Oct 2015 07:28:00 GMT` → 距当前时间的秒数（已过期则为 0）
- 无该头 / 无法解析：回退到策略

```php
$delays = [];
$relay = new Relay(2, 300);
$relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs) use (&$delays): void {
    $delays[] = $delayMs;   // 429 场景下这里是服务端指定的等待毫秒数
    if ($e instanceof \Relay\Exceptions\RateLimitException) {
        error_log('server asked to wait '.$e->retryAfterMs.'ms');
    }
});
```

需要手动解析该头时可用公共静态方法：

```php
use Relay\Exceptions\ProviderErrorMapper;

ProviderErrorMapper::parseRetryAfter('1.5');  // 1500
ProviderErrorMapper::parseRetryAfter('bad');  // null
```

## 六·五、熔断状态跨请求持久化

默认情况下，熔断器的状态（连续失败数、打开时间戳）只活在**当前 Relay 实例的内存**里。在 PHP-FPM 这类"每请求重建 Relay"的部署模式下，每次请求都是全新的熔断器，熔断形同虚设——上游已经被打挂，新请求仍会照常打过去。

从 v1.27 起，可以给熔断器挂一个 `CacheStore`，让状态跨请求、跨进程共享。它复用 Relay 已有的缓存契约（array / redis / laravel / hyperf / thinkphp / psr16 六种实现 + `CacheStoreFactory`），**零新依赖**。

```php
use Relay\RelayFactory;

// 数组配置：circuit_store 走 CacheStoreFactory::create()
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'failure_threshold' => 3,
    'reset_timeout_ms' => 30000,
    'circuit_store' => ['type' => 'redis', 'host' => '127.0.0.1', 'prefix' => 'relay:cb:'],
]);
```

直接使用构造函数（追加的第 7 个参数）：

```php
use Relay\Relay;
use Relay\Retrieval\RedisCacheStore;

$relay = new Relay(
    2, 300, null,
    3, 30000,          // failure_threshold / reset_timeout_ms
    null,              // retryStrategy（null = linear）
    $sharedStore       // ← circuitStore
);
```

**语义与边界（务必了解）：**

- 每个 provider 用独立 key `relay:breaker:{name}` 存储，互不干扰。
- 持久化的是 `failures`（连续失败数）与 `opened_at_ms`（打开的绝对时间戳，毫秒）。
- **半开探针 `probing` 不持久化**：它是某个进程内正在飞行的请求，若一并写入，进程崩溃会让熔断永久卡死。因此每个新进程从快照恢复时都是"未探针"状态。
- 写入是 **best-effort**：缓存读写异常一律吞掉，绝不影响被保护的请求链路。缓存挂了 = 退回进程内熔断，不会让请求失败。
- 缓存条目 TTL 设为 `reset_timeout_ms/1000 + 60` 秒，保证冷却窗口完整；`recordSuccess()` 会立即写入 closed 状态供其它实例看到。
- **一致性是 best-effort**：`CacheStore` 契约只有 get/set，没有 CAS；多进程同时写是"最后写入者胜"，失败计数偶尔少算。对熔断保护而言足够，不追求精确计数。

业务侧通常不需要直接操作状态，但 `CircuitBreaker` 暴露了 `snapshot()` / `restore()` 供调试与测试：

```php
$breaker = new \Relay\CircuitBreaker(3, 30000);
$breaker->restore(['failures' => 2, 'opened_at_ms' => 1700000000000.0]);
$state = $breaker->snapshot(); // ['failures' => 2, 'opened_at_ms' => 1700000000000.0]
```

> **使用前提**：每次请求重建 Relay 时，必须传入**同一个共享 store**（如同一个 Redis 实例）。若每个请求都 `new ArrayCache()`，则各请求状态隔离，等于没开持久化。`ArrayCache` 仅适合单进程 / CLI / 测试。

## 六·六、Retry-After 上限

服务端可能返回异常大的 `Retry-After`（如 `3600` 秒），若照单全收会让请求挂死一小时。用 `max_retry_after_ms` 给这个提示加一个上限（毫秒）：

```php
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'max_retries' => 2,
    'max_retry_after_ms' => 60000,   // 服务端提示超过 60s 时按 60s 等待
]);
```

- 默认 `0` = 不限，保持历史行为（服务端提示永远优先）；
- 仅在 429 且解析出 `Retry-After` 时生效，其它失败仍走重试策略；
- 最后一次重试不等待——上限不会改变这条边界。

## 七、监控联动与日志字段

`onRetry` 钩子的 `$delayMs` 就是实际等待时间（429 场景为 `Retry-After` 的值）；重试日志（`relay.chat.retry` / `relay.stream.retry` / `relay.chat_json.retry`）额外包含：

- `error_type` —— 具体异常类名
- `retry_after_ms` —— 429 场景下的服务端指定延迟，其余为 `null`
- `request_id` —— 上游 request id，没有则为 `null`

```php
$relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs): void {
    error_log("retry {$provider} #{$attempt}: wait {$delayMs}ms");
});
```

便于在日志系统里按错误类型聚合、定位限流来源。

## 八、边界行为

- 最后一次重试（attempt 已达 `maxRetries`）不会等待，即使有 `Retry-After`；
- 策略返回的负值会被 clamp 到 0；
- 熔断器和降级链不受策略影响——策略只控制同一 provider 内两次尝试之间的等待；
- 未传策略时默认 `LinearRetryStrategy($retryDelayMs)`，与旧版完全一致。

## 九、上下文超长自动裁剪（`auto_trim`）

长会话 / 长 RAG 上下文顶到模型窗口时，provider 会返回 400（部分网关 413/422），Relay 识别为 `ContextLengthException`。默认行为就比旧版更聪明：**同一份超长请求不会盲目重试**、**不计入熔断**，直接降级到链里的下一个 provider；开启 `auto_trim` 后还会先裁剪历史再重试同一 provider：

```php
use Relay\RelayFactory;

$relay = RelayFactory::fromArray([
    'providers' => [...],
    'auto_trim' => true,              // 默认 max_attempts = 2
    // 'auto_trim' => ['max_attempts' => 3, 'trimmer' => function (array $messages, int $round) {
    //     return MessageWindow::fitTokens($messages, 6000);
    // }],
]);
```

手动构造：`(new Relay(2, 300))->autoTrim(true)->addProvider(...)`。

行为细节：

- **默认裁剪策略**：保留所有 `system` 消息，非 system 历史按 `MessageWindow::keepLast()` **成组减半**——assistant 的工具调用与紧随其后的 tool 结果永远一起保留或一起丢弃，不会产生孤立的 tool 消息；最后一轮用户输入（含工具结果单元）不会被丢，若只剩它仍超长则放弃裁剪。
- **重试方式**：每次裁剪后立刻重试**同一个 provider**，不消耗 `max_retries` 预算、不等待退避延迟；`max_attempts` 用完或无法再缩小时，直接走正常降级链（`onFallback` 照常触发）。
- **不计熔断**：超长是请求侧问题，不是 provider 故障，既不触发 `recordFailure` 也不打开熔断器。
- **自定义 trimmer**：`callable(list<Message> $messages, int $round): list<Message>`，返回必须仍是 `Message` 列表；返回值与输入完全一致视为「无法再缩」，停止重试；返回非数组 / 非 Message 抛 `RelayException`。
- **生效入口**：`chat()`、`stream()`（仅首个 chunk 之前；开始输出后不再重放）、`chatJson()`（含 repair 轮次的异常）。异步 `batch()` 路径不覆盖。
- **可观测性**：日志 `relay.context.trim`（provider / attempt / round / messages_before / messages_after）与 `relay.context.overflow`（放弃裁剪时）；传入 `CallTrace` 时记录 `context_trim` 事件（含同样的计数字段），被放弃的那次尝试记一条 `attempt_failed` 后接 `fallback`。
- **与手工裁剪配合**：想自己控制策略就传 `trimmer`，例如用 `MessageWindow::fitTokens()` 或 `MessageWindow::fitChars()`；未开启 `auto_trim` 时旧行为保持不变（除「不再盲目重试同一超长请求 / 不计熔断」这条改进外）。

```php
$trace = new CallTrace();
$relay->chat(['deepseek', 'qwen'], $request, $trace);
// events 里会出现：
// ['type' => 'context_trim', 'provider' => 'deepseek', 'attempt' => 1, 'round' => 1,
//  'messages_before' => 14, 'messages_after' => 7, ...]
```
