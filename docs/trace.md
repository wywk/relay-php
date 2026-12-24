# Trace — 请求级调用追踪

> 一次 `chat()` / `stream()` / `chatJson()` 调用，网关背后到底发生了什么？传一个 `CallTrace` 进去，拿回来的就是完整时间线：熔断跳过、每次尝试（成功/失败、耗时、退避）、降级决策、终态与 token 用量。**零依赖、纯追加、不传 trace 时行为逐字节不变。**

## 一、为什么需要请求级 Trace

框架已有两层可观测性，各管一段：

- **日志钩子**（`Psr\Log\LoggerInterface` + `onRetry` / `onFallback`）：面向全进程，散落在日志文件里，难以和"某一次调用"对应。
- **AgentResult->trace**：只覆盖 Agent 工具循环。

缺的是**请求级画像**：这次调用降级链走了哪条路？重试了几次？哪个 provider 最终接住了？token 花在谁身上？排障和监控都需要它。

## 二、最小用法

```php
use Relay\Observability\CallTrace;

$trace = new CallTrace();
$response = $relay->chat(['primary', 'backup'], $request, $trace);

echo $trace->providerUsed;   // 实际接住的 provider（可能是 backup）
echo $trace->totalMs();      // 网关总耗时（毫秒）
echo $trace->failureCount(); // 失败尝试次数
var_dump($trace->fellBack()); // 是否发生了降级
echo json_encode($trace->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
```

`toArray()` 输出可直接 `json_encode` 的快照，适合写进结构化日志或按 request ID 汇聚：

```json
{
  "operation": "chat",
  "chain": ["primary", "backup"],
  "status": "ok",
  "provider_used": "backup",
  "finish_reason": "stop",
  "model": "deepseek-chat",
  "usage": {"prompt_tokens": 3, "completion_tokens": 5, "total_tokens": 8,
            "cached_tokens": 0, "reasoning_tokens": 0},
  "total_ms": 412,
  "fell_back": true,
  "events": [
    {"type": "attempt_failed", "provider": "primary", "attempt": 1,
     "error": "500 Internal Server Error", "delay_ms": 300, "ts": 1765...},
    {"type": "fallback", "from": "primary", "to": "backup", "ts": 1765...},
    {"type": "attempt_ok", "provider": "backup", "attempt": 1,
     "duration_ms": 380, "usage_total_tokens": 8, "ts": 1765...}
  ]
}
```

## 三、AI 门面便捷入口

大多数场景不直接碰 Relay。`AI` 追加了两个入口：

```php
use Relay\AI;

$ai = AI::make([...]);

// 一句话问答 + trace
$result = $ai->askWithTrace('帮我总结这段合同的风险点');
echo $result['answer'];
$trace = $result['trace'];

// 已有 ChatRequest 时
$send = $ai->sendWithTrace($request);
// $send['response'] 是 ChatResponse，$send['trace'] 是 CallTrace
```

## 四、覆盖的入口

| 入口 | trace 参数 | 说明 |
|---|---|---|
| `Relay::chat()` | 第 3 参 `?CallTrace` | 记录 duration_ms 与 usage |
| `Relay::stream()` | 第 3 参 `?CallTrace` | 记录 ttfb_ms（首块延迟）；usage / finishReason 从流内增量捕获 |
| `Relay::chatJson()` | 第 4 参 `?CallTrace` | 与 chat 相同；schema 违规也计入 attempt_failed |
| `AI::askWithTrace()` | — | 返回 `['answer', 'trace']` |
| `AI::sendWithTrace()` | — | 返回 `['response', 'trace']` |
| `Relay::batch()` / 异步 Promise 路径 | 暂不支持 | 并发语义下需要并发安全的收集器，后续版本考虑 |

## 五、事件类型

| type | 含义 | 关键字段 |
|---|---|---|
| `circuit_skip` | provider 熔断打开，整段跳过 | `provider` |
| `attempt_failed` | 一次尝试失败（含重试） | `provider`, `attempt`, `error`, `error_class`, `delay_ms` |
| `attempt_ok` | 一次尝试成功 | `provider`, `attempt`, `duration_ms`（chat）/ `ttfb_ms`（stream），`usage_total_tokens` |
| `fallback` | 整条链降级到下一个 provider | `from`, `to`（最后一个为 null）, `error` |
| `cache_hit` | 响应缓存命中（精确或语义） | `provider`, `model`, `source`（`exact` / `semantic`；语义缓存命中时带 `similarity`） |

终态字段：`status`（`ok` / `failed` / `running`）、`error`（失败时）、`providerUsed`、`finishReason`、`model`、`usage`。

## 六、实用模式

**排障：失败后把 trace 整包落日志**

```php
try {
    $result = $ai->askWithTrace($prompt);
} catch (\Throwable $e) {
    error_log('LLM call failed: '.json_encode($trace->toArray(), JSON_UNESCAPED_UNICODE));
    throw $e;
}
```

注意：全失败抛异常时 trace 依然完整（`status=failed`、失败原因、每个 attempt 都在），可以 catch 后直接序列化。

**监控告警：不干净的调用单独上报**

```php
$result = $ai->askWithTrace($prompt);
if (! $result['trace']->wasClean()) {
    metrics::increment('llm.degraded_call', ['provider' => $result['trace']->providerUsed]);
}
```

`wasClean()` = 成功且零重试、零降级、零熔断跳过。生产上建议对 `! wasClean()` 的调用打点，这是降级链路健康度的直接信号。

**流式 UI：首块延迟单独统计**

`stream()` 的 trace 里 `attempt_ok` 事件带 `ttfb_ms`（time to first byte/chunk），是流式体验最关键的延迟指标；完整总耗时在 `totalMs()`（生成器耗尽后）。

## 七、兼容性说明

- 所有新参数都是**末尾可选参数**，现有调用零改动。
- 不传 trace 时插桩点全部短路，性能损耗可忽略。
- `CallTrace` 是普通 PHP 对象，无依赖，事件是关联数组，`json_encode` 直接可用。
