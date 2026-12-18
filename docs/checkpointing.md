# Agent 断点续跑与延迟审批

> v2.3.0 新增，v2.4.0 加固（工具调用级进度、运行租约、压缩与待审批索引） · 零新增依赖（复用任意 `CacheStore`）
> 相关：[agent.md](./agent.md)（Agent 循环 / 会话持久化）、[reliability.md](./reliability.md)（重试/降级/熔断）

`Session` 解决的是「多轮对话跨请求续聊」，但它只在**整轮结束**时落盘一次；长 Agent 循环遇到 provider 失败、worker 重启或需要人工审批时，整轮进度会丢。从 v2.3.0 起，`AgentRunner` 提供 **CheckpointStore + 可恢复方法** 和 **延迟审批**：每一轮后保存可序列化的运行快照，暂停/失败后从断点继续。v2.4.0 起检查点细化到**每个工具调用**，并补上运行租约（防并发写）、待审批运行索引与可选 gzip 压缩。

## 1. 检查点是什么

- **`Relay\Agent\CheckpointStore`**：`new CheckpointStore(CacheStore $store, ?int $ttlSeconds = null, array $options = [])`，权威键为 `relay.agent.run.<runId>`，TTL 每次保存刷新；运行租约键 `relay.agent.run.<runId>.lock`，待审批索引键 `relay.agent.pending`。方法：
  - 基本：`load(string $runId): ?AgentRunCheckpoint`、`save($runId, $checkpoint, ?string $token = null)`、`delete($runId, ?string $token = null)`、`exists()`、`key()`。缺失返回 `null`；**存在但损坏抛 `RelayException`**（不会悄悄当作「没有运行」而让调用方重跑产生副作用）。
  - 租约：`acquire($runId, ?string $owner = null): string`、`refresh($runId, $token)`、`release($runId, $token)`、`lockingEnabled()`、`lockKey()`。
  - 待审批索引：`pending()`、`purgePending()`。
  - 统计：`stats($runId)`、`size($runId)`。
  - 构造选项：`compress`（bool，默认 false，gzip 压缩载荷）、`lock_ttl`（int 秒，默认 90；`0` 关闭运行租约）。
- **`Relay\Agent\AgentRunCheckpoint`**：一次运行的状态快照——`messages`（含当前轮 assistant 的 tool_calls 意图）、`completedTurns`（已完成的模型调用数）、`calls` / `results`、`callCounts`（循环检测签名计数）、累计 `usage`、`status`（`running` / `awaiting_approval`）、`pendingCalls`、`pendingOutputs`（与 `pendingCalls` 对齐的已压缩工具输出，`null` 表示尚未产出）、`pendingRepeated`。`toArray()/fromArray()` 可 JSON 序列化（消息复用 `Message::toStorageArray()`）；`schema_version` 现为 2，仍可读取 v1（缺 `pending_outputs` 时槽位补 `null`）。

## 2. 断点续跑

```php
use Relay\Agent\CheckpointStore;
use Relay\Retrieval\CacheStoreFactory;

$store = new CheckpointStore(CacheStoreFactory::create('redis'), 3600);

$agent = $ai->agent([
    'checkpoints' => $store,          // 必须；runResumable/resumeRun 依赖它
]);

$result = $agent->runResumable('run:user-42:1', '帮我整理这份数据的结论');

// 若中途 provider 抛异常 / worker 崩溃，checkpoint 仍停在上一轮完成处：
$result = $agent->resumeRun('run:user-42:1');     // 从断点继续，不重跑已完成轮次
// 流式：$agent->runResumableStreamed('run:user-42:1', '问题', [], $onDelta);（v2.16.0）
// 流式恢复：$agent->resumeRunStreamed('run:user-42:1', [], $onDelta);
```

语义：

- `runResumable($runId, $prompt, $history = [])` 在第一轮模型调用**之前**就保存初始检查点，此后**每完成一轮**更新检查点；从 v2.4.0 起，模型响应带工具调用时会先把「本轮待执行的工具调用」与 `pendingOutputs`（全 `null`）落盘，**每个工具产出结果后立即再保存一次**（含压缩后的结果）。同一个 `runId` 已存在检查点时抛 `RelayException`（避免覆盖未完成的运行；用 `resumeRun()` 或换 id）。
- `resumeRun($runId, $approvals = [])` 读取检查点：
  - `status = running` 且 `pendingCalls` 为空：直接从 `completedTurns + 1` 轮继续；模型调用若在上次崩溃时尚未完成，则重放该轮（已完成轮次不重放）。
  - `status = running` 且 `pendingCalls` 非空：上一轮工具执行到一半中断——只执行 `pendingOutputs` 中仍为 `null` 的工具，已完成的工具**不再重跑**（副作用只发生一次），全部结果按模型调用原序回填后继续下一轮，且**不会重新请求该轮模型**；这一路径不再询问审批（这些调用此前已获批或已被拒）。
  - `status = awaiting_approval`：见第 3 节。检查点不存在抛 `RelayException`。
- **完成**（`answer`）、**护栏停止**（`loop` / `max_turns`，`throw_on_stop` 照旧在抛 `AgentLoopException` 前保存并删除检查点）后**删除检查点**；`answer` 路径与普通 `run()` 一致。
- **与 `Session` 配合**：`runResumable` 开始时照旧从 `session` 读历史；**暂停期间不写 `Session`**（不会把半截轨迹暴露给下一轮普通对话），最终完成时把完整轨迹落到 `Session`。`session` 与 `$history` 仍互斥。
- **可观测性**：`before_turn` 钩子 `fn(int $turn, AgentRunner $runner): void` 在每轮模型请求前触发；`on_turn` 行为不变。恢复后的 `AgentResult::$turns` 是累计模型调用数；`usage` 跨暂停累计。
- **运行租约**：`runResumable()` / `resumeRun()` / `resumeRunStreamed()` 自动 `acquire($runId)`，`save()` / `delete()` 时校验并续期租约，结束时（含异常）`finally` 释放；第二个 worker 在租约未过期时启动/恢复同一 `runId` 会直接收到 `RelayException`，不会覆盖写。详见第 5 节。

边界：resume 时请使用与启动时相同的 runner 配置（模型、链、工具/executor、`max_turns` 等），检查点只保存执行状态不保存配置；`CacheStore` 无原子 CAS，租约是**尽力而为**的互斥（见第 5 节）。

## 3. 延迟审批（人工在环）

`'defer_approvals' => true` 时，模型请求工具后 Runner **不执行任何工具**，而是落盘 `awaiting_approval` 检查点并返回：

```php
$paused = $agent->runResumable('run:order-1', '帮用户退款并删除订单');

if ($paused->awaitingApproval()) {               // stopReason === 'awaiting_approval'
    foreach ($paused->pendingToolCalls as $call) {
        // 展示给人工审批：$call->id / $call->name / $call->argumentsArray()
    }
    // 审批后继续：true / '' / null = 允许；false 或非空字符串 = 拒绝（字符串作为原因）
    $done = $agent->resumeRun('run:order-1', [
        'call_1' => true,
        'call_2' => '删除操作风险太高，需人工复核',
    ]);
}
```

规则：

- `AgentResult` 新增 `pendingToolCalls`（`list<ToolCall>`，默认 `[]`，构造尾参追加，向后兼容）与 `awaitingApproval()`；`stopReason` 新增 `'awaiting_approval'`。
- 决策 **按 tool call id** 传；**没给决策的调用一律拒绝**（`no decision supplied`），不会默默放行。
- 被批准的工具在 `resumeRun` 时执行（仍走串行/并行、`max_result_chars` / `result_compressor`），结果按原始顺序回填；被拒绝的输出是 `{"error":"Tool \"x\" was rejected by the approval policy[: 原因]."}`，模型可据此改口或收尾。
- **`max_turns` 与循环检测跨暂停累计**：暂停的那一轮计入 `turns`；恢复后剩余轮数不足则 `max_turns` 停止；重复签名计数在暂停前已计入，恢复时若已触发重复阈值，执行完本轮工具后以 `stopReason = 'loop'` 结束。
- **审批恢复中途崩溃**：`resumeRun($runId, $approvals)` 执行获批工具时同样按工具落进度——第一个工具产出后检查点即转为 `running`、待审批索引移除该 run，之后若崩溃，再次 `resumeRun()`（无需再传 `$approvals`）只补跑剩余未产出结果的工具，已获批的已完成工具不重复执行。若恢复后在**第一个**工具产出前就失败/崩溃，检查点仍是 `awaiting_approval`，需重新提交审批决策（这避免在未落盘任何结果前丢失拒绝决策）。
- `defer_approvals` 只对 `runResumable()` / `runResumableStreamed()` / `resumeRun()` / `resumeRunStreamed()` 生效；普通 `run()` / `runStreamed()` 设置该选项会抛 `RelayException`（普通路径无法恢复）。审批钩子 `on_approval`（同步）与延迟审批相互独立，延迟模式下不再调用同步钩子。
- **选择性延迟审批（v2.16.0）**：默认（不传过滤器）`defer_approvals` 会暂停一轮里的所有工具；配 `'approval_required' => callable(Tool $tool, array $args): bool` 后，**只有返回 true 的调用暂停等人工审批**，同一轮里返回 false 的只读工具（如知识库检索、订单查询）立即执行。
  ```php
  $agent = $ai->agent([
      'checkpoints'      => $store,
      'defer_approvals'  => true,
      'approval_required' => fn(Tool $tool, array $args): bool => $tool->name === 'refund_order',
  ]);
  ```
  - 暂停时 `AgentResult::$pendingToolCalls` 与 `ApprovalQueue::pending()` 只列出真正待审批的调用（已自动执行的调用输出已写入检查点 `pendingOutputs`，不再出现）。
  - 恢复后仍按模型原始调用顺序回填全部工具结果（自动执行 + 审批结果）；自动执行的工具不会重复执行。
  - 过滤器抛异常按**安全拒绝**处理（该调用视为需要审批），并触发 `on_approval_error`；损坏的过滤器不会静默放行。
  - 若一轮里所有工具都不需要审批，则不暂停、直接走正常执行并继续下一轮。
- **流式 + 延迟审批**：`runResumableStreamed($runId, $prompt, $history = [], $onDelta = null)`（v2.16.0）与 `runResumable()` 行为一致，只是每轮模型文本通过 `Relay::streamResponse()` 实时回调 `$onDelta(fn(StreamDelta $delta, int $turn): void)`；遇需审批工具时照常暂停返回 `awaiting_approval`，审批后用 `resumeRunStreamed()` 边生成边推送。适合 SSE 接口（参见 [AI 客服端到端教程](./tutorial-ai-service.md)）。
- 离线示例：[`examples/approval-flow.php`](../examples/approval-flow.php)。

## 4. 子 Agent 作为工具

`Relay\Agent\SubAgentTool` 把内层 `AgentRunner` 包成一个 `Tool`（默认参数 `prompt`），注册给外层 Agent 即可实现 handoff / 分工，无需另建编排引擎：

```php
$researcher = $ai->agent(['system' => '你是严谨的调研员。', 'max_turns' => 4]);

$planner = $ai->agent(['max_turns' => 8]);
(new SubAgentTool($researcher, 'research', '调研一个问题并返回事实结论', [
    'max_depth' => 3,                             // 默认 3，防 runner 互相注册导致无限递归
    'on_result' => fn(AgentResult $r) => /* 观察内层 usage */ null,
]))->register($planner);
```

- handler 返回内层最终 `answer` 字符串；内层非 `answer` 停止（`max_turns` / `loop`）或抛错 → 抛异常，经 `ToolRegistry` 转成工具错误 JSON 回填外层模型，外层循环不中断。
- 内层调用有独立的 Relay 重试/降级/熔断/守卫/成本记账，不会自动合并进外层 `AgentResult::$usage`（用 `on_result` 观察）。
- 离线示例：[`examples/subagent.php`](../examples/subagent.php)。

## 5. 检查点存储加固（v2.4.0）

### 5.1 工具调用级进度

- **串行**：每个工具返回后立即压缩并写入 `pendingOutputs[i]`，再保存检查点。
- **并行**（`ToolRegistry` / 任意 `AsyncToolExecutor`）：每个 promise settle 时回调同样立即保存；配置 `max_tool_concurrency` 时分块顺序执行，块间天然有保存点。并行批次里单个工具抛错仍按原语义转成错误结果，不会中断其他工具；但若回调本身抛错（例如租约已丢失），会在批次结算后向上抛出而不是被当成工具错误吞掉。
- **审批钩子 `/ 拒绝`**：被 `on_approval` 拒绝的调用直接写入错误输出并保存，不需要再次询问。非延迟模式下从 `running` 检查点恢复时，对尚无输出的 pending 调用会重新经过 `on_approval` 钩子——崩溃前未来得及审核的调用不会绕过审批；延迟模式下 `running` 剩余的调用此前已由人工决策批准，不再调用同步钩子。
- **pendingOutputs 与消息**：工具结果在整轮工具全部完成后才统一追加到 `messages` / `calls` / `results`，所以 `messages` 中不会出现「一半工具结果」的中间态；检查点用 `pendingCalls` + `pendingOutputs` 表达中间进度，恢复完成后再一次性落成正常轨迹。

### 5.2 待审批运行索引

`CheckpointStore` 在 `relay.agent.pending` 维护 `runId => 暂停时间戳` 索引：

```php
foreach ($store->pending() as $entry) {
    // ['run_id' => 'run:order-1', 'since' => 1765..., 'completed_turns' => 1,
    //  'pending_calls' => list<ToolCall>]
}
$removed = $store->purgePending(); // 清理已过期/不再是 awaiting_approval 的索引项
```

- 保存 `awaiting_approval` 检查点时自动登记；转为 `running` 或删除检查点时自动移除。
- `pending()` 会懒清理：检查点已不存在或状态已不是 `awaiting_approval` 的索引项在读列表时被剔除；损坏的检查点保留在索引中供人工排查（不静默丢弃，也不在列表中返回）。
- `purgePending()` 返回本次清理的条目数，适合定时任务调用。

### 5.3 压缩与统计

```php
$store = new CheckpointStore($cache, 3600, ['compress' => true]);

$stats = $store->stats('run:1');
// ['run_id' => ..., 'status' => 'running', 'completed_turns' => 1,
//  'messages' => 3, 'calls' => 0, 'bytes' => 564, 'compressed' => true]
$bytes = $store->size('run:1'); // stats()['bytes']，缺失返回 null
```

- `compress => true` 时载荷序列化为 JSON 后 gzip + base64 存入 `['__relay_checkpoint_gz' => ...]`；加载自动识别明文与压缩两种格式，可共存；zlib 不可用或 gzip 失败时静默退回明文。
- `stats()` / `size()` 用于观察长会话检查点体积；检查点不存在返回 `null`，损坏检查点仍抛 `RelayException`。

### 5.4 运行租约（并发写保护）

```php
$store = new CheckpointStore($cache, 3600, ['lock_ttl' => 90]); // 0 = 关闭租约
// runResumable / resumeRun / resumeRunStreamed 自动 acquire → save 时续期 → finally release
```

- `acquire($runId, $owner)` 写入 `relay.agent.run.<runId>.lock`（`token` / `owner` / `expires_at`）；未过期租约存在时再次 `acquire` 抛 `RelayException`（`already being driven by another worker`）。
- `save($runId, $checkpoint, $token)` / `delete($runId, $token)` 传入 token 时先校验并续期；token 不再匹配（租约过期被他人接管）时抛 `RelayException` 且**不写入**，避免覆盖新 worker 的进度。租约在长时间运行中随每次保存（含每个工具完成后的保存）自动续期。
- `release($runId, $token)` 只删除属于自己的租约，可重复调用；`runResumable` / `resumeRun` 用 `try/finally` 保证异常路径也会释放。
- 手动 API `save($runId, $checkpoint)`（不传 token）保持 v2.3.0 行为，不做租约校验，方便后台/脚本直接检查点操作。
- **限制**：`CacheStore` 接口没有原子的 compare-and-set / SETNX，租约是尽力而为的互斥；在无原子原语的存储上极窄的并发窗口仍可能被两个进程同时通过 `acquire`。若需要强互斥，请使用后端自身的原子锁（如 Redis `SET NX PX`）并实现自己的 `CacheStore` 或在业务侧加锁。

### 5.5 离线示例

[`examples/checkpoint-hardening.php`](../examples/checkpoint-hardening.php)：模拟工具执行到一半崩溃 → 检查点显示 `pendingOutputs` 只完成第一个工具 → 并发 worker 被租约拒绝 → 恢复后只补跑第二个工具、首个工具不重复执行，完成后租约与检查点均被清理。

## 相关文档

- [Agent 工具循环](./agent.md) — 工具注册、并行、审批钩子、流式、会话持久化
- [MCP 客户端](./mcp.md) — MCP 工具接入与动态刷新
- [异步审批队列](./approval-queue.md) — `ApprovalQueue`、`approval_timeout` 过期 fail-closed、决策存储与后台恢复（v2.10.0）
- [多 Agent 编排](./multi-agent.md) — `CancellationToken`、`AgentPipeline`、`AgentTeam`（v2.10.0）
- [可靠性](./reliability.md) — 重试 / 降级 / 熔断 / 上下文超长自动裁剪
