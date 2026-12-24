# 对话级响应缓存（`ResponseCache`）

> v2.2.0 新增；v2.8.0 扩展 `chatJson()` / `stream()` 回放与批量失效 · 零新增依赖（复用任意 `CacheStore`）
> 相关：[guardrails.md](./guardrails.md)（命中跳过 Guard）、[observability.md](./observability.md)（`cache_hit` 事件）、[semantic-response-cache.md](./semantic-response-cache.md)（v2.17.0 语义层）

检索缓存（`CachedRetriever`）和语义缓存（`SemanticCachedRetriever`）都只缓存**检索结果**；同一个确定性提问反复进来（客服 FAQ、固定前缀的批处理、回归测试），每次仍会重新调一次模型、重新计费。`ResponseCache` 补的是这一层：**对 `Relay::chat()` 的最终回答做精确匹配缓存**，v2.8.0 起还支持可选开启的 `chatJson()` 结果缓存、`stream()` 增量回放与批量失效。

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
        'chat_json' => false,             // v2.8.0：缓存 chatJson() 结果（默认关闭）
        'stream' => false,                // v2.8.0：缓存并回放 stream()（默认关闭）
        'stream_replay_chunk_size' => 200,// 回放时每个增量块的字符数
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
- **`forget()`**：可按 `(chain, request)` 精确删除 chat 与 chatJson 两个键；批量失效见下一节。
- **共享存储的租户隔离**：键只包含请求内容本身，不包含用户身份。不同租户若会问到完全相同的问题、且答案应按权限区分，请把租户上下文写进 system prompt，或用不同的 `prefix` 区分——否则会互相命中。

## 6. v2.8.0 扩展：chatJson、stream 回放、批量失效

三项能力默认全部关闭，保持 v2.2 以来的行为不变，按需显式开启：

```php
'response_cache' => [
    'store' => 'redis',
    'chat_json' => true,               // chatJson() 命中/写入
    'stream' => true,                  // stream() 命中/写入
    'stream_replay_chunk_size' => 200, // 回放增量块大小（字符）
],
```

### 6.1 `chatJson()` 缓存

- 在 Middleware 与 `withJsonSchema()` 之后、provider 循环之前查缓存；命中直接返回已校验的 `data`，跳过上游与熔断，trace 记 `cache_hit`（`providerUsed = 'cache'`、`usage = null`）。
- 键包含独立的 `kind = chat_json` 维度，与 `chat()` 的键隔离；仍遵守 `temperature <= 0` 策略（`allow_any_temperature` 同样生效）。
- 只在成功解码并通过 Schema 校验后写入：存 `data` + 最终 `ChatResponse` 元信息（含 repair 轮次合并后的 usage）。失败、Schema 不合法、坏条目均不缓存/当 miss。
- store 异常 fail-open，日志记 `relay.cache.error`（`op = get_json` / `put_json`）。

### 6.2 `stream()` 缓存回放

- **与 `chat()` 共用同一个键**：stream 完成后把组装出的完整 `ChatResponse`（content、reasoning、toolCalls、usage、finishReason、provider）写入缓存；之后 `chat()` 也可直接命中，反之 `chat()` 的缓存条目也能被 `stream()` 回放。
- 命中时在进入 provider 循环前生成合成 `StreamDelta` 序列：
  - `reasoning` 单独按 `stream_replay_chunk_size` 切片回放；
  - `content` 按块回放（首块带 `role = assistant`）；
  - `toolCalls` 还原为 `toolCallDeltas`（`index` / `id` / `function.name` / `function.arguments`），`streamResponse()` 端组装结果与原响应一致；
  - 末尾一个终止 delta 带 `finishReason` / `usage` / `provider`。
- **只在流被完整消费时写入**：消费者中途 `break` 或上游异常都不写缓存，避免半截输出被记住。
- trace 在回放结束后记 `cache_hit`（`providerUsed = 'cache'`、`usage = null`）；日志 `relay.cache.hit`（`operation = stream`）。

### 6.3 批量失效（索引方案）

`CacheStore` 没有 scan 能力，因此 `put` / `putJson` 会在 `prefix + '__index'` 维护一个键索引（记录 `kind`、`model`、`chain`）；索引读写是 best-effort 且非原子——极窄并发下可能漏记条目，遗漏条目会按 TTL 自然过期。索引损坏视为空，不阻断请求。

```php
$cache->prefix();                          // 当前键前缀
$cache->forgetAll();                       // 清空当前 prefix 下所有已登记条目，返回删除数
$cache->forgetModel('deepseek-chat');      // 只清某模型的条目，返回删除数
$cache->forgetChain(['deepseek', 'qwen']); // 只清某 provider 链（顺序敏感）
$cache->forget(['deepseek'], $request);    // 同时删除该请求的 chat 与 chat_json 键
```

### 明确不做的事（本版本）

- **`batch()` 仍不走响应缓存**：异步链路没有接入缓存读写；`chat()` / `chatJson()` / `stream()`（开启对应开关后）各自覆盖。
- **`chatJson()` 与 `stream()` 默认关闭**：不显式开启时行为与 v2.2 完全一致（只缓存 `chat()`）；`streamResponse()` / `AI::askStream()` / `AgentRunner::runStreamed()` 只在 `stream => true` 时受益。
- **本类不做语义相似匹配**：精确匹配键，不做 embedding 相似问法合并；需要相似问法复用请用 v2.17.0 的 [SemanticResponseCache](./semantic-response-cache.md) 包在本类外层（先精确、再语义；`chatJson()` 仍只走精确）。RAG 侧的 `SemanticCachedRetriever` 是独立的检索结果缓存。
- **不做自动失效**：模型权重、prompt 模板、知识库内容变化不会自动驱逐旧条目——靠 TTL、换 `prefix` 或手动 `forget()`。
- **含 `tool_calls` 的响应也会被缓存**：相同输入（temperature=0）会还原出相同的工具调用意图；如果你的工具带副作用，确认「重复同一调用」可接受，或对这类请求绕过缓存。缓存命中时 `finishReason` 仍为 `'tool_calls'`，Agent 循环会照常继续执行工具。

## 相关文档

- [可靠性](./reliability.md) — 重试 / 降级 / 熔断 / 上下文超长自动裁剪
- [限流与预算护栏](./guardrails.md) — Guard 与缓存命中的关系
- [离线示例](../examples/response-cache.php) — 第一次调用写缓存、第二次命中 zero spend、temperature=0.7 绕过
- [离线示例（v2.8.0 扩展）](../examples/response-cache-ext.php) — chatJson 缓存、stream 回放、批量失效
- [语义级响应缓存](./semantic-response-cache.md) — `SemanticResponseCache`：embedding 相似问法复用、scope 隔离、阈值/TTL/统计/fail-open
- [离线示例（语义缓存）](../examples/semantic-response-cache.php) — 精确命中 / 语义命中 / scope 隔离 / 阈值未命中
