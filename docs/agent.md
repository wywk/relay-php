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

## 护栏与停止原因

| 配置键 | 默认值 | 作用 |
| --- | --- | --- |
| `max_turns` | `10` | 模型调用次数硬上限 |
| `max_repeats` | `3` | 同一工具调用（名字 + 规范化参数）重复达到该次数即判定死循环 |
| `throw_on_stop` | `false` | 为 `true` 时护栏触发抛 `AgentLoopException`（携带部分结果），否则返回 `AgentResult` |
| `system` | — | 自动作为 system 消息插到历史最前 |
| `temperature` | — | 每轮请求的 temperature |
| `on_turn` | — | `fn(int $turn, ChatResponse $response)`，每轮回调，适合打日志/统计 token |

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

## 续接历史 / 多轮对话

`run($prompt, $history)` 的第二参数可传入既有 `Message[]`（如 `Conversation` 积累的历史）：

```php
use Relay\DTO\Message;

$result = $agent->run('再帮我查上海', [
    Message::assistant('好的，请问查哪个城市？'),
]);
// $result->messages 包含完整轨迹，可喂给下一次 run 或 Context/MessageWindow 裁剪
```

## 手动 function calling vs AgentRunner

| | 手动 `Relay::chat()` | `AgentRunner` |
| --- | --- | --- |
| 循环 | 自己拼消息、自己再调用 | 框架自动跑到最终答案 |
| 多工具调用 | 逐个手写 | 一轮内多个调用自动并行执行 |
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
