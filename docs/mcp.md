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
- **并行说明**：一轮里模型请求多个工具时，Agent 层仍会并行调度；但同一个 `McpClient` 的 stdio 请求是同步一问一答，所以这些调用会被客户端串行化。需要真并行时，给不同 worker/任务各自建一个 client，或等后续异步传输。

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

## 4. 安全与边界

- **MCP server 就是可执行代码**：`McpClient::stdio()` 会以当前进程权限启动你给的命令，只连你信任的 server；不要让模型或用户输入决定命令本身。
- 命令不走 shell，但 server 进程会继承当前环境变量（`env` 是在其上合并）。
- 不要跨请求长期复用同一个 client 实例于并发场景：stdio 是单连接、单请求-响应；在 PHP-FPM 里按需创建、用完 `close()` 即可（构造本身零 IO）。

### 仍未实现的行为（截至 v2.7.0）

- **OAuth 动态授权流程**：认证仍靠静态 headers（`Authorization: Bearer ...` 等）；长连接 GET SSE 目前是 `poll()` 轮询模式而非后台常驻线程（每次 poll 结束会重连）。
- **并发**：`McpClient` 仍是同步一问一答，同一 client 的并发调用会串行化（stdio 与 HTTP 传输均如此）。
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
- [工具调用（手动两轮）](./function-calling.md) — 底层 wire 格式
- [离线示例](../examples/mcp-tools.php) — 启动真实子进程 MCP server，注册工具并跑完一次 Agent 循环
