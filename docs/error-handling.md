# 异常处理与 Retry-After 使用指南

Relay 把 provider 层的失败统一映射成一套细分异常体系。目标是：**既能一把梭捕获，也能按类型精确处理**，同时把服务端给出的 `Retry-After`、`request id` 等关键信息透传出来。

## 异常体系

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

## 捕获方式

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

注意：Relay 在所有 provider 都失败后，会在最外层抛出 `RelayException('All providers failed.')`，原异常放在 `getPrevious()` 里。想拿到最后一次的具体异常类型：

```php
use Relay\Exceptions\RelayException;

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

## 分类规则

| HTTP 状态 | 异常类型 |
| --- | --- |
| 401 / 403 | `AuthenticationException` |
| 408 / 504 | `TimeoutException` |
| 429 | `RateLimitException` |
| 其他 4xx | `InvalidRequestException` |
| 其他 5xx | `ServerException` |

传输层（网络错误、连接失败）：Guzzle 抛出的异常若携带响应，会按上表分类；纯网络超时归类为 `TimeoutException`；其余归类为 `ProviderException` 基类。

> 重试 / 降级行为不受异常类型影响：任何 provider 失败都会先重试，再切下一个。细分类型的价值在于**可观测性与调用方决策**，不是改变编排逻辑。

## Retry-After

429 响应若带 `Retry-After` 头，Relay 会把它解析成毫秒并用于**下一次重试前的等待**，替代配置的固定 `retryDelayMs`：

- 支持 delta-seconds：`Retry-After: 2` → 2000ms
- 支持 HTTP 日期：`Retry-After: Wed, 21 Oct 2015 07:28:00 GMT` → 距当前时间的秒数（已过期则为 0）
- 无该头 / 无法解析：回退到配置的固定延迟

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

最后一次重试（attempt 已达 `maxRetries`）不会等待，即使有 `Retry-After`。

需要手动解析该头时可用公共静态方法：

```php
use Relay\Exceptions\ProviderErrorMapper;

ProviderErrorMapper::parseRetryAfter('1.5');  // 1500
ProviderErrorMapper::parseRetryAfter('bad');  // null
```

## 日志字段

重试警告日志（`relay.chat.retry` / `relay.stream.retry` / `relay.chat_json.retry`）现在额外包含：

- `error_type` —— 具体异常类名
- `retry_after_ms` —— 429 场景下的服务端指定延迟，其余为 `null`
- `request_id` —— 上游 request id，没有则为 `null`

便于在日志系统里按错误类型聚合、定位限流来源。
