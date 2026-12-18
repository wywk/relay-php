# OpenAPI → Tools：把现有 REST API 接给 Agent

> v2.15.0 新增 · 零第三方依赖 · 离线可跑示例：[`examples/openapi-tools.php`](../examples/openapi-tools.php)

很多 PHP 后端已经有完整的 REST API（OpenAPI 3 文档）。`Relay\OpenApi\OpenApiToolkit` 把这份文档直接转换成 Relay 的 `Tool` 定义 + HTTP handler：每个 operation 变成一个工具，Agent 调工具时由它按 OpenAPI 描述拼出路径、查询串、请求头与请求体，复用 `Relay\Http\Transport`（默认 cURL，也支持代理 / 私有 CA 选项数组或自定义 Transport），返回原始响应体文本。

```php
use Relay\Agent\ToolRegistry;
use Relay\OpenApi\OpenApiToolkit;

$toolkit = OpenApiToolkit::fromFile(__DIR__.'/openapi.json', [
    'base_url' => 'https://api.example.com/v3',       // 或使用文档里的 servers[0].url
    'security' => ['bearerAuth' => getenv('API_TOKEN')],
    'prefix'   => 'billing_',
]);

// 1) 注册到 ToolRegistry（给 AgentRunner 用）
$toolkit->register($registry);

// 2) 或直接注册到 AgentRunner（只有默认 ToolRegistry 时）
foreach ($toolkit->tools() as $tool) {
    $agent->register($tool, $toolkit->handlers()[$tool->name]);
}

// 3) 不走 Agent 也能直接调用 / 查看工具
echo $toolkit->call('billing_listInvoices', ['status' => 'open']);
foreach ($toolkit->toolNames() as $name => $description) {
    echo $name.' — '.$description."\n";
}
```

也支持 `new OpenApiToolkit($specArray, $options)`、`OpenApiToolkit::fromJson($json, $options)`。**只支持 OpenAPI 3.x 的 JSON 文档**（YAML 请先转成 JSON；Swagger 2.0 不支持会明确报错）。

## 1. 选项

| 选项 | 说明 |
| --- | --- |
| `base_url` | 覆盖 `servers[0].url`（含服务器变量替换后的值）；没传时取 `servers[0].url` 并用 `variables.*.default` 填充模板 |
| `headers` | 默认请求头 `array<string,string>`（例如租户头）；会被 security 头与同名 header 参数覆盖（不区分大小写） |
| `query` | 默认查询参数 `array`，拼在每个请求上 |
| `security` / `credentials` | 安全方案凭证：`schemeName => 'token'` 或 `['token'=>...]` / `['api_key'=>...]` / `['username'=>..., 'password'=>...]` |
| `server_variables` | 覆盖服务器 URL 模板变量：`['env' => 'prod', 'version' => '3']` |
| `client` / `transport` | `Relay\Http\Transport` 实例、Guzzle 客户端、`CurlTransport` 选项数组（`['timeout'=>..., 'proxy'=>..., 'ca_bundle'=>..., ...]`）或 null |
| `timeout` | 请求超时秒数（默认 30）；`client` 数组里的 `timeout` 在未显式传 `timeout` 时生效 |
| `prefix` | 工具名前缀 |
| `include` / `exclude` | 按 operationId 或 `"<method>:<path>"`（如 `get:/pets/{petId}`）过滤，不区分大小写 |
| `tags` | 只保留带指定 tag 的 operation |
| `include_deprecated` | 是否包含 `deprecated: true` 的 operation（默认 `true`） |
| `max_response_chars` | 大于 0 时截断超长响应体，末尾加 `... [truncated]`（默认 0 不截断） |

## 2. 映射规则

### 工具名与描述

- 工具名优先取 `operationId`，否则由 `method + path` 生成（如 `get /pets/{petId}` → `get_pets_petId`，`GET /` → `get_root`）。
- 非 `[A-Za-z0-9_-]` 字符替换为 `_`，首尾 `_-` 去掉，超过 64 字符截断；重名自动追加 `_2`、`_3`……；最后拼上 `prefix`。
- 描述拼接 `summary` 与 `description`（都有且不同则换行分隔）；都没有时用 `"GET /path"`。

### 参数（path / query / header）

- 每个参数成为工具 JSON Schema 的顶层属性；`in: path` 一律进入 `required`，其他参数遵循 `required: true`。
- `cookie` 参数忽略（不映射为工具参数）。
- 参数 schema 中的本地 `$ref`（`#/components/...`）会被内联；递归 schema 会在成环处替换成 `{type: "object", description: "Recursive reference to ..."}`，保证生成的 schema 有限且可序列化。
- 路径模板里出现但未声明的 `{placeholder}` 自动补成 required string 参数，避免拼 URL 时漏占位符。
- 同名参数出现在不同位置时，后者加位置前缀（如 `query_id`）避让。

### 请求体（requestBody）

- 内容类型优先级：`application/json` → 任意名含 `json` 的类型 → `application/x-www-form-urlencoded` → 第一个 content 类型。
- 若 schema 是 object 且属性名与已有参数**不冲突**：属性**扁平化**到工具顶层参数（LLM 最自然）；`requestBody.required` 为 true 时，body schema 里的 `required` 字段也进入工具 required。
- 若属性名冲突或 schema 不是 object：整个请求体作为单个 `body` 属性暴露（再冲突则 `body_2`……），`requestBody.required` 为 true 时 `body` 进入 required。
- 扁平化 / `body` 的值按内容类型编码：json 系列 `json_encode`；`application/x-www-form-urlencoded` 用 `http_build_query`。

### 服务器与安全

- 根 `servers[0].url`（支持 `{variable}` 模板与 `server_variables`）；operation 或 path item 自带 `servers` 时优先，相对路径会拼上根 base 的 origin。
- `security`：operation 级 `security` 覆盖根配置；`security: []` 表示显式关闭认证。多个备选要求（数组元素）中，选择**第一个能由 `security` 选项完全满足**的方案。
- 支持的安全方案：`apiKey`（header / query / cookie）、`http`（`bearer`、`basic`）、`oauth2` / `openIdConnect`（按 Bearer token 发送）。缺凭证的方案会跳过，不会中断工具生成。

### 请求构建细节

- 路径参数 `rawurlencode` 后替换 `{name}`。
- query 参数：标量直接编码；数组默认按 `key=a&key=b` 重复（OpenAPI `explode: false` 时用 `key=a,b`）；关联数组默认 `key[a]=v` 形式，`style: deepObject` 用 `key[a]=v` 括号形式；`true`/`false` 编码为字符串。
- header 参数覆盖同名默认头 / security 头；未显式提供 `Accept` 时默认 `application/json`。
- 必填参数缺失在发请求前抛 `OpenApiException`，不会浪费一次网络调用。

## 3. 错误与返回值

- 成功返回原始响应体文本（JSON 保持 JSON 字符串，不二次包装）；204 / 空 body 返回空字符串。
- 非 2xx 抛 `Relay\OpenApi\OpenApiException`：消息含 `HTTP <status>` 与响应摘要；`status()` 返回状态码，`responseBody()` 返回原始响应体。
- 网络错误（`TransportException`）同样包成 `OpenApiException`，`status()` 可能为 null，`getPrevious()` 保留原异常。
- 经 `ToolRegistry` 调用时，异常会按既有约定变成 `{"error": "Tool \"...\" failed: ..."}` 回填给模型，Agent 循环继续。

## 4. 边界

- 仅 OpenAPI 3.x JSON；不支持 YAML、Swagger 2.0、外部 `$ref`（只解析文档内 `#/...`）、`multipart/form-data` 文件上传、OpenAPI callbacks / links / webhooks。
- 不解析响应 schema：返回值就是原始 body；需要结构化结果时由模型或调用方自行解析，或用 `max_response_chars` 控制长度。
- 不支持 `operationId` 级别的服务器变量以外的高级服务器组合；如有特殊签名（AWS SigV4、自定义 HMAC）请用自定义 `Relay\Http\Transport` 包装 `CurlTransport` 实现。

## 相关文档

- [离线示例 openapi-tools.php](../examples/openapi-tools.php) — 生成工具、注册到 ToolRegistry、脚本化 Pet API 调用与错误回填
- [Agent 工具循环](./agent.md) — 工具定义、并行执行、审批与错误回填
- [HTTP 传输](./http-transport.md) — `client` 选项数组、代理 / 私有 CA / 超时与自定义 Transport
