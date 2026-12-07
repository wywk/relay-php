# Reasoning — 推理内容解析

> 推理模型（DeepSeek-R1、OpenAI o 系列、Claude extended thinking 等）会在答复之外返回一段内部思考。Relay 把这段内容统一暴露出来——**回答归回答，思考归思考**，两者互不污染。

## 一、为什么需要单独解析

推理模型的响应里通常有两段文本：

- **reasoning / thinking**：模型内部的思维链，用于抬升答案质量，通常不直接展示给终端用户。
- **content**：最终答复。

早期很多框架把两段拼在一起或干脆丢掉思考。Relay 的做法是：

| 位置 | 字段 | 说明 |
|---|---|---|
| `ChatResponse::$content` | 最终答复 | 与以前完全一致，`ask()` 仍只返回它 |
| `ChatResponse::$reasoning` | 推理文本 | 追加字段，无思考时为 `null` |
| `Usage::$reasoningTokens` | 推理 token 数 | 追加字段，便于单独计费与监控 |
| `StreamDelta::$reasoning` | 流式推理增量 | 追加字段，思考与答案分块下发 |

三个便利判断：`$response->hasReasoning()`、`$usage->hasReasoningMetrics()`、`$delta->isReasoning()`。

## 二、非流式：读取推理文本

`send()` 返回完整的 `ChatResponse`，推理文本在 `reasoning` 属性：

```php
use Relay\AI;

$ai = AI::make([
    'providers' => [['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY')]],
    'model' => 'deepseek-reasoner',
]);

$response = $ai->send('一个数和它的一半相乘等于 8，这个数是多少？');

echo $response->content, "\n";   // 最终答案
if ($response->hasReasoning()) {
    echo "思考过程：\n", $response->reasoning, "\n";
}
if ($response->usage !== null && $response->usage->hasReasoningMetrics()) {
    echo "推理消耗 token：{$response->usage->reasoningTokens}\n";
}
```

要点：

- `ask()` 仍然只返回 `$response->content`（字符串），**不会**把思考混进答案——现有代码零感知。
- 想拿推理就必须用 `send()`（或 `Relay::chat()`）拿完整响应对象。

### 三家协议的来源

| 协议 | 推理文本字段 | 推理 token 来源 |
|---|---|---|
| DeepSeek / OpenAI 兼容 | `message.reasoning_content`（部分端点为 `message.reasoning`） | `usage.completion_tokens_details.reasoning_tokens` 或 `usage.reasoning_tokens` |
| Anthropic (Claude) | `content[]` 中 `type=thinking` 的块（多块自动拼接） | 官方无独立计数（含在 output_tokens）；兼容网关的 `reasoning_tokens` 兜底读取 |

Relay 屏蔽了这些差异：`reasoning` / `reasoningTokens` 的读取方式对所有 provider 完全一致。

## 三、流式：思考与答案分块下发

推理模型的 SSE 流里，思考增量和答案增量是交错的。`StreamDelta` 用两个字段区分：

- `$delta->isReasoning()` 为真 → 这是思考增量，读 `$delta->reasoning`
- 否则 → 普通答案增量，读 `$delta->content`

要同时拿到两者，用 `Relay::stream()` 直接消费 `StreamDelta`（`AI::askStream()` 只输出答案文本，会过滤掉思考块）：

```php
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;

foreach ($ai->relay()->stream($ai->chainNames(), new ChatRequest('deepseek-reasoner', [
    Message::user('证明 √2 是无理数'),
])) as $delta) {
    if ($delta->isReasoning()) {
        echo "\033[90m{$delta->reasoning}\033[0m";  // 思考：灰色显示
    } elseif ($delta->content !== null) {
        echo $delta->content;                        // 答案
    }
}
```

`StreamDelta` 的其余字段（`role`、`finishReason`、`usage`、`toolCallDeltas`）行为不变，推理字段是纯追加。

## 四、计费与展示建议

- **推理 token 单独算钱**：reasoning tokens 通常按 completion 价计费，且数量可能远超答案 token。用 `hasReasoningMetrics()` 判断后单独统计，别把它算进"答案长度"。
- **默认不要展示思考**：思维链是模型的中间过程，可能包含试错、自我纠正。面向终端用户的产品一般只展示 `content`；调试、教育、审计场景才展示 `reasoning`。
- **流式 UI 分区**：如果做"边思考边输出"的界面，给思考区独立的视觉样式（灰色/折叠），用 `isReasoning()` 分流，避免用户误把思考当成答案。

## 五、兼容性说明

本次改动**全部是追加式**，不破坏任何现有调用：

- 三个 DTO 的新字段都是构造函数末尾的可选参数，旧代码 `new Usage(1, 2, 3)`、`new ChatResponse(...)`、`new StreamDelta(...)` 全部照常工作。
- 无推理字段时，`reasoning` 为 `null`、`reasoningTokens` 为 `0`，三个便利方法均返回 `false`。
- `ask()` / `askStream()` 的输出与以前逐字节一致。
