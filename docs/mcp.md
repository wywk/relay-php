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

## 4. 安全与边界

- **MCP server 就是可执行代码**：`McpClient::stdio()` 会以当前进程权限启动你给的命令，只连你信任的 server；不要让模型或用户输入决定命令本身。
- 命令不走 shell，但 server 进程会继承当前环境变量（`env` 是在其上合并）。
- 不要跨请求长期复用同一个 client 实例于并发场景：stdio 是单连接、单请求-响应；在 PHP-FPM 里按需创建、用完 `close()` 即可（构造本身零 IO）。

### Phase 1 明确不做的事

- 传输：只有 stdio；Streamable HTTP / SSE 传输留待后续（`McpTransport` 接口已经为此预留）。
- 能力：只做 `tools/list` 与 `tools/call`；`resources`、`prompts`、`roots`、`sampling`、`elicitation` 均未实现，server 发起的请求一律回 `-32601`。
- 通知订阅（如 `notifications/tools/list_changed`）、取消（`notifications/cancelled`）、进度通知、自动重连均未实现；`tools/list` 每次调用实时获取。
- 工具重名：清洗/加前缀后若仍重名，后注册的覆盖先注册的（与 `ToolRegistry` 语义一致）。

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
