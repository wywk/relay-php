# Agent 断点续跑与延迟审批

> v2.3.0 新增 · 零新增依赖（复用任意 `CacheStore`）
> 相关：[agent.md](./agent.md)（Agent 循环 / 会话持久化）、[reliability.md](./reliability.md)（重试/降级/熔断）

`Session` 解决的是「多轮对话跨请求续聊」，但它只在**整轮结束**时落盘一次；长 Agent 循环遇到 provider 失败、worker 重启或需要人工审批时，整轮进度会丢。从 v2.3.0 起，`AgentRunner` 提供 **CheckpointStore + 可恢复方法** 和 **延迟审批**：每一轮后保存可序列化的运行快照，暂停/失败后从断点继续。

## 1. 检查点是什么

- **`Relay\Agent\CheckpointStore`**：`new CheckpointStore(CacheStore $store, ?int $ttlSeconds = null)`，键为 `relay.agent.run.<runId>`，TTL 每次保存刷新。方法：`load(string $runId): ?AgentRunCheckpoint`、`save()`、`delete()`、`exists()`、`key()`。缺失返回 `null`；**存在但损坏抛 `RelayException`**（不会悄悄当作「没有运行」而让调用方重跑产生副作用）。
- **`Relay\Agent\AgentRunCheckpoint`**：一次运行的状态快照——`messages`（含当前轮 assistant 的 tool_calls 意图）、`completedTurns`（已完成的模型调用数）、`calls` / `results`、`callCounts`（循环检测签名计数）、累计 `usage`、`status`（`running` / `awaiting_approval`）、`pendingCalls`、`pendingRepeated`。`toArray()/fromArray()` 可 JSON 序列化（消息复用 `Message::toStorageArray()`）。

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
// 流式恢复：$agent->resumeRunStreamed('run:user-42:1', [], $onDelta);
```

语义：

- `runResumable($runId, $prompt, $history = [])` 在第一轮模型调用**之前**就保存初始检查点，此后**每完成一轮**（拿到模型响应、如需执行工具则执行并回填工具结果后）更新检查点。同一个 `runId` 已存在检查点时抛 `RelayException`（避免覆盖未完成的运行；用 `resumeRun()` 或换 id）。
- `resumeRun($runId, $approvals = [])` 读取检查点：`status = running` 时直接从 `completedTurns + 1` 轮继续；模型调用若在上次崩溃时尚未完成，则重放该轮（已完成轮次不重放）。检查点不存在抛 `RelayException`。
- **完成**（`answer`）、**护栏停止**（`loop` / `max_turns`，`throw_on_stop` 照旧在抛 `AgentLoopException` 前保存并删除检查点）后**删除检查点**；`answer` 路径与普通 `run()` 一致。
- **与 `Session` 配合**：`runResumable` 开始时照旧从 `session` 读历史；**暂停期间不写 `Session`**（不会把半截轨迹暴露给下一轮普通对话），最终完成时把完整轨迹落到 `Session`。`session` 与 `$history` 仍互斥。
- **可观测性**：`before_turn` 钩子 `fn(int $turn, AgentRunner $runner): void` 在每轮模型请求前触发；`on_turn` 行为不变。恢复后的 `AgentResult::$turns` 是累计模型调用数；`usage` 跨暂停累计。

边界：`runId` 无锁——同一 id 同时只应由一个请求驱动（读改写，后写覆盖先写）；resume 时请使用与启动时相同的 runner 配置（模型、链、工具/executor、`max_turns` 等），检查点只保存执行状态不保存配置。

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
- `defer_approvals` 只对 `runResumable()` / `resumeRun()` 生效；普通 `run()` 设置该选项会抛 `RelayException`（普通路径无法恢复）。审批钩子 `on_approval`（同步）与延迟审批相互独立，延迟模式下不再调用同步钩子。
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

## 相关文档

- [Agent 工具循环](./agent.md) — 工具注册、并行、审批钩子、流式、会话持久化
- [MCP 客户端](./mcp.md) — MCP 工具接入与动态刷新
- [可靠性](./reliability.md) — 重试 / 降级 / 熔断 / 上下文超长自动裁剪
