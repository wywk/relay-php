# MCP Server：把 Relay 工具暴露给外部 MCP 客户端

> v2.15.0 新增 · 零第三方依赖 · 离线可跑示例：[`examples/mcp-server.php`](../examples/mcp-server.php)

前面 [MCP 客户端](./mcp.md) 解决的是「让 Relay 的 Agent 用上 MCP server 的工具」。这一篇是反方向：**把 Relay 的 `Tool` / `ToolRegistry` / 业务能力发布成一个 MCP server**，让 Claude Desktop、Cursor 或另一个 `Relay\Mcp\McpClient` 通过标准 MCP 协议（JSON-RPC 2.0）发现并调用你的工具、读取资源、渲染提示词。

核心类都在 `Relay\Mcp` 下：

| 类 | 作用 |
| --- | --- |
| `McpServer` | 协议处理核心：注册 tools / resources / prompts，`handle()` 处理单条 JSON-RPC，`serve()` 驱动消息循环 |
| `McpServerTransport` | 服务端传输接口（`receive` / `send` / `eof` / `close`），可自定义 |
| `StdioServerTransport` | 内置 stdio 传输：STDIN 非阻塞读、STDOUT 逐行写 JSON-RPC |
| `McpServerHttp` | 无状态 Streamable HTTP 入口：把 `Relay\Http\HttpRequest` 变成 `HttpResponse` |

## 1. 快速上手

### stdio server（给 Claude Desktop / Cursor / 命令行客户端）

```php
use Relay\Mcp\McpServer;
use Relay\Mcp\StdioServerTransport;

$server = new McpServer([
    'name' => 'my-app',
    'version' => '1.0.0',
    'instructions' => 'Use echo for testing; docs tools search the handbook.',
]);

$server->tool(
    'echo',
    'Echo text back',
    [
        'type' => 'object',
        'properties' => ['text' => ['type' => 'string']],
        'required' => ['text'],
    ],
    static function (array $arguments): string {
        return (string) ($arguments['text'] ?? '');
    }
);

$server->serve(new StdioServerTransport());   // 阻塞运行，直到客户端关闭 stdin
```

MCP 客户端配置里写 `php /path/to/server.php` 即可。注意：**STDOUT 只留给 JSON-RPC**，日志一律写 STDERR（`fwrite(STDERR, ...)`）。

### 发布已有的 Relay `ToolRegistry`

```php
use Relay\Agent\ToolRegistry;
use Relay\Mcp\McpServer;

/** @var ToolRegistry $registry 你的工具注册表 */
$server = new McpServer(['name' => 'billing', 'version' => '2.0.0']);
$count = $server->addToolsFrom($registry, [
    'prefix'  => 'billing_',          // 暴露名加前缀
    'only'    => ['create_invoice'],  // 只暴露这些原始名字（可选）
    'exclude' => ['delete_everything'], // 排除这些原始名字（可选）
]);
```

`addToolsFrom()` 读取 `ToolRegistry::definitions()` 与 `handlers()`，保留 description / JSON Schema；handler 返回 `Relay\Async\PromiseInterface` 时会自动 `wait()`，所以 `McpToolBridge` 注册的异步 MCP 工具也能再被发布出去。

### Streamable HTTP 入口（Laravel / Symfony / 原生 PHP）

```php
use Relay\Http\HttpRequest;
use Relay\Mcp\McpServerHttp;

$http = new McpServerHttp($server);
$response = $http->handle(new HttpRequest(
    $_SERVER['REQUEST_METHOD'],
    '/mcp',
    ['Content-Type' => $_SERVER['CONTENT_TYPE'] ?? ''],
    (string) file_get_contents('php://input')
));

http_response_code($response->status());
foreach ($response->headers() as $name => $value) {
    header($name.': '.$value);
}
echo $response->body();
```

也可以直接用 `handleRaw('POST', $rawBody)`；框架里把路由 `/mcp` 指向这段代码即可。该入口是**无状态**的（不签发 `Mcp-Session-Id`），适合 PHP-FPM / 多实例部署。

## 2. 注册能力

### tools

- `tool(string $name, string $description, array $inputSchema, callable $handler): self`：快捷注册。
- `addTool(Relay\DTO\Tool $tool, callable $handler): self`：注册现成 `Tool`。
- `addToolsFrom(ToolRegistry $registry, array $options = []): int`：批量发布。

handler 收到解码后的 `arguments` 数组，返回值会被规范成 MCP `tools/call` 结果：

| 返回值 | 结果 |
| --- | --- |
| `string` | `content: [{type: "text", text: ...}]` |
| `int` / `float` / `bool` / `null` | 转字符串文本（`true`/`false`、`null` → 空串） |
| `array` / `object` | 无 `content` 键时 JSON 编码为 text；有 `content` 键时按 MCP 结果透传（支持 `isError`、`structuredContent`） |
| `McpToolResult` | 原样转成 `toArray()`（content / isError / structuredContent） |

**错误语义**：handler 抛异常默认变成 `{content: [{type: "text", text: "Error: ..."}], isError: true}`，让调用方模型看到失败并自行纠正；构造传 `'tool_errors_as_results' => false` 则变成 JSON-RPC `-32603` 协议错误。未知工具 / 缺参数返回 `-32602`。

### resources

```php
$server->addResource(
    'file:///handbook.md',
    'handbook',
    static function (string $uri): string {
        return file_get_contents(__DIR__.'/handbook.md');
    },
    'text/markdown',
    'Team handbook'
);
```

loader 可返回 `string`（文本，mimeType 用注册时的默认值）、`Relay\Mcp\McpResourceContent`（text 或 base64 blob）、单个内容数组，或它们的列表（一次返回多份内容）。`resources/read` 输出 `{contents: [{uri, mimeType?, text|blob}]}`。未知 URI `-32602`，loader 抛错 `-32603`。

### prompts

```php
$server->addPrompt(
    'code_review',
    'Review a diff with a strict checklist',
    static function (array $arguments): array {
        return [
            ['role' => 'system', 'content' => ['type' => 'text', 'text' => 'You are a strict reviewer.']],
            ['role' => 'user', 'text' => "Review:\n".($arguments['diff'] ?? '')],
        ];
    },
    [['name' => 'diff', 'description' => 'Unified diff', 'required' => true]]
);
```

renderer 可返回：`string`（单条 user 消息）、消息数组（元素为 `['role'=>..., 'content'=>...]` 或 `['role'=>..., 'text'=>...]`，content 可为字符串 / 单个内容块 / 内容块列表）、`McpPromptResult`、或 `['description' => ..., 'messages' => [...]]`。

## 3. 协议行为

- **initialize**：返回协商后的 `protocolVersion`（客户端请求 `2025-06-18` / `2025-03-26` / `2024-11-05` 之一则采用，否则用服务端配置版本，默认 `2025-06-18`）、`serverInfo`（`name` / `version`）、可选 `instructions`。`capabilities` 按已注册内容生成：有工具才宣告 `tools`（`listChanged: false`），有资源才宣告 `resources`（`subscribe: false, listChanged: false`），有提示词才宣告 `prompts`；全空时为 `{}`。
- **ping**：返回 `{}`。
- **通知**：没有 `id` 的合法消息（`notifications/initialized`、`notifications/cancelled` 等）静默消费，不产生响应。
- **批量**：`handleBatch()` / HTTP POST 数组 / stdio 一行 JSON 数组都支持，响应按请求顺序返回，通知不占位；空数组按 JSON-RPC 规范回 `-32600`。
- **错误码**：`-32700` 解析错误、`-32600` 非法请求、`-32601` 未知方法、`-32602` 非法参数（未知工具/资源/提示词、缺 name/uri）、`-32603` 内部错误。
- **幂等 / 无状态**：不要求先 `initialize` 才能 `tools/call`（方便无状态 HTTP 每次新建服务实例）；不签发 session id；不主动发起 server 请求或通知，也不支持 GET SSE 服务端推送——这是有意取舍，保证单请求生命周期里行为确定。
- **协议版本默认 `2025-06-18`**：与 `McpClient` 默认一致。

## 4. 传输

### `StdioServerTransport`

- 构造可注入输入 / 输出资源：`new StdioServerTransport($stdin, $stdout)`；默认用 `php://stdin` / `php://stdout`。
- STDIN 设为非阻塞并配合 `stream_select()`，`receive($timeout)` 不会挂死；一行一个 JSON-RPC 消息，非法 JSON 行抛 `McpException`，由 `serve()` 转成 `-32700` 响应并调用可选 `onError` 回调。
- `send()` 逐行 compact JSON + `fflush`；输出不可写时抛异常。
- `close()` 幂等并 flush；客户端关闭 stdin 后 `eof()` 为 true，`serve()` 正常退出。

### `McpServer::serve(McpServerTransport $transport, ?callable $onError = null)`

循环 `receive(0.5)` → `handle()` → `send()`，直到 `eof()`。单条请求、批量请求、解析错误都在这里统一处理；`$onError` 收到解码/传输异常（例如客户端发来非 JSON 行）。

### `McpServerHttp`

| 请求 | 响应 |
| --- | --- |
| POST 单个请求（带 id） | `200 application/json`，JSON-RPC 响应 |
| POST 通知（无 id） | `202`，空 body |
| POST 批量（数组） | `200 application/json` 响应数组；全是通知时 `202` |
| POST 非法 JSON / 空 body | `400`，JSON-RPC `-32700` |
| POST `[]` 或非请求对象 | `400` / `200` 带 `-32600`（非请求对象按协议回错误） |
| 非 POST 方法 | `405`，`Allow: POST`，body 为 JSON-RPC 错误 |

不支持 GET SSE 流（客户端会退回 POST 模式）。需要鉴权时在进入 `McpServerHttp::handle()` 之前由应用校验 `Authorization` 即可（例如复用 [MCP 客户端篇](./mcp.md) 里的 OAuth 思路或网关）。

## 5. 与 `McpClient` 互通

`tests/fixtures/mcp-relay-server.php` 就是一个完整的 stdio server 夹具，`tests/McpServerTest.php` 用 `McpClient::stdio([PHP_BINARY, 夹具])` 跑通 initialize → tools/list → tools/call（含文本、JSON、isError、异常）→ resources/list/read（文本与 blob）→ prompts/list/get → 未知工具错误。自己验证也可以：

```php
$client = McpClient::stdio([PHP_BINARY, __DIR__.'/my-mcp-server.php']);
$client->initialize();
foreach ($client->listTools() as $tool) {
    echo $tool->name."\n";
}
echo $client->callTool('echo', ['text' => 'hello'])->text();
$client->close();
```

## 相关文档

- [MCP 客户端](./mcp.md) — 连接外部 MCP server：工具发现、OAuth、并发、resources / prompts、server 请求回调
- [离线示例 mcp-server.php](../examples/mcp-server.php) — HTTP 入口演示 + `--stdio` 真实 stdio server 模式
- [Agent 工具循环](./agent.md) — `ToolRegistry`、`Tool`、并行工具与审批钩子
