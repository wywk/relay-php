# 异常处理、重试与降级

Relay 把 provider 层的失败统一映射成一套细分异常体系，并用可插拔的 `RetryStrategy` 决定重试等待时间。目标是：**既能一把梭捕获，也能按类型精确处理**，同时把服务端给出的 `Retry-After`、`request id` 透传出来。

> **两条铁律**：
> 1. 任何 provider 失败都会先重试、再切下一个——细分异常类型只为**可观测性与调用方决策**服务，不改变编排逻辑。
> 2. HTTP 429 且带 `Retry-After` 时，服务端指定的时间**永远优先**于重试策略——服务端最清楚何时能再接收请求。策略只作用于其他失败。

## 一、异常体系

```
RelayException (RuntimeException)
├── ProviderException          —— 所有 provider 失败的基类
│   ├── AuthenticationException —— 401 / 403
│   ├── RateLimitException      —— 429（带 retryAfterMs / requestId）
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
