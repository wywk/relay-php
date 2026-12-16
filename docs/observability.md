# 可观测性：Trace 落盘、成本估算、指标聚合

> 适用版本：v1.25.0+ · 示例：`examples/observability.php` · 底层 Trace 见 [trace.md](./trace.md)

v1.22 的 `CallTrace` 让单次调用有完整时间线，但它只在内存里。这一版补上三件生产可用的能力，**全部 opt-in、零依赖、不传则不产生任何开销**：

1. `onTrace` 终端钩子 —— 一次调用结束后统一回调。
2. `TraceSink` 落盘 —— JSONL 文件 / PSR-3 logger。
3. `CostEstimator` + `UsageMeter` —— 成本估算与按 provider/model 聚合的指标。

## 一、onTrace 钩子

`Relay::onTrace(callable|TraceSink)` 在 `chat` / `stream` / `chatJson` 到达终态（成功或全失败）后触发一次。传入你自己创建的 trace，或什么都不传——只要注册了 sink，relay 会自动为每次调用建一个 trace。

```php
use Relay\Observability\CallTrace;

$relay->onTrace(function (CallTrace $trace): void {
    if (! $trace->wasClean()) {
        // 降级 / 重试 / 熔断跳过，都是健康度信号
        error_log(json_encode($trace->toArray(), JSON_UNESCAPED_UNICODE));
    }
});
```

异常会被吞掉并记到 PSR-3 logger，可观测性永远不能拖垮业务请求。`batch()` / 异步 Promise 路径**不在覆盖范围**（与 v1.22 一致）。

## 二、Trace 落盘（一行配置）

```php
$ai = AI::make([
    'providers' => [/* ... */],
    'logger' => app('log'),           // PSR-3，可省略
    'trace_sinks' => [
        ['type' => 'jsonl', 'directory' => '/var/log/relay', 'prefix' => 'relay'],
        ['type' => 'logger', 'level' => 'info'],   // 用上面的 logger
    ],
]);
```

每天一个文件：`/var/log/relay/relay-2026-12-08.jsonl`，每行一个 `toArray()` 快照。也可直接注册实例：

```php
use Relay\Observability\JsonlTraceSink;
use Relay\Observability\PsrLoggerTraceSink;

$ai->relay()->onTrace(new JsonlTraceSink('/var/log/relay'));
$ai->relay()->onTrace(new PsrLoggerTraceSink($logger));
```

落盘失败（目录不可写、磁盘满）会被静默忽略，不影响调用本身。

## 二·五、落盘前脱敏（PII）

`RedactionMiddleware` 管的是**出站**文本，但 trace 里仍可能带着同样的手机号/邮箱：网关校验失败时常把出问题的输入回显在 message 里，这条原文就顺着异常消息进了 `error` 和事件。两条出口各写一份规则，迟早会不一致。

`PiiRules` 把规则收成单一来源，`RedactingTraceSink` 用它包装任意 sink：

```php
use Relay\Middleware\PiiRules;
use Relay\Observability\JsonlTraceSink;
use Relay\Observability\RedactingTraceSink;

$ai->relay()->onTrace(new RedactingTraceSink(
    new JsonlTraceSink('/var/log/relay'),
    PiiRules::piiRules()          // 省略该参数同样默认 piiRules()
));
```

配置里只需一个键：

```php
'trace_sinks' => [
    ['type' => 'jsonl', 'directory' => '/var/log/relay', 'redact' => true],
    ['type' => 'logger', 'level' => 'info', 'redact' => [
        '/\d{4}-\d{4}-\d{4}/' => '[MASKED_ORDER]',   // 自定义规则
    ]],
],
```

`redact` 取值：

| 值 | 行为 |
|---|---|
| 省略 / `false` / `null` | 不脱敏（历史行为，默认） |
| `true` | 用 `PiiRules::piiRules()` |
| `['/正则/' => '替换']` | 用给定规则，完全覆盖预设 |

两套预设：

- `PiiRules::commonRules()` —— 手机号（大陆 11 位）、邮箱、18 位身份证。与 `RedactionMiddleware::commonRules()` 的返回值逐字节一致，老代码继续可用。
- `PiiRules::piiRules()` —— 在上面基础上加银行卡（16–19 位，允许空格/短横分组）与 15 位老身份证。

几个要点：

- **不改原始 trace**：装饰器 `clone` 一份再擦，调用方手上的 `$trace` 仍是原文，排障信息不损失。
- **只擦字符串字段**：`error` 与 `events[*]['error']`；`provider` / `model` / 状态字段保持原样，指标聚合不受影响。
- **畸形正则不致命**：`PiiRules::redact()` 忽略 `preg_replace` 的 `null`，一条坏规则不会清空文本或抛错。
- **是启发式，不是合规工具**：域内敏感字段（订单号、地址、内部 ID）请自行补规则。

离线演示见 `examples/pii-redaction.php`。

## 二·六、OTLP / OpenTelemetry 导出（v2.6.0）

如果已有 OpenTelemetry Collector / Jaeger / Tempo / Datadog，可以直接把 trace 以标准 **OTLP/HTTP JSON** 导出（零新增依赖，复用内建 HTTP 传输）：

```php
use Relay\Observability\OtlpTraceSink;

$relay->onTrace(new OtlpTraceSink('http://127.0.0.1:4318', [
    'service_name' => 'my-app',
    'headers' => ['Authorization' => 'Bearer <token>'],
]));
// 或配置： 'trace_sinks' => [['type' => 'otlp', 'endpoint' => 'http://127.0.0.1:4318']]
```

每个 `CallTrace` 导出为一个 `relay.<operation>` span，重试/降级/熔断/缓存/超长裁剪变成 span events，token 用量与耗时变成 attributes；发送失败只记 `relay.trace_sink.error` 日志，不影响业务请求。字段映射、超时与边界见 [otlp.md](./otlp.md)。

## 三、成本估算

`CostEstimator` 把归一化的 `Usage` 换算成金额。**价格是数据不是逻辑**：内置表仅作示例，生产务必按厂商定价页替换或用自己的计费系统。

```php
use Relay\Observability\CostEstimator;

$est = new CostEstimator([
    'gpt-4o-mini' => [
        'input' => 0.15, 'output' => 0.60,
        'cached_input' => 0.015, 'protocol' => 'openai',
    ],
]);
$cost = $est->estimate('gpt-4o-mini', $response->usage, 'openai');
// total / input_cost / output_cost / cache_cost / cache_savings ...
```

按模型名精确匹配优先，再取最长前缀（如 `claude` 命中所有 Claude 变体），最后回退到 provider 名。两种计费口径都正确处理：

- **OpenAI 系**：`promptTokens` **已含** cached tokens，先扣除再按输入价计费，缓存命中按 `cached_input`（默认输入价的 1/10）；自动缓存无写入费。
- **Anthropic**：`promptTokens` **不含** cache，读命中按 `cached_input`、写按 `cache_write`（默认输入价的 1.25 倍）单独计。

`reasoning_tokens` 已包含在 completion 里，只上报不重复计费。内置表的价格是 USD/1M tokens 的示例值，仅用于演示换算逻辑。

## 四、指标聚合

`UsageMeter` 本身就是一个 `TraceSink`，按 `provider|model` 累积调用数、失败数、降级/重试/熔断数、token 总量、缓存命中、以及 p50/p95 延迟。默认落在进程内 `ArrayCache`，可换成任意 `CacheStore`（Redis 等）做跨进程共享。

```php
use Relay\Observability\UsageMeter;

// 不传 store 时用进程内 ArrayCache；生产可传 Redis 等 CacheStore 实现。
$meter = new UsageMeter(null, 'relay:metrics');
$ai->relay()->onTrace($meter);

// ... 跑一段流量 ...
$snapshot = $meter->snapshot();
// ['p|gpt-4o-mini' => ['calls'=>.., 'total_tokens'=>.., 'p95_latency_ms'=>.., ...]]
```

共享后端上的 get→改→set 非原子，并发 worker 可能丢几个计数——指标用于观测足够，精确计费请用 `CostEstimator` + 独立账本。

## 五、覆盖与兼容

| 组件 | 入口 | 说明 |
|---|---|---|
| `onTrace` | `Relay::onTrace()` | 终端回调，可传 callable 或 TraceSink |
| `JsonlTraceSink` | TraceSink | 按天分文件的 JSONL |
| `PsrLoggerTraceSink` | TraceSink | PSR-3 结构化日志 |
| `OtlpTraceSink` | TraceSink | OTLP/HTTP JSON 导出到 OpenTelemetry Collector / APM，见 [otlp.md](./otlp.md) |
| `CostEstimator` | `estimate(model, usage, provider?)` | 注入价格表，零依赖 |
| `UsageMeter` | TraceSink + `snapshot()` | 聚合指标，可换 CacheStore |
| `PiiRules` | `commonRules()` / `piiRules()` / `redact()` | 脱敏规则单一来源，出站与落盘共用 |
| `RedactingTraceSink` | TraceSink 装饰器 | 落盘前擦 `error` 与事件 error，不改原始 trace |

全部追加式，现有调用零改动；不注册任何 sink 时，三个入口的行为与 v1.24 完全一致。
