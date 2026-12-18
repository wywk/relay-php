# 异步审批队列（`ApprovalQueue`，v2.10.0）

> 相关：[断点续跑与延迟审批](./checkpointing.md)、[Agent 工具循环](./agent.md)、[离线示例](../examples/approval-queue.php)

`defer_approvals` + `CheckpointStore` 已经能让一次运行在工具执行前暂停；但把「谁该批准、什么时候过期、后台怎么扫」交给业务代码自己拼，很容易遗漏。`ApprovalQueue` 把这层补齐：**独立的决策存储 + 审批超时（fail-closed）+ 待审批列表/批量恢复/过期清扫**。

## 1. 工作流

```
① worker A: runner->runResumable($runId, $prompt)  (defer_approvals + approval_timeout)
                     │ 模型请求危险工具
                     ▼
              checkpoint 状态 = awaiting_approval
              pending_calls / pending_outputs / pending_deadline 落盘
              on_awaiting_approval($runId, $result) 钩子（可发通知/webhook）
                     │
② 审批方（UI / API / 另一个进程）:
     queue->pending()                 列出待审批运行、截止时间、已提交决策
     queue->approve/reject/decide()   写入决策（独立键，不碰 checkpoint）
                     │
③ worker B（定时任务 / 队列消费者）:
     queue->expireOverdue($runner)    截止已过的运行：忽略一切决策、全部拒绝、继续循环
     queue->resumeAll($runner)        用已存决策恢复其余待审批运行（单 run 失败互不影响）
                     │
                     ▼
              运行完成 → checkpoint 与决策都被清理
```

## 2. 审批超时：`approval_timeout`

```php
$runner = new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, [
    'checkpoints' => $checkpoints,
    'defer_approvals' => true,
    'approval_timeout' => 300,          // 秒（float 也支持）；null/省略 = 不过期
    'clock' => $clock,                  // 可选：返回 Unix 秒的可调用时钟（测试用）
    'on_awaiting_approval' => function (string $runId, \Relay\DTO\AgentResult $result): void {
        // 发通知 / 入审批队列；钩子抛异常会被忽略，不影响暂停状态落盘
    },
]);
```

- 暂停时 `AgentRunCheckpoint::$pendingDeadline` 记为 `now + approval_timeout`（序列化在 `pending_deadline`，缺失时按 `null` 读取，兼容旧检查点）。
- **过期 fail-closed**：`resumeRun()` 时若 `pendingDeadline` 已过，**忽略所有传入/已存的批准决策**，把每个待审批调用按拒绝处理，原因 `approval timed out`（工具结果为 `{"error":"Tool \"x\" was rejected by the approval policy: approval timed out."}`），随后正常继续循环（模型可能给出新回答或再次请求工具并产生新的截止时间）。
- 未过期时决策语义与既有 `resumeRun()` 一致：`true` / `''` / `null` 允许；`false` 拒绝；非空字符串拒绝并把该字符串写成原因；缺失决策默认拒绝。
- 恢复时清空 `pendingDeadline`；`applyPendingResults()` 也会清空。
- `AgentRunCheckpoint::isApprovalExpired(?float $now = null)` 可单独判断。

## 3. `ApprovalQueue` API

```php
use Relay\Agent\ApprovalQueue;

$queue = new ApprovalQueue($checkpoints, ['clock' => $clock]); // clock 可选
```

| 方法 | 说明 |
| --- | --- |
| `pending(): list<array>` | 待审批运行（最旧优先）：`run_id`、`since`、`deadline`、`expired`、`completed_turns`、`pending_calls`（`ToolCall[]`，只含尚未产出结果的调用；v2.16.0 起选择性延迟审批中已自动执行的只读工具不再出现）、`decisions`（已存决策）。惰性清理过期/不再等待的索引项 |
| `get(string $runId): ?array` | 单个待审批运行的详情；不在等待返回 `null` |
| `decide($runId, $callId, $decision): void` | 记录一个决策（`bool` 或字符串；其它类型抛 `RelayException`）；`$runId` 必须正在等待审批且 `$callId` 存在 |
| `approve($runId, $callId)` / `reject($runId, $callId, $reason = '')` | 快捷方法；`reason === ''` 时存 `false` |
| `decideMany($runId, array $decisions): void` | 批量写入；先整体校验再保存 |
| `decisions($runId): array` | 读取已存决策（`callId => bool|string`） |
| `clear($runId): void` | 清除某运行的已存决策 |
| `resume(AgentRunner $runner, $runId, array $overrides = []): AgentResult` | 用「已存决策 + 显式 overrides（优先）」调用 `resumeRun()`；**成功后**清理决策（含再次暂停的情况） |
| `resumeAll(AgentRunner $runner, array $overrides = []): array` | 恢复所有待审批运行，逐 run 隔离异常；返回 `runId => ['run_id','result','error']` |
| `expireOverdue(AgentRunner $runner): array` | 只处理已过期运行：清掉其过期决策，全部拒绝并继续；返回同 `resumeAll` |
| `purge(): int` | 清理 checkpoint 已消失/不再等待的 pending 索引项 |

**决策存储**：保存在 `CheckpointStore` 的独立键 `relay.agent.run.<runId>.decisions`（方法 `loadDecisions()` / `saveDecisions()` / `clearDecisions()` / `decisionsKey()`），与 checkpoint 本体分离——审批方的写入不会与 runner 的 `save()` 竞争覆盖。checkpoint `delete()`（运行完成或被清理）时同步删除决策；恢复成功（`ApprovalQueue::resume()`）时清空，恢复失败则保留以便重试。

## 4. 后台 worker 用法

```php
// cron / queue worker：每分钟扫一次
foreach ($queue->expireOverdue($runner) as $runId => $entry) {
    if ($entry['error'] !== null) {
        log_error($runId, $entry['error']);
    } else {
        notify_completed($runId, $entry['result']);
    }
}
foreach ($queue->resumeAll($runner) as $runId => $entry) {
    // 有已提交决策的 run 会被处理；没有决策的 run 会按既有语义全部拒绝
}
```

> 注意：`resumeAll()` 会处理**所有**待审批运行——完全没有决策的 run 也会被恢复并全部拒绝（这是 `resumeRun()` 既有的默认拒绝语义）。如果希望只恢复「已有决策」的 run，可先用 `pending()` 过滤 `decisions !== []` 再逐个 `resume()`。

## 5. 边界与注意

- **同一 run 仍需单写者**：`resume()` 走 `resumeRun()` 的租约保护；不要用不同 runner 配置恢复同一 run（检查点只存执行状态，不存模型/链/工具配置）。
- **权限与审计**：`ApprovalQueue` 不做认证/授权——谁能批准由你的 API 层决定；决策里不记录审批人（需要的话由业务层在 `decide()` 外记录）。
- **时钟**：默认 `microtime(true)`；生产不传 `clock` 即可，测试可注入确定性时钟。
- **`ApprovalQueue` 不自动驱动新运行**：`runResumable()` 仍由你的请求/worker 发起；队列只管理暂停之后的部分。

## 相关文档

- [断点续跑与延迟审批](./checkpointing.md) — `CheckpointStore`、`runResumable()` / `resumeRun()`、`defer_approvals`、检查点加固
- [多 Agent 编排](./multi-agent.md) — `CancellationToken`、`AgentPipeline`、`AgentTeam`
- [离线示例](../examples/approval-queue.php) — 两个暂停运行：一个超时被拒绝、一个审批后恢复
