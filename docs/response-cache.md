# 对话级响应缓存（`ResponseCache`）

> v2.2.0 新增 · 零新增依赖（复用任意 `CacheStore`）
> 相关：[guardrails.md](./guardrails.md)（命中跳过 Guard）、[observability.md](./observability.md)（`cache_hit` 事件）

检索缓存（`CachedRetriever`）和语义缓存（`SemanticCachedRetriever`）都只缓存**检索结果**；同一个确定性提问反复进来（客服 FAQ、固定前缀的批处理、回归测试），每次仍会重新调一次模型、重新计费。`ResponseCache` 补的是这一层：**对 `Relay::chat()` 的最终回答做精确匹配缓存**。

## 1. 快速上手

配置方式（`RelayFactory` / Laravel / Symfony 通用）：

```php
$relay = RelayFactory::fromArray([
    'providers' => [...],
    'response_cache' => [
        'store' => 'redis',               // 任意 CacheStoreFactory 规格：redis / laravel / array / psr16 / 实例
        'ttl' => 3600,                    // 秒；null = 不过期；默认 3600
        'prefix' => 'relay.response.',    // 可选：键前缀（多租户可各自加前缀）
        'allow_any_temperature' => false, // 默认 false：只缓存显式 temperature <= 0 的请求
    ],
]);
```

手动构造：

```php
use Relay\Cache\ResponseCache;
use Relay\Relay;

$cache = new ResponseCache(CacheStoreFactory::create('redis'), ['ttl' => 3600]);
$relay = (new Relay(2, 300))
    ->addProvider($provider)
    ->responseCache($cache);

$request = new ChatRequest('deepseek-chat', [Message::user('怎么退货？')], 0.0);
$a = $relay->chat(['deepseek'], $request);   // 第一次：调 provider，写缓存
$b = $relay->chat(['deepseek'], $request);   // 第二次：命中缓存，零 provider 调用、零 token
```

`AI::ask()` / `AI::askWithTrace()` / `AI::send()` 底层都走 `relay->chat()`，因此配置一次即自动受益；`AgentRunner::run()`（非流式）的每一轮模型调用同样命中。

## 2. 键是怎么算的

缓存键是 `prefix + sha256(规范化 JSON)`，输入包含：

- **provider 链**（顺序敏感：`['deepseek', 'qwen']` 与 `['qwen', 'deepseek']` 不同键）
- **经过 Middleware 处理后的请求**：`ChatRequest::toArray()` 的全部内容——model、messages（含 tool_calls / tool 消息 / 多模态内容渲染结果）、temperature、max_tokens、response_format（JSON Schema）、tools、tool_choice、extra 参数

规范化时对关联数组**递归按键排序**（列表顺序保留），所以 `['a'=>1,'b'=>2]` 与 `['b'=>2,'a'=>1]` 得到同一个键；内容、模型、链、参数任何一处不同都会 miss。同一个 store 上的多条链 / 多个 Relay 实例共享缓存（Redis 下即跨进程、跨机器共享）。

## 3. 默认只缓存确定性请求

- `temperature !== null && temperature <= 0` 才可缓存（`0` 即确定性输出）。
- `temperature` **未设置（null）** 表示「用 provider 默认值」，很多模型默认并非 0，所以默认绕过缓存而不是偷偷冻结一次随机采样；`temperature = 0.7` 同样绕过。
- 确需缓存其他温度时显式开 `'allow_any_temperature' => true`（风险自负：同参数会固定返回第一次抽到的答案）。

## 4. 命中时发生什么

- **跳过 Guard 与所有 provider 调用**：`RateLimitGuard` / `BudgetGuard` 的 `beforeCall` / `afterCall` 都不会执行——命中的是缓存，本次零花费、零上游请求，也不消耗令牌桶配额。
- **跳过熔断状态**：即使链上 provider 当前被熔断，缓存命中仍可正常返回。
- **trace / 日志**：传入 `CallTrace` 时会记录 `cache_hit` 事件（`provider` 为当初产出答案的 provider、`model`），最终 `providerUsed = 'cache'`、`usage = null`、`wasCacheHit() === true`、`wasClean() === true`；日志输出 `relay.cache.hit`。
- **返回内容完整保留**：响应里的 `content`、`model`、`provider`、`usage`（原始调用的 token 统计）、`requestId`、`finishReason`、`reasoning`、`toolCalls`（id / name / arguments）都按原样还原；但 trace 的 `usage` 置 `null`，不会重复计入 `UsageMeter` / `CostEstimator`。

```php
use Relay\Observability\CallTrace;

$trace = new CallTrace();
$relay->chat(['deepseek'], $request, $trace);
$trace->wasCacheHit();     // true / false
$trace->wasClean();        // 命中时仍为 true
$trace->providerUsed;      // 命中时为 'cache'
```

## 5. 失败与边界

- **fail-open**：缓存 store 的读 / 写异常会被吞掉并记一条 `relay.cache.error`（`op` 为 `get` / `put`），请求照常走 provider——缓存故障绝不影响主流程。
- **坏条目当作 miss**：store 里被篡改或格式不对的条目解码返回 `null`，随后被正常响应覆盖。
- **`forget()`**：可按 `(chain, request)` 精确删除一条；`CacheStore` 本身也能按 `prefix` 用外部工具清理。
- **共享存储的租户隔离**：键只包含请求内容本身，不包含用户身份。不同租户若会问到完全相同的问题、且答案应按权限区分，请把租户上下文写进 system prompt，或用不同的 `prefix` 区分——否则会互相命中。

### 明确不做的事（本版本）

- **只缓存 `chat()`**：`stream()` 需要逐块回放与工具调用碎片重组、`chatJson()` 带修复与校验状态、`batch()` 走异步链路，均不走响应缓存；`streamResponse()` / `AgentRunner::runStreamed()` 因此也不命中。
- **不做语义相似匹配**：精确匹配键，不做 embedding 相似问法合并（RAG 侧的 `SemanticCachedRetriever` 是独立能力）。
- **不做自动失效**：模型权重、prompt 模板、知识库内容变化不会自动驱逐旧条目——靠 TTL、换 `prefix` 或手动 `forget()`。
- **含 `tool_calls` 的响应也会被缓存**：相同输入（temperature=0）会还原出相同的工具调用意图；如果你的工具带副作用，确认「重复同一调用」可接受，或对这类请求绕过缓存。缓存命中时 `finishReason` 仍为 `'tool_calls'`，Agent 循环会照常继续执行工具。

## 相关文档

- [可靠性](./reliability.md) — 重试 / 降级 / 熔断 / 上下文超长自动裁剪
- [限流与预算护栏](./guardrails.md) — Guard 与缓存命中的关系
- [离线示例](../examples/response-cache.php) — 第一次调用写缓存、第二次命中 zero spend、temperature=0.7 绕过
