# 上下文窗口裁剪使用指南

长对话或多轮工具调用很容易超出模型的上下文窗口，触发 400 错误。`MessageWindow` 提供纯函数式的裁剪策略，帮你把历史压到预算内——**Relay 从不擅自丢弃历史，策略完全由你决定**。

## 核心设计

裁剪以「组」（unit）为单位：

- 一个普通消息（`system` / `user` / 普通 `assistant`）是一组；
- 一条带 `toolCalls` 的 assistant 消息，会与紧随其后连续的 `tool` 结果消息合并成**一组**，不可拆散。

这匹配 provider API 的硬性要求：`tool` 结果消息必须紧跟在发起调用的 assistant 消息之后。如果拆散，OpenAI / Anthropic 都会返回 400。

所有 `system` 消息在任意策略下都会保留（它们是行为约束），且其长度计入预算。

## 三种策略

### 按条数：keepLast

保留所有 system 消息 + 最近 N 组非 system 消息：

```php
use Relay\Context\MessageWindow;

$messages = [
    Message::system('You are helpful.'),
    Message::user('第一轮'),
    Message::assistant('回复'),
    Message::user('第二轮'),
];

$trimmed = MessageWindow::keepLast($messages, 1);
// => [system, user('第二轮')]
```

`limit = 0` 时只保留 system 消息。

### 按字符数：fitChars

从最新往最旧遍历，把能塞进字符预算的组保留下来；放不下的组整组跳过（并按顺序扫描更早的、可能更小的组）：

```php
$trimmed = MessageWindow::fitChars($request->messages, 12000);
```

工具调用的参数 JSON 长度也计入成本，避免一组看起来短、实际塞进了超长参数。

### 按 token：fitTokens

与 `fitChars` 逻辑相同，但用近似 token 估算：

- 非 ASCII 字符（中文、日文、emoji 等）≈ 1 token/字
- ASCII 文本 ≈ 1 token / 4 字符

```php
$trimmed = MessageWindow::fitTokens($request->messages, 4000);
```

这是**预算用的粗估**，计费与精确窗口以 provider 自己的 tokenizer 为准。可单独估算文本：

```php
MessageWindow::estimateTokens('你好');            // 2
MessageWindow::estimateTokens('abcdefgh');        // 2
```

## 与请求配合

裁剪结果通过 `ChatRequest::withMessages()` 写回新请求，原请求不变：

```php
use Relay\Context\MessageWindow;
use Relay\DTO\ChatRequest;

$trimmed = MessageWindow::fitTokens($request->messages, 4000);
$request = $request->withMessages($trimmed);

$response = $relay->chat($chain, $request);
```

`withMessages` 保留 model / temperature / maxTokens / extra / jsonSchema / tools / toolChoice 等全部字段，只替换消息列表。

## 工具调用场景示例

```php
$messages = [
    Message::system('sys'),
    Message::user('天气?'),
    Message::assistantWithToolCalls([new ToolCall('c1', 'get_weather', '{"city":"BJ"}')]),
    Message::toolResult('c1', 'sunny'),
    Message::user('谢谢'),
];

// 最近一组是 user('谢谢')，limit=1 不会保留它前面的工具组
MessageWindow::keepLast($messages, 1);
// => [system, user('谢谢')]

// limit=2 才会带上完整的工具调用/结果组
MessageWindow::keepLast($messages, 2);
// => [system, assistant(toolCalls), tool, user('谢谢')]
```

无论哪种预算策略，工具调用与结果都不会被拆成「只留结果」或「只留调用」的非法组合。

## 边界行为

- system 消息超过预算：仍保留所有 system，非 system 全部丢弃；
- 某个非 system 组单独就超预算：整组跳过，继续尝试更早的组；
- 空消息列表：返回空数组；
- `limit` 为负数：按 0 处理。

## 与 Agent Session 配合

`AgentRunner` 挂上 `Session` 后历史会持续增长，把 `MessageWindow` 作为 `Session` 的 trimmer 即可在每次落盘前自动裁剪（返回的 `AgentResult` 不受影响，仍是完整轨迹）：

```php
use Relay\Agent\Session;

$session = new Session($store, 'chat:user-42', 86400, static function (array $messages): array {
    return MessageWindow::fitTokens($messages, 6000);
});
```

因为 `MessageWindow` 成组保留工具调用与结果，裁剪后的历史仍能直接丢给 provider。会话持久化细节见 [agent.md](./agent.md)。

## 与 Relay 的 `autoTrim()` 配合

`Relay::autoTrim()`（v2.2.0）内置的裁剪策略就是这里 `MessageWindow::keepLast()` 的成组语义：provider 返回上下文超长时，保留全部 system、把非 system 历史减半并重试同一 provider，工具调用与结果不会拆开。想换成按 token 预算裁剪，给 `autoTrim` 传自定义 `trimmer`：

```php
$relay->autoTrim([
    'max_attempts' => 2,
    'trimmer' => static function (array $messages, int $round): array {
        return MessageWindow::fitTokens($messages, 6000);
    },
]);
```

完整规则与可观测事件见 [reliability.md](./reliability.md) 第九节。
