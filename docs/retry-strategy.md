# 重试策略使用指南

Relay 的重试等待时间由可插拔的 `RetryStrategy` 决定。你可以用固定延迟、指数退避 + jitter，或实现自己的策略。

> **优先级**：HTTP 429 且响应带 `Retry-After` 时，服务端指定的时间永远优先于策略——服务端最清楚何时能再接收请求。策略只作用于其他失败。

## 两种内置策略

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
$strategy = new ExponentialRetryStrategy(
    baseDelayMs: 300,
    multiplier: 2.0,
    maxDelayMs: 30000,
    jitterRatio: 0.2
);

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

## 自定义策略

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

## 数组配置（RelayFactory / Laravel / Symfony）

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

## 与监控联动

`onRetry` 钩子的 `$delayMs` 就是策略计算出的等待时间，429 场景则是 `Retry-After` 的值。重试日志（`relay.chat.retry` 等）同样含 `retry_after_ms`：

```php
$relay->onRetry(function (string $provider, int $attempt, \Throwable $e, int $delayMs): void {
    error_log("retry {$provider} #{$attempt}: wait {$delayMs}ms");
});
```

## 边界行为

- 最后一次重试（attempt 已达 `maxRetries`）不会等待；
- 策略返回的负值会被 clamp 到 0；
- 熔断器和降级链不受策略影响——策略只控制同一 provider 内两次尝试之间的等待；
- 未传策略时默认 `LinearRetryStrategy($retryDelayMs)`，与旧版完全一致。
