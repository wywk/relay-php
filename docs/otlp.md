# OTLP / OpenTelemetry 导出（`OtlpTraceSink`）

> v2.6.0 新增 · 零新增依赖（OTLP/HTTP JSON + 内建 HTTP 传输）
> 相关：[observability.md](./observability.md)、[trace.md](./trace.md)、[configuration.md](./configuration.md)

`CallTrace` 记录了一次网关调用里的重试、降级、熔断、缓存命中、超长裁剪和 token 用量。`OtlpTraceSink` 把每个结束的 `CallTrace` 转成**一个 OpenTelemetry Span**，通过标准 **OTLP/HTTP JSON** 协议 POST 到 OpenTelemetry Collector / Jaeger / Tempo / Datadog 等（不需要安装 `open-telemetry/sdk`，也不需要 protobuf/gRPC 扩展）。

## 1. 一行接入

```php
use Relay\Observability\OtlpTraceSink;

$relay->onTrace(new OtlpTraceSink('http://127.0.0.1:4318', [
    'service_name' => 'my-app',
    'headers' => ['Authorization' => 'Bearer <token>'],   // 可选（如多租户 / 网关鉴权）
    'resource' => ['deployment.environment' => 'prod'],   // 可选，额外 resource 属性
    'timeout' => 5.0,
]));
```

或走 `RelayFactory` 配置（`trace_sinks` 支持 `'type' => 'otlp'`）：

```php
$relay = RelayFactory::fromArray([
    'providers' => [...],
    'trace_sinks' => [
        [
            'type' => 'otlp',
            'endpoint' => 'http://127.0.0.1:4318',   // 自动补全 /v1/traces
            'service_name' => 'my-app',
            'headers' => ['Authorization' => 'Bearer <token>'],
            'resource' => ['deployment.environment' => 'prod'],
            'timeout' => 5,
            // 'redact' => true,                     // 可选：落盘/导出前套用 PII 脱敏
        ],
    ],
]);
```

- `endpoint` 传 Collector 根地址（`http://host:4318`）或带 `/v1` / `/v1/traces` 的地址都可以，最终都规范化为 `.../v1/traces`。
- 未显式传 `CallTrace` 时，只要注册了 `trace_sinks` 就会自动创建 trace 并导出（与 JSONL / PSR-3 sink 相同）。
- 与 `RedactingTraceSink` 兼容：配置 `'redact' => true` 或手动 `new RedactingTraceSink(new OtlpTraceSink(...), $rules)` 即可在导出前擦除 `error` / 事件 error 中的 PII。

## 2. Span 映射

每个 `CallTrace` → 一个 `INTERNAL` span：

| OTLP 字段 | 值 |
| --- | --- |
| `traceId` | `CallTrace::$traceId`（32 位 hex，构造/start 时生成，同一条 trace 内稳定） |
| `spanId` | `CallTrace::$spanId`（16 位 hex） |
| `name` | `relay.<operation>`（`relay.chat` / `relay.stream` / `relay.chat_json`） |
| `kind` | `1`（INTERNAL） |
| `startTimeUnixNano` / `endTimeUnixNano` | `startedAt` / `finishedAt` 转纳秒字符串 |
| `status` | `ok` → `{"code":1}`；`failed` → `{"code":2,"message":"<error>"}`；其他 → `{"code":0}` |

**Span attributes**（OTLP AnyValue 编码：整数用 `intValue` 字符串，布尔用 `boolValue`，列表用 `arrayValue`）：

| key | 说明 |
| --- | --- |
| `relay.operation` / `relay.status` | 入口类型与终态 |
| `relay.chain` | 请求的 provider chain（字符串数组） |
| `relay.provider_used` / `relay.model` / `relay.finish_reason` | 最终生效的 provider / 模型 / 结束原因（非空时才带） |
| `relay.total_ms` | 网关墙钟耗时（毫秒） |
| `relay.fell_back` / `relay.failure_count` | 是否降级过 / 失败尝试次数 |
| `relay.circuit_skip_count` | 熔断跳过次数 |
| `relay.error` | 失败时的错误消息（非空时才带） |
| `relay.usage.*` | `prompt_tokens` / `completion_tokens` / `total_tokens` / `cached_tokens` / `reasoning_tokens` |

**Span events**（`trace->events` 逐条映射，名称 `relay.<event type>`，时间取事件的 `ts`）：

- `relay.attempt_failed`、`relay.attempt_ok`、`relay.fallback`、`relay.circuit_skip`、`relay.guard_block`、`relay.context_trim`、`relay.cache_hit`
- 事件原字段加 `relay.event.` 前缀成为事件属性，如 `relay.event.provider`、`relay.event.delay_ms`、`relay.event.error`、`relay.event.messages_before`。

**Resource attributes**：

- `service.name`（默认 `relay`，由 `service_name` 覆盖）
- `telemetry.sdk.name = relay-php`、`telemetry.sdk.language = php`
- 自定义 `resource` 数组中的键值
- scope：`name = relay-php`

## 3. 发送语义与边界

- **同步发送 + fail-open**：`write()` 在请求结束后触发，默认 5 秒超时；网络失败、非 2xx、Collector 挂掉都只会记录 PSR-3 `relay.trace_sink.error`（`sink=otlp`）并返回，不会影响或中断 LLM 调用。
- **传输层**：复用 `Relay\Http\Transport`，默认内建 cURL，可注入 Guzzle / PSR-18 / 自定义传输（例如测试桩或带 mTLS 的客户端）。
- **只做 traces**：第一版不做 OTLP gRPC / protobuf、不做批量/异步队列/重试、不做 metrics / logs 信号。
- **自动补全**：OTLP JSON 的 `intValue` 以字符串编码（符合 proto3 JSON 映射）；时间戳为字符串纳秒。
- **排查用**：`$sink->toPayload($trace)` 可直接拿到请求体数组，便于离线检查、批量发送或自定义转发。离线示例：[`examples/otlp-trace.php`](../examples/otlp-trace.php)。

## 4. 与 JSONL / PSR-3 的选择

| 需求 | 选择 |
| --- | --- |
| 已有 Collector / APM（Jaeger、Tempo、Datadog 等） | `OtlpTraceSink` |
| 只想落本地文件 / 简单 grep | `JsonlTraceSink` |
| 已有 PSR-3 日志聚合 | `PsrLoggerTraceSink` |
| 成本与按 provider 聚合指标 | `CostEstimator` + `UsageMeter` |

可以同时注册多个 sink（`trace_sinks` 数组里都列上即可），互不影响。

## 相关文档

- [可观测性](./observability.md) — Trace 落盘、脱敏、成本估算、指标聚合
- [请求级追踪](./trace.md) — `CallTrace` 字段与事件详解
- [Configuration reference](./configuration.md) — `trace_sinks` 配置键
