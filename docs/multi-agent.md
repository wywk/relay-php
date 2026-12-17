# 多 Agent 编排（v2.10.0）

> 相关：[Agent 工具循环](./agent.md)、[断点续跑与延迟审批](./checkpointing.md)、[异步审批队列](./approval-queue.md)、[离线示例](../examples/multi-agent.php)

`SubAgentTool` 解决的是「把一个 AgentRunner 当工具交给另一个 Agent」；v2.10.0 在此基础上补三类编排原语，全部零新增依赖、追加式 API：

| 原语 | 用途 |
| --- | --- |
| `CancellationToken` | 一个令牌在主管/子 Agent/流水线阶段间共享，协作式取消 |
| `AgentPipeline` | **顺序流水线**：研究员 → 写手 → 审校，上一阶段答案按模板/回调传给下一阶段 |
| `AgentTeam` | **主管-工作者**：把多个具名 worker 注册为主管 Agent 的子 Agent 工具，由模型决定委派给谁 |

它们不是 DAG/图执行引擎：没有并行扇出、条件分支语言或可视化编排；需要并行请用 `Relay::batch()` 或你自己在应用层调度，需要长时间挂起用 [ApprovalQueue](./approval-queue.md)。

## 1. `CancellationToken`

```php
use Relay\Agent\CancellationToken;

$token = new CancellationToken();
$agent = $ai->agent(['cancellation' => $token, 'max_turns' => 8]);
// 业务侧（另一个进程/信号处理/工具 handler）:
// $token->cancel('operator stop');
$result = $agent->run('整理这些文件');
if ($result->stopReason === 'cancelled') { /* ... */ }
```

- `cancel(string $reason = '')`：幂等，第一次取消生效；`isCancelled()` / `reason()` / `throwIfCancelled()`（后者抛 `RelayException`，在工具 handler 里调用会被 `ToolRegistry` 转成工具错误回填）。
- **协作式检查点**：`AgentRunner` 在每轮模型调用前、模型返回后执行工具前、`runPendingToolCalls()` 处理每个待执行调用前、串行/并行工具派发前检查令牌；已取消时返回 `stopReason = 'cancelled'`（`throw_on_stop => true` 时抛 `AgentLoopException`，`reason()` 为 `cancelled`），未执行的工具写入 `Tool "x" was not executed: the run was cancelled...` 错误结果，保持消息轨迹完整。
- **无法中断正在进行中的阻塞调用**：provider 的 HTTP 请求或工具 handler 正在执行时不会被打断；handler 可自行检查 `$token->isCancelled()` / 调 `throwIfCancelled()` 提前返回。
- **自动向下传递**：父 run 执行期间通过 `SubAgentTool` 启动的内层 `AgentRunner`（未配置自己的 `cancellation` 时）会继承父令牌；内层取消后外层在工具结果之后同样停止。
- `AgentRunner::withCancellation(?CancellationToken $token)` 返回克隆（共享同一个 `executor`/`Relay`，只替换 token 选项），`AgentRunner::cancellation()` 读取当前生效令牌（自有或继承）。`AgentTeam` / `AgentPipeline` 用这个把令牌接进已有 runner。

## 2. `AgentPipeline`（顺序交接）

```php
use Relay\Agent\AgentPipeline;

$pipeline = new AgentPipeline([
    'researcher' => [
        'runner' => $researcher,
        'input' => '先调研这个主题并给出事实：{{input}}',
    ],
    'writer' => [
        'runner' => $writer,
        'input' => "根据以下要点写一段介绍：\n{{previous}}\n\n保留事实：{{outputs.researcher}}",
    ],
    'reviewer' => ['runner' => $reviewer], // 默认输入 = 上一阶段答案
], [
    'cancellation' => $token,              // 可选：共享取消令牌
    'on_stage' => function (string $name, \Relay\DTO\AgentResult $result, array $outputs): void {},
]);

$result = $pipeline->run('主题', $history); // $history 只传给第一个阶段
```

- **阶段输入**：缺省时第一阶段为 `{{input}}`、后续阶段为 `{{previous}}`；字符串模板支持 `{{input}}`、`{{previous}}`、`{{outputs.<阶段名>}}`；也可传 `fn(string $input, string $previous, array $outputs): string`。
- **`PipelineResult`**（`Relay\DTO\PipelineResult`）：
  - `answer`：最后一个已完成阶段的答案（中途停止时保留此前最后答案或 `''`）
  - `stages`：`阶段名 => AgentResult`（按执行顺序）
  - `usage`：各阶段 `AgentResult::$usage` 累加
  - `stopReason` / `stoppedAt`：某阶段不是 `answer`（`max_turns` / `loop` / `cancelled` / `awaiting_approval`）时停止并标注阶段名；`reachedAnswer()` 判断是否走完
  - `output(string $stage): ?string`、`stageNames(): array`
- **配置与记忆**：每个阶段是独立的 `AgentRunner`，保留各自的工具、system、session、checkpoint 配置；流水线本身不持久化阶段间状态（需要断点请让阶段 runner 使用 `runResumable()`，或自己记录阶段输出）。阶段配置不支持 `input` 以外的转交策略——上下文交接完全通过 `input` 模板/回调控制。
- 阶段被取消后，后续阶段不再运行，`stoppedAt` 指向下一个未执行的阶段名。

## 3. `AgentTeam`（主管-工作者）

```php
use Relay\Agent\AgentTeam;

$team = new AgentTeam($supervisor, [
    'researcher' => $researcher,
    'writer' => ['runner' => $writer, 'description' => '把调研笔记改写成短文'],
], [
    'prefix' => 'delegate_',    // 工具名 = prefix + worker 名（默认 ''）
    'parameter' => 'prompt',    // 子 Agent 工具的参数名（默认 prompt）
    'max_depth' => 3,           // 递归深度护栏（SubAgentTool 默认 3）
    'cancellation' => $token,   // 可选；省略时团队自建并传给主管/所有 worker
]);

$team->register();               // 把 worker 注册到主管（可传另一个 AgentRunner/ToolRegistry）
$result = $team->run('写一份关于 X 的简报');     // 等价于 supervisor->run()
$team->runStreamed('...', [], $onDelta);        // 流式

$team->workerNames();            // ['researcher', 'writer']
$team->tools();                  // worker 名 => Tool
$team->results();                // 已捕获的 worker AgentResult（名 => 结果）
$team->result('researcher');     // 单个 worker 最新结果
$team->cancel('shutdown');       // 取消共享令牌（主管与在途 worker 在下一个检查点停止）
$team->reset();                  // 清空捕获结果
```

- 每个 worker 通过 `SubAgentTool` 暴露为一个工具（参数 `prompt`，返回 worker 最终 `answer`；worker 非 `answer` 停止或异常会转成工具错误回填给主管，不炸主管循环）。
- 工人描述可传 `['runner' => ..., 'description' => '...']`；工具名使用 `prefix + worker 名`，注意与主管已有工具重名时后注册覆盖先注册（与 `ToolRegistry` 一致）。
- **取消传播**：`AgentTeam` 构造时用 `withCancellation()` 克隆主管和所有 worker，取消令牌对三者同时生效；`AgentTeam::workers()` 可拿到克隆后的 worker runner。
- **用量与预算**：worker 的 token 用量不会并入主管的 `AgentResult::$usage`（可用 `results()` 里每个 worker 的 `AgentResult::$usage` 汇总）。多 Agent 共享预算请把同一个 `BudgetGuard`（同一个 `CacheStore` 或共享实例）分别加到各 runner 的 `Relay` 上——`BudgetGuard` 本身按配置的 store/keyPrefix 计数，天然可跨 Agent 共享。
- 限制：同步工具执行意味着主管一轮里调用多个子 Agent 工具仍按 `parallel_tools` 语义调度，但 `SubAgentTool` handler 是同步运行的内层循环；没有跨进程并行 worker 调度器。

## 4. 和审批、断点的组合

- worker 或阶段 runner 可以各自使用 `defer_approvals` + `CheckpointStore`；主管视角它们只是工具调用，暂停会以 `stopReason = awaiting_approval` 冒泡为工具错误或阶段停止（`AgentResult::$pendingToolCalls` 在 `PipelineResult::$stages[<name>]` / `AgentTeam::result(<name>)` 里可查）。需要主管级审批暂停时，给主管本身配 `defer_approvals`。
- 取消与审批超时独立的看语义：`stopReason = 'cancelled'` 是立即终止且删除 checkpoint；`approval timed out` 是把待审批调用当拒绝后继续循环（见 [approval-queue.md](./approval-queue.md)）。

## 相关文档

- [Agent 工具循环](./agent.md) — 单 Agent 循环、审批钩子、流式、会话
- [断点续跑与延迟审批](./checkpointing.md) — `CheckpointStore`、`SubAgentTool`
- [异步审批队列](./approval-queue.md) — 决策存储、超时 fail-closed、后台恢复
- [离线示例](../examples/multi-agent.php) — 流水线、团队委派与取消
