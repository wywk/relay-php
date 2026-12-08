# Function calling / tools 使用指南

Relay 支持 OpenAI 兼容厂商（OpenAI、DeepSeek、通义、Moonshot、智谱、本地 Ollama/vLLM 等）和 Anthropic Messages API（Claude 全系）的工具调用。

**核心原则**：Relay 只负责「传输工具调用意图」——把你的工具定义发给模型、把模型返回的调用意图解析成 `ToolCall`、把执行结果回传给模型。**工具的执行永远在你的应用代码里**。这是 Relay 的定位边界：它是编排库，不是 Agent 框架。

## 目录

- [安装](#安装)
- [完整闭环：两轮调用](#完整闭环两轮调用)
- [关键 API](#关键-api)
- [多轮循环](#多轮循环)
- [流式工具调用](#流式工具调用)
- [切换 provider 与跨协议降级](#切换-provider-与跨协议降级)
- [tool_choice 的取值](#tool_choice-的取值)
- [常见问题](#常见问题)

## 安装

```bash
composer require relay-php/relay:^1.1
```

要求 PHP 7.4+。tools 功能从 v1.1.0 起提供。

## 完整闭环：两轮调用

模型本身不执行工具，只返回「我要调用某个工具、参数是这些」的意图。你要做的是把结果喂回去，再问一次。

```php
<?php

declare(strict_types=1);

require __DIR__.'/vendor/autoload.php';

use GuzzleHttp\Client;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

$relay = (new Relay(2, 300))->addProvider(new OpenAICompatibleProvider(
    'deepseek',
    getenv('DEEPSEEK_API_KEY') ?: '',
    'https://api.deepseek.com/v1',
    new Client(['timeout' => 30])
));

// ① 定义工具：名称 + 描述 + 参数的 JSON Schema
$getWeather = new Tool('get_weather', '查询城市当前天气', [
    'type' => 'object',
    'properties' => [
        'city' => ['type' => 'string', 'description' => '城市名称'],
    ],
    'required' => ['city'],
]);

$messages = [Message::user('北京天气怎么样？')];

// ② 第一次调用：tools 是 ChatRequest 第 7 个参数，tool_choice 是第 8 个
$response = $relay->chat(['deepseek'], new ChatRequest(
    'deepseek-chat', $messages, null, null, null, null, [$getWeather], 'auto'
));

// ③ 模型可能返回工具调用意图，而不是直接回答
if ($response->toolCalls !== []) {
    // 把模型自己的调用意图追加进上下文（必须，否则模型看不到它要调什么）
    $messages[] = Message::assistantWithToolCalls($response->toolCalls);

    foreach ($response->toolCalls as $call) {
        $args = $call->argumentsArray();          // ['city' => '北京']

        // ★ 你的工具实现：查数据库、调第三方 API、读文件……都在这里
        $result = sprintf('%s 晴，28 度', $args['city'] ?? '未知城市');

        // 回传结果，必须带上 call->id，模型靠它对应是哪次调用
        $messages[] = Message::toolResult($call->id, $result);
    }

    // ④ 第二次调用：模型结合结果给出最终自然语言回答
    $response = $relay->chat(['deepseek'], new ChatRequest(
        'deepseek-chat', $messages, null, null, null, null, [$getWeather], 'auto'
    ));
}

echo $response->content;   // 最终回答，例如「北京现在晴，28 度」
```

运行：

```bash
DEEPSEEK_API_KEY=你的key php examples/tools.php
```

完整可运行版本见仓库 `examples/tools.php`。

## 关键 API

### `Tool` — 定义工具

```php
new Tool(string $name, string $description, array $parametersJsonSchema);
```

- `name`：工具名，模型据此选择调用
- `description`：工具描述，写清楚能干什么、什么时候用，直接影响模型选择准确率
- `parameters`：参数 JSON Schema（标准 `object` 结构，`type` / `properties` / `required`）

内部提供 `toOpenAIArray()` 和 `toAnthropicArray()`，两种协议自动适配，业务代码无需关心。

### `ToolCall` — 模型的调用意图

`$response->toolCalls` 是一个 `ToolCall` 数组，每个元素：

| 属性 / 方法 | 说明 |
|---|---|
| `$call->id` | 调用 id，回传结果时必须带上 |
| `$call->name` | 工具名，对应你定义的 `Tool::$name` |
| `$call->arguments` | 原始 JSON 字符串 |
| `$call->argumentsArray()` | 解码后的参数数组，如 `['city' => '北京']` |

`$response->finishReason === 'tool_calls'` 也表示模型要调工具（等价于 `$response->toolCalls !== []`）。

### `Message` — 两个新增构造方法

```php
Message::assistantWithToolCalls(array $toolCalls, string $content = '');  // 助手消息携带调用意图
Message::toolResult(string $toolCallId, string $content);                 // 工具结果回传
```

### `ChatRequest` 的构造参数顺序

```php
new ChatRequest(
    string $model,
    array $messages,
    ?float $temperature = null,
    ?int $maxTokens = null,
    ?array $extra = null,
    ?JsonSchema $jsonSchema = null,
    ?array $tools = null,          // ← 第 7 个：工具定义列表
    $toolChoice = null             // ← 第 8 个：工具选择策略
);
```

因为库要兼容 PHP 7.4，没有使用命名参数，工具相关的两个参数在末尾，照上面的位置传即可。

## 多轮循环

复杂任务里，模型拿到工具结果后可能还要继续调别的工具。把「调用 → 执行 → 回传」放进循环，直到 `toolCalls` 为空：

```php
$messages = [Message::user('对比北京和上海的天气，推荐今天去哪个城市')];
$tools = [$getWeather, $otherTool];

for ($round = 0; $round < 10; $round++) {   // 设上限，防止模型无限调用
    $response = $relay->chat(
        ['deepseek'],
        new ChatRequest('deepseek-chat', $messages, null, null, null, null, $tools, 'auto')
    );

    if ($response->toolCalls === []) {
        break;                               // 没有工具调用，拿到最终回答
    }

    $messages[] = Message::assistantWithToolCalls($response->toolCalls);

    foreach ($response->toolCalls as $call) {
        $result = executeTool($call->name, $call->argumentsArray()); // 你的执行逻辑
        $messages[] = Message::toolResult($call->id, $result);
    }
}

echo $response->content;
```

要点：
- **每轮都必须追加 assistant 调用意图 + toolResult 结果**，否则上下文断裂
- 加循环上限（如 10 轮），避免模型陷入无限调用
- 执行函数按 `$call->name` 分发，别信任模型传来的参数——做校验

## 流式工具调用

工具参数是分多个 chunk 到达的（比如 `{"city":` 和 `"北京"}` 分两次）。Relay 把原始片段放在 `StreamDelta::$toolCallDeltas`，拼装交给 `ToolCallAssembler`。

推荐用 `streamResponse()`：一边 yield 增量，一边在流结束时把整条流折成一个 `ChatResponse`。

```php
$generator = $relay->streamResponse(
    ['deepseek'],
    new ChatRequest('deepseek-chat', $messages, null, null, null, null, [$getWeather], 'auto')
);

foreach ($generator as $delta) {
    echo $delta->content;                // 文本增量照常输出
}

$response = $generator->getReturn();     // ChatResponse
foreach ($response->toolCalls as $call) {
    // 同样的执行 + 回传逻辑，与非流式完全一致
}
```

必须迭代完再取 `getReturn()`——中途 `break` 的生成器没有返回值。

只想自己管增量时，直接用装配器（内存 O(工具数)，不必缓存所有碎片）：

```php
use Relay\Streaming\ToolCallAssembler;

$assembler = new ToolCallAssembler();
foreach ($relay->stream(['deepseek'], $request) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
    $assembler->push($delta->toolCallDeltas);   // 传 null 也安全
}
$calls = $assembler->calls();
```

- `calls()` 中途调用返回快照（可用于进度展示），`hasCalls()` / `count()` 便于判断，`reset()` 清空。
- 碎片已经缓存成全量列表时，`ToolCall::accumulate($fragments)` 等价——内部走同一套合并规则。
- 同一响应里的多个调用靠 `index` 区分、可交错到达；`calls()` 按 index 排序，与模型给出的顺序一致。
- 有些网关每个 chunk 都重发完整 `id` / `name`，装配器会跳过完全重复的值（否则会拼成 `get_weatherget_weather`）；真正的分片 `"get_" + "weather"` 仍正常拼接。参数碎片从不去重，重复的 JSON 标点是合法的。

Anthropic 的 `content_block_start` / `input_json_delta` 已映射为同样的片段格式，上面代码跨协议通用。

`AI` 门面还有一行版：`askStreamWithTools()` yield 文本增量、返回 `ChatResponse`：

```php
$gen = $ai->askStreamWithTools('北京天气怎么样');
foreach ($gen as $token) { echo $token; }
$calls = $gen->getReturn()->toolCalls;
```

## 切换 provider 与跨协议降级

换 provider 只需构造不同的 provider 对象，**所有工具相关代码完全不变**：

```php
use Relay\Providers\AnthropicProvider;

$relay = (new Relay())->addProvider(new AnthropicProvider(
    'claude', getenv('ANTHROPIC_API_KEY'), 'https://api.anthropic.com/v1', $http
));
```

Relay 自动把 `Tool` 转成 Anthropic 的 `input_schema`，把 `tool_use` 块解析成 `ToolCall`，把 `Message::toolResult()` 转成 `tool_result` 块。

降级链可以混排两种协议——Claude 挂了自动切 DeepSeek，工具调用照常工作：

```php
$relay = (new Relay())
    ->addProvider($anthropicProvider)
    ->addProvider($deepseekProvider);

$response = $relay->chat(['claude', 'deepseek'], $request);  // 工具调用跨协议降级
```

## `tool_choice` 的取值

| 值 | 含义 |
|---|---|
| `'auto'`（默认） | 模型自行决定是否调用工具 |
| `'required'` | 必须调用至少一个工具 |
| `'none'` | 不调用工具（Anthropic 无原生 none，会自动省略 tools 字段） |
| `['type' => 'function', 'function' => ['name' => 'get_weather']]` | 强制调用指定工具 |

Anthropic 侧的对应关系：`auto → {type: auto}`、`required → {type: any}`、指定工具 → `{type: tool, name: ...}`。

## 常见问题

**Q：Relay 会自动执行工具吗？**
不会。这是刻意设计——执行权在你手里，Relay 只传意图和结果。这样工具可以是任何东西（数据库、HTTP、命令行），Relay 不需要知道。

**Q：模型返回的 arguments 是坏 JSON 怎么办？**
`argumentsArray()` 对非法 JSON 返回空数组，不会抛异常。你可以在执行前自己校验参数，校验不通过就回传一条错误信息给模型让它重试：

```php
$messages[] = Message::toolResult($call->id, '参数错误：city 不能为空');
```

**Q：工具结果有长度限制吗？**
取决于具体模型。结果太长会被截断或影响 token 消耗，建议只回传必要信息。

**Q：可以和结构化输出（chatJson）一起用吗？**
可以——`ChatRequest` 同时接受 `jsonSchema` 和 `tools`。但两者目标不同：JSON Schema 约束最终输出格式，tools 让模型调用外部能力。注意部分厂商对两者同时启用有限制，以厂商文档为准。

**Q：这些参数是 PHP 8 命名参数吗？**
不是。库兼容 PHP 7.4，全部用位置参数。`tools` 和 `tool_choice` 是 `ChatRequest` 构造方法的第 7、8 个参数。
