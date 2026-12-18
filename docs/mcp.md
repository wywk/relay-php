# MCP 客户端：把 MCP server 的工具接进 Agent

> v2.1.0 新增 · 零第三方依赖（内建 stdio 传输，基于 `proc_open` + 行分隔 JSON-RPC 2.0）
> 离线可跑示例：[`examples/mcp-tools.php`](../examples/mcp-tools.php)

MCP（Model Context Protocol）server 已经提供了现成的工具。此前要把这些工具交给 `AgentRunner`，你得自己写协议握手、进程管道，再把每个工具翻译成 `Tool` + handler。`Relay\Mcp` 把这段接起来：**发现工具（`tools/list`）→ 注册成 Relay `Tool`（`McpToolBridge`）→ 模型调用时转发 `tools/call`**，全部复用 Agent 已有的循环、护栏和错误回填。

## 1. 快速上手

```php
use Relay\Mcp\McpClient;
use Relay\Mcp\McpToolBridge;

// 启动任意本地 MCP server（stdio），参数走参数向量，不经过 shell
$mcp = McpClient::stdio(
    ['npx', '-y', '@modelcontextprotocol/server-filesystem', '/tmp'],
    ['timeout' => 30.0]                 // 单个 JSON-RPC 请求的超时秒数
);

try {
    $agent = $ai->agent(['max_turns' => 8]);

    // 一次注册全部工具（也可只注册子集 / 加前缀）
    $count = (new McpToolBridge($mcp, ['prefix' => 'fs_']))->register($agent);

    $result = $agent->run('帮我看看 /tmp 下有哪些 markdown 文件，并总结第一个文件');

    // 直接调客户端也可以
    // $tools  = $mcp->listTools();                       // list<McpTool>
    // $result = $mcp->callTool('read_file', ['path' => '/tmp/a.md']);
    // echo $result->text();
} finally {
    $mcp->close();                       // 关闭 stdin → 等待退出 → 必要时终止子进程
}
```

不想用 Agent，只想拿工具清单或直接调用：

```php
$mcp = McpClient::stdio(['php', 'mcp-server.php']);
foreach ($mcp->listTools() as $tool) {
    echo $tool->name.' — '.$tool->description.PHP_EOL;   // $tool->inputSchema 是 JSON Schema
}
$result = $mcp->callTool('get_weather', ['city' => '北京']);
echo $result->text();                 // 多段 text 用换行拼接；image 等二进制只留占位符
$mcp->close();
```

## 2. 协议与生命周期

```
McpClient                                                MCP server (stdio)
   |-- initialize {protocolVersion, capabilities:{}, clientInfo} -->|
   |<------------- result {protocolVersion, capabilities, serverInfo} -|
   |-- notifications/initialized (无 id) ---------------------------->|
   |-- tools/list [cursor] ----------------------------------------->|
   |<------------- result {tools, nextCursor?} -----------------------|
   |-- tools/call {name, arguments} -------------------------------->|
   |<------------- result {content, isError?, structuredContent?} ----|
```

- **懒握手**：构造 `McpClient` 只保存配置，不启动进程、不发 IO；第一次 `listTools()` / `callTool()` / `initialize()` 才做 `initialize` → `notifications/initialized`。`initialize()` 可重复调用，返回缓存结果。
- **协议版本**：默认请求 `2025-06-18`（可用 `protocol_version` 改）；server 协商回来的版本通过 `protocolVersion()` 读取。
- **serverInfo 图标默认去掉**：`serverInfo.icons` 是纯展示字段（SVG/PNG 的 base64 data URI，例如 server-everything 2.4.1 会带两个 SVG），Relay 不渲染它们，因此默认从 `initialize()` 返回值与 `serverInfo()` 里移除 `serverInfo.icons`；需要原样透传时构造传 `['include_icons' => true]`。
- **分页**：`listTools()` 自动跟随 `nextCursor` 取完全部页（最多 100 页，并对重复 cursor 做了防环）。
- **通知与服务端请求**：等待响应期间收到无 `id` 通知直接跳过；收到 server 发起的请求（如 `sampling/createMessage`）会回复 JSON-RPC 错误 `-32601`，不会让对方一直等。
- **超时**：`timeout` 是**单个请求**的总时限，覆盖发送后等待响应的全过程；超时抛 `McpException`（消息含 `timed out`）。
- **错误**：server 返回 JSON-RPC `error` 对象时抛 `McpException`，`rpcCode()` / `rpcData()` 保留原始 `code` 与 `data`。
- **空 arguments**：`callTool($name, [])` 会把 `arguments` 编码成 JSON `{}`（而不是 `[]`），符合协议对象要求。
- **工具级失败**：`tools/call` 结果为 `isError: true` 不算协议错误——`callTool()` 照常返回 `McpToolResult`；只有通过 `McpToolBridge` 注册时才会把它转成异常以触发 Agent 的错误回填。

### 传输：`StdioTransport`

`McpClient::stdio()` 的 `$command` 接受两种形式：

```php
// 1) 参数向量
McpClient::stdio(['php', 'server.php']);

// 2) 配置数组
McpClient::stdio([
    'command' => 'npx',
    'args'    => ['-y', '@modelcontextprotocol/server-filesystem', '/tmp'],
    'cwd'     => '/srv/app',              // 可选
    'env'     => ['NODE_NO_WARNINGS' => '1'], // 可选，合并到当前环境变量之上
], ['timeout' => 30.0]);
```

行为细节（都写进了代码注释）：

- 进程通过 `proc_open()` 以**参数向量**启动，**不经过 shell**，参数里的空格和元字符不会被解释。
- stdout 非阻塞 + `stream_select()`：每次 `receive()` 都受调用方超时约束，不会在死掉的 server 上挂死。
- stderr 持续排空并保留最后 4 KB；失败消息会附上 `Server stderr: …`，也避免 server 日志写满管道把子进程卡住。
- **stdout 只允许 JSON-RPC 行**：出现非 JSON 行视为协议违规，抛 `McpException`（server 的日志应该写 stderr）。
- `close()` 幂等：先关闭 stdin（多数 server 的 EOF 退出信号），短暂等待进程退出，必要时 SIGTERM → SIGKILL，最后 `proc_close()`，不留孤儿子进程；`__destruct()` 也会调用它。
- 依赖 `proc_open`；在禁用危险函数的托管环境里无法使用 stdio 传输（可自行实现 `McpTransport` 注入任意传输，测试里就是用它做内存桩）。

## 3. 桥接进 Agent：`McpToolBridge`

```php
$bridge = new McpToolBridge($mcp, [
    'prefix'  => 'fs_',              // 可选：暴露给模型的名字加前缀
    'only'    => ['read_file'],      // 可选：只注册这些 MCP 原始工具名
    'exclude' => ['write_file'],     // 可选：排除这些 MCP 原始工具名
]);
$count = $bridge->register($agent);   // AgentRunner 或 ToolRegistry
$tools = $bridge->tools();            // list<Relay\DTO\Tool>，不注册只拿定义
```

- **名称映射**：`inputSchema` 原样作为 `Tool::$parameters`；没有 `description` 时用暴露名兜底；暴露名中 `[A-Za-z0-9_-]` 以外的字符替换为 `_`，而 `tools/call` 始终使用 **MCP 原始名字**（`get.weather` → 暴露为 `svc_get_weather`，调用仍发 `get.weather`）。
- **结果转文本**：`McpToolResult::text()` 把 content blocks 展平——`text` 原样、多段用换行拼接；`image` / `audio` 变成 `[image image/png]` 这类占位符（不会把 base64 灌进 prompt）；`resource` 有内嵌文本就用文本，否则留 `[resource uri]`；`resource_link` 留 `[resource_link 名称 uri]`；content 为空时回退到 `structuredContent` 的 JSON。
- **错误语义**：`isError: true` → handler 抛 `McpToolException` → `ToolRegistry` 捕获后把 `{"error":"Tool \"…\" failed: MCP tool \"…\" returned an error: …"}` 喂回模型，循环继续，模型可以改调用或放弃——与手写工具异常的回填行为完全一致。
- **并行说明**：一轮里模型请求多个工具时，Agent 层会并行调度；v2.14.0 起 `HttpTransport` 支持并发请求，`McpToolBridge` 的 handler 会自动返回 Promise，多个 `tools/call` 通过 `curl_multi` 真正并行（见 3·七）。同一个 `McpClient` 的 stdio 请求仍是同步一问一答，会被客户端串行化；需要真并行时给不同 worker/任务各自建一个 client，或改用 HTTP 传输。

## 3·五、Phase 2：HTTP 传输、通知工具刷新、resources / prompts（v2.3.0）

### Streamable HTTP 传输（`HttpTransport`）

```php
use Relay\Mcp\McpClient;

$client = McpClient::http('https://mcp.example.com/mcp', [
    'headers' => ['Authorization' => 'Bearer YOUR_TOKEN'],  // 静态鉴权头
    'timeout' => 30.0,
    // 'transport' => $customRelayHttpTransport,            // 可注入 Relay\Http\Transport
]);
```

- 复用 `Relay\Http\Transport`（默认 `CurlTransport`，零新增依赖，可注入测试桩）；单端点 POST；请求头 `Accept: application/json, text/event-stream`、`MCP-Protocol-Version`，`initialize` 响应头里的 `Mcp-Session-Id` 会自动回传到后续请求，`close()` 时尽力 `DELETE` 结束会话。
- 响应按 `Content-Type` 解析：`application/json` 直接解码；`text/event-stream` 解析 `data:` 多行帧（忽略注释/心跳），一帧里夹带的响应与通知都会排队；JSON-RPC 批响应也支持。
- 客户端通知（无 id，如 `notifications/initialized`）POST 后接受 2xx/202；非 2xx 响应与非法 body 统一抛 `McpException`（带 HTTP 状态码，存于 `rpcCode()` 与消息中）。
- 同步语义与 stdio 相同：`send()` 完成 HTTP 交换并把消息放入队列，`receive()` 依次取出；单次 `callTool` 的 `timeout` 选项会同时作用于 HTTP 传输超时（若传输提供 `setTimeout()/timeout()`）。

### 通知订阅与工具动态刷新

- `McpClient::onNotification(callable $handler)`：订阅所有无 id 通知（`notifications/progress`、`notifications/tools/list_changed`、日志等）；handler 抛错会被吞掉，不影响协议循环。
- `drainNotifications(?string $method = null): array`：取出并清空已缓冲通知（可按方法过滤）；`pollNotifications(float $timeout = 0.0)` 可在不发请求时读取传输层待处理消息（适合 HTTP 响应后残留的通知或 stdio 主动推送）。
- `McpToolBridge::sync($target)`：重新拉取 `tools/list` 并做差异同步——新增/覆盖变更工具、移除自己注册过但已消失（或被 `only/exclude` 过滤掉）的工具，**不动用户手工注册的工具**；返回 `['added'=>..,'updated'=>..,'removed'=>..]`。`isDirty()` 在收到 `notifications/tools/list_changed` 后为 true，`syncIfDirty($target)` 仅脏时同步。
- `AgentRunner` 现在**每轮重新读取** `ToolRegistry::definitions()`，并新增 `before_turn` 钩子，把动态刷新接进循环只需：

```php
$bridge = new McpToolBridge($mcp);
$agent = $ai->agent([
    'before_turn' => static function (int $turn) use ($bridge, &$agent): void {
        $bridge->syncIfDirty($agent);
    },
]);
$bridge->register($agent);
```

### resources / prompts（只读）

- `listResources(): list<McpResource>`（`uri / name / description / mimeType`，自动分页）；`readResource(string $uri): list<McpResourceContent>`（`text` 或 base64 `blob`，`isText()` / `asString()`）。
- `listPrompts(): list<McpPrompt>`（`name / description / arguments[]`，自动分页）；`getPrompt(string $name, array $arguments = []): McpPromptResult`（`description`、`messages: list<McpPromptMessage>`，`message->text()` 复用 content block 展平规则，`prompt->text()` 输出 `role: text` 行）。
- 未按 capability 预检查：server 不支持对应方法时会原样抛出 JSON-RPC 错误（通常 `-32601`）。

### `callTool` 选项

```php
$result = $client->callTool('long_task', ['x' => 1], [
    'timeout' => 120.0,                          // 本次调用单独的超时（秒）
    'progress_token' => 'my-token',              // 写入 params._meta.progressToken
    'on_progress' => function (array $params): void {
        // $params: progress / total / message ...
    },
]);
```

- 未显式传 `progress_token` 但传了 `on_progress` 时自动生成 token；只回调匹配该 token 的 `notifications/progress`；请求结束自动注销回调。
- 取消：见下节 Phase 3。

## 3·六、Phase 3：双向请求、取消与 GET SSE 轮询（v2.7.0）

### server 发起的请求（`onRequest`）

```php
$client->onRequest('roots/list', static function (array $params): array {
    return ['roots' => [['uri' => 'file:///workspace', 'name' => 'workspace']]];
});
$client->onRequest('sampling/createMessage', static function (array $params): array {
    // 调用自家模型生成结果后返回 {role, content, model, stopReason, ...}
});
$client->onRequest('elicitation/create', static function (array $params): array {
    return ['action' => 'accept', 'content' => ['confirm' => true]];
});
```

- 注册回调收到解码后的 `params`，返回值作为 JSON-RPC `result`（`null` / `[]` 编码为 `{}`）；抛 `McpException` 时按它的 `rpcCode()` / `rpcData()` 回错误对象，其他异常回 `-32603`。
- `ping` 内建默认回 `{}`（可用 `onRequest('ping', ...)` 覆盖）；未注册的方法仍回 `-32601`。
- 无论是等待普通响应期间收到的 server 请求，还是通过 `pollNotifications()` / `HttpTransport::poll()` 在后台流收到的，都会自动分发并回复。HTTP 传输下对 server 请求的回复（带 id、无 method 的响应）按通知方式 POST 并接受 2xx/202，不会被误判为新请求。

### 取消（`notifications/cancelled`）

- 请求超时（默认行为，`'cancel_on_timeout' => false` 可关闭）会自动发送 `notifications/cancelled`，`params = {requestId, reason}`，随后照常抛超时 `McpException`；发送失败不会掩盖超时异常。
- `$client->cancel($requestId, $reason)` 可手动取消某个请求 id。

### HTTP GET SSE 后台流轮询（`HttpTransport::poll`）

```php
$transport = new HttpTransport('https://mcp.example.com/mcp', [
    'headers' => ['Authorization' => 'Bearer ...'],
    'timeout' => 30.0,
]);
$client = new McpClient($transport);
$client->initialize();

$notifications = $client->pollNotifications(5.0); // 在 5 秒窗口内等待推送并分发 server 请求
```

- `HttpTransport::poll(float $timeout = 1.0): ?array`：向端点发 `GET`（`Accept: text/event-stream`），携带 `Mcp-Session-Id`、`MCP-Protocol-Version`、自定义头以及上次 SSE `id:` 记下的 `Last-Event-ID`，读取 SSE 帧直到拿到一条消息或超时；超时/连接中断返回 `null` 并递增 `reconnectCount()`，下次调用自动重连带 `Last-Event-ID`；HTTP 4xx/5xx 抛 `McpException`（带状态码）。`lastEventId()` / `reconnectCount()` / `lastPollError()` 可用于观测。
- `McpClient::pollNotifications($timeout)`：`$timeout > 0` 且传输提供 `poll()` 时走阻塞轮询；否则退回 `receive($timeout)`；返回期间收集到的通知数组，遇到 server 请求自动回复。
- **仍是同步轮询**：没有后台线程/常驻协程，需要调用方在轮次间隙主动 `pollNotifications()`（例如 `AgentRunner` 的 `before_turn` 钩子里顺手轮询一次）；每次 `poll()` 结束都会关闭当前 GET 流，下一次重新连接。

## 3·七、Phase 4：OAuth 授权、令牌刷新与并发请求（v2.14.0）

> 零新增依赖：OAuth 客户端与并发传输都建在 `Relay\Http`（默认 `CurlTransport`）之上
> 离线可跑示例：[`examples/mcp-oauth.php`](../examples/mcp-oauth.php)

### OAuth 客户端（`Relay\Mcp\OAuth\OAuthClient`）

`OAuthClient` 是 `McpClient::http()` / `HttpTransport` 的动态令牌来源：每个请求前提供有效 Bearer token，收到 HTTP 401 时刷新令牌并重放一次。支持两种授权方式：

```php
use Relay\Mcp\McpClient;
use Relay\Mcp\OAuth\FileTokenStore;
use Relay\Mcp\OAuth\OAuthClient;

// 机器对机器：client_credentials，无交互
$oauth = new OAuthClient([
    'resource'      => 'https://mcp.example.com/mcp',   // 也是 RFC 8707 resource 参数
    'client_id'     => 'my-service',
    'client_secret' => '...',
    'grant_type'    => 'client_credentials',            // 没存令牌时自动换取，过期自动重取
    'scope'         => ['mcp:tools'],
    'store'         => new FileTokenStore('/var/lib/app/mcp-oauth.json'),
]);
$client = McpClient::http('https://mcp.example.com/mcp', [
    'oauth'   => $oauth,     // token_provider 的别名
    'timeout' => 30.0,
]);
```

交互式授权码 + PKCE（S256，MCP 规范要求）：

```php
$oauth = new OAuthClient([
    'resource'     => 'https://mcp.example.com/mcp',
    'client_id'    => '...',
    'redirect_uri' => 'http://localhost:8765/callback',
    'scope'        => 'mcp:tools',
    'store'        => new FileTokenStore('/var/lib/app/mcp-oauth.json'),
    'refresh_skew' => 60,                              // 距过期 60 秒内就提前刷新
]);

// 1) 生成授权 URL + PKCE（同一进程内自动记住 state -> code_verifier）
$pending = $oauth->beginAuthorization();
header('Location: '.$pending['url']);                 // ['url', 'state', 'code_verifier']
// 多进程 / 无状态回调时自行保存 state 与 code_verifier，并显式传回
$pending = $oauth->beginAuthorization(['state' => $savedState, 'code_verifier' => $savedVerifier]);

// 2) 回调里用 code (+ state) 换令牌并写入 store
$token = $oauth->exchangeCode($_GET['code'], $_GET['state']);
// 无状态写法：$oauth->exchangeCode($code, null, $savedVerifier, $redirectUri);

// 3) 之后照常创建 MCP client
$client = McpClient::http('https://mcp.example.com/mcp', ['oauth' => $oauth]);
```

- **元数据发现**：未显式配置端点时按 MCP 授权规范自动发现——先读 RFC 9728 受保护资源元数据（`<origin>/.well-known/oauth-protected-resource<path>`，再退回根路径；也可用 `resource_metadata_url` 直接指定），从 `authorization_servers[0]` 得到授权服务器，再依次尝试 RFC 8414 `/.well-known/oauth-authorization-server...` 与 OpenID Connect `/.well-known/openid-configuration...`。结果缓存于实例内存；显式传入的 `token_endpoint` / `authorization_endpoint` / `registration_endpoint` 优先于发现值，只配了端点时不会触发发现。
- **动态客户端注册（RFC 7591）**：`$oauth->registerClient(['client_name' => 'My App'])` 向发现的 `registration_endpoint` POST 注册，自动记住返回的 `client_id` / `client_secret`（之后发起授权码流程或刷新会按 `token_endpoint_auth_methods_supported` 选择 `client_secret_basic` / `client_secret_post` / `none`，默认有 secret 走 Basic）。
- **PKCE 工具**：`OAuthClient::createPkce()` 返回 `['code_verifier', 'code_challenge']`；`OAuthClient::codeChallenge($verifier)` 计算 S256；`beginAuthorization()` 的 `$pending` 含 `url` / `state` / `code_verifier`；`extra_params` 可追加自定义查询参数（如 `prompt=consent`）。
- **令牌刷新与轮换**：`refresh(?OAuthToken $token = null)` 用 `refresh_token` 换新令牌；若服务端轮换 refresh token 则保存新值，未返回则沿用旧值；`accessToken()` 在令牌过期或距过期不足 `refresh_skew`（默认 60 秒）时自动刷新；没有过期时间（`expires_at` 为空）的令牌视为长期有效。响应可带 `expires_in` 或持久化的 `expires_at`。
- **401 刷新并重试一次**：`HttpTransport` 收到 401 会调用 `refreshAfterUnauthorized($failedToken)`——若 store 里的令牌已被其他进程刷新（与失败令牌不同且未过期）直接复用；否则刷新（或重新走 `client_credentials`）；拿不到新令牌就抛出带原因的 `McpException`，不会死循环重试。同步 `send()`、GET SSE `poll()`、并发 `sendRequestAsync()` 三条路径行为一致。
- **令牌存储**：`TokenStore` 接口（`load` / `save` / `clear`，按 key 隔离，默认 key 为 resource URL，可用 `store_key` 覆盖）。内置 `ArrayTokenStore`（进程内）与 `FileTokenStore`（JSON 文件，0600 权限、临时文件 + 原子 rename、损坏文件按无令牌处理、自动建目录）。需要 Redis/数据库时实现 `TokenStore` 即可。并发刷新同一轮换令牌可能竞争，建议单进程刷新或容忍重新授权。
- **自定义令牌来源**：实现 `Relay\Mcp\OAuth\TokenProvider`（`accessToken()` + `refreshAfterUnauthorized(?string $failedToken)`）即可接入 vault / DPoP / 外部刷新；`HttpTransport` 的 `token_provider` 选项也接受无参 callable（每次请求调用，401 后再调用一次并重试；无法强制刷新时请用 `TokenProvider`）。
- **错误语义**：令牌端点非 2xx 或返回 `error` 时抛 `McpException`，消息包含 HTTP 状态、`error`、`error_description`，`rpcCode()` 为 HTTP 状态码；发现全部失败时消息带最后一次探测的错误。**实现边界**：未内建浏览器回调服务器与本地重定向页（由应用层完成跳转和回调），设备码授权、JWT 校验、DPoP 未包含；所有令牌请求走配置的 `Relay\Http\Transport`（`transport` 选项，默认 `CurlTransport`，支持代理 / 私有 CA 选项数组或自定义 Transport）。

### 并发请求（`callToolAsync` / `callTools` / `callToolsSettled`）

`HttpTransport` 实现可选能力接口 `AsyncMcpTransport::sendRequestAsync()`：通过 `Transport::sendAsync()`（`CurlTransport` 下即 `curl_multi`）发起非阻塞 POST，返回 `Relay\Async\PromiseInterface`，响应支持 JSON、SSE 或 JSON-RPC 批响应；等待多个 Promise 时由 promise tick 驱动所有在途请求一起前进。

```php
use Relay\Mcp\McpClient;

$client = McpClient::http('https://mcp.example.com/mcp', ['oauth' => $oauth]);

// 一次并发调用多个工具，结果按输入顺序返回
$results = $client->callTools([
    ['name' => 'search_docs', 'arguments' => ['q' => 'oauth']],
    ['name' => 'get_weather', 'arguments' => ['city' => '北京'], 'timeout' => 10.0],
    ['name' => 'list_files',  'arguments' => ['path' => '/tmp']],
]);
foreach ($results as $result) {
    echo $result->text();
}

// 单个非阻塞调用
$promise = $client->callToolAsync('read_file', ['path' => '/tmp/a.md']);
$result  = $promise->wait();                 // McpToolResult；失败抛 McpException

// 只要部分成功、不整体抛错：逐项返回 fulfilled / rejected 状态
$settled = $client->callToolsSettled($calls);
// $settled[$i] = ['state' => 'fulfilled', 'result' => McpToolResult]
//             | ['state' => 'rejected',  'error'  => McpException]
```

- **并发语义**：`callTools($calls)` 先完成（可能懒触发的）握手，然后按输入顺序返回 `McpToolResult` 列表；任意调用失败时，等全部请求结束后按输入顺序抛出第一个 `McpException`。`callToolsSettled()` 不因单个调用失败抛错（入参校验错误仍在发送前抛出），每项为 `['state' => 'fulfilled', 'result' => ...]` 或 `['state' => 'rejected', 'error' => ...]`。每个调用有自己的 JSON-RPC id，响应按 id 对齐而非完成顺序；缺失响应、JSON-RPC `error`（保留 `rpcCode()` / `rpcData()`）、传输失败都会落到对应项。
- **单次调用选项**：每个 call 支持 `name` / `arguments` / `timeout`（秒，覆盖该请求的传输超时）；`callToolAsync($name, $arguments, ['timeout' => ...])` 同样支持 `timeout`。并发路径不流式回调 `on_progress`——传入 `on_progress` 时 `callToolAsync()` 自动退回同步 `callTool()`（进度回调照常工作）。
- **传输降级**：传输未实现 `AsyncMcpTransport`（如 `StdioTransport` 或自定义 `McpTransport`）时，`supportsConcurrency()` 返回 false，`callToolAsync()` 立即同步执行并返回已完成的 Promise，`callTools()` / `callToolsSettled()` 顺序调用，结果与返回结构完全一致，只是没有加速。
- **Agent 并行工具轮自动受益**：`McpToolBridge` 在 `supportsConcurrency() === true` 且 `parallel` 选项为 true（默认）时，注册的 handler 返回 Promise；`AgentRunner` 在一轮里并发调度多个 MCP 工具时会真正同时发出 `tools/call`（返回 `McpToolException` 的工具错误会以 rejected promise 进入既有错误回填逻辑）。`new McpToolBridge($client, ['parallel' => false])` 可强制同步 handler。

## 4. 安全与边界

- **MCP server 就是可执行代码**：`McpClient::stdio()` 会以当前进程权限启动你给的命令，只连你信任的 server；不要让模型或用户输入决定命令本身。
- 命令不走 shell，但 server 进程会继承当前环境变量（`env` 是在其上合并）。
- 不要跨请求长期复用同一个 client 实例于并发场景：stdio 是单连接、单请求-响应；在 PHP-FPM 里按需创建、用完 `close()` 即可（构造本身零 IO）。HTTP 传输的并发请求只在同一进程内同时驱动，跨 worker 仍各自持有 client。
- **OAuth 令牌即凭证**：`FileTokenStore` 以 0600 权限落盘，仍应放在应用私有目录、不要提交到版本库；生产环境务必走 HTTPS，`redirect_uri` 用本机回环或已登记地址，`state` 与 `code_verifier` 要绑定到当前用户会话（防 CSRF / 授权码注入）。刷新令牌轮换期间避免多进程同时刷新同一 key。

### 边界与未内建行为（截至 v2.14.0）

- **OAuth**：已内置授权码 + PKCE、client_credentials、刷新与 401 重试、元数据发现、动态客户端注册与令牌存储；未内建浏览器回调服务器、设备码流程、JWT 校验与 DPoP。长连接 GET SSE 仍是 `poll()` 轮询模式而非后台常驻线程（每次 poll 结束会重连）。
- **并发**：HTTP 传输可并发发请求（`callTools` / `callToolAsync` / `McpToolBridge` 并行工具轮）；`StdioTransport` 仍是单管道一问一答，按顺序执行。并发路径不流式回调 `on_progress`。
- 工具重名：清洗/加前缀后若仍重名，后注册的覆盖先注册的（与 `ToolRegistry` 语义一致）。
- server 发起的 `sampling` / `roots` / `elicitation` 请求协议层已打通（`onRequest`），但 Relay 不内建采样/审批 UI 逻辑，需要应用提供对应回调。

## 真实 server 冒烟验证

仓库自带 `tools/mcp-smoke.php`（手动运行、不进 CI，CI 依赖内嵌的假 server 保持离线可复现）：对官方参考 server `@modelcontextprotocol/server-everything` 与 `@modelcontextprotocol/server-filesystem` 实际走一遍握手、工具发现、文本与图片结果展平、未知工具错误、`isError` 回填、`McpToolBridge` 注册到 AgentRunner、真实文件读写，以及 `close()` 后的进程回收检查。

```bash
npm install -g @modelcontextprotocol/server-everything @modelcontextprotocol/server-filesystem
php tools/mcp-smoke.php
```

最新版 server 需要 Node >= 24；较早的 1.0.0 版本可在 Node 16+ 运行。已在 PHP 7.4（Node 16 + server 1.0.0）与 PHP 8.2（Node 24 + server 2.4.1 / 2.4.3）上各跑通 14 项检查，协议版本均为 `2025-06-18`。

## 相关文档

- [Agent 工具循环](./agent.md) — 工具注册、并行执行、审批钩子、会话持久化
- [MCP server](./mcp-server.md) — 反方向：把 Relay 工具 / 资源 / 提示词发布成 MCP server（stdio 与 Streamable HTTP）
- [工具调用（手动两轮）](./function-calling.md) — 底层 wire 格式
- [离线示例 mcp-tools.php](../examples/mcp-tools.php) — 启动真实子进程 MCP server，注册工具并跑完一次 Agent 循环
- [离线示例 mcp-oauth.php](../examples/mcp-oauth.php) — OAuth 发现 / PKCE / 令牌刷新 + 401 重试 + 并发 `callTools`（脚本化传输，无需网络）
