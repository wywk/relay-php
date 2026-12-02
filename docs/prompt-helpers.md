# Prompt 构造助手

> 对应版本：v1.6.0。目标只有一个：减少手写 message 数组的样板代码。助手只产出普通的 `Message` 列表和 `ChatRequest` 对象，Relay 不会对你隐藏 DTO。

## 单轮快捷：`Prompt::chat()`

最常见的形态——可选 system 提示 + 一次 user 提问，直接包成 `ChatRequest`：

```php
use Relay\Prompt;

$request = Prompt::chat(
    'deepseek-chat',
    '用一句话介绍 Relay',
    system: null,        // 注意：PHP 7.4 不支持命名参数，请按位置传参
    temperature: 0.7,    // （此处仅为示意，实际请按位置传参）
);
```

PHP 7.4 兼容写法（按位置传参）：

```php
// Prompt::chat($model, $user, $system = null, $temperature = null, $maxTokens = null, $extra = null)
$request = Prompt::chat('deepseek-chat', '用一句话介绍 Relay', null, 0.7);

$relay->chat(['deepseek'], $request);
```

## 多轮对话：`Conversation` builder

链式累积历史，最后读出 messages 或直接包成请求：

```php
use Relay\Conversation;

$conversation = Conversation::create('你是一名中英翻译助手')
    ->user('hello')
    ->assistant('你好')
    ->user('goodbye');

// 读出消息列表（配合 MessageWindow 裁剪等）
$messages = $conversation->toMessages();

// 或直接产出 ChatRequest
$request = $conversation->request('deepseek-chat', 0.3, 1024);
```

几个便利点：

- `Conversation::fromMessages($messages)` — 续接已有历史（比如补完 tool 结果之后继续追加 user）。
- `->append([...])` — 追加预构建的 `Message`（典型用途：`assistantWithToolCalls` + `toolResult` 这类 tool 消息）。
- builder 本身是可变的、链式返回 `$this`；`request()` 引用的是累积的同一个消息数组。

### 与工具调用闭环组合

```php
$response = $relay->chat(['deepseek'], $conversation->request('deepseek-chat', tools: ...));
// PHP 7.4: 用位置参数或 ChatRequest 构造

if ($response->toolCalls) {
    $conversation->append([
        \Relay\DTO\Message::assistantWithToolCalls($response->toolCalls),
        // ...逐个执行工具后：
        \Relay\DTO\Message::toolResult($call->id, $result),
    ]);
}

// 继续第二轮
$next = $conversation->request('deepseek-chat');
```

## Few-shot 模板：`Prompt::fewShot()`

把示例对转成交替的 user/assistant 消息，模型可以模仿：

```php
use Relay\Prompt;

$messages = Prompt::fewShot(
    'Translate "cat"',                       // 真实输入（最后一条 user）
    [
        ['dog', '狗'],
        ['bird', '鸟'],
    ],
    '你是翻译器'                              // 可选 system
);
// 产出: system, user(dog), assistant(狗), user(bird), assistant(鸟), user(Translate "cat")
```

- 每个示例必须是恰好两个字符串元素 `[userText, assistantText]`，否则抛 `RelayException`。
- `examples` 为空数组时抛 `RelayException`。
- 返回 `list<Message>`，配合 `new ChatRequest($model, $messages, ...)` 使用。

## 占位符插值：`Prompt::template()`

把用户输入安全地填进 prompt 模板：

```php
use Relay\Prompt;

$prompt = Prompt::template(
    '总结以下邮件，收件人是 {{ name }}，优先级 {{ priority }}：',
    ['name' => $name, 'priority' => $priority]
);
```

规则：

- `{{name}}` 和 `{{ name }}`（带空格）都支持；占位符名必须以字母或下划线开头。
- 变量缺失时**抛 `RelayException`**——静默发送半填的 prompt 几乎总是 bug。错误信息会列出所有缺失的变量名（去重）。
- 值会被强制转成 string（数字可用）。
- 单花括号 `{a: 1}` 和畸形占位符 `{{}}` 不会被处理，原样保留。

## PHP 7.4 注意

示例里的命名参数仅为示意，PHP 7.4 不支持。所有方法都按位置传参即可，签名如下：

```php
Prompt::chat(string $model, string $user, ?string $system = null, ?float $temperature = null, ?int $maxTokens = null, ?array $extra = null): ChatRequest
Prompt::fewShot(string $instruction, array $examples, ?string $system = null): array
Prompt::template(string $template, array $vars): string
Conversation::create(?string $system = null): self
Conversation::fromMessages(array $messages): self
Conversation::request(string $model, ?float $temperature = null, ?int $maxTokens = null, ?array $extra = null): ChatRequest
```
