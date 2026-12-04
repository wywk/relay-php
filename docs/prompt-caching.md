# Prompt Caching — 提示词缓存

> 让长而稳定的提示词前缀被厂商服务端缓存，命中部分按缓存价（通常为原价 1/10）计费。
> Relay 的角色：**请求侧**为需要显式标记的协议打缓存断点，**响应侧**把三家协议的缓存指标统一成一组字段供你观测与计费。

## 一、三家协议的缓存行为

| 协议 | 缓存方式 | 最小前缀 | Relay 需要做什么 |
|---|---|---|---|
| OpenAI | 自动（服务端按前缀哈希） | 1024 tokens | **什么都不用配**，保持前缀稳定即可 |
| DeepSeek | 自动（上下文缓存） | — | 同上，什么都不用配 |
| Anthropic (Claude) | **显式** `cache_control` 断点 | 1024 tokens（2048 更稳） | 用 `Message::cachedSystem()` 打断点 |

三家缓存的都是**提示词前缀**：请求开头的逐字节相同部分。前缀里任何一个字符变化（时间戳、随机 ID、每次不同的 RAG 片段）都会让缓存失效。

## 二、请求侧：打缓存断点

### 自动缓存协议（OpenAI / DeepSeek 等）

不需要任何请求参数。唯一要做的工程实践：

```php
$request = new ChatRequest('deepseek-chat', [
    Message::system("你是 ACME 客服助手。\n（长系统提示词 + RAG 上下文，多轮对话间逐字节不变）"),
    Message::user($question), // 只有这里每轮变化
]);
```

要点：

- **system 放最前**，RAG 检索上下文放进 system（而不是每轮 user 消息），历史消息按顺序追加
- 前缀内容**逐字节稳定**：不要拼 `date()`、随机 ID、每次重排的上下文
- 多轮对话：保留完整历史时天然命中（前缀就是上一轮的完整提示词）

### Anthropic（显式断点）

Anthropic 需要在内容块上写 `cache_control: {"type": "ephemeral"}`。Relay 提供语义标记：

```php
Message::cachedSystem('你是 ACME 客服助手。（长系统提示词 + RAG 上下文）')
```

AnthropicProvider 会把带 `cacheable` 标记的 system 消息合并成一个带 `cache_control` 的文本块：

```json
"system": [
  {"type": "text", "text": "你是 ACME 客服助手。…", "cache_control": {"type": "ephemeral"}}
]
```

行为细节：

- 普通 `Message::system()` 的 wire 形态**不变**（仍是字符串）
- 多个 system 消息合并为一个块；只要其中一个是 `cachedSystem`，合并结果就带断点
- structured output（`chatJson`）的 JSON 指令作为**额外块追加在断点之后**——稳定前缀照常缓存，逐 schema 变化的指令不污染缓存键
- 断点写在 system 上，tools 想缓存可用 `extra` 传原始 `cache_control`（Anthropic 支持在 tools 上打点）

## 三、响应侧：统一缓存指标

`Relay\DTO\Usage` 新增两个字段（追加式，不影响现有代码）：

| 字段 | 含义 | 来源 |
|---|---|---|
| `cachedTokens` | 缓存命中 tokens（按缓存价计费） | OpenAI `prompt_tokens_details.cached_tokens` / DeepSeek `prompt_cache_hit_tokens` / Anthropic `cache_read_input_tokens` |
| `cacheWriteTokens` | 缓存写入 tokens（按写入价计费，比原价贵） | Anthropic `cache_creation_input_tokens`；自动缓存协议恒为 0 |

```php
$response = $relay->chat([$provider], $request);
$usage = $response->usage;

if ($usage->hasCacheMetrics()) {
    echo "命中 {$usage->cachedTokens} tokens，写入 {$usage->cacheWriteTokens} tokens";
}
```

流式同样可用：usage 在最后一个 delta 上（`$delta->usage->cachedTokens`）。

## 四、计费口径

两家口径不同，算钱时注意：

```text
OpenAI / DeepSeek（prompt_tokens 已包含缓存命中）:
  未命中输入 = prompt_tokens − cachedTokens
  成本 = 未命中输入×输入价 + cachedTokens×缓存价 + completion_tokens×输出价

Anthropic（input_tokens 不含缓存 tokens，三者分开计）:
  成本 = input_tokens×输入价 + cache_read_input_tokens×缓存价
       + cache_creation_input_tokens×写入价 + output_tokens×输出价
```

完整可跑的折扣账单对比见 `examples/prompt-caching.php`（离线）。

## 五、最佳实践

1. **长前缀才值得**：前缀太短（< 最小长度）厂商根本不缓存；系统提示词 + 固定 RAG 上下文是典型场景
2. **稳定优先**：前缀里避免时间戳、随机 ID、每次不同的排序——任何字节变化都作废
3. **RAG 场景**：检索结果放进 `cachedSystem` 的 system，用户问题放最后的 user 消息；同一知识库的多轮问答命中率最高
4. **Anthropic 写入成本**：`cacheWriteTokens` 按 1.25× 原价计费，断点复用 ≥2 次才回本；频繁变化的前缀别打断点
5. **观测优先**：先上线 `cachedTokens` 统计，看命中率再决定是否加断点

## 相关文档

- [配置](./configuration.md) — provider / 链 / 模型配置
- [检索缓存](./rag/retrieval-cache.md) — 客户端侧的检索结果缓存（与本页的厂商服务端缓存互补）
- [用量与成本示例](../examples/usage-cost.php) — token 用量采集与记账
