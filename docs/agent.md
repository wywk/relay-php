# Agent：工具调用循环

> v1.12.0 新增。Relay 的底层网关只传输工具调用意图、**从不执行工具**；
> `AgentRunner` 把"模型请求工具 → 框架执行 → 结果回填 → 再次调用"的循环自动化，
> 并配好最大轮数与循环检测两道护栏。完全离线示例见 [`examples/agent.php`](../examples/agent.php)。

## 为什么需要它

只用 `Relay::chat()` 做 function calling 时，你要手写两轮（甚至多轮）请求：
第一轮拿到 `toolCalls`，自己执行、拼 `assistantWithToolCalls` + `toolResult` 消息，
再发第二轮——多工具、多轮时样板代码很快失控。之前 `examples/tools.php` 演示的就是这个手动过程。

`AgentRunner` 把这段循环收进框架，同时保留 Relay 的全部可靠性能力：
每一轮都是一次普通的 `Relay::chat()`，所以重试、降级、熔断、中间件、钩子照常生效。

```
   user prompt
       |
       v
  +-> Relay.chat  -- 无 tool_calls --> 最终答案（返回 AgentResult）
  |        |
  |   tool_calls
  |        v
  +-- 执行工具 + 回填 tool result 消息
       (循环检测 / 轮数上限守住出口)
```

## 3 行跑通

```php
use Relay\AI;
use Relay\DTO\Tool;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
$agent = $ai->agent(['max_turns' => 8]);        // 绑定当前 relay 链与模型
$agent->register(
    new Tool('get_weather', '查询天气', ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]]),
    fn(array $args): string => "{$args['city']} 晴 28°C"
);

$result = $agent->run('北京天气怎么样？');
echo $result->answer;                            // 模型拿到工具结果后的最终回答
```

## 工具注册：ToolRegistry

`AgentRunner` 默认内含一个 `ToolRegistry`，`register(Tool, callable)` 把**工具定义**和**执行函数**绑在一起：

- 工具定义是标准 `Relay\DTO\Tool`（OpenAI / Anthropic 两种 wire 格式都由 DTO 处理）
- handler 收到解码后的参数数组，返回字符串（或任意可 JSON 编码的值，会自动转成 JSON 字符串）
- 同名重复注册会覆盖，适合动态更新工具
- handler 抛异常**不会中断循环**：异常被转成 `{"error":"..."}` 回填给模型，模型可改用其他工具或给出解释
- 模型调用了未注册的工具同样回填错误，而不是抛异常

也可以实现 `Relay\Contracts\ToolExecutor` 自己接管分发（如从容器动态解析工具），
传给构造器第二个位置：

```php
use Relay\Agent\AgentRunner;
use Relay\Contracts\ToolExecutor;

final class ContainerExecutor implements ToolExecutor
{
    public function execute(string $name, array $arguments): string
    {
        return (string) app()->make($name)->handle($arguments);
    }
}

$runner = new AgentRunner($ai->relay(), $ai->chainNames(), $ai->model(), new ContainerExecutor());
```

## 并行执行（v1.14.0）

模型经常在**一轮里返回多个 tool_call**（例如"查天气 + 查时间 + 查股价"）。
默认情况下 `AgentRunner` 会把这一轮的工具调用**并发发起**，而不是逐个等待：

```php
$agent = $ai->agent([
    'parallel_tools'       => true,  // 默认
    'max_tool_concurrency' => 4,     // 0 = 不限；这里最多同时 4 个
]);
```

**关键前提：PHP 没有 Fiber，同步 handler 无论怎么包 Promise 都不会真的并行。**
要获得真正的并发，handler 本身必须是非阻塞的——返回 `GuzzleHttp\Promise\PromiseInterface`，
内部用异步 I/O（如 Guzzle 的 `getAsync()` / 基于事件循环的客户端）：

```php
use GuzzleHttp\Promise\PromiseInterface;

$agent->register($weather, static function (array $args): PromiseInterface {
    return $http->getAsync('/weather?city='.$args['city'])
        ->then(static function ($response): string {
            return (string) $response->getBody();
        });
});
```

- 返回普通值的 handler 也会被包装成已完成的 Promise，照常工作——只是仍然顺序执行。**这不是 bug，是 PHP 的语言限制**。
- `ToolRegistry` 同时实现了 `ToolExecutor` 与新的 `Relay\Contracts\AsyncToolExecutor` 契约；
  自定义 executor 只需实现 `AsyncToolExecutor::executeAsync()` 即可参与并发。
- 只实现了同步 `ToolExecutor` 的自定义 executor 会自动退回串行，零改动兼容。
- **结果按原始 tool_call 顺序回填**，与完成先后无关；`tool_result` 的 id 和 `AgentResult::$toolResults` 始终对齐调用顺序。
- **单个工具失败不拖垮整批**：Promise 被 reject 或 handler 抛错都会转成 `{"error":"..."}` 回填，循环继续，与串行模式的错误语义一致。
- `parallel_tools => false` 可强制串行（排查问题或工具间有依赖时）。
- 自定义 executor 实现 `AsyncToolExecutor` 时，`executeAsync()` 抛出的同步异常同样被转成错误结果，不会中断批次。

## 流式输出

`run()` 要等整轮循环跑完才返回，工具轮次一多，用户就只能盯着空白。`runStreamed()` 把每轮的文本增量实时推出来，返回的 `AgentResult` 与 `run()` 完全一致：

```php
use Relay\DTO\StreamDelta;

$result = $runner->runStreamed('帮我查北京天气', [], function (StreamDelta $delta, int $turn): void {
    if ($delta->content !== null) {
        echo $delta->content;      // 第 $turn 轮的实时文本
    }
});

echo $result->answer;              // 与非流式完全相同
```

要点：

- **工具不会边流边执行**：参数 JSON 到齐才能调用，所以工具执行仍发生在轮次之间。这是协议限制，不是实现取舍。
- 审批钩子、结果压缩、并行执行、loop 检测、`max_turns` 全部照旧生效——两条入口共用同一个内部循环，只是取响应那一步不同。
- 不需要观察增量就传 `null`。
- 每轮都走 `Relay::streamResponse()`，重试、降级、熔断语义与非流式一致。
- 回调里抛异常会中断本次运行并向上传播，与 `on_turn` 一致。

## 护栏与停止原因

| 配置键 | 默认值 | 作用 |
| --- | --- | --- |
| `max_turns` | `10` | 模型调用次数硬上限 |
| `max_repeats` | `3` | 同一工具调用（名字 + 规范化参数）重复达到该次数即判定死循环 |
| `throw_on_stop` | `false` | 为 `true` 时护栏触发抛 `AgentLoopException`（携带部分结果），否则返回 `AgentResult` |
| `system` | — | 自动作为 system 消息插到历史最前 |
| `temperature` | — | 每轮请求的 temperature |
| `on_turn` | — | `fn(int $turn, ChatResponse $response)`，每轮回调，适合打日志/统计 token |
| `parallel_tools` | `true` | 同一轮多个工具调用是否并发执行（需 executor 支持，见下） |
| `max_tool_concurrency` | `0` | 同时发起的工具数上限；`0` 表示不限制 |
| `max_result_chars` | `0` | 工具结果回填前的字符预算；`0` 不裁剪。超出时结构化结果按字段截断并标记 |
| `result_compressor` | — | `fn(string $toolName, string $output): string`，自定义压缩，优先于 `max_result_chars` |
| `on_approval` | — | `fn(Tool $tool, array $args): bool\|string\|null`，执行前审批；返回 `false` 或非空字符串则拒绝（见下节） |
| `approval_required` | — | `fn(Tool $tool, array $args): bool`（v2.16.0），配合 `defer_approvals` 只让返回 true 的工具暂停审批，其余同轮直接执行；过滤器抛错按需要审批处理 |
| `on_approval_error` | — | `fn(string $toolName, \Throwable $e)`，审批钩子抛异常时回调（默认安全拒绝） |

`AgentResult` 字段：

| 字段 | 说明 |
| --- | --- |
| `answer` | 最终回答；被护栏停止时为空字符串 |
| `stopReason` | `'answer'` / `'loop'` / `'max_turns'` |
| `turns` | 实际模型调用轮数 |
| `toolCalls` / `toolResults` | 所有工具调用与结果，位置一一对应 |
| `messages` | 完整对话轨迹（含工具消息与最终回答），可直接续接下一轮 |
| `usage` | 跨轮累加的 `prompt_tokens` / `completion_tokens` / `total_tokens` |

**循环检测**用规范化签名：工具名 + 递归排序后的参数 JSON 取 SHA-1。
所以 `{"a":1,"b":2}` 与 `{"b":2,"a":1}` 算同一次调用，不会因为参数键顺序不同而漏判。
模型参数完全相同的反复调用（典型的"卡住"表现）在第 `max_repeats` 次被拦下。

护栏触发时若想拿到已收集的过程：

```php
use Relay\Exceptions\AgentLoopException;

$agent = $ai->agent(['throw_on_stop' => true]);   // 在构造时开启
try {
    $result = $agent->run('...');
} catch (AgentLoopException $e) {
    echo $e->reason();                  // loop | max_turns
    $partial = $e->result();            // 部分 AgentResult
    echo count($partial->toolCalls);
}
```

## 工具结果压缩

工具可能返回一个巨大的 JSON / HTML / 日志。原样塞回下一轮会撑爆上下文、并在后续每一轮重复计费。`max_result_chars` 会在**结果回填前**裁剪：

```php
$agent = $ai->agent(['max_result_chars' => 2000]);
```

- 纯文本按 UTF-8 字符边界截断并追加 `…[truncated]` 标记，不会截断半个汉字。
- JSON 结果尽量保留顶层结构：超预算的字段值被替换为标记，并追加 `"__truncated__": true`。
- 想完全自定义，传 `result_compressor`（优先于 `max_result_chars`）：

```php
use Relay\Agent\ResultCompressor;

$agent = $ai->agent([
    'result_compressor' => static function (string $tool, string $output): string {
        return $tool === 'search' ? ResultCompressor::compress($output, 800) : $output;
    },
]);
```

## 危险工具审批钩子

对删除文件、发邮件、调支付这类有副作用的工具，可在执行前拦截。`on_approval` 收到 `Tool` 定义和已解码参数，返回值语义：

| 返回 | 含义 |
| --- | --- |
| `true` / `null` / 其它 | 允许执行 |
| `false` | 拒绝，回填 `{"error":"...was rejected by the approval policy."}` |
| 非空字符串 | 拒绝，语义同上（字符串仅用于你的日志） |

被拒绝的调用**不会执行**，模型会收到拒绝结果并据此继续（询问用户、换工具或直接解释）。串行与并行模式都会先过审批。

```php
$agent = $ai->agent([
    'on_approval' => static function (Tool $tool, array $args): bool {
        // 只放行只读工具；写操作需人工确认（这里默认拒绝）
        return strpos($tool->name, 'get_') === 0;
    },
    'on_approval_error' => static function (string $name, \Throwable $e): void {
        error_log("approval hook failed for {$name}: ".$e->getMessage());
    },
]);
```

审批钩子抛异常时按**安全拒绝**处理（不会静默放行），并通过 `on_approval_error` 回调上报。

## 从 callable 自动生成工具 Schema

手写参数的 JSON Schema 很啰嗦。`Tool::fromCallable()` 用反射 + `@param` 注释从类型签名自动生成：

```php
use Relay\DTO\Tool;

$weather = Tool::fromCallable(
    'get_weather',
    'Get the weather for a city',
    function (string $city, int $days = 1): string { /* ... */ }
);
// -> properties: city:string(required), days:integer(default 1)

$agent->register($weather, $handler);
```

- 支持 `string` / `int`(integer) / `float`(number) / `bool` / `array`；可选参数（有默认值）不进 `required`，默认值写入 `default`。
- 复杂结构或需要精确控制时，传第 4 个参数显式覆盖自动生成的 `parameters`。
- `SchemaGenerator::fromCallable($handler)` 可单独取 schema（例如先检查再注册）。

## 续接历史 / 多轮对话

`run($prompt, $history)` 的第二参数可传入既有 `Message[]`（如 `Conversation` 积累的历史）：

```php
use Relay\DTO\Message;

$result = $agent->run('再帮我查上海', [
    Message::assistant('好的，请问查哪个城市？'),
]);
// $result->messages 包含完整轨迹，可喂给下一次 run 或 Context/MessageWindow 裁剪
```

### 会话持久化：`Session`（v2.0.1）

跨请求的多轮对话不必自己拼 `$history`：把 `Session` 挂到 runner 上，它在循环开始前读取历史，结束后把完整轨迹写回存储。

```php
use Relay\Agent\Session;
use Relay\Retrieval\CacheStoreFactory;

$session = new Session(
    CacheStoreFactory::create('redis'),   // 任意 CacheStore：redis / laravel / psr16 / 实例
    'chat:user-42',                       // 会话 id
    86400                                 // TTL 秒（每次保存刷新；null 永不过期）
);

$agent = $ai->agent([
    'system'  => '你是天气助手。',
    'session' => $session,
]);

$agent->run('北京今天天气？');   // 落盘 system + user + assistant(tool_calls) + tool + assistant
$agent->run('那上海呢？');       // 自动续接上一轮，含工具调用/结果消息
```

新的 HTTP 请求里重建 runner 也一样：只要指向同一个 store 与 id，历史自动读回，不需要把消息塞进进程内存或手写序列化。

语义与边界：

- **存了什么**：就是 `AgentResult::$messages`——system、user、assistant、assistant(tool_calls)、tool 逐条保留。`Message::toStorageArray()` / `fromStorageArray()` 是专门的无损存储格式（区别于面向 provider 的 `toArray()`），`toolCalls` 的 id/name/arguments、`toolCallId`、图片 `parts`、`cacheable` 都能原样还原。
- **落盘时机**：正常结束（`answer`）与护栏停止（`max_turns` / `loop`，包括 `throw_on_stop` 抛异常之前）都会保存；provider 异常中断的请求**不保存**，旧历史保持不变。
- **system 不重复**：已持久化的历史若以 system 开头，再次运行不会再前置一份 `system` 选项；只有首轮（历史为空）才会自动补上。
- **与 `$history` 互斥**：挂了 `session` 就不能再传 `$history`，否则抛 `RelayException`。
- **`save()` 是全量替换**，不是追加；空列表会删除条目，`clear()` 直接把会话从 store 里删掉。
- **限长**：构造第四参传 trimmer，保存前裁剪。`MessageWindow` 的三种策略都会保留 system 并成组保留工具调用/结果对：

```php
use Relay\Context\MessageWindow;

$session = new Session($store, 'chat:user-42', 86400, static function (array $messages): array {
    return MessageWindow::fitTokens($messages, 6000);
});
```

- **并发**：load → run → save 是读改写、没有加锁，同一个会话 id 同时只应有一个请求在写（后写覆盖先写）；多端/并发场景请用不同 id。
- **坏数据容错**：store 里损坏或不合法的条目读取时会被跳过，不会让一次真实请求失败。

完整离线示例见 [examples/agent-session.php](../examples/agent-session.php)。

### 断点续跑与延迟审批（v2.3.0）

`Session` 只在整轮结束后落盘；要在长循环里抗崩溃 / 人工审批，使用 `CheckpointStore` + `runResumable()` / `resumeRun()`：

```php
use Relay\Agent\CheckpointStore;

$agent = $ai->agent([
    'checkpoints' => new CheckpointStore($cacheStore, 3600),
    'defer_approvals' => true,          // 工具调用暂停，等待人工决策
]);

$paused = $agent->runResumable('run:order-1', '退款并删除订单');
// $paused->stopReason === 'awaiting_approval'，$paused->pendingToolCalls 是待审批调用

$done = $agent->resumeRun('run:order-1', [
    'call_1' => true,                   // 允许
    'call_2' => '风险太高，需复核',      // 拒绝（字符串作为原因）
]);
```

- 检查点在第一轮模型调用前与每轮完成后保存；provider/worker 异常后 `resumeRun($runId)` 从断点继续，不重放已完成轮次；完成时删除检查点（并按需写回 `Session`）。
- v2.4.0 起每个工具完成后立即落盘进度：一轮工具执行到一半崩溃，恢复时只补跑未完成的工具（副作用不重复），该轮模型也不会被重新请求；`runResumable`/`resumeRun` 自动加运行租约（`lock_ttl` 默认 90 秒），并发 worker 会被拒绝；`CheckpointStore::pending()` 列出待审批运行，`compress => true` 可 gzip 检查点，`stats()` 查看体积与状态。
- `stopReason` 新增 `awaiting_approval`；`AgentResult::$pendingToolCalls` 列出待审批调用；未给决策的调用默认拒绝；`max_turns` / 循环检测跨暂停累计。
- 完整语义与边界见 [checkpointing.md](./checkpointing.md)。

### 子 Agent 作为工具（v2.3.0）

`SubAgentTool` 把内层 `AgentRunner` 包成 `Tool` 注册给外层，用于分工 / handoff：

```php
use Relay\Agent\SubAgentTool;

(new SubAgentTool($researcher, 'research', '调研一个事实问题'))->register($planner);
```

内层返回最终 `answer` 作为工具结果；非 answer 停止或异常转成工具错误回填外层；带 `max_depth`（默认 3）递归保护；内层 usage 独立记账，可用 `on_result` 观察。见 [checkpointing.md](./checkpointing.md)。

## 手动 function calling vs AgentRunner

| | 手动 `Relay::chat()` | `AgentRunner` |
| --- | --- | --- |
| 循环 | 自己拼消息、自己再调用 | 框架自动跑到最终答案 |
| 多工具调用 | 逐个手写 | 一轮内多个调用并发执行（handler 返回 Promise 时真并发，见上） |
| 工具异常 | 要自己决定如何回填 | 自动转成错误结果回填 |
| 循环保护 | 无（易死循环烧钱） | `max_turns` + `max_repeats` 双护栏 |
| 可靠性 | 完全由你控制 | 每轮复用 Relay 重试/降级/熔断/中间件 |
| 适用场景 | 需要完全定制每轮逻辑 | 标准"模型调工具出答案"场景 |

底层网关没有被隐藏：需要精细控制时仍可用 `$ai->relay()->chat()`，
`examples/tools.php` 保留了手动两轮的完整写法供参考。

## 生产注意

- **handler 幂等性**：模型可能重试或重复请求，写操作（下单、发邮件）务必在 handler 内自己做幂等（如按业务 id 去重）。
- **超时**：工具 handler 自身的超时要自己控制（如 HTTP 客户端 timeout），`AgentRunner` 不管你的 I/O。
- **成本控制**：`max_turns` 首当其冲；把 `on_turn`  hook 接到你的可观测系统，按 `usage` 累加做实时账单。
- **权限边界**：只注册允许模型调用的工具，handler 里再做一次参数校验——不要把"模型没请求就删库"的可能留给它。

## 相关文档

- [工具调用（手动两轮）](./function-calling.md) — 底层 wire 格式与流式拼装
- [AI 门面](./frameworks.md) — 各框架怎么拿到 `$ai` / `$agent`
- [可靠性](./reliability.md) — 每轮复用的重试 / 熔断 / 降级
- [离线示例](../examples/agent.php) — 无需 API key 的完整循环演示
- [离线示例（会话持久化）](../examples/agent-session.php) — `Session` 跨 run 续聊、工具消息还原、system 不重复
- [断点续跑与延迟审批](./checkpointing.md) — `CheckpointStore`、`runResumable()` / `resumeRun()`、`defer_approvals`、`SubAgentTool`
- [异步审批队列](./approval-queue.md) — `ApprovalQueue`、`approval_timeout`、审批决策存储与后台恢复（v2.10.0）
- [多 Agent 编排](./multi-agent.md) — `CancellationToken` 取消、`AgentPipeline` 顺序流水线、`AgentTeam` 主管-工作者（v2.10.0）
- [离线示例（延迟审批）](../examples/approval-flow.php) — 暂停 → 人工决策 → 恢复执行
- [离线示例（子 Agent）](../examples/subagent.php) — 把内层 AgentRunner 包成工具交给外层
- [MCP 客户端](./mcp.md) — 用 `McpToolBridge` 把 MCP server 的工具注册进 `AgentRunner`
