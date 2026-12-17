# Provider 接入（v2.9.0）

> 相关：[配置参考](./configuration.md)、[可靠性](./reliability.md)、[快速上手](./getting-started.md)、[离线示例](../examples/provider-ecosystem.php)

Relay 把「调用模型」抽象成 `Relay\Contracts\Provider`（异步版 `AsyncProvider`），内置四种协议实现，全部走同一套重试 / 降级 / 熔断 / 观测链路，可在同一条 `chain` 里混排。

| `type` | 类 | 协议 / 端点 | 鉴权方式 |
| --- | --- | --- | --- |
| `openai`（默认） | `OpenAICompatibleProvider` | `POST {base_uri}/chat/completions` | `Authorization: Bearer <key>` |
| `ollama` | `OpenAICompatibleProvider` | 同上，本地 Ollama 的 `/v1` 兼容端点 | 占位 key，可省略 |
| `anthropic` | `AnthropicProvider` | `POST {base_uri}/messages` | `x-api-key` + `anthropic-version` |
| `gemini`（别名 `google`） | `GeminiProvider` | `POST {base_uri}/v1beta/models/{model}:generateContent` | `x-goog-api-key` |
| `azure` | `OpenAICompatibleProvider` 预设 | `POST {endpoint}/openai/deployments/{deployment}/chat/completions?api-version=...` | `api-key`（移除 `Authorization`） |

## 1. 自定义请求头（`headers`）

企业网关（签名、租户路由、代理鉴权、追踪头）通常需要附加请求头。所有内置 provider、embedder 与 Cohere reranker 都支持 `'headers' => [...]`：

```php
$relay = RelayFactory::fromArray([
    'providers' => [[
        'name' => 'gateway',
        'api_key' => 'sk-test',
        'base_uri' => 'https://gateway.example/v1',
        'headers' => [
            'X-Tenant' => 'acme',
            'X-Gateway-Signature' => 'sig-123',
            'authorization' => 'Token rotated-token', // 大小写不敏感覆盖默认 Authorization
            // 'X-Debug' => null,                     // null 表示移除默认同名头
        ],
    ]],
]);
```

合并规则（`Relay\Http\RequestHeaders::merge`）：

- 头名**大小写不敏感**比较：自定义 `authorization` 会替换默认 `Authorization`，不会出现两个同名头。
- 值为 `null` 时移除默认头（Azure 预设即以此去掉 `Authorization`，只保留 `api-key`）。
- 未冲突的自定义头直接追加；流式请求的 `Accept: text/event-stream` 由 provider 默认值提供，也可被自定义头覆盖。
- PHP 层直接构造时，各构造函数都在末尾追加了 `array $headers = []` 参数（向后兼容），例如：
  `new OpenAICompatibleProvider($name, $key, $baseUri, $http, 30.0, ['X-Tenant' => 'acme'])`。

Embedder 与 reranker 同样支持：`RelayFactory::embedder([... , 'headers' => [...]])`；`RelayFactory::rerankingRetriever(['reranker' => ['type' => 'cohere', ..., 'headers' => [...]]])`。

## 2. Gemini 原生协议

```php
use Relay\RelayFactory;

$relay = RelayFactory::fromArray([
    'providers' => [[
        'name' => 'gemini',
        'type' => 'gemini',
        'api_key' => getenv('GEMINI_API_KEY'),
        // 'base_uri' => 'https://generativelanguage.googleapis.com', // 默认值
        // 'headers' => ['X-Tenant' => 'acme'],
    ]],
    'chain' => ['gemini'],
]);
```

手动构造：`new GeminiProvider('gemini', $apiKey, $baseUri = 'https://generativelanguage.googleapis.com', $http = null, 30.0, $headers = [])`。`base_uri` 可带 `/v1beta` 或不带（自动补 `/v1beta`）；`model` 来自 `ChatRequest::$model`，支持 `gemini-2.5-flash` 这类名称（前导 `models/` 会被去掉）。

**请求/响应映射**

| Relay | Gemini |
| --- | --- |
| `system` 消息 | `systemInstruction.parts[].text`（多条以空行拼接） |
| `user` / `assistant` 消息 | `contents[].role = user` / `model`，文本在 `parts[].text` |
| `ImagePart`（base64） | `inlineData: {mimeType, data}` |
| `ImagePart`（URL） | `fileData: {fileUri}`（Gemini 对公网 URL 的支持取决于模型/接口，建议先用 `ImagePart::fromPath()` / `fromBase64()`） |
| `tools` | `tools[0].functionDeclarations[{name, description, parameters}]` |
| `toolChoice` | `toolConfig.functionCallingConfig`：`none → NONE`，`required/any → ANY`，指定工具 → `ANY + allowedFunctionNames`，`auto`/省略不发送 |
| 历史 assistant `toolCalls` | `role=model` 的 `functionCall: {name, args}` 片段 |
| 历史 `tool` 消息 | `role=user` 的 `functionResponse: {name, response}`；`name` 由前文对应 `toolCallId` 解析；结果若是 JSON 对象直接作为 `response`，否则包成 `{"result": "..."}` |
| `temperature` / `max_tokens` | `generationConfig.temperature` / `maxOutputTokens` |
| `jsonSchema` | `generationConfig.responseMimeType = application/json` + 在 `systemInstruction` 追加 Schema 指令；合法性仍由 `Relay::chatJson()` 客户端校验 |
| `extra` | 浅合并到请求顶层（与 OpenAI provider 一致） |

**响应解析**：`candidates[0].content.parts` 中普通 `text` 拼成 `content`；`thought: true` 的文本拼成 `reasoning`；`functionCall` 变成 `ToolCall`（`id` 取响应里的 `id`，没有则生成 `call_1`、`call_2`…）；`finishReason` 映射 `STOP → stop`（有工具调用时为 `tool_calls`）、`MAX_TOKENS → length`、`SAFETY`/`RECITATION` 等 → `content_filter`；`usageMetadata` 映射 `promptTokenCount` / `candidatesTokenCount` / `totalTokenCount` / `cachedContentTokenCount` / `thoughtsTokenCount` → `Usage`（含 cached / reasoning 字段）；`responseId` 进 `requestId`，`modelVersion` 进 `model`。

**流式**：`streamGenerateContent?alt=sse`，逐行解析 `data:` 帧；支持文本增量、`thought` 推理增量、`functionCall` 工具调用（交给 `ToolCallAssembler` 拼装）、`usageMetadata` 与 `finishReason`。`Relay::stream()` / `streamResponse()` / `chatJson()` / Agent 循环与批量的语义完全一致。

**边界**：不做 `responseSchema` 精确约束（用 Schema 指令 + `responseMimeType` + 客户端校验）；`Message::$cacheable` 断点在该协议下被忽略（与 OpenAI 一致）；不支持 Gemini Files API 上传流程（自行提供 `fileData`/`inlineData` 或 URL）。

## 3. Azure OpenAI 预设

Azure OpenAI 与 OpenAI 同协议，但 URL 与鉴权不同；`type => 'azure'` 只需替换地址与头：

```php
$relay = RelayFactory::fromArray([
    'providers' => [[
        'name' => 'azure',
        'type' => 'azure',
        'api_key' => getenv('AZURE_OPENAI_KEY'),
        'resource' => 'my-resource',          // → https://my-resource.openai.azure.com
        'deployment' => 'gpt-4o-mini',        // → /openai/deployments/gpt-4o-mini
        'api_version' => '2024-10-21',        // 默认 2024-10-21
        // 或直接给完整部署地址（含 /openai/deployments/<deployment>）：
        // 'base_uri' => 'https://my-resource.openai.azure.com/openai/deployments/gpt-4o-mini',
        // 'headers' => ['X-Tenant' => 'acme'],
    ]],
]);
```

- 请求 URL 为 `{endpoint}/openai/deployments/{deployment}/chat/completions?api-version={api_version}`；流式同样带上 `api-version` 查询串（请求体仍是 OpenAI 的 `stream: true` + `stream_options`）。
- 鉴权默认发送 `api-key: <api_key>` 并移除 `Authorization`；自定义 `headers` 可再次覆盖（例如再加租户头）。
- `base_uri` 已包含 `/openai/deployments/` 时不再要求 `deployment`；只给 `resource` 或 `base_uri` 时必须提供 `deployment`。
- 模型名仍放在 `ChatRequest::$model`，Azure 实际路由到哪个部署由 URL 里的 `deployment` 决定（二者通常一致）。

## 4. Anthropic 补充

```php
['name' => 'claude', 'type' => 'anthropic', 'api_key' => '...',
 'base_uri' => 'https://api.anthropic.com/v1',
 'anthropic_version' => '2023-06-01',     // 可选，默认 2023-06-01
 'headers' => ['X-Tenant' => 'acme']]
```

`anthropic_version` 配置（或自定义 `headers` 里的 `anthropic-version`）会覆盖默认版本头；其余行为（system 顶层化、`tool_use`/`tool_result` 映射、JSON Schema 指令追加、prompt caching 断点）见类注释与 [prompt-caching.md](./prompt-caching.md)。

## 5. 自定义 Provider

实现 `Relay\Contracts\Provider`（`name()` + `chat()`）或 `AsyncProvider`（再加 `chatAsync()` / `stream()`）即可接入任意协议，并自动获得重试、降级、熔断、Guard、cost / trace 与 ResponseCache 能力。也可以传入 `RelayFactory::fromArray` 之外的实例：`$relay->addProvider(new MyProvider(...))`。

## 相关文档

- [配置参考](./configuration.md) — `providers` / `chain` / timeout 等全部配置键
- [可靠性](./reliability.md) — 重试、降级、熔断、上下文超长自动裁剪
- [HTTP 传输层](./http-transport.md) — 内建 cURL / Guzzle / PSR-18，以及自定义 Transport
- [离线示例](../examples/provider-ecosystem.php) — 自定义头、Azure 预设、Gemini 请求与响应（无需 API key）
