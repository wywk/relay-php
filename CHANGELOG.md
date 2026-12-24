# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/),
and this project adheres to [Semantic Versioning](https://semver.org/).

## [2.17.0] - 2026-12-24

### Added — 语义级响应缓存（`SemanticResponseCache`）

- **`Relay\Cache\SemanticResponseCache`**（实现新接口 `Relay\Contracts\ResponseCacheInterface`）：在现有精确 `ResponseCache` 外套一层 embedding + `VectorStore` 语义匹配：
  - **先精确后语义**：`get()` 先委托精确缓存（命中 `source=exact`）；精确 miss 后提取最后一条纯文本 user 消息（非空、非多模态、非 tools 请求），embedding 后到 `VectorStore` 按 `threshold`（默认 0.93）/`top_k`（默认 3）检索。
  - **严格 scope 隔离**：向量条目 payload 带 `namespace` 与 `scope_fp`；`scope_fp = sha256(规范化 JSON)` 覆盖 provider 链（顺序敏感）、model、temperature / max_tokens / response_format / extra / tools / tool_choice、system prompt、此前历史消息、`namespace`（默认取精确缓存 `prefix`）与 embedder `name()`；只有二者都匹配且未过期才算命中。
  - **写入**：`put()` 同时写精确缓存与语义向量条目（稳定 id = `sha1(namespace|scope_fp|query)`，upsert 去重）；payload 存 `ResponsePayload::encode()` 的完整响应与 `expires_at`（TTL 默认 3600 秒，`null` = 不过期，过期在检索时惰性删除）。
  - **安全边界**：温度策略继承精确缓存（默认仅显式 `temperature <= 0`）；默认跳过带 `tools` 的请求（`allow_tools => true` 可放开），含 `tool_calls` 的响应永不写入语义缓存；多模态 / 非 user 结尾 / 空消息跳过语义层；`chatJson()` 仍只走精确缓存；`stream()` 开启 `stream => true` 后共享同一套语义命中与回放。
  - **fail-open 与观测**：embedding / 向量库 search-upsert / payload 解码异常全部捕获为 miss（`stats()['errors']++`，触发 `on_semantic_error`），不影响主流程；`stats()` 统计 `hits` / `exact_hits` / `misses` / `writes` / `errors`（可 `resetStats()`）；`lastHitInfo()` 暴露 `source` / `similarity`；支持 `on_semantic_hit` / `on_semantic_miss` / `on_semantic_error` 回调与可注入 `clock`。
  - **失效**：`forget()` 同时删精确条目与对应向量条目；`forgetAll()` 默认只清精确缓存（避免误删共享向量库），`clear_semantic_on_forget_all => true` 或 `clearSemantic()` 可清空专用向量库；`forgetModel()` / `forgetChain()` 仅清精确条目（向量库无扫描能力，语义条目靠 TTL 过期）。
- **`Relay\Cache\ResponsePayload`**：从 `ResponseCache` 抽出的共享响应编解码与规范化工具（`encode` / `decode` / `canonicalize`），精确缓存与语义缓存共用同一安全格式。
- **`Relay\Contracts\ResponseCacheInterface`**：统一响应缓存契约；`ResponseCache` 实现并新增 `lastHitInfo()`（`['source' => 'exact']`）；`Relay::responseCache()` 参数放宽为接口，`RelayFactory` 的 `response_cache` 接受 `SemanticResponseCache` 实例或配置数组内嵌 `'semantic' => ['embedder' => EmbeddingProvider|配置数组, 'vector_store' => VectorStore|'memory'|配置数组, 'threshold', 'top_k', 'ttl', 'namespace', 'max_query_chars', 'allow_tools', 'clear_semantic_on_forget_all', 回调...]`。
- **trace / 日志增强**：`CallTrace::recordCacheHit(?string $provider, string $model, array $meta = [])` 支持附加字段；语义命中时 `cache_hit` 事件带 `source=semantic` 与 `similarity`（精确命中 `source=exact`），日志 `relay.cache.hit` 上下文同步带 `source` / `similarity`；Guard 依旧在命中时跳过。
- **示例与文档**：新增 `examples/semantic-response-cache.php`（离线：精确命中 → 换问法语义命中 → 不同 system prompt 的 scope 隔离 miss → 低于阈值 miss，双版本实跑一致）；新增 `docs/semantic-response-cache.md`（配置、命中流程、scope 隔离、安全边界、trace/统计/回调、fail-open/失效、生产建议与明确不做的事）；更新 `docs/response-cache.md`、`docs/configuration.md`、`docs/trace.md`、`config/relay.php`、中英 README 与 CHANGELOG。
- **测试**：新增 `tests/SemanticResponseCacheTest.php`（8 用例 / 128 断言：Relay 端到端精确+语义命中/trace/log/Guard 跳过、完整 scope 隔离矩阵（chain/model/temperature/max_tokens/extra/system/history/tools/namespace/embedder）、阈值与 stats reset、TTL 过期与 forget/forgetAll/clearSemantic、embedder/向量库/损坏 payload fail-open、tools / tool_calls / 多模态 / 非 user / 空消息跳过、stream 语义回放与 chatJson 仅精确、RelayFactory 配置与校验）。全量 **827 tests / 4269 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）；文档链接 427 个 / 51 个 markdown 零失效；`composer validate` 通过。

## [2.16.2] - 2026-12-18

### Added — 一键生成 `.env` 并启动服务（`setup.php`）

- **`examples/support-service/setup.php`**（CLI 启动器）：
  - 读取 `env.example` 并解析出 12 个厂商配置块（标题、`# provider: id`、`LLM_*` 变量，模板为单一来源）；`--list` 或交互模式继续逐条列出：协议、端点/资源与部署、默认模型、Key 是否必填。
  - 交互模式：输入编号或 id 选择厂商 → 填 Key（终端 TTY 下隐藏输入；占位符 key 拒绝）→ Azure 追问资源名/部署名（模型默认跟随部署名）、火山方舟占位模型追问推理接入点 ID → 展示打码后的将写入配置 → 已有 `.env` 时确认是否覆盖 → 生成 `.env`（临时文件 + 原子 rename，权限 0600）→ TTY 下询问是否立即启动服务（`php -S`）。
  - 非交互模式：`--provider=<id|编号> --key=<key> [--model=] [--base-uri=] [--azure-resource=] [--azure-deployment=] [--azure-api-version=] [--env-file=] [--force] [--start|--no-start] [--host=] [--port=]`；缺 key/占位符/缺模型/已有文件未 `--force` 均给出明确错误与非零退出码；`--help`。
  - 启动服务时通过 `SUPPORT_ENV_FILE` 把生成的 `.env` 路径传给子进程（支持自定义 `--env-file`），`Ctrl+C` 正常停止。
- **`examples/support-service/env.example`**：每个厂商块新增 `# provider: <id>`（deepseek / qwen / kimi / zhipu / siliconflow / openai / openrouter / ark / ollama / anthropic / gemini / azure）供脚本稳定寻址；头部加入 `setup.php` 一键用法。
- **文档**：`docs/connect-real-llm.md` 第 1 节改为「一键交互式（推荐）+ 手动三步」，补充非交互示例与 12 个 provider id；`docs/tutorial-ai-service.md` 第 0 节与中英 README 示例表同步加入 `setup.php`。
- **测试**：新增 `tests/SupportSetupScriptTest.php`（6 用例 / 89 断言：`--list` 12 家清单、非交互生成 DeepSeek `.env` 与 0600 权限/密钥打码、Ollama 无 key 与 Azure 资源部署、火山方舟占位模型校验、缺 key/占位符拒绝与 `--force` 覆盖保护、管道交互式流程含 Azure 追问）。全量 **819 tests / 4141 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）；`setup.php --start --port=18188` 实测拉起的服务 `/api/health` 返回 `mode=live`；文档链接 407 个 / 50 个 markdown 零失效。

## [2.16.1] - 2026-12-18

### Added — 真实模型接入示例（照抄 `.env` 模板 + 自检脚本）

- **`examples/support-service/env.example`**：真实模型配置模板，按厂商分好 12 个可直接取消注释的配置块（DeepSeek / 通义千问 DashScope / Moonshot Kimi / 智谱 GLM / 硅基流动 / OpenAI / OpenRouter / 火山方舟豆包 / 本地 Ollama / Anthropic Claude / Google Gemini / Azure OpenAI），附通用项（`LLM_TIMEOUT` / `LLM_MAX_RETRIES` / `LLM_HEADERS`）与服务可选项说明；复制为 `examples/support-service/.env` 填 key 即用。
- **`examples/support-service/app.php`**：新增 `support_env_file()` / `support_load_dotenv()` / `support_env()`（极简 `.env` 解析：`KEY=value`、`export`、引号、行内注释；进程环境变量优先）与 `support_llm_config()`（统一解析并校验：`LLM_TYPE` 支持 `openai` / `anthropic` / `gemini` / `azure` / `ollama`（含 `google` 别名），按协议补默认 `base_uri` / `model`，`LLM_TYPE=ollama` 可不填 key；Azure 由 `LLM_AZURE_RESOURCE` / `LLM_AZURE_DEPLOYMENT` / `LLM_AZURE_API_VERSION` 推导端点与默认模型；`LLM_HEADERS` JSON 校验并透传自定义请求头；`LLM_TIMEOUT`（默认 60）与 `LLM_MAX_RETRIES`（默认 2）；错误信息明确指出缺哪个变量）。`support_service()` 改为复用该解析结果，`LLM_API_KEY` 优先、兼容 `DEEPSEEK_API_KEY`，原有离线演示模式行为不变。
- **`examples/support-service/check-llm.php`**：真实模型接入自检 CLI——打印打码后的配置摘要；第 1 步 `chat` 连通性（回答 + 耗时 + token 用量）；第 2 步 `AgentRunner` 注册 `get_weather` 工具验证 function calling 真的被触发；第 3 步 `--service` 通过 `SupportService::chat()` 走知识库 `search_kb` 全链路；`--json` 机器可读；退出码 `0/1/2`；失败时按 401/403、404、429/配额、400 不支持 tools、超时、网络/SSL 等给出可操作排查提示。
- **`docs/connect-real-llm.md`**：照着配文档——三步接入、12 家厂商 `LLM_TYPE`/`LLM_BASE_URI`/`LLM_MODEL` 速查表、完整环境变量表、自检脚本输出说明、在自己项目里接真实模型的最小 `AI::preset` / `AI::make` 代码（含 Claude/Gemini/Azure/Ollama provider 写法、企业代理由 `client` 选项配 `proxy`/`ca_bundle`）、常见报错对照表与安全提醒。`docs/tutorial-ai-service.md` 第 0 节、`docs/tutorial-ai-service.md` 与中英 README 索引/示例表同步更新。
- **测试**：新增 `tests/SupportServiceConfigTest.php`（5 用例 / 52 断言：无 key / `SUPPORT_OFFLINE=1` 演示模式、`.env` 解析与进程环境优先级、五种协议类型映射与默认值、非法配置报错、`check-llm.php --json` 离线提示与退出码）；新增 `tests/fixtures/llm-mock-server.php` 本地 OpenAI 兼容 mock（JSON + SSE + tool_calls），用 `check-llm.php --service` 在 PHP 7.4 / 8.2 实跑通过（配置、连通性、工具调用、客服服务链路）并验证 live 模式 SSE 流式对话；全量 **813 tests / 4052 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过），文档链接 406 个 / 50 个 markdown 零失效。

## [2.16.0] - 2026-12-18

### Added — 流式延迟审批（`runResumableStreamed` + 选择性审批）+ AI 客服端到端服务教程

- **`AgentRunner::runResumableStreamed(string $runId, string $prompt, array $history = [], ?callable $onDelta = null): AgentResult`**：`runResumable()` 的流式变体（v2.16.0）。每轮模型调用走 `Relay::streamResponse()`，`$onDelta` 实时收到 `StreamDelta`；同时保留检查点、`session`、`defer_approvals` 与 `awaiting_approval` 暂停语义，审批后可用 `resumeRun()` / `resumeRunStreamed()` 继续。适合 SSE 聊天端点等"边生成边推送 + 需要人工审批"的场景。
- **选择性延迟审批（`approval_required` 过滤器）**：`AgentRunner` 新增选项 `'approval_required' => fn(Tool $tool, array $args): bool`。`defer_approvals => true` 时默认仍暂停该轮所有工具；配置过滤器后只有返回 `true` 的调用暂停等人工审批，其余调用（如只读的知识库检索、订单查询）**在同一轮立即执行**，输出写入检查点 `pendingOutputs`：
  - `AgentResult::$pendingToolCalls` 与 `ApprovalQueue::pending()` 只列出真正待审批的调用（`ApprovalQueue::pending()` 同步过滤已有输出槽位的调用）；
  - 恢复后按模型原始调用顺序回填全部结果（自动执行 + 审批结果），已执行的只读工具不会重复执行；审批被拒绝的敏感工具不执行并按既有语义回填拒绝错误；
  - 若一轮里没有需要审批的调用则不暂停，走正常执行路径（延迟模式下不调用同步 `on_approval` 钩子）；
  - 过滤器抛异常按安全拒绝处理（视为需要审批）并触发 `on_approval_error`；若在持久化暂停后、执行只读工具途中崩溃，恢复时对未执行的只读工具按过滤器自动放行，需审批调用仍 fail-closed（过期则全部拒绝）。
- **AI 客服端到端示例 `examples/support-service/`**（可运行 Web 应用，零新增依赖）：
  - `server.php`：PHP 内置服务器路由脚本，提供 `GET /`（聊天页）、`GET /api/health`、`POST /api/chat`（JSON）、`POST /api/chat/stream`（SSE：`start` / `delta` / `done` / `approval_required` / `error` + `[DONE]`）、`GET /api/approvals`、`POST /api/approvals/decide`；
  - `app.php`：`SupportFileCacheStore`（文件版 `CacheStore`：临时文件 + 原子 rename、TTL，持久化 Session / CheckpointStore / ApprovalQueue / 检索缓存）、`SupportLocalEmbedder`（零依赖字符 n-gram 哈希向量）、`SupportDemoProvider`（无 API key 时的离线脚本化模型：意图识别、多轮订单号记忆、流式分片与 tool_calls 流式片段）、`SupportService`（`AI::agent()` + `Session` + `CheckpointStore` + `defer_approvals` + `approval_required` 只暂停 `refund_order`；工具 `search_kb` 混合检索 + 关键词精排 + 缓存、`lookup_order`、`refund_order`；系统提示词约束先检索再引用 `[来源: 文件]`；`chat` / `decide` / `pendingApprovals` / `health`）、`support_service()` 按环境变量选择离线演示或真实 OpenAI-compatible 模型（`DEEPSEEK_API_KEY` / `LLM_API_KEY` / `LLM_BASE_URI` / `LLM_MODEL` / `SUPPORT_OFFLINE` / `SUPPORT_DATA_DIR`）；
  - `public/index.html`：单文件离线聊天页（SSE `ReadableStream` 解析、流式打字机气泡、引用来源与工具标签、审批卡片与待审批列表、会话 id 持久化、新会话按钮，全程 `textContent` 防 XSS）；
  - `knowledge/*.md`：售后政策 / 配送说明 / 商品目录 3 个 Markdown 知识文件（12 个小节）；注意按 Markdown 小节切分入库时每个小节需要唯一 `source`（示例用 `文件名#序号` 并另存 `metadata['file']` 用于展示），否则 `KnowledgeBase` 的 `(index, source, chunk_index)` 向量 id 会互相覆盖。
- **新增教程 `docs/tutorial-ai-service.md`**：架构图、离线/真实模型启动、环境变量、一次对话生命周期（含流式 + 审批暂停/恢复时序）、API/SSE 事件表、关键实现导览（`makeRunner` 装配、知识库坑、三种工具、文件缓存、离线模型）、前端说明、生产替换清单（Redis/真实 embedding/向量库/鉴权/脱敏/限流）、Nginx SSE 配置、排障表。`docs/tutorial.md` 末尾链接到教程（二）；`docs/checkpointing.md`、`docs/approval-queue.md`、`docs/agent.md` 补充 `approval_required` / `runResumableStreamed` 说明；中英 README 特性、教程索引与示例表同步。
- **测试**：新增 `tests/ResumableStreamedTest.php`（4 用例 / 53 断言：流式普通回答 + Session 持久化、流式到延迟审批暂停再流式恢复、拒绝审批、选择性审批混合工具轮 / 只列出待审批调用 / 原始顺序回填 / 过滤器异常 fail-closed / 纯只读轮不暂停且清理检查点）。示例服务用 curl 在 PHP 7.4 与 8.2 实跑：健康检查、知识问答（12 段落检索命中正确小节）、订单查询、退款审批暂停/批准/拒绝、多轮会话记忆（先查订单再说"那帮我申请退款"沿用历史订单号）、SSE 流式与 `approval_required` 事件；`LLM_API_KEY=sk-dummy` 验证真实模型模式装配（mode=live）。全量 **808 tests / 4000 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.15.1] - 2026-12-18

### Docs & Examples — 客服机器人端到端教程补全（人工审批 + 评测回归）

- **教程扩展** `docs/tutorial.md`（第 0~10 步，11 个阶段）：在原有 RAG / 混合检索 / Rerank / 缓存 / 工具 Agent / Vision / 流式 / 生产降级之后新增两节——
  - **第 9 步：人工审批（延迟审批与恢复）**：对比同步 `on_approval` 钩子与 `defer_approvals => true` + `CheckpointStore` + `ApprovalQueue` 的生产做法；`runResumable()` 暂停返回 `stopReason = awaiting_approval` / `pendingToolCalls`，`queue->approve()/reject()` 决策后 `queue->resume()` 恢复，工具仅在批准后执行；解释审批超时 fail-closed、拒绝结果回填模型、工具级检查点幂等与运行租约，以及 Web 请求 / 审批接口 / 后台 worker（`resumeAll` / `expireOverdue`）的拆分。
  - **第 10 步：评测回归**：用 `EvalSuite` 固定 `text` / `rag` / `agent` 用例（`contains` / `notContains` / `sourcesContain` / `toolsUsed` / `toolsNotUsed`），`tools/eval.php` 保存基线 JSON、`--baseline` 对比、`--markdown` 报告与退出码 `0/1/2/3` CI 门禁；展示回归报告中的用例级与断言级退化明细，以及 `EvalReport::compare()` 的 PHP API。
- **可运行示例**：
  - `examples/tutorial-support-bot.php` 从 9 个阶段扩展到 11 个阶段：新增第 9 步退款工具延迟审批全流程（脚本化模型请求 `refund_order` → 暂停未执行 → `ApprovalQueue` 批准 → 恢复执行并收尾）与第 10 步内嵌评测基线对比（正常 3/3 → 模拟回归 2/3，打印 delta 与退化断言）；新增 `toolCallResponse()` 辅助函数；离线、零 API key。
  - 新增 `examples/support-bot-eval.php`：可直接交给 `tools/eval.php` 的客服机器人评测套件（脚本化 Provider 覆盖 `faq-refund` text、`rag-return-policy` rag、`agent-order-lookup` agent 三个用例；`SUPPORT_BOT_MODE=bad` 模拟换模型导致退款 FAQ 回归，退出码 3；`$GLOBALS['supportBotEvalMode']` 也可供教程内联复用）。
- **README**：中英 README 教程索引与示例表更新（11 阶段说明 + `support-bot-eval.php` 行）。
- 本次仅文档 / 示例改动，无 `src/` 变更；双版本全量 **804 tests / 3947 assertions** 保持通过（1 个既有 Redis 跳过），`check:docs` 369 相对链接 / 45 markdown 零失效，两个示例 PHP 7.4 + 8.2 实跑输出一致，`tools/eval.php` 基线 / 对比 / 回归退出码 0 / 0 / 3 验证通过。

## [2.15.0] - 2026-12-18

### Added — MCP Server 端（stdio + Streamable HTTP）+ OpenAPI 3 → Tools 生成器

- **新增 `Relay\Mcp\McpServer`**（零新增依赖，全部追加式 API）：把 Relay 工具 / 资源 / 提示词发布成标准 MCP server，供 Claude Desktop / Cursor / 另一个 `McpClient` 调用。
  - 协议方法：`initialize`（协议版本协商 2025-06-18 / 2025-03-26 / 2024-11-05，能力按已注册内容生成，支持 `instructions`）、`ping`（`{}`）、`tools/list`、`tools/call`、`resources/list`、`resources/read`、`prompts/list`、`prompts/get`；通知静默消费；`handle()` 返回响应或 `null`，`handleBatch()` 支持 JSON-RPC 批量（空批 `-32600`）；错误码 `-32700` / `-32600` / `-32601` / `-32602` / `-32603` 完整区分。
  - 工具注册：`tool($name, $description, $schema, $handler)`、`addTool(Tool, $handler)`、`addToolsFrom(ToolRegistry, ['prefix' => ..., 'only' => ..., 'exclude' => ...])`；handler 返回 `string` / 标量（`true`/`false`、`null`→空串）/ `array`（默认 JSON 文本；带 `content` 键按 MCP 结果透传）/ `McpToolResult`（新增 `toArray()`）；Promise 返回值自动等待；handler 异常默认转 `isError: true` 文本结果（`tool_errors_as_results => false` 时转 `-32603` 协议错误），未知工具 `-32602`。
  - 资源：`addResource($uri, $name, $loader, $mimeType, $description)`，loader 可返回文本 / `McpResourceContent`（text 或 base64 blob）/ 内容数组 / 列表，`resources/read` 输出 `{contents:[...]}`，默认 mimeType 自动补全。
  - 提示词：`addPrompt($name, $description, $renderer, $arguments)`，renderer 可返回字符串（单条 user 消息）、消息数组（支持 `content` 字符串 / 内容块 / 块列表或 `text` 简写）、`McpPromptResult`、或 `{description, messages}`；参数定义规范化输出 `{name, description?, required}`。
  - 传输：新增 `McpServerTransport` 接口（`receive` / `send` / `eof` / `close`）；`StdioServerTransport`（STDIN 非阻塞 + `stream_select`，逐行 JSON-RPC 到 STDOUT，可注入输入/输出流，非法 JSON 行抛错由 `serve()` 转 `-32700` 并回调 `onError`，EOF 正常退出）；`McpServer::serve($transport, ?$onError)` 统一处理单条 / 批量 / 解析错误；`McpServerHttp` 提供无状态 Streamable HTTP 入口（`handle(HttpRequest): HttpResponse` / `handleRaw()`：POST 请求 200 JSON、通知 202 空体、批量 200 数组或 202、非法 JSON/空体 400 `-32700`、`[]` 400 `-32600`、非请求对象 200 带 `-32600`、非 POST 405 + `Allow: POST`；不签发 session，无 GET SSE 服务端推送，适合 PHP-FPM）。
  - 配套增量：`ToolRegistry::handlers()` 暴露原始 handler 映射（供 `addToolsFrom()` 不经过 `execute()` 的 JSON 错误包装直接暴露），`McpToolResult::toArray()` 输出 wire 结果。
- **新增 `Relay\OpenApi\OpenApiToolkit` + `OpenApiException`**：把 OpenAPI 3.x JSON 文档（数组 / JSON 字符串 / `fromJson()` / `fromFile()`）转成 Relay `Tool` 定义 + HTTP handler。
  - 名称与描述：优先 `operationId`，否则 `method_path` 生成（`/` → `get_root`）；非法字符清洗、首尾修剪、64 字符截断、重名 `_2` / `_3` 去重、可选 `prefix`；描述拼接 `summary` + `description`。
  - 参数：path / query / header 参数映射到顶层 JSON Schema 属性（path 始终 required；`required: true` 生效；cookie 参数忽略；同名跨位置自动加位置前缀；未声明的路径占位符自动补 required string）；本地 `$ref`（`#/...`，含 `~0`/`~1` 转义）完整内联，递归 schema 在成环处截断为占位对象；外部 `$ref` 明确报错。
  - 请求体：内容类型优先级 `application/json` → `*json*` → `application/x-www-form-urlencoded` → 首个；object schema 且属性不与参数冲突时扁平化到工具参数（body required 时把 body schema 的 `required` 合并进工具 required），冲突或非 object 时整体暴露为 `body`（再冲突 `body_2`…）；JSON 编码或 `http_build_query` 编码。
  - 请求构建：服务器 URL `{variable}` 模板与 `server_variables`、operation/path 级 `servers` 覆盖、`base_url` 覆盖；query 支持标量、重复数组键、`explode: false` 逗号连接、关联数组 / `deepObject` 括号形式；路径参数 `rawurlencode`；默认 `headers` / `query`；`Accept: application/json` 默认；安全方案支持 `apiKey`（header/query/cookie）、`http` basic/bearer、`oauth2`/`openIdConnect`（Bearer），多备选要求选择第一个可完全满足的方案，`security: []` 关闭认证，凭证支持字符串或 `['token'|'api_key'|'username'+'password']` 数组。
  - 过滤与调用：`include` / `exclude`（匹配 operationId 或 `"<method>:<path>"` / `"<METHOD> <path>"`，大小写不敏感）、`tags`、`include_deprecated`（默认包含）；`tools()` / `toolNames()` / `handlers()` / `register(ToolRegistry)` / `call($tool, $args)`；响应返回原始 body 文本（204/空体返回空串），`max_response_chars` 截断；非 2xx 与网络错误抛 `OpenApiException`（`status()` / `responseBody()` / `getPrevious()`）；缺必填参数在发请求前报错；`client` / `transport` 支持 `Transport`、Guzzle 客户端或 `CurlTransport` 选项数组。
- **测试与示例**：新增 `tests/McpServerTest.php`（9 用例 / 190 断言：握手协商与能力、ping、工具结果归一化与错误语义、`addToolsFrom` 前缀/过滤/Promise、资源各种 loader 形状、提示词各种 renderer 形状、HTTP 入口状态码与批量、`serve()` 循环批量/解析错误/EOF、与 `McpClient` 的 stdio 子进程端到端全链路）；新增 `tests/fixtures/mcp-relay-server.php`；新增 `tests/OpenApiToolkitTest.php`（5 用例 / 133 断言：schema 生成与 `$ref`/递归/扁平化/冲突回退/表单/安全/过滤/命名边界、非法输入与 ref 报错、脚本化传输的完整请求构建与错误处理/截断/ToolRegistry 集成、本地真实 HTTP 服务器端到端）；`tests/fixtures/http-router.php` 新增 `/api/*` 回显路由。新增离线示例 `examples/mcp-server.php`（HTTP 入口演示 + `--stdio` 真实 stdio server 模式）与 `examples/openapi-tools.php`（脚本化 Pet API），双版本实跑输出一致。新增 `docs/mcp-server.md`、`docs/openapi.md`，`docs/mcp.md` 补充对应链接，中英 README 特性/文档索引/示例表同步。全量 **804 tests / 3947 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.14.0] - 2026-12-18

### Added — MCP OAuth 授权与令牌刷新 + 并发请求

- **新增 `Relay\Mcp\OAuth` 模块**（零新增依赖，全部追加式 API）：
  - `OAuthToken`：不可变令牌值对象，支持 `expires_in`（相对秒数）与 `expires_at`（持久化绝对时间）、refresh token、scope、`isExpired($skew)`、`canRefresh()`、`authorizationHeader()`（`token_type` 归一化为 `Bearer`）、`fromArray()` / `toArray()` 往返。
  - `TokenStore` 接口 + `ArrayTokenStore`（进程内）+ `FileTokenStore`（JSON 文件按 key 存多份令牌，目录自动创建、临时文件 0600 + 原子 rename、损坏/缺失文件按无令牌处理，`load`/`save`/`clear`）。
  - `TokenProvider` 接口（`accessToken()` + `refreshAfterUnauthorized(?string $failedToken)`）供 `HttpTransport` 调用，也可自定义 vault / DPoP / 外部刷新实现。
  - `OAuthClient`：元数据发现（RFC 9728 `/.well-known/oauth-protected-resource<path>` 及根路径回退 → `authorization_servers[0]` → RFC 8414 `oauth-authorization-server` / OIDC `openid-configuration`，`resource_metadata_url` 可显式指定，结果内存缓存，显式端点优先于发现）；授权码 + **PKCE S256**（`beginAuthorization()` 返回 `url` / `state` / `code_verifier`，同进程自动记住 state→verifier，也支持无状态显式传回；`exchangeCode($code, $state, $verifier, $redirectUri)`；`createPkce()` / `codeChallenge()`）；**刷新与轮换**（`refresh()`：服务端旋转 refresh_token 时保存新值、否则沿用旧值；`accessToken()` 在 `refresh_skew`（默认 60s）窗口内提前刷新；`refreshAfterUnauthorized()` 遇到别的进程已刷新则直接复用，否则刷新或重取 `client_credentials`，无能力时明确抛出重新授权提示）；`clientCredentials()`；**动态客户端注册 RFC 7591**（`registerClient()` 提交 `client_name` / `redirect_uris` / `grant_types` / `response_types` / `token_endpoint_auth_method`，记住返回的 `client_id` / `client_secret`）；令牌端点认证方式按 `token_endpoint_auth_methods_supported` 自动选择 `client_secret_basic` / `client_secret_post` / `none`（可显式覆盖）；令牌端点错误带 HTTP 状态 + `error` + `error_description`，`rpcCode()` 保留状态码；`token()` / `invalidate($accessToken = null)` 辅助方法。
- **`HttpTransport` / `McpClient` OAuth 集成**：新增构造选项 `token_provider`（`McpClient::http()` 同时接受别名 `oauth`），`TokenProvider` 或返回令牌字符串的 callable；每次请求动态注入 `Authorization: Bearer ...`（覆盖静态 Authorization 头）；收到 HTTP 401 时调用 `refreshAfterUnauthorized($failedToken)` 并在拿到新令牌后重放请求一次（拿不到则直接报错，不死循环）——同步 `send()`、GET SSE `poll()`、异步 `sendRequestAsync()` 三条路径一致；`close()` 的会话 DELETE 也带当前令牌。
- **MCP 并发请求**：新增可选接口 `AsyncMcpTransport::sendRequestAsync(array $message, ?float $timeout = null): PromiseInterface`，`HttpTransport` 实现之（基于 `Transport::sendAsync()`，`CurlTransport` 下即 `curl_multi`；缓冲响应支持 JSON / SSE / JSON-RPC 批响应，保留 401 刷新重试与超时 `McpException` 语义）。`McpClient` 新增 `supportsConcurrency()`、`callToolAsync()`（非阻塞单次调用；`on_progress` 或缺异步传输时自动退回同步语义）、`callTools($calls)`（并发调用、结果按输入顺序返回，失败时等全部结束后按输入顺序抛第一个 `McpException`）、`callToolsSettled($calls)`（逐项 `fulfilled`/`rejected`，隔离 JSON-RPC 错误 / 缺失响应 / 传输失败，并记录响应中夹带的通知、自动回复 server 请求）。每个调用独立 JSON-RPC id，响应按 id 对齐而非完成顺序；非异步传输（如 `StdioTransport`）自动降级为顺序调用，返回结构一致。`McpToolBridge` 在异步传输下（`parallel` 选项默认 true）handler 返回 Promise，`AgentRunner` 并行工具轮中的多个 `tools/call` 真正同时发出，`isError` 仍转为 `McpToolException` 错误回填。
- **测试与示例**：新增 `tests/McpOAuthTest.php`（9 用例 / 178 断言：令牌解析/过期/往返、内存与文件存储权限/损坏容错、PKCE URL 与换码请求体/无状态与 public client/显式 verifier、刷新轮换/保留旧 refresh token/提前刷新/无 refresh token 报错/端点错误、client_credentials 两种认证方式与 401 恢复、发现候选顺序（路径→根→RFC 8414→OIDC）/缓存/自定义 resource_metadata_url/全失败报错、动态注册成功与错误、401 刷新重试请求序与令牌落库/不可刷新时不重试/callable provider、poll 与异步路径 401 重试、对本地真实 HTTP 服务器的端到端发现+401 刷新+重试+调用）；新增 `tests/McpConcurrencyTest.php`（5 用例 / 69 断言：并发启动顺序与乱序完成按 id 对齐、`callToolsSettled` 错误隔离/SSE 通知/缺失响应/传输失败/入参校验、非异步传输降级、`McpToolBridge` Promise handler 与 `parallel => false`、真实 `curl_multi` 并发——用单进程 `stream_select` 事件循环夹具服务器 `tests/fixtures/mcp-event-server.php` 确定性验证 3×250ms 并发 <0.65s）；`tests/fixtures/http-router.php` 新增 `/mcp-plain`、`/mcp-auth`、OAuth 发现与令牌端点路由。新增离线示例 `examples/mcp-oauth.php`（双版本实跑输出一致）；`docs/mcp.md` 新增 3·七 节（OAuth 客户端、发现、注册、刷新、401 重试、存储、并发 API 与降级语义）并更新安全边界与未内建行为；中英 README 同步。全量 **790 tests / 3624 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.13.0] - 2026-12-18

### Added — cURL 传输网络选项 + strict JSON Schema 助手

- **`CurlTransport` 网络选项**（构造第三参 `array $options`）：`proxy`、`proxy_auth`、`verify`（默认 true）、`ca_bundle`（构造时校验文件存在）、`follow_redirects`（默认 false）、`max_redirects`（默认 5）、`user_agent`、`connect_timeout`、`curl_options`（原始 `CURLOPT_*` 逃生口，合并在 Relay 自身选项之下，URL/方法/头/回调/超时仍以 Relay 为准）。未知键、类型错误、不存在的 CA 文件在构造阶段抛 `InvalidArgumentException`；新增 `options()` 返回生效中的规范化配置。`send()` / `stream()` / `sendAsync()` 共用 `createHandle()`，选项三者一致生效。
- **`TransportResolver::resolve()` 接受数组**：`['timeout' => 60, 'proxy' => ..., 'ca_bundle' => ..., ...]` 按 `CurlTransport` 选项构建；数组里的 `timeout` 覆盖 provider 的 timeout 参数，其余透传。所有经 resolver 的组件（全部 Provider、embedder、`CohereReranker`、`MilvusVectorStore`、`QdrantVectorStore`、`OtlpTraceSink`）自动支持在 `client` 配置中传选项数组，例如企业出口代理 + 私有 CA；错误消息同步更新。
- **`StructuredOutput::strictSchema(array $schema, bool $requireAllProperties = false): array`**：递归为 object schema 补 `additionalProperties: false`（已有显式值保留），`$requireAllProperties = true` 时把每个 object 的 `required` 补全为全部 properties；遍历 `properties` / `definitions` / `$defs` / `items`（单 schema 与元组）/ `anyOf` / `oneOf` / `allOf` / `not` / 嵌套 `additionalProperties`；幂等、非 object schema 原样返回。解决真实网关（OpenAI strict）因缺少 `additionalProperties: false` / 未全列 `required` 返回 400 的问题。
- **测试与文档**：新增 `tests/TransportOptionsTest.php`（4 用例 / 26 断言：默认 302 → `follow_redirects` 跟随到 200、resolver 数组归一化与 `timeout` 覆盖、Provider 与 `RelayFactory` 数组 `client` 走本地 fixture 端到端、13 组非法选项报错）与 `tests/StructuredSchemaTest.php`（4 用例 / 22 断言：递归 `additionalProperties`、`requireAllProperties`、幂等、与 `chatJson()` 端到端）；`tests/fixtures/http-router.php` 新增 `/redirect`。`docs/http-transport.md` 新增第五节 cURL 网络选项（原五~九顺延为六~十）并更新「不做的事」表述；`docs/configuration.md` 的 `client` 行与新章节、`docs/getting-started.md` 结构化输出 strict 提示、`config/relay.php` 注释、中英 README 同步。全量 **776 tests / 3377 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.12.0] - 2026-12-17

### Added — RAG 增量入库 + 向量缓存

- **`Relay\Providers\CachedEmbedder`**（`EmbeddingProvider` 装饰器，零新增依赖）：
  - 任意 `CacheStore` 缓存 `text -> vector`：键 `prefix + namespace + ':' + sha1(text)`，值 `['vector' => [...], 'model' => ..., 'ts' => ...]`；选项 `prefix`（默认 `relay:embedding:`）、`ttl`（秒，null 不过期）、`namespace`、`logger`（PSR-3）。
  - 批内去重（相同文本只查/只 embed 一次）；只有未命中文本以一次批量调用发给内层，返回顺序与重复项严格还原；全部命中 `usage = null`、`model` 取缓存条目；部分命中 `usage` 只统计真实调用。
  - 命名空间隔离：`OpenAICompatibleEmbedder::cacheNamespace()`（`openai:<name>:<model>:<dimensions|native>`）与 `OllamaEmbedder::cacheNamespace()`（`ollama:<name>:<model>:<v1|native>`）；自定义 embedder 可实现同名方法，否则退回 `name()`。
  - 缓存读写异常 fail-open（记 `relay.embedding_cache.error` 当提供 logger）；坏条目 / 空向量当 miss；`texts = []` 委托内层。`name()` 为 `cached:<inner>`。
  - 与 `ReliableEmbedder` 的正确组合是**包在每个叶 provider 上**（主备向量空间不同，不可包在 reliable 外层）；`RelayFactory::embedder()` 的顶层 `cache` 会自动分发给每个叶 provider。
- **`Relay\DTO\IngestReport` + `KnowledgeBase` 增量入库**：
  - 构造器末尾追加 `?CacheStore $ingestStore = null, array $ingestOptions = []`；选项 `incremental`（`null` 自动 / `true` / `false`）、`manifest_key`（默认 `relay:kb:ingest:<index>`）、`manifest_ttl`（默认 null）。
  - 清单（manifest）保存 `source => chunkId => fingerprint`，`fingerprint = sha1(text . "\0" . canonicalJson(metadata))`（关联键排序、列表保序）；损坏/缺失清单按空处理、退化为全量入库。
  - 开关解析：显式 `ingest_store` > 回退 `bm25_store` > 无存储则关闭；`incremental => true` 且无存储时清单只存当前实例内存；`false` 强制全量。
  - `ingestWithReport($documents): IngestReport`（`total` / `written` / `skipped` / `removed`，含 `toArray()`）；`ingest()` 仍返回 `int`，语义为**本次实际写入的 chunk 数**（未开启增量时与旧行为一致）。
  - 未变 chunk 不调 `embed()`、不 `upsert`，但仍进入进程内 `documentRows` 与 BM25 索引（新进程增量入库后 `documents()` / 混合检索仍完整）；metadata 只变会重写 payload（配 `CachedEmbedder` 时复用文本向量、零 provider 调用）；文档变短/清空清理陈旧 chunk 并同步删清单项；清单写失败 best-effort（下次重算，不丢数据）。
  - 新增 `resetIngestState(?string $source = null): int`（外部清库/重建后强制全量）、`ingestManifestKey()`、`incrementalIngestEnabled()`。
- **`RelayFactory` 接线**：`embedder()` 配置新增 `cache`（`CacheStore` 实例 / `CacheStoreFactory` 规格 / 选项数组 `['store' => ..., 'ttl' => ..., 'prefix' => ..., 'namespace' => ..., 'logger' => ...]`）；`type => reliable` 时顶层 `cache` 分发到每个叶 provider（已有 `CachedEmbedder` 不重复包）。`knowledgeBase()` 新增 `ingest_store` 与 `ingest_options`；`config/relay.php` 注释示例同步。
- **测试与示例**：新增 `tests/IncrementalIngestTest.php`（14 用例 / 139 断言：缓存命中/批内去重/部分命中/顺序还原、namespace/prefix/ttl 校验、fail-open 与坏条目修复、空输入与非字符串、与 `ReliableEmbedder` 按叶隔离、工厂 cache 包装、增量跳过/只写变更/陈旧清理/空文档、metadata 变更复用向量、跨实例清单持久化与 `resetIngestState()`、损坏清单退化、开关与选项校验、工厂 `ingest_store` 全链路离线验证）；新增离线示例 `examples/incremental-ingest.php`（双版本实跑输出一致）；新增 `docs/rag/knowledge-base.md` 6.1 节、`docs/rag/embeddings.md` 第八节，更新 `docs/configuration.md`、`config/relay.php`、中英 README、`CHANGELOG.md`。全量 **768 tests / 3329 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.11.1] - 2026-12-17

### Fixed — 评测报告错误信息透传根因

- `Evaluator` 记录用例错误时展开异常的 `getPrevious()` 链：格式 `<顶层消息> (caused by: <根因>; ...)`（最多 4 层、单条消息超过 400 字符截断、重复与空消息跳过）；`checks` 的 `not evaluated: <错误>` 明细同步带上根因。修复真实环境中 `Relay::chatJson()` 等包装异常（`All providers failed to produce schema-valid JSON.`）导致评测报告看不到 provider 真实报错的问题——例如 OpenAI strict JSON Schema 缺少 `additionalProperties: false` 时网关返回的 400 `Invalid schema for response_format ...`。
- 新增 `tests/EvalTest.php::testErrorMessageIncludesRootCauseChain`（多级 previous 链、重复消息去重、空消息跳过、超长截断、Relay 包装 provider 异常场景），并同步更新 `testProviderErrorsAreRecordedOrRethrown` 的期望消息与 `docs/evaluation.md` 的错误语义说明。全量 **754 tests / 3190 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.11.0] - 2026-12-17

### Added — 评测回归工具（`Relay\Evaluation`）

- **新增 `Relay\Evaluation` 模块**（零新增依赖、全部追加式 API）：
  - `EvalSuite`（具名用例集 + 套件级默认选项 + `add()` / `filterByTags()`）、`EvalCase`（`id` / `input` / `checks` / `options`：`mode` / `system` / `model` / `temperature` / `tags` / `schema` / `json_repair` / `retrieval_options` / `context_options` / `agent` / `tools` / `runner`）。
  - `EvalCheck` + `EvalChecks` 断言工厂：`contains` / `containsAny` / `notContains` / `regex` / `equals` / `schema`（复用 `StructuredOutput::validate()`）/ `jsonPath`（点号路径存在或值相等，数值宽松比较）/ `sourcesContain`（`source` / `id` / `title` / `name` / `uri`，大小写不敏感）/ `toolsUsed` / `toolsNotUsed` / `custom($name, $fn)`；断言名由参数生成用于跨运行聚合，断言内异常记为失败（`check threw: ...`）。
  - `Evaluator`：五种模式——`text`（`AI::askWithTrace()`）、`json`（`Relay::chatJson()` + 同一 `CallTrace`，强制要求 `schema`）、`rag`（`AI::answerWithContext()` + trace）、`agent`（`AI::agent()`，支持 `tools` 钩子注册真实工具）、`custom`（返回字符串或输出字段数组）；选项 `mode` / `system` / `model` / `temperature`（默认 `0.0`；`null` 用 provider 默认）/ `pricing`（`CostEstimator` 实例或价格表）/ `clock`（测试时钟）/ `continue_on_error`（默认 true：provider 异常记为失败用例；false 直接抛出）；合并顺序 Evaluator 默认 ← suite ← case；用例通过 = 无错误且全部断言通过，`score` = 通过断言数 / 断言总数。
  - `EvalCaseResult` / `EvalOutput`：`traceSummary()` 从 `CallTrace` 事件统计重试 / 降级 / 缓存命中 / 超长裁剪 / 熔断跳过；成本走 `CostEstimator`（USD），`usage` 取真实 token。
  - `EvalReport`：`summary()`（通过率、平均分、延迟 avg/p50/p95（最近秩百分位）、成本、token、trace 计数、逐断言通过率、tag 分组）、`toArray()` / `toJson()`（保留浮点小数位）/ `toMarkdown()`（总览 + 断言 + tag + 用例 + 失败详情）/ `fromArray()` / `fromJson()`（基线读取，字段缺失容错）/ `find()`；`compare(EvalReport $baseline)` 返回 `pass_rate_delta` / `score_avg_delta` / `cost_delta`（单例平均成本）/ `p95_latency_delta`（以上均只按**共同用例**计算）、`regressions` / `improvements` / `unchanged` / `new_cases` / `removed_cases`、`regressed_checks`（用例级 + 断言级退化，附失败原因）/ `fixed_checks`、`has_regressions`。
- **`AI` 追加式改动**：`answerWithContext` / `askWithContext` / `answerWithRetriever` / `askWithRetriever` 末尾新增可选参数 `?CallTrace $trace = null`，传入时生成调用走 `Relay::chat(..., $trace)`，使 `rag` 模式也能统计 usage / 降级 / 裁剪；不传行为不变。
- **CLI `tools/eval.php`**（`composer eval` 别名）：`php tools/eval.php suite.php [--baseline=report.json] [--json=out.json] [--markdown=out.md] [--tag=faq[,json]] [--quiet] [--help]`；suite 文件返回 `['ai' => AI, 'suite' => EvalSuite, 'evaluator' => ?array]`；退出码 `0` 全通过且无回归、`1` 用法/配置/IO 错误、`2` 有用例失败或出错、`3` 相对基线存在回归；带 `--baseline` 时在输出附 `## Baseline comparison`。
- **测试与示例**：新增 `tests/EvalTest.php`（18 用例 / 210 断言：text/json/rag/agent/custom 五模式端到端、全部断言工厂与失败明细、数值类型与成本延迟、trace 计数、tags 过滤与分组、错误记录与 `continue_on_error=false` 重抛、套件默认值与用例覆盖、报告序列化往返与 Markdown、基线对比（回归/改进/新增/移除/断言级）、最近秩百分位、参数校验、CLI 退出码 0/2/3 与各用法错误）及 `tests/fixtures/eval-suite.php`；新增离线示例 `examples/eval-regression.php`（脚本化模型 + 五种模式 + 模拟回归对比）；新增 `docs/evaluation.md`，更新中英 README、`composer.json`（`eval` 脚本）、`CHANGELOG.md`。全量 **753 tests / 3182 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.10.0] - 2026-12-17

### Added — 异步审批队列 + 多 Agent 编排

- **审批超时（`approval_timeout`）**：`AgentRunner` 新增选项 `approval_timeout`（秒，仅 `defer_approvals` 暂停时生效）、`clock`（Unix 秒可调用时钟，测试用）与 `on_awaiting_approval` 钩子（`fn(string $runId, AgentResult $result): void`，异常被吞不影响暂停）。`AgentRunCheckpoint` 新增 `pendingDeadline`（序列化 `pending_deadline`，缺失按 null 兼容旧检查点）与 `isApprovalExpired(?float $now)`；暂停时写入截止时间，恢复时清空。**过期 fail-closed**：`resumeRun()` 若截止已过则忽略所有传入/已存批准决策，将全部待审批调用按拒绝处理（原因 `approval timed out`）后继续循环。
- **决策持久化**：`CheckpointStore` 新增独立键 `relay.agent.run.<runId>.decisions` 及 `decisionsKey()` / `loadDecisions()` / `saveDecisions()` / `clearDecisions()`；checkpoint `delete()` 同步清理决策。
- **`Relay\Agent\ApprovalQueue`**：`pending()`（run_id / since / deadline / expired / completed_turns / pending_calls / decisions）、`get()`、`decide()` / `approve()` / `reject()` / `decideMany()`（校验 run 等待状态与 callId、决策类型 bool|string）、`decisions()` / `clear()`、`resume()`（已存决策 + overrides 优先；成功后清决策）、`resumeAll()`（逐 run 隔离异常，返回 `run_id` / `result` / `error`）、`expireOverdue()`（仅清扫过期运行，清掉过期决策并全部拒绝后继续）、`purge()`；构造支持 `clock`。
- **`Relay\Agent\CancellationToken`**：协作式取消（`cancel()` 幂等 / `isCancelled()` / `reason()` / `throwIfCancelled()`）。`AgentRunner` 新增 `'cancellation'` 选项、`withCancellation(?CancellationToken)` 克隆与 `cancellation()` 读取；每轮模型调用前、模型返回后、工具执行前、`runPendingToolCalls()` 每个调用前与工具派发前检查；取消时返回 `stopReason = 'cancelled'`（`throw_on_stop` 抛 `AgentLoopException`，`reason() = cancelled`），未执行工具写入 `Tool "x" was not executed: the run was cancelled...` 错误结果。`SubAgentTool` 内层 runner 自动继承外层令牌。
- **`Relay\Agent\AgentPipeline` + `Relay\DTO\PipelineResult`**：顺序多 Agent 流水线；阶段输入默认 `{{input}}` / `{{previous}}`，支持 `{{outputs.<stage>}}` 模板或 `fn($input, $previous, $outputs)` 回调；`history` 仅传第一阶段；`PipelineResult` 含 `answer` / `stages`(AgentResult map) / 聚合 `usage` / `stopReason` / `stoppedAt` / `reachedAnswer()` / `output()` / `stageNames()`；阶段非 `answer` 时提前停止并标注阶段名；支持构造函数或 `run()` 传入 `CancellationToken`、`on_stage` 钩子。
- **`Relay\Agent\AgentTeam`**：主管-工作者团队；把具名 worker（实例或 `['runner'=>..., 'description'=>...]`）注册为 `SubAgentTool`（`prefix` / `parameter` / `max_depth` 可配）；`register()` / `run()` / `runStreamed()` / `tools()` / `workers()` / `workerNames()` / `results()` / `result()` / `reset()` / `cancel()` / `cancellation()`；团队自建或接收共享令牌并克隆主管与全部 worker，取消同时生效；worker 结果通过 `on_result` 捕获（用量不并入主管 usage）。
- **测试与示例**：新增 `tests/ApprovalQueueTest.php`（8 用例 / 62 断言：deadline/expired 元数据、决策校验与跨实例持久化、override 优先、过期 fail-closed、`expireOverdue` 仅清扫过期、`resumeAll` 隔离失败、`on_awaiting_approval` 钩子、决策存储往返与清理、purge/校验）与 `tests/MultiAgentTest.php`（9 用例 / 79 断言：令牌与克隆、首轮前取消、循环中取消跳过剩余工具、子 Agent 继承取消、Pipeline 模板/输出/usage/回调输入/停止阶段/阶段间取消、Team 注册委派/结果捕获/取消）；新增离线示例 `examples/approval-queue.php`、`examples/multi-agent.php`；新增 `docs/approval-queue.md`、`docs/multi-agent.md`，更新 `docs/checkpointing.md`、`docs/agent.md`、中英 README。全量 **735 tests / 2972 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.9.0] - 2026-12-17

### Added — Provider 生态：自定义请求头、Azure OpenAI 预设、Gemini 原生协议

- **自定义请求头（全链路）**：新增 `Relay\Http\RequestHeaders::merge()`——头名大小写不敏感覆盖默认头，值为 `null` 时移除默认头。`OpenAICompatibleProvider` 构造末尾追加 `array $headers = []` 与 `array $query = []`；`AnthropicProvider` 追加 `array $headers = []`；`OpenAICompatibleEmbedder` / `OllamaEmbedder` / `CohereReranker` 同样追加 `headers` 参数。`RelayFactory` 的 provider / embedder / cohere reranker 配置支持 `headers`（非数组抛 `RelayException`）；provider 还支持 `anthropic_version`（默认 `2023-06-01`）与 OpenAI/ollama 的 `query` 查询参数。
- **`Relay\Providers\GeminiProvider`（原生 Gemini 协议）**：`type => 'gemini'`（别名 `google`），`base_uri` 默认 `https://generativelanguage.googleapis.com`（自动补 `/v1beta`，可带 `/v1beta` 覆盖）。
  - 请求映射：`system` → `systemInstruction`；`user`/`assistant` → `contents[].role=user/model`；`ImagePart` base64 → `inlineData`、URL → `fileData`；`tools` → `functionDeclarations`；`toolChoice` → `toolConfig`（`none`/`required`/指定工具）；历史 assistant `toolCalls` → `functionCall` 片段；`tool` 消息 → `functionResponse`（由前文 `toolCallId` 解析函数名；JSON 对象结果直接作为 `response`，否则包 `{"result": ...}`）；`temperature`/`max_tokens` → `generationConfig`；`jsonSchema` → `responseMimeType: application/json` + system 追加 Schema 指令（客户端校验仍由 `Relay::chatJson()` 完成）；`extra` 浅合并顶层。
  - 响应映射：`text` 拼接 content、`thought: true` 拼接 reasoning、`functionCall` → `ToolCall`（无 id 时 `call_1`/`call_2`…）、`finishReason` 映射（`STOP → stop`/有工具调用 `tool_calls`、`MAX_TOKENS → length`、安全类 → `content_filter`）、`usageMetadata` → `Usage`（prompt/candidates/total/cached/reasoning）、`responseId` → requestId、`modelVersion` → model（去 `models/` 前缀）。
  - 流式：`streamGenerateContent?alt=sse` 逐帧解析文本、推理、`functionCall` 增量（交给 `ToolCallAssembler`）、`finishReason` 与 `usageMetadata`；`chatAsync()` 走既有 `Transport::sendAsync()`。
- **Azure OpenAI 预设**：`type => 'azure'` 复用 `OpenAICompatibleProvider`——`resource`（→ `https://<resource>.openai.azure.com`）或完整部署 `base_uri` + `deployment` 拼接 `/openai/deployments/<deployment>`；`api_version` 默认 `2024-10-21` 追加为 URL 查询串（同步与流式都带）；鉴权发送 `api-key` 并移除 `Authorization`（自定义 `headers` 可再覆盖）。缺失 `resource/base_uri` 或 `deployment` 抛明确配置错误。
- **`AI` 预设**：新增 `gemini` 预设（别名 `google`），默认模型 `gemini-2.5-flash`。
- **测试与示例**：新增 `tests/ProviderEcosystemTest.php`（10 用例 / 101 断言：头合并/覆盖/移除、Anthropic 版本头、Azure URL/api-key/流式/校验、Gemini 请求体/工具/多模态/JSON Schema/工具历史、流式增量与 `streamResponse()` 端到端、错误映射与工厂、`AI::preset('gemini')`、embedder/reranker 头透传）；新增离线示例 `examples/provider-ecosystem.php`；新增 `docs/providers.md`，更新 `docs/configuration.md`、`docs/getting-started.md`、`config/relay.php`、中英 README。全量 **718 tests / 2831 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.8.0] - 2026-12-17

### Added — 响应缓存扩展、Embedding 可靠性包装、JSON / CSV 加载器

- **ResponseCache 扩展（默认关闭）**：`Relay\Cache\ResponseCache` 新增构造选项 `chat_json`（bool，默认 false）、`stream`（bool，默认 false）、`stream_replay_chunk_size`（int，默认 200）与 `prefix()` / `chatJsonEnabled()` / `streamEnabled()` / `streamReplayChunkSize()` / `chatJsonKey()` / `getJson()` / `putJson()`。
  - `Relay::chatJson()` 在 Middleware + `withJsonSchema()` 之后查缓存：命中直接返回已校验数据（跳过上游与熔断，trace 记 `cache_hit`、`providerUsed = 'cache'`、`usage = null`），成功路径才写入（含 repair 合并后的 usage 元信息）；`chat_json` 键含独立 `kind` 维度与 chat 键隔离；坏条目当 miss；store 异常 fail-open（`relay.cache.error` 的 `op = get_json` / `put_json`）。
  - `Relay::stream()` 命中缓存时合成 `StreamDelta` 序列回放（reasoning / content 按块、toolCalls 还原为 `toolCallDeltas`、末尾带 `finishReason` / `usage` / `provider`），`streamResponse()` / `AI::askStream()` / `AgentRunner::runStreamed()` 自动受益；未命中时随流累积 content / reasoning / toolCalls / usage 并在**完整消费后**写入（提前 `break` 或异常不写）；stream 与 chat 共用同一个键可互相命中。
  - **批量失效**：`put` / `putJson` 在 `<prefix>__index` 维护 `kind` / `model` / `chain` 索引；新增 `forgetAll()` / `forgetModel()` / `forgetChain()` 返回删除数，`forget()` 同时删除该请求的 chat 与 chat_json 键；索引损坏视为空、非原子（丢失条目按 TTL 过期）。
  - `RelayFactory` 的 `response_cache` 配置透传上述选项（无需额外白名单）。
- **`Relay\Providers\ReliableEmbedder`**：包装一个或多个 `EmbeddingProvider`（可用 `RelayFactory::embedder(['type' => 'reliable', 'providers' => [...]])` 构建，`knowledgeBase()` / `semanticRetriever()` / `semantic_cache` 直接可用）。
  - 每个 provider 最多尝试 `max_retries + 1` 次，`retry_delay_ms` / `retry_strategy`（`linear` / `exponential` / 配置数组 / `RetryStrategy` / callable）控制退避；429 `Retry-After` 优先并受 `max_retry_after_ms` 钳制。
  - `AuthenticationException` / `InvalidRequestException` 不在同一 provider 重试、直接降级；其他失败重试。
  - 可选每 provider 三态熔断（`failure_threshold` > 0，`reset_timeout_ms`，`circuit_store` 复用 `CacheStore` 跨进程持久化，键 `relay:embedder.breaker.<name>`）；全部熔断抛 `RelayException`，全部失败抛出最后一个原始异常。
  - 钩子 `on_retry` / `on_fallback`（异常被吞）、`logger`、测试用 `clock` / `sleep`；空 `texts` 不发请求；构造校验 providers 非空 / 名称唯一 / 选项合法性
- **`Relay\Retrieval\JsonLoader`**（`type = json` / `jsonl` / `ndjson`）：顶层 JSON 数组逐条、单对象、标量数组；JSONL 逐行解析（空行跳过、错误报行号）；UTF-8 BOM 去除；`format` / `text_field` / `id_field` / `metadata_fields`；记录渲染为 `key: value` 行（嵌套值紧凑 JSON），metadata 带 `source` / `record_index`；空内容记录跳过；`text_field` 缺失或非法 JSON 抛 `RelayException`。
- **`Relay\Retrieval\CsvLoader`**（`type = csv`）：`fgetcsv` 逐行解析；`delimiter` / `enclosure` / `escape` / `header`（false → `column_N`）/ `input_encoding`（GBK 等先整体转 UTF-8）/ `text_fields` / `id_field` / `metadata_fields` / `skip_empty`；表头 trim、空表头规范化、重复表头 `_2`/`_3`；短行补空、长行截断；BOM 剥离；引号内换行保留；`row_index` 1-based；未知列抛 `RelayException`。
- **`Relay\Retrieval\StructuredRecordText`**：JsonLoader 与 CsvLoader 共用的记录渲染器（`key: value` 行、嵌套 JSON、跳过空值）。
- **`DirectoryLoader`**：`loaderFor()` 补齐已支持类型的显式分发：`md` / `txt` / `pdf` / `docx` / `json` / `jsonl` / `csv`（默认扩展名映射保持不变，仍只扫 md/html/txt）。
- **`RelayFactory::documentLoader()`** 新增 `json` / `jsonl` / `ndjson` / `csv` 类型及选项透传；`embedder()` 新增 `type = reliable`；`config/relay.php` 同步注释示例。
- **测试与示例**：新增 `tests/ResponseCacheExtTest.php`（10 用例 / 84 断言）、`tests/ReliableEmbedderTest.php`（12 用例 / 56 断言）、`tests/StructuredLoaderTest.php`（12 用例 / 76 断言）；新增离线示例 `examples/response-cache-ext.php`、`examples/reliable-embedder.php`、`examples/structured-loaders.php`；文档更新 `docs/response-cache.md`（第 6 节）、`docs/rag/embeddings.md`（第七节）、`docs/rag/document-loaders.md`（第七节）、`docs/configuration.md`、中英 README。全量 **708 tests / 2730 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.7.0] - 2026-12-17

### Added — MCP Phase 3：双向请求回调、取消与 HTTP GET SSE 轮询

- **server 发起请求回调**：`McpClient::onRequest(string $method, callable $handler)` 注册 `roots/list`、`sampling/createMessage`、`elicitation/create` 等 server→client 请求处理；handler 接收 params 数组、返回值作为 JSON-RPC `result`（`null` / `[]` 编码为 `{}`）；抛 `McpException` 按其 `rpcCode()`/`rpcData()` 回复错误，其他异常回 `-32603`；`ping` 内建默认回 `{}`（可覆盖），未注册方法仍回 `-32601`。等待响应、`pollNotifications()`、`HttpTransport::poll()` 收到的 server 请求都会自动分发。`McpClient` 构造选项新增 `'cancel_on_timeout'`（bool，默认 true）。修正 `HttpTransport::send()` 把「带 id 无 method」的 JSON-RPC 响应误当请求的问题：此类回复按通知 POST 并接受 2xx/202。
- **取消**：请求超时自动发送 `notifications/cancelled`（`params = {requestId, reason}`，发送失败不掩盖超时异常）；新增 `McpClient::cancel($requestId, string $reason = '')` 手动取消。
- **HTTP GET SSE 轮询**：`HttpTransport::poll(float $timeout = 1.0): ?array` 通过 `GET`（`Accept: text/event-stream`，携带 `Mcp-Session-Id`、`MCP-Protocol-Version`、自定义头、SSE `id:` 记下的 `Last-Event-ID`）读取 SSE 帧直到拿到一条消息或超时；超时/断连返回 `null`、递增 `reconnectCount()`、记录 `lastPollError()`，下次自动带 `Last-Event-ID` 重连；HTTP 4xx/5xx 抛 `McpException`；新增 `lastEventId()` / `reconnectCount()` / `lastPollError()`。`McpClient::pollNotifications($timeout)` 在 `$timeout > 0` 且传输提供 `poll()` 时走阻塞轮询（否则退回 `receive($timeout)`），并对期间收到的 server 请求自动回复。
- **测试与文档**：新增 `tests/McpPhase3Test.php` 4 用例 / 60 断言（onRequest/roots/ping/错误码与不支持方法、超时自动取消与禁用/手动取消、HttpTransport poll 的 GET 头/Last-Event-ID/重连统计/401/响应 POST 202、pollNotifications 分发 server 请求）与 `tests/McpPhase2Test.php` 新增真实 fixture GET SSE 用例（`/mcp` GET SSE + Last-Event-ID 切换 + server 请求回复 202；fixture 路由扩展 GET SSE 与响应消息 202 处理）；更新 `docs/mcp.md` 新增 Phase 3 章节与「仍未实现」边界、中英 README。全量 **674 tests / 2514 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.6.0] - 2026-12-16

### Added — PDF / DOCX 可选依赖桥接 + OTLP/OpenTelemetry TraceSink

- **新增 `Relay\Retrieval\PdfLoader`**（实现 `DocumentLoader`，不引入硬依赖）：驱动链「自定义 `extractor` callable → `smalot/pdfparser`（检测 `Smalot\PdfParser\Parser`）→ `pdftotext` CLI（poppler-utils，`proc_open` 参数数组不经 shell、`stream_select` 超时控制、stderr 错误信息）」，都不可用时抛 `RelayException` 并提示安装方式。默认 `split_pages => true`：空白页跳过，每页一个 Document，metadata 合并用户 metadata + `source`、`page`（1-based）、`page_count`；`split_pages => false` 合并为单 Document；string 结果按 `\f` 分页；`driver`（auto/smalot/pdftotext）、`pdftotext_bin`、`timeout`（默认 30s）可配；扫描件返回 `[]`（不做 OCR）。
- **新增 `Relay\Retrieval\DocxLoader`**（实现 `DocumentLoader`）：桥接 `phpoffice/phpword`（`IOFactory::load()`）或自定义 `extractor`，把段落 / 列表 / 表格（`单元格 | 单元格`）展平成纯文本输出单个 Document（metadata 带 `source`）；空文档返回 `[]`；未装 PHPWord 抛明确异常提示 `composer require phpoffice/phpword`；`driver`（auto/phpword）可配。
- **`RelayFactory::documentLoader()` 扩展**：新增 `type => 'pdf'`、`'docx' | 'word'`，透传上述 options；未知类型错误提示更新。`DirectoryLoader` 默认扩展名映射保持不变（避免没装依赖的环境整目录扫描失败），文档说明通过 `extensions` 显式开启 PDF/DOCX。`composer.json` 的 `suggest` 补 `smalot/pdfparser` / `phpoffice/phpword`（不新增 require）。
- **`CallTrace` 新增 OTLP/W3C 风格 ID**：构造/`start()` 时生成 `traceId`（32 位 hex）与 `spanId`（16 位 hex），`ensureIds()` 幂等补齐，`toArray()` 追加 `trace_id` / `span_id`。
- **新增 `Relay\Observability\OtlpTraceSink`**（实现 `TraceSink`，零新增依赖）：把每个结束的 `CallTrace` 转成标准 **OTLP/HTTP JSON** 请求 `POST <endpoint>/v1/traces`（endpoint 自动规范化，支持 base / `/v1` / `/v1/traces`），复用 `Relay\Http\Transport`（默认内建 cURL，可注入测试桩/自定义传输）。映射：resource attributes（`service.name`、`telemetry.sdk.name=relay-php`、`telemetry.sdk.language=php` + 自定义 `resource`）、scope `relay-php`、span `relay.<operation>`（kind INTERNAL，纳秒时间戳字符串，`status.code` ok=1 / failed=2 带 message）、span attributes（operation/status/chain/provider_used/model/finish_reason/total_ms/fell_back/failure_count/circuit_skip_count/error/usage.*，OTLP AnyValue 类型编码，intValue 字符串）、trace events → span events（`relay.<type>` + `relay.event.*` 属性）。`write()` 捕获全部异常记 PSR-3 `relay.trace_sink.error` 后返回（fail-open，默认 5 秒超时，非 2xx 也按失败记录）；公开 `toPayload(CallTrace)` 便于检查/批量转发。
- **`RelayFactory::trace_sinks` 新增 `['type' => 'otlp', 'endpoint' => ..., 'service_name' => ..., 'headers' => [...], 'resource' => [...], 'timeout' => 5, 'client' => ?Transport]`**，与 jsonl/logger 一样支持 `'redact'` 包装；`config/relay.php` 与 docblock 同步。
- **测试与示例**：新增 `tests/DocumentBridgeTest.php` 7 用例 / 52 断言（PDF 分页/合并/form-feed/空页/自定义 extractor 与校验/smalot 缺失提示/假 pdftotext 脚本成功与失败、DOCX extractor/空/校验/PHPWord 缺失提示、工厂构建）与 `tests/OtlpTraceSinkTest.php` 5 用例 / 85 断言（ID 生成、OTLP payload 结构与属性/事件映射、失败状态与 endpoint 规范化、异常吞掉并记日志/非 2xx、选项校验与工厂 config 端到端）；新增离线示例 `examples/pdf-docx.php`、`examples/otlp-trace.php`；新增文档 `docs/otlp.md`，更新 `docs/rag/document-loaders.md`、`docs/configuration.md`、`docs/observability.md`、`examples` 索引、中英 README、`config/relay.php`、`composer.json` suggest。全量 **669 tests / 2443 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.5.0] - 2026-12-15

### Added — RAG 生产化组件（RecursiveTextSplitter + QdrantVectorStore + PgVectorStore）

- **新增 `Relay\Retrieval\RecursiveTextSplitter`**（实现 `TextSplitter`，零依赖）：按分隔符优先级「段落空行 → 换行 → 中文句末（。！？；）→ 英文句末 → 空格 → 硬切字符」递归切分，仅当片段仍超长才降级到下一级；支持 `chunk_size`（默认 800）、`chunk_overlap`（默认 100）、自定义 `separators` 与 `length_function`（如 token 估算）；UTF-8 安全、非法字节回退字节切分；前缀 overlap 按上一块尾部字符截取（下一块本身已满时跳过重叠而不超长）；最终切片 `trim()` 并跳过空块，继承 metadata、补 `source` / `chunk_index`。构造参数校验（size>=1、0<=overlap<size、分隔符必须为字符串）。
- **新增 `Relay\Retrieval\QdrantVectorStore`**（实现 `VectorStore`，零新增依赖）：走 Relay 的 HTTP `Transport`（默认内建 cURL，可注入 Guzzle/PSR-18/测试桩）。`upsert` → `POST /collections/{c}/points?wait=true`（先懒建 collection：`GET` 404 时 `PUT` 创建，`vector_size`/`auto_create` 可配、维度来自配置或首条向量）；`search` → `POST /collections/{c}/points/search`（`score_threshold` + `with_payload`，Cosine 直接返回相似度，按 `minScore` 过滤降序）；`delete` → `points/delete`；`clear` → 空 filter 删除全部点（不删 collection）。任意字符串 id 经 `QdrantVectorStore::pointId()` 确定性映射为 UUID（UUID/数字 id 原样保留），payload 以保留键 `__relay_id` 保存原 id、搜索时还原并移除；`api_key` 走 `api-key` 头；非 2xx / 非 JSON 抛 `ProviderException`；维度不匹配发请求前抛 `RelayException`。
- **新增 `Relay\Retrieval\PgVectorStore`**（实现 `VectorStore`，PDO）：表结构 `id TEXT PRIMARY KEY, embedding vector(N), payload JSONB`，表名仅允许简单标识符；首次 `upsert` 懒建表（`CREATE TABLE IF NOT EXISTS`，维度取自 `dimensions` 或首条向量；pgvector 扩展需用户预先 `CREATE EXTENSION vector`）；`upsert` 用 `ON CONFLICT (id) DO UPDATE`；`search` 用余弦距离 `<=>` 计算 `score = 1 - distance` 并在 SQL 内过滤 `min_score`、`ORDER BY <=> ASC LIMIT topK`；`delete` 按 id，`clear` 仅清该表；`vectorLiteral()` 公开静态方法格式化为 `[0.1,...]`。
- **`RelayFactory` 配置扩展**：`knowledgeBase` / `semanticRetriever` 的 `vector_store` 新增 `['type' => 'qdrant', ...]`、`['type' => 'pgvector'|'pgsql'|'postgres', 'pdo' => PDO | 'dsn' => ..., ...]`；`splitter` 新增 `['type' => 'recursive'|'recursive_character', 'chunk_size', 'chunk_overlap', 'separators']`。
- **测试与示例**：新增 `tests/RagProductionTest.php` 9 个用例 / 114 断言（递归切分段落/overlap/硬切/自定义长度/校验、Qdrant 建表/upsert/search/delete/clear/维度/错误包装/UUID 映射、PgVector SQL/参数/结果映射/校验/工厂接线、未知 splitter 报错与 Qdrant 工厂端到端）与离线示例 `examples/rag-production.php`；新增文档 `docs/rag/vector-stores.md`，同步 `docs/rag/knowledge-base.md`、`docs/configuration.md`、`config/relay.php`、中英 README。全量 **657 tests / 2306 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.4.0] - 2026-12-15

### Added — Agent 检查点加固（工具调用级进度、运行租约、待审批索引、压缩与统计）

- **工具调用级检查点**：`AgentRunCheckpoint` 新增 `pendingOutputs`（与 `pendingCalls` 对齐的已压缩工具输出，`null` 表示尚未产出；`schema_version` 升为 2，仍可读取 v1 并自动补 `null`）。模型返回工具调用后先落盘本轮待执行调用，`AgentRunner` 在**每个工具完成后立即压缩并保存进度**（串行逐调用；并行在 promise settle 回调中保存；`max_tool_concurrency` 分块之间天然有保存点），审批钩子拒绝的调用直接记为错误输出。一轮工具执行到一半崩溃/抛错时，`resumeRun()` 只补跑 `pendingOutputs` 仍为 `null` 的调用，**已完成工具不重跑（副作用不重复）、该轮模型不被重新请求**；`awaiting_approval` 恢复后执行获批工具同样按工具落进度，若首个工具产出前失败则保持 `awaiting_approval`（不丢失拒绝决策），在首个产出后转为 `running`，后续恢复无需再传 `$approvals`。结果仍等整轮工具全部完成后才按原序写入 `messages` / `calls` / `results`，避免半截轨迹。
- **运行租约（并发写保护）**：`CheckpointStore` 新增 `acquire($runId, ?$owner)` / `refresh()` / `release()` / `lockingEnabled()` / `lockKey()` 与构造选项 `lock_ttl`（默认 90 秒，`0` 关闭）。`runResumable()` / `resumeRun()` / `resumeRunStreamed()` 自动获取租约、`save()` / `delete()` 携带 token 校验并续期、`finally` 释放；第二个 worker 在未过期租约存在时收到 `RelayException`，过期或被接管的 token 写入被拒绝（不覆盖新进度）。`CacheStore` 无原子 CAS，文档如实标注为尽力而为的互斥。
- **待审批运行索引**：`CheckpointStore::pending()` 列出 `awaiting_approval` 的运行（`run_id` / `since` / `completed_turns` / `pending_calls`），`purgePending()` 清理过期或已不在等待审批的索引项；索引存于 `relay.agent.pending`，保存/删除检查点时自动维护，`pending()` 读列表时懒清理；损坏检查点保留在索引中不静默丢弃。
- **压缩与统计**：`CheckpointStore` 构造第三参支持 `['compress' => true]`（JSON → gzip → base64，读取自动识别明文/压缩，zlib 不可用时回退明文）；新增 `stats($runId)`（status / completed_turns / messages / calls / bytes / compressed）与 `size($runId)`。
- **测试与示例**：新增 `tests/CheckpointHardeningTest.php` 9 个用例 / 93 断言（串行与并行工具级恢复、审批恢复中途崩溃不重复执行也不重问、非延迟模式恢复时重新应用 `on_approval` 防绕过、待审批索引与懒清理/purge、压缩往返与损坏检测/统计、租约互斥/过期接管/陈旧 token 拒绝/禁用、Runner 繁忙拒绝与异常后释放、schema v2 与 v1 兼容及错位损坏检测）与 `examples/checkpoint-hardening.php`（离线）；`docs/checkpointing.md` 新增第 5 节并更新语义说明，`docs/agent.md`、中英 README 同步。全量 **648 tests / 2192 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例跳过）。

## [2.3.0] - 2026-12-15

### Added — MCP Phase 2（Streamable HTTP、动态工具刷新、resources / prompts）+ Agent 断点续跑 / 延迟审批 / 子 Agent

**Agent 运行时**

- 新增 `Relay\Agent\AgentRunCheckpoint`（可序列化运行快照：`messages`、`completedTurns`、`calls`/`results`、`callCounts`、累计 `usage`、`status`、`pendingCalls`、`pendingRepeated`；消息复用 `Message::toStorageArray()`）与 `Relay\Agent\CheckpointStore`（任意 `CacheStore`，键 `relay.agent.run.<runId>`，滑动 TTL；缺失返回 null，存在但损坏抛 `RelayException` 而不是伪装成「无运行」）。
- `AgentRunner` 新增 `'checkpoints' => CheckpointStore` 选项与 `runResumable($runId, $prompt, $history = [])`、`resumeRun($runId, $approvals = [])`、`resumeRunStreamed($runId, $approvals = [], ?callable $onDelta = null)`：第一轮模型调用前与每轮完成后落检查点；provider 异常 / worker 重启后从断点继续、不重放已完成轮次；完成（`answer`）或护栏停止（`loop`/`max_turns`，`throw_on_stop` 抛异常前照旧落盘）后删除检查点；同一 runId 已存在检查点时 `runResumable` 抛错；`Session` 仅在最终完成时写回、暂停期间不写半截轨迹。
- 延迟审批：`'defer_approvals' => true`（仅 resumable 方法可用，普通 `run()` 会报错提示）时模型请求工具后不执行，返回 `stopReason = 'awaiting_approval'` 与 `pendingToolCalls`；`resumeRun($runId, ['call_id' => true|''|null|false|'原因'])` 按 tool call id 应用决策——缺省一律拒绝，非空字符串作为拒绝原因；被批准工具在恢复时执行（仍走串行/并行、结果压缩与原序对齐）。`max_turns`、循环检测签名计数跨暂停累计（暂停轮计入 turns；`pendingRepeated` 在恢复执行完本轮工具后以 `loop` 停止）。`AgentResult` 新增 `pendingToolCalls`（构造尾参默认 `[]`，兼容旧调用）与 `awaitingApproval()`；`stopReason` 文档新增 `awaiting_approval`。
- `AgentRunner` 每轮重新读取 `ToolRegistry::definitions()`（不再在循环外只读一次），并新增 `before_turn` 选项 `fn(int $turn, AgentRunner $runner): void`，方便在轮次间隙刷新动态工具（如 `McpToolBridge::syncIfDirty()`）。
- 新增 `Relay\Agent\SubAgentTool`：将内层 `AgentRunner` 包成 `Tool`（默认参数 `prompt`）注册到 `AgentRunner` / `ToolRegistry`；返回内层最终 `answer`；内层非 answer 停止或异常抛错，由外层工具层转成错误回填；`max_depth`（默认 3）静态深度护栏防自递归；`on_result` 观察内层 `AgentResult`/usage（内层成本独立记账）。

**MCP Phase 2**

- 新增 `Relay\Mcp\HttpTransport implements McpTransport`（Streamable HTTP，基于 `Relay\Http\Transport`，默认 `CurlTransport`，可注入测试桩）：单端点 POST，`Accept: application/json, text/event-stream` 与 `MCP-Protocol-Version` 头；按 `Content-Type` 解析 JSON 或 SSE（多行 `data:` 帧、忽略注释/心跳，支持 JSON-RPC 批响应）；`initialize` 响应头捕获 `Mcp-Session-Id` 并在后续请求携带、`close()` 尽力 `DELETE`；通知 POST 接受 2xx/202；非 2xx / 非法 body 统一 `McpException`（HTTP 状态存 `rpcCode()`）；`timeout()` / `setTimeout()` 支持单次调用超时覆盖。新增 `McpClient::http($endpoint, $options)` 工厂（`headers` 静态鉴权、`timeout`、`protocol_version`、可注入 `transport`）。
- `McpClient` 通知与进度：`onNotification(callable)`（handler 异常被吞）、`drainNotifications(?string $method = null)`、`pollNotifications(float $timeout = 0.0)`；等待响应时收到的无 id 消息不再丢弃而是缓冲并回调。`callTool($name, $arguments = [], $options = [])` 新增 `timeout`、`progress_token`、`on_progress`（未给 token 自动生成；匹配 `notifications/progress` 后回调并自动注销监听）。
- `McpClient` 新增只读能力：`listResources()` / `readResource($uri)`（`McpResource`、`McpResourceContent`：`text` 或 base64 `blob`、`isText()`/`asString()`）、`listPrompts()` / `getPrompt($name, $arguments = [])`（`McpPrompt`、`McpPromptResult`、`McpPromptMessage`，`text()` 复用 `McpToolResult::flattenContent()` 展平规则）；均支持分页与既有超时/错误路径。
- `McpToolBridge` 动态刷新：监听 `notifications/tools/list_changed` 置脏；`isDirty()`、`sync($target)` 差异同步（新增/更新/移除自己注册过的工具，不动用户手工注册工具，返回 `added/updated/removed`）、`syncIfDirty($target)`；`McpToolResult::flattenContent(array $blocks)` 公开为可复用静态方法。
- `Relay\Integrations\Hyperf\RelayFactoryBridge` 在 `hyperf/guzzle` 可用时自动为未配置 `client` 的 provider 注入协程 Guzzle client（复用 `GuzzleTransport`，未安装则保持内建 cURL）；原生 `SwooleCoroutineTransport` 因本地无 `ext-swoole` 环境暂未实现，流式协程行为未验证，已如实写入 `docs/http-transport.md`。
- 文档：新增 `docs/checkpointing.md`（检查点、恢复、延迟审批、子 Agent）；`docs/agent.md` 新增两节并更新相关文档；`docs/mcp.md` 新增 Phase 2 章节并重写「仍未实现的行为」；`docs/http-transport.md` 新增「Hyperf / Swoole 协程」；中英 README 特性条目 / 文档索引 / 示例表同步。
- 示例：`examples/approval-flow.php`（暂停 → 批准/拒绝 → 恢复）、`examples/subagent.php`（子 Agent 委派）离线可跑；`examples/mcp-http` 由 `tests/fixtures/mcp-http-router.php` 覆盖。
- 测试：新增 `tests/ResumableAgentTest.php` 12 个用例（检查点暂停与审批决策、缺省拒绝、provider 失败后续跑、缺失/重复 runId、跨暂停 `max_turns` 与循环检测、流式恢复、Session 仅完成落盘、CheckpointStore 校验与损坏、SubAgentTool 委派/错误回填/深度护栏/参数校验）与 `tests/McpPhase2Test.php` 6 个用例（真实本地 fixture HTTP server 上 JSON+SSE、session/protocol 头、通知捕获、progress 回调、JSON-RPC 错误、resources/prompts、错误状态与工厂；桥接差异同步；AgentRunner 每轮重读工具定义与 `before_turn`）。全量 **639 tests / 2099 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过）。

## [2.2.0] - 2026-12-15

### Added — 上下文超长自动裁剪 + 对话级响应缓存

- **新增 `Relay\Exceptions\ContextLengthException`（继承 `ProviderException`）**：`ProviderErrorMapper::fromStatus()` 对 400 / 413 / 422 识别上下文超长响应体，覆盖 OpenAI/DeepSeek/Qwen 的 `context_length_exceeded` / `maximum context length`、Anthropic 的 `prompt is too long`、`input is too long`、`reduce the length of the messages` 以及中文网关的「上下文长度超限 / 输入超长 / 内容过长」等文案；429 配额类消息（如 "too many tokens per minute"）仍归 `RateLimitException`，普通 400 仍是 `InvalidRequestException`。
- **新增 `Relay::autoTrim($config = true)`**（`RelayFactory` 配置键 `auto_trim`）：上下文超长时保留全部 `system`、用 `MessageWindow::keepLast()` 把非 system 历史**成组减半**（工具调用与紧随的 tool 结果永远同进同退，不会产生孤立 tool 消息），然后**立即重试同一 provider**——不消耗 `max_retries` 预算、不等待退避。`max_attempts` 默认 2；`trimmer => callable(list<Message> $messages, int $round): list<Message>` 可自定义策略（如 `MessageWindow::fitTokens`），返回值与输入一致视为无法再缩而停止；非法配置 / 非法返回值抛 `RelayException`。
- **超长语义改进**：无论是否开启 `auto_trim`，超长请求都**不再被盲目重试**、**不再计入熔断失败**（provider 本身健康，是请求太大），直接降级到链里的下一个 provider；开启 `auto_trim` 且裁剪成功时先同 provider 重试，裁剪不可行（只剩当前 prompt / 达到 `max_attempts` / trimmer 无进展）才降级。生效入口：`chat()`、`stream()`（仅首块之前，开始输出后不重放）、`chatJson()`；异步 `batch()` 不覆盖。
- **可观测性**：新增日志 `relay.context.trim`（provider / attempt / round / messages_before / messages_after）与 `relay.context.overflow`；`CallTrace` 新增 `context_trim` 事件（含计数字段），放弃裁剪时仍记 `attempt_failed` 并接 `fallback`。
- **新增 `Relay\Cache\ResponseCache`**：`chat()` 的精确匹配响应缓存，架在任意 `CacheStore` 上（`CacheStoreFactory` 的 redis / laravel / array / psr16 / 自定义实例；可跨进程共享）。键为 `prefix + sha256(规范化 JSON)`，包含 provider 链顺序与 **Middleware 处理后**的 `ChatRequest::toArray()`（model / messages / temperature / max_tokens / response_format / tools / tool_choice / extra）；关联数组递归按键排序（列表顺序保留），键序不同但语义相同的请求共享同一条目。响应编解码完整保留 `content` / `model` / `provider` / `usage`（含 cached、cache-write、reasoning 字段）/ `requestId` / `finishReason` / `reasoning` / `toolCalls`。
- **缓存策略与语义**：默认只缓存显式 `temperature !== null && <= 0` 的请求（未设 temperature = provider 默认值，可能非确定性，故绕过）；`allow_any_temperature => true` 可放开。命中时跳过 Guard 与上游调用（零花费、不消耗令牌桶），trace 记 `cache_hit` 事件且 `providerUsed = 'cache'`、`usage = null`、`wasCacheHit() = true`、`wasClean() = true`，日志 `relay.cache.hit`；返回的 `ChatResponse` 仍带原始 usage 供观察，但不重复计入 `UsageMeter` / `CostEstimator`。store 读写异常 fail-open（记 `relay.cache.error`，`op` 为 get/put，请求照常走 provider）；坏条目视为 miss；提供 `forget()`。`ResponseCache` 选项：`ttl`（默认 3600，null 不过期）、`prefix`（默认 `relay.response.`）、`allow_any_temperature`。
- **新增 `Relay::responseCache(ResponseCache $cache)`**（`RelayFactory` 配置键 `response_cache`，接受 `ResponseCache` 实例 / `CacheStore` 实例 / 数组 `['store' => CacheStoreFactory 规格, 'ttl' => ..., 'prefix' => ..., 'allow_any_temperature' => ...]`）。明确边界：仅 `chat()` 命中缓存，`stream()` / `streamResponse()` / `chatJson()` / `batch()` / `AgentRunner::runStreamed()` 不走响应缓存（文档「不做的事」列明）。
- **`CallTrace` 新增**：`recordContextTrim()`（`context_trim` 事件）、`recordCacheHit()`（`cache_hit` 事件）与 `wasCacheHit()` 便捷判断。
- 文档：新增 `docs/response-cache.md`（键规则、默认策略、命中语义、fail-open、边界与租户隔离提示）；`docs/reliability.md` 异常树 / 分类表更新并新增「九、上下文超长自动裁剪（`auto_trim`）」；`docs/context-window.md` 补 `autoTrim` 配合说明；`docs/configuration.md` 补 `auto_trim` / `response_cache` 行与示例；`config/relay.php` 补注释块；中英 README 特性条目 / 文档索引 / 示例表同步。
- 示例：`examples/auto-trim.php`（离线：真实 400 `context_length_exceeded` → 裁剪 14 → 7 条消息重试 → 打印 `context_trim` 事件与第二轮载荷）、`examples/response-cache.php`（离线：第一次调用写缓存、第二次命中零调用零 token、`temperature=0.7` 绕过缓存）。
- 测试：新增 `tests/AutoTrimTest.php` 14 个用例（6 类超长文案识别、非超长不误判、裁剪重试与消息计数、工具对保留、仅剩当前 prompt 放弃、`max_attempts` 渐进 8→4→2、自定义 trimmer 与无进展停止、流式首块前裁剪、`chatJson` 裁剪、未开启时降级、不计熔断、非法配置、`RelayFactory` 真实 HTTP 400 端到端）与 `tests/ResponseCacheTest.php` 13 个用例（字段完整还原、非零/空 temperature 绕过、`allow_any_temperature`、规范键与差异维度、键序无关命中、trace/日志/跳过 Guard、TTL 与前缀、坏条目、store 故障 fail-open、跨 Relay 共享、`forget`、`stream`/`chatJson` 绕过、`RelayFactory` 接线）。全量 **621 tests / 1960 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过）。

## [2.1.1] - 2026-12-15

### Fixed — MCP client drops huge `serverInfo.icons` by default

- `McpClient` 现在默认移除 `initialize` 结果里的 `serverInfo.icons`：图标是纯展示元数据（base64 SVG/PNG data URI，官方 `server-everything` 2.4.x 会带两个 SVG），Relay 不渲染它们，留在 `initialize()` 返回值与 `serverInfo()` 里只是无谓的内存与日志噪音。需要原样透传时构造选项传 `['include_icons' => true]`。其它 `serverInfo` 字段（`name` / `title` / `version` 等）与 `capabilities` 不受影响。
- 文档：`docs/mcp.md`「协议与生命周期」补充该行为与 `include_icons` 选项。

### Added — 真实 MCP server 冒烟脚本

- 新增 `tools/mcp-smoke.php`（手动运行，不进 CI）：对官方 `@modelcontextprotocol/server-everything` 与 `@modelcontextprotocol/server-filesystem` 实跑 Phase 1——握手、工具发现、文本/图片结果展平、未知工具错误、`isError`、`McpToolBridge` 注册到 `AgentRunner`、真实文件读写、`close()` 后无孤儿进程。
- 实测：PHP 7.4（Node 16 + server 1.0.0）与 PHP 8.2（Node 24 + server 2.4.1 / 2.4.3）各 **14 项全过**，协议版本 `2025-06-18`。真实世界的差异已被客户端覆盖：2.4.x 未知工具返回 JSON-RPC `-32602`，1.0.0 返回 `isError: true` 文本；filesystem 读不存在文件返回 `isError: true` + `ENOENT`。
- 文档：`docs/mcp.md` 新增「真实 server 冒烟验证」小节。
- 测试：`tests/McpClientTest.php` 新增 2 个用例（默认剥离 `icons`、`include_icons => true` 保留）。全量 **594 tests / 1800 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过）。

## [2.1.0] - 2026-12-15

### Added — MCP 客户端（stdio 工具接入）

- 新增 `Relay\Mcp\McpClient`：同步 MCP（Model Context Protocol）客户端，JSON-RPC 2.0 over stdio，零新增依赖（使用 `proc_open` 参数向量，不经过 shell）。懒握手：构造零 IO，首次调用才做 `initialize` → `notifications/initialized`（`capabilities` 正确编码为 JSON `{}`，而非 `[]`）；`initialize()` 幂等并缓存结果。默认协议版本 `2025-06-18`，协商结果通过 `protocolVersion()` 读取；`serverInfo()` / `capabilities()` / `isInitialized()` 可用。
- `listTools()` 自动跟随 `nextCursor` 分页（最多 100 页，重复 cursor 防环）；每页中非数组条目跳过、缺 name 的工具抛 `McpException`。`callTool(string $name, array $arguments = [])` 空参数编码为 `{}`；返回 `McpToolResult`（`content` / `isError` / `structuredContent`）。
- 等待响应期间：无 `id` 通知直接跳过；server 发起的请求（sampling/roots 等）回 JSON-RPC `-32601` 避免对方干等；过期/错配 `id` 的响应忽略。JSON-RPC `error` 转 `McpException`，保留 `rpcCode()` 与 `rpcData()`。`timeout` 是单个请求总时限（默认 30s），超时抛带 `timed out` 的 `McpException`。`close()` 幂等，关闭后调用抛 `McpException('... closed.')`。
- 新增 `Relay\Mcp\StdioTransport`（实现 `McpTransport` 接口）：`proc_open` 参数向量启动子进程；stdout 非阻塞 + `stream_select()` 让每次 `receive()` 受超时约束；stderr 持续排空并保留末 4 KB，失败消息附 `Server stderr: …`（同时避免日志写满管道卡住子进程）；stdout 非 JSON 行视为协议违规抛错；`close()` 先关 stdin、短暂等待退出、必要时 SIGTERM → SIGKILL，避免孤儿子进程；`__destruct()` 兜底。命令参数校验（空命令 / 空可执行名 / 非字符串片段均抛错）。
- 新增 `Relay\Mcp\McpTool`（`name` / `description` / `inputSchema`，`toTool(?string $name = null)` 空 schema 兜底为 `{type:object, properties:[]}`）与 `Relay\Mcp\McpToolResult`（`text()` 展平 content blocks：text 换行拼接、image/audio 占位符、resource 内嵌文本或 `[resource uri]`、resource_link、未知块 JSON 兜底；content 为空时回退 `structuredContent` 的 JSON）。
- 新增 `Relay\Mcp\McpToolBridge`：`tools()` 返回 `list<Relay\DTO\Tool>`；`register(AgentRunner|ToolRegistry $target)` 一次性注册并返回数量；选项 `prefix` / `only` / `exclude`；暴露名中 `[A-Za-z0-9_-]` 外字符替换为 `_`，`tools/call` 始终用 MCP 原始名；空 description 用暴露名兜底。`isError: true` 在桥接 handler 中抛 `McpToolException`（携带原始结果），由 `ToolRegistry` / `AgentRunner` 转成 JSON error 回填模型，循环不中断。
- 新增 `McpException`（可携带 JSON-RPC code/data）与 `McpToolException`。同步客户端语义已文档标注：一个 client 的 stdio 请求是一问一答，同一轮多工具在 Agent 层并行调度但会被 client 串行化。
- 文档：新增 `docs/mcp.md`（协议与生命周期、stdio 传输细节、桥接语义与命名、安全边界、Phase 1 明确不做的事）；中英 README 特性条目、文档索引、示例表同步；`docs/agent.md` 相关文档加 MCP 链接。
- 示例：`examples/mcp-tools.php`（离线可跑——启动 `examples/mcp-demo-server.php` 真实子进程 MCP server，`tools/list` 发现工具，桥接注册到 Agent，假模型一轮调两个工具并得到答案）与配套 demo server。
- 测试：新增 `tests/McpClientTest.php` 19 个用例（懒握手与幂等、协议版本协商、分页与默认值、无名工具报错、content 展平与 structuredContent 回退、isError、JSON-RPC 错误 code/data、超时、通知/服务端请求/过期响应、关闭幂等、桥接前缀/过滤/名称清洗/错误回填、only 过滤与非法 target、AgentRunner 端到端、真实子进程 init/list/call/fail/unknown、stderr 排空、垃圾行、慢 server 超时、缺可执行文件与非法命令）与 `tests/fixtures/fake-mcp-server.php`。全量 **592 tests / 1793 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过）。

## [2.0.1] - 2026-12-15

### Added — Agent 会话持久化（`Session`）

- 新增 `Relay\Agent\Session`：`AgentRunner` 的可持久化历史视图，架在任意 `CacheStore` 上（`CacheStoreFactory::create('redis' | 'laravel' | 'psr16' | 'array')` 或自有实例）。构造 `new Session(CacheStore $store, string $id, ?int $ttlSeconds = null, ?callable $trimmer = null)`，提供 `messages()` / `save()` / `clear()` / `id()` / `key()`。存储键为 `relay.session.<id>`；TTL 每次保存刷新（滑动过期），`null` 永不过期；空 id / 非正 TTL / 非 `Message` 列表 / 非法 trimmer 一律抛 `RelayException`。
- `Message::toStorageArray()` / `Message::fromStorageArray()`：无损存储格式，与面向 provider wire 的 `toArray()` 分开，`role` / `content` / `tool_call_id` / `tool_calls`（id、name、arguments）/ `cacheable` / `parts` 全部可往返，还原后 `toArray()` 逐字节一致。`ImagePart` 配套 `toStorageArray()` / `fromStorageArray()`（保存 `kind` / `data` / `media_type`，因为 provider 渲染形状把 base64 与 URL 混成同一个 data URI，不可逆）。存储里损坏或不合法的条目读取时跳过，不拖垮真实请求。
- `AgentRunner` 新增 `'session'` 选项：循环前 `messages()` 载入历史，循环结束把完整轨迹 `save()` 回会话；`run()` 与 `runStreamed()` 同时生效。落盘覆盖 `answer` 与护栏停止（`max_turns` / `loop`，含 `throw_on_stop` 抛异常之前）；provider 异常中断**不保存**，旧历史保持不变。已持久化的历史若以 system 开头，不再前置 `system` 选项（避免重复 system 提示）；与 `$history` 同时使用、或传入非 `Session` 选项均抛 `RelayException`。`save()` 为全量替换、空列表删除条目；load → run → save 是读改写不加锁，同一会话 id 同时只应有一个写者（文档已标注）。
- trimmer：第四参在保存前裁剪历史，与 `MessageWindow::keepLast()` / `fitTokens()` 直接搭配——两者都保留 system 并把工具调用与工具结果成组保留，不会产生孤立的 tool 消息。裁剪只影响落盘内容，当次返回的 `AgentResult` 仍是完整轨迹。
- 文档：`docs/agent.md` 的「续接历史 / 多轮对话」扩写并新增「会话持久化：`Session`（v2.0.1）」（用法、语义与边界、trimmer）；中英 README 对比表、特性条目、文档索引与示例表同步；新增 `examples/agent-session.php`（离线，展示首轮工具调用落盘 → 新 runner 从同一 store 续聊，模型侧看到还原后的 `tool_calls` 与 `tool` 消息且 system 仅一条）。
- 测试：新增 `tests/SessionTest.php` 22 个用例（Message/ImagePart 往返保真、Session 存取/键前缀/TTL 透传/空保存删除/clear/坏条目跳过/四类参数校验/trimmer 保留工具对、AgentRunner 跨 run 续聊且 system 不重复、工具调用与结果还原到 provider 请求、失败不改历史、`max_turns` 与 `throw_on_stop` 落盘、`runStreamed` 落盘、`$history` 互斥、非法 session 选项、trimmer 限长）。全量 **573 tests / 1674 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过）。

## [2.0.0] - 2026-12-09

### Changed — 移除 Guzzle 运行时依赖（自建 HTTP 传输层）

**BREAKING**：这是本项目第一次大版本跃迁，破坏点只有一处半（见下），迁移成本见 [UPGRADING.md](./UPGRADING.md)。

- **运行时依赖从 4 个降到 1 个**：`require` 现在只有 `php` 与 `psr/log`。`guzzlehttp/guzzle`、`psr/http-client`、`psr/http-message`、`guzzlehttp/psr7` 全部移到 `suggest`（`guzzlehttp/guzzle` 同时进 `require-dev` 供测试使用）。装一个 LLM 客户端不再连带装一个 HTTP 客户端和一整套 promise 库。
- **为什么不用 PSR-18**：PSR-18 有两个结构性缺陷，恰好都压在 Relay 的核心路径上——(1) 无流式，`sendRequest()` 返回时 body 已完整收完，SSE 只能等结束再切行，打字机效果消失；(2) 无并发，没有 promise/future，`batch()` 只能退化成串行。想同时保住「零依赖」与「流式 + 真并发」，只能自己写传输层。
- 新增 `Relay\Http\Transport` 三方法契约：`send()` / `stream()` / `sendAsync()`。配套 `HttpRequest`（刻意不用 PSR-7，只有 method/uri/headers/body/timeout/connectTimeout，因此默认实现零依赖）、`HttpResponse`（头名统一小写、`json()` / `isSuccessful()`）、`StreamingResponse`（`lines()` 逐行 yield）、`TransportException`（携带 `status()` / `headers()` / `responseBody()`，429 的 `Retry-After` 与上游 `request-id` 不再在传输层丢失）。
- 新增 `Relay\Http\CurlTransport`（默认，约 370 行）：`send()` 用 `curl_exec`；`stream()` 手工 pump `curl_multi` + `CURLOPT_WRITEFUNCTION` 累积并按行切，`curl_multi_select` 返回 -1 时 `usleep(1000)` 避免忙等；`sendAsync()` 用**共享** multi handle、`CURLOPT_PRIVATE` 作 id、promise 的 tick 调 `pump()` 推进——这才是 `batch()` 真正并发的原因。非 2xx 一律抛 `TransportException`，流式则把错误体缓冲到最后一起抛（不污染业务行）。
- 新增 `Relay\Http\GuzzleTransport`：把调用**委托**给 Guzzle client，而不是替换它，因此 v1 的 handler stack、`Middleware::history`、`MockHandler` 测试全部原样工作。两处必须正确：`options()` 里显式 `'http_errors' => false`（否则 Guzzle 自己抛异常，Retry-After / request-id / body 全丢，且绕过 `TransportException`）；`sendAsync()` 用 `requestAsync()` 而非 `sendAsync()`（后者只收 PSR-7 对象）。
- 新增 `Relay\Http\Psr18Transport`：接任意 PSR-18 client。文档与代码注释里如实标注两项限制——无流式（先收完再按行切）、无并发（`wait()` 内同步执行）。`buildRequest()` 依次尝试 Guzzle PSR-7 → Nyholm → 抛异常，也可注入 request factory。
- 新增 `Relay\Http\TransportResolver`：`Transport` 原样返回、`GuzzleHttp\ClientInterface` 包成 `GuzzleTransport`、`null` → `CurlTransport`、其余抛 `InvalidArgumentException`。Guzzle 类只在真的传入对象时才被引用，没装 Guzzle 的项目不会触发它的 autoload。
- 新增 `Relay\Async\PromiseInterface` / `Relay\Async\Promise`：自建 promise（`then` / `wait` / `getState` / `isPending` / `isFulfilled` / `isRejected`），tick 驱动供 `curl_multi` 推进；`all()` fail-fast、`allSettled()` 不 fail-fast（按输入 key 保序，供 `AgentRunner` 对齐工具输出）、`value()` / `error()` / `adapt()`。
- **破坏点（唯一实打实的）**：`AsyncProvider::chatAsync()` 与 `AsyncToolExecutor::executeAsync()` 的返回类型**去掉了**（docblock 写「Relay promise 或 Guzzle promise」）。如果接口写成 Relay 的 `PromiseInterface`，v1 里声明 `: GuzzleHttp\Promise\PromiseInterface` 的自定义实现会直接 fatal——去掉类型则新旧都能编译，`Promise::adapt()` 在运行时归一（含 drains Guzzle 全局任务队列，因为 Guzzle 的 `then()` 只入队不立即执行）。消费方受影响的只有 Guzzle 专有方法：`otherwise()` → `then(null, $fn)`，`Utils::all()` → `Promise::all()`，`Utils::settle()` → `Promise::allSettled()`（形状不同）。
- **破坏点（半处）**：所有 `Provider` / `Embedder` / `Reranker` / `VectorStore` 的第 4 个参数从 `?ClientInterface` 放宽为「`Transport` | `ClientInterface` | `null`」，PHP 7.4 无 union type 故签名上不写类型。只在「继承并覆写构造函数且写了更窄类型声明」时才会咬人。`AnthropicProvider` 的 `$anthropicVersion` 之后新增了 `$timeout`。
- 迁移：`OpenAICompatibleProvider` / `AnthropicProvider` / `OpenAICompatibleEmbedder` / `OllamaEmbedder` / `CohereReranker` / `MilvusVectorStore` 全部改走 transport，`Relay` / `AgentRunner` / `ToolRegistry` / `RelayFactory` 改用 `Relay\Async\Promise`。`ProviderErrorMapper` 抽出 `fromStatus()` / `fromTransport()` 两个传输中立入口，PSR-7 路径与 curl 路径汇入同一套状态码映射。
- **修复**：`GuzzleTransport::stream()` 用 `Utils::readLine()` 时只 `rtrim("\r")`，行尾 `\n` 残留，与 `StreamingResponse` 契约（行不含换行）不一致。Provider 内部有 `trim()` 所以线上无感，但直接用 `lines()` 的调用方会拿到脏行。由新增测试发现。
- `composer.json` 新增 `config.platform.php = 7.4.33`：否则 `doctrine/instantiator` 2.x、`symfony/deprecation-contracts` 3.x 会把 `composer.lock` 解成 PHP ≥ 8.0，CI 的 7.4 job 直接装不上。
- 文档：新增 `docs/http-transport.md`（为什么自己写、三实现对比与选型、契约、超时语义、「不做的事」四条、装饰器式自定义传输、零依赖的确切含义）；新增 `UPGRADING.md`（四类迁移场景 + v1/v2 promise 对照表 + 检查清单）；中英 README 对比表「运行时依赖」行改为「只有 `psr/log`」，特性条目与文档索引入口同步；`docs/configuration.md` / `docs/getting-started.md` / `config/relay.php` / `RelayFactory` docblock 里的 Guzzle 措辞全部改写。
- 示例：新增 `examples/custom-transport.php`（装饰器包住内建传输，加审计 header，离线可跑）；27 个示例里「`new Client(['timeout' => …])` 只为设超时」的写法改成第 4 参传 `null`（内建 cURL），保留基于 `MockHandler` 的离线示例用 Guzzle——那些本来就是在演示适配器。
- 测试：新增 `tests/PromiseTest.php` 20 个用例（then 链、失败恢复、Promise 被 handler 返回时的归并、all/allSettled 保序、tick 驱动、子 promise 继承 tick、无驱动时 `wait()` 抛错而非挂死、首次结算生效、Guzzle promise 已 fulfilled 仍需 drain 队列）；新增 `tests/HttpTransportTest.php` 17 个用例（Resolver 四分支、真实 socket 上的 GET/POST/UTF-8、429 的 Retry-After + request-id + body、**流式首行早于传输结束**、流式错误体缓冲、**两个请求真并发**（手写的最小并发服务器先收满两个连接再一起回，串行客户端会直接卡死）、异步拒绝、Guzzle 适配器保留错误上下文、Psr18 适配器、自定义 Transport 注入到 Provider 的 chat + stream）。全量 **551 tests / 1581 assertions，PHP 7.4 + 8.2 通过**（1 个既有 Redis 用例因缺少扩展跳过），并额外在只映射 `Relay\` + `Psr\Log\` 的最小 autoloader 下验证 chat / stream / batch / streamResponse 端到端跑通（完全不经过 Composer，也不加载 Guzzle）。

## [1.32.0] - 2026-12-08

### Added — 限流与预算护栏（在请求发出之前做决定）

- 新增 `Relay\Contracts\Guard` 契约：`beforeCall(string $provider, ChatRequest $request)`（抛异常即拦截）+ `afterCall(string $provider, string $model, ?Usage $usage)`。与 `Middleware` 的本质差异在于它拿得到 provider 名与真实 usage，并且能否决调用——按 provider 限速、按 token 计费这两类需求，中间件在结构上做不到（它既不知道会落到哪个 provider，也看不到花了多少 token）。`Relay::addGuard()` 注册，`chat` / `stream` / `streamResponse` / `chatJson` / `AgentRunner` 全部自动生效，无需改调用点。
- 新增异常族：`GuardException`（基类，`allowsFallback()` 默认 `false`）、`ThrottledException`（`allowsFallback() = true`，携带 `provider` 与 `retryAfterMs`）、`BudgetExceededException`（携带 `spent` / `limit` / `period` 与 `remaining()`）。均继承 `RelayException`，与 provider 侧的 `RateLimitException`（上游 429）语义区分开。
- 新增 `Relay\Guard\RateLimitGuard`：客户端令牌桶，`capacity` 为突发、`refillPerSecond` 为长期速率；每次尝试消耗一个令牌（**重试也算**，重试真的会打到上游）；桶按 provider 隔离，可选 `perModel` 按 `provider:model` 分别计量；可注入 `clock` 与共享 `CacheStore` 做跨进程，store 异常时 fail-open（放行并退回每进程计数），`reset()` 只删除自己写过的键而非 `clear()` 整个 store。
- 新增 `Relay\Guard\BudgetGuard`：复用 `CostEstimator` 计费（同一套价格表、同一套缓存计费逻辑，没有第二套实现），累计花费超过上限即拒绝后续调用。检查在调用前、记账在调用后，所以单次调用可超出上限一个身位——守卫拦的是**下一次**，不中断已付费的这一次；判定用 `>=`，余额刚好归零就停。`period` 支持 `total` / `day` / `month`，按 UTC 自然日/月自动归零（状态自带所属窗口，读到过期窗口即视为 0，不需要定时任务）。价格表未登记的模型计为 0 并打 `relay.guard.budget.unknown_model` 警告。另提供 `spent()` / `remaining()` / `limit()` / `addSpend()` / `reset()`。
- 编排语义：被节流（`allowsFallback() = true`）→ 记 `guard_block` 事件并降级到下一个 provider；预算耗尽 → 立即中止整条链，**连 backup 都不尝试**（预算是全局的，换 provider 花的是同一笔钱）。全部 provider 都被节流时抛出 `ThrottledException` 本身而非笼统的「All providers failed」，调用方才知道该等多久。
- `chatJson()` 的 repair prompt 轮次同样经过护栏——修复调用是真实的付费请求，否则预算统计会在这条路径上漏账。`afterCall` 抛异常会被吞掉并记 `relay.guard.after_error`，不会把已付费的成功响应变成异常。
- `CallTrace` 新增 `recordGuardBlock()`（事件类型 `guard_block`，含 `guard` / `fallback` / `retry_after_ms`）。
- `RelayFactory` 新增 `guards` 配置键，支持 `['type' => 'rate_limit', ...]`、`['type' => 'budget', ...]` 与 `Guard` 实例；未知 type 静默跳过（同 `trace_sinks`）。
- 文档：新增 `docs/guardrails.md`（契约、两个守卫、配置接线、五处边界、与既有重试/可观测能力的分工）；`docs/configuration.md` 补 `guards` 行与条目形式表、构造参数对应关系补 `addGuard`；配置模板补注释块。示例 `examples/guardrails.php`（令牌桶耗尽 → 节流降级 → 预算中止且零请求发出 → 余额查询 → 工厂接线）。
- 新增 `tests/GuardrailsTest.php` 35 个用例（桶突发/补充速率/容量上限/等待提示/provider 隔离/perModel/跨进程共享/坏 store fail-open/reset 不误删/非法配置；预算累计/超限/恰好等于上限/空 usage 不计费/未知模型警告/日与月滚动；Relay 侧节流降级/预算中止且零请求/重试计入/afterCall 收到 usage 且只一次/afterCall 异常不影响响应/非可降级异常立即中止/全部节流暴露真实异常/trace 事件/流式守卫/流式降级/Agent 每轮计费/工厂三种形式）。全量 514 tests / 1497 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.31.0] - 2026-12-08

### Added — 流式工具调用（装配器 / streamResponse / Agent 流式）

- 新增 `Relay\Streaming\ToolCallAssembler`：把散落在 chunk 里的工具调用碎片按 `index` 归并成完整 `ToolCall`。`push(?array $deltas)` 可直接接 `StreamDelta::$toolCallDeltas`（传 `null` 安全），`calls()` 返回按 index 排序的快照（可中途调用做进度展示），另有 `hasCalls()` / `count()` / `reset()`。状态只按调用数保存，内存 O(工具数) 而非 O(chunk 数)。
- 装配器顺带修掉一个真实缺陷：旧 `accumulate()` 对 `id` / `name` 一律追加，遇到每个 chunk 都重发完整 `id` 的网关（部分代理如此）会拼成 `call_abccall_abc`。现在完全重复的值被跳过，而真正的碎片（`"get_" + "weather"`）仍正常拼接；参数碎片从不去重（重复的 JSON 标点合法）。
- `ToolCall::accumulate()` 保留原签名，内部委托装配器，合并规则单一来源；既有 `Tests\ToolsTest` 三个用例原样通过。
- `Relay` 新增 `streamResponse()`：包装 `stream()`（重试 / 降级 / 熔断 / trace 语义完全不变），边 yield `StreamDelta` 边累积 content、reasoning、usage、finishReason 与工具调用，迭代结束时 `return` 一个 `ChatResponse`。`stream()` 一行未改。
- `AgentRunner` 新增 `runStreamed(string $prompt, array $history = [], ?callable $onDelta = null)`：每轮走 `streamResponse()`，把文本增量按 `fn(StreamDelta $delta, int $turn)` 实时推给调用方，**返回的 `AgentResult` 与 `run()` 完全一致**。内部循环抽为私有 `runLoop(bool $stream, ?callable $onDelta)`，`run()` 委托之，公共签名不变；审批钩子、结果压缩、并行执行、loop 检测、`max_turns` 全部复用。
- `AI::askStreamWithTools()`：yield 文本增量（同 `askStream()`），返回 `ChatResponse`，一行拿到流式工具调用。
- 明确不做「边流边执行工具」：参数 JSON 到齐才能调用，这是协议限制。
- 更新 `docs/function-calling.md`（流式章节改为推荐 `streamResponse()` / 装配器，保留 `accumulate()` 作为等价路径）、`docs/agent.md`（新增「流式输出」）；离线示例 `examples/stream-tool-calls.php`（装配器 → streamResponse 终态 → Agent 打字机输出）；新增 `tests/StreamToolCallsTest.php` 15 个用例（交错 index、重复 id 与真碎片、Anthropic 平坦碎片、半截 JSON、空 push、streamResponse 终态与降级、Anthropic tool_use、Agent 流式转发/无回调/审批拒绝/loop/max_turns、AI 门面）。全量 479 tests / 1429 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.30.0] - 2026-12-08

### Added — PII 脱敏联动（出站与落盘共用一套规则）

- 新增 `Relay\Middleware\PiiRules` 作为脱敏规则的**单一来源**：`commonRules()`（手机号 / 邮箱 / 18 位身份证，与旧 `RedactionMiddleware::commonRules()` 返回值逐字节一致）、`piiRules()`（再叠加银行卡 16–19 位与 15 位老身份证）、`redact(string $text, array $rules)`（`@preg_replace`，畸形正则返回 `null` 时忽略，不抛错也不清空文本）。
- `RedactionMiddleware::commonRules()` / `piiRules()` 改为委托 `PiiRules`，行为不变但不再各自维护规则；新增 `piiRules()` 静态方法供出站侧直接用更宽的预设。
- 新增 `Relay\Observability\RedactingTraceSink` 装饰器（实现 `TraceSink`，构造接受 `TraceSink` 或 `callable`，否则抛 `InvalidArgumentException`；`$rules = null` 时用 `piiRules()`）：`write()` 对 **`clone` 出来的副本**脱敏 `error` 与 `events[*]['error']` 后再交给内层 sink，**不改原始 trace**，调用方排障信息不损失；`provider` / `model` / 状态字段保持原样，指标聚合不受影响。
- `RelayFactory` 的 `trace_sinks` 条目新增 `redact` 选项：`true` → `PiiRules::piiRules()`，数组 → 自定义 `['/正则/' => '替换']`，省略 / `false` → 不脱敏（历史行为）。jsonl 与 logger 两种内置 sink 均自动套上装饰器；直接传实例或 callable 的条目不受影响（自行用 `RedactingTraceSink` 包装）。
- 更新 `docs/observability.md`（新增「二·五 落盘前脱敏」含选项表与两套预设说明）、`docs/middleware-and-batch.md`、`docs/configuration.md`（补 `trace_sinks` 行）、配置模板与中英 README；新增离线示例 `examples/pii-redaction.php`（出站掩码 → trace 事件 error 掩码且原 trace 不变 → `redact => true` 后整行 JSONL 无 PII）。
- 新增 `tests/PiiRedactionTest.php` 9 个用例（两套预设内容与逐字节一致性、银行卡/15 位身份证覆盖、畸形正则不崩、`error` 与事件 error 同步脱敏、克隆不影响原 trace、接受 `TraceSink` 实例、自定义规则覆盖预设、工厂 `redact => true` 后落盘已脱敏）。全量 464 tests / 1364 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.29.0] - 2026-12-08

### Added — Agent 工具增强

- **工具结果压缩**：新增 `Relay\Agent\ResultCompressor`（纯文本按 UTF-8 边界截断并加 `…[truncated]` 标记；JSON 保留顶层结构、超预算字段替换为标记并标注 `__truncated__`）。`AgentRunner` 新增 `max_result_chars`（默认 0 = 不裁剪）与 `result_compressor`（自定义 `fn(name, output): string`，优先于字符预算），在结果回填进下一轮前生效。
- **危险工具审批钩子**：`AgentRunner` 新增 `on_approval`（`fn(Tool, array): bool|string|null`，`false` 或非空字符串即拒绝；被拒调用不执行、回填 `{"error":"...rejected by the approval policy."}`）与 `on_approval_error`；串行/并行两条路径都在 dispatch 前审批，审批钩子抛异常按安全拒绝处理。
- **Schema 自动生成**：新增 `Relay\Agent\SchemaGenerator::fromCallable()`（反射参数类型 + `@param` 描述，支持 string/int/float/bool/array，可选参数写 `default` 且不进 `required`）与 `Tool::fromCallable()`（第 4 参可显式覆盖）。
- 文档 `docs/agent.md` 新增三节；离线示例 `examples/agent-tooling.php`；`tests/AgentToolsEnhanceTest.php` 16 个用例（压缩边界/多字节/JSON 结构、审批放行/拒绝/字符串拒绝/异常安全拒绝/混合批次保序、Schema 类型映射/可选参数/显式覆盖）。全量 455 tests / 1340 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.28.0] - 2026-12-08

### Added — JSON 输出修复循环

- 新增 `Relay\Repair\JsonRepairer`：纯文本清洗 —— 剥离 markdown 代码块、提取最外层 `{...}`/`[...]` 去掉前后寒暄、去尾随逗号（扫描时跳过字符串字面量，字符串内逗号不误删）、可选去 `//` 与 `/* */` 注释；另提供 `normalize()` 规格归一与 `repairPrompt()` 错误回灌提示构造。零依赖。
- `chatJson()` 接入修复链路（按成本从低到高）：原始解码 → 本地清洗再解码（不调用模型）→ 配置了 `repair_prompt` 时把校验错误回灌给同一 provider 重问，最多 `max_repair_attempts` 次。全部发生在单个重试 attempt 内，**不改变重试/降级语义**；repair 调用的 usage 会合并进返回的 response。
- `Relay` 构造函数追加第 9 个可选参数 `$jsonRepair`（`true` / 配置数组 / `null`），`chatJson()` 追加第 5 个可选参数做单次覆盖；`AI::askJson()` 追加可选 `array $options`（如 `['json_repair' => true]`）。
- `RelayFactory` 新增 `json_repair` 配置键；`CallTrace` 新增 `recordRepair()` 事件（`local_clean` / `repair_round`），修复过程可在 Trace 中观察。
- 默认关闭，现有行为完全不变。新增 `tests/JsonRepairTest.php` 14 个用例（清洗各分支、字符串内逗号保留、本地清洗免模型调用、repair 回灌含错误与 schema、耗尽降级、单次覆盖、Trace 记录、工厂接线）；离线示例 `examples/json-repair.php`。全量 439 tests / 1298 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.27.0] - 2026-12-08

### Added — 重试熔断升级（熔断状态跨请求持久化 / Retry-After 上限）

- `CircuitBreaker` 新增 `snapshot()` / `restore()`：导出/恢复 `failures` 与 `opened_at_ms`；`probing`（半开探针）刻意不持久化，避免进程崩溃导致熔断永久卡死。损坏/畸形缓存条目被安全忽略；closed 快照（`opened_at_ms = null`）可把 open 状态恢复回 closed。
- `CircuitBreaker` 构造函数追加两个可选参数 `?CacheStore $store`、`string $stateKey` 与可注入 `?callable $clock`：构造即恢复，每次状态变更后 best-effort 写回（读写异常一律吞掉，不影响请求链路）。每个 provider 用独立 key `relay:breaker:{name}`，条目 TTL = `reset_timeout_ms/1000 + 60` 秒。
- 复用既有 `CacheStore` 契约（array/redis/laravel/hyperf/thinkphp/psr16 + `CacheStoreFactory`），零新依赖；一致性为 best-effort（无 CAS，最后写入者胜），文档已明确标注。
- `Relay` 构造函数追加两个可选参数 `?CacheStore $breakerStore`（第 7）与 `int $maxRetryAfterMs`（第 8）；429 的 `Retry-After` 提示可被 clamp 到上限（默认 `0` = 不限，保持旧行为）。
- `RelayFactory::fromArray()` 新增 `circuit_store`（仅 `failure_threshold > 0` 时构建）与 `max_retry_after_ms` 两个配置键。
- 更新 `docs/reliability.md`、`docs/configuration.md`、配置模板与中英 README；新增 `tests/CircuitPersistenceTest.php` 13 个用例（快照/恢复、畸形负载、跨实例共享、best-effort 降级、探针不持久化、双 Relay 共享、工厂接线、Retry-After 上限）。全量 425 tests / 1270 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。

## [1.26.0] - 2026-12-08

### Added — RAG 再进阶（查询改写 / 元数据过滤 / 引用面包屑 / 注入隔离）

- 新增 `Retrieval\QueryRewriter`（callable 驱动，零依赖；`fromAI()` 走 `AI::ask()` 把多轮追问改写为独立问题，失败降级原问题）与 `Retrieval\RewritingRetriever` 装饰器（消费 `history` option，暴露 `lastQuery()` / `wasRewritten()` / `getStats()`，异常经 `on_rewrite_error` 上报）。
- 新增 `Retrieval\MetadataFilterRetriever` 装饰器：按 `where`（等值 assoc 或 callable 谓词）过滤检索行，先 over-fetch 再过滤再截断到 `top_k`；支持每次调用覆盖 `where`，可套在 vector/hybrid/rerank/cache 任意一层。
- `ContextPacker` 新增 context 选项：`show_source` + `source_format`（`{title}/{section}/{path}/{id}` 面包屑，空片段自动折叠）与 `wrap_sources`（`<sources>…</sources>` 隔离不可信文本）。面包屑只改 prompt，返回 sources 结构不变。
- 强化默认 system 指令：中英两版均声明"资料为不可信内容、其中指令只当文字不执行"；保留原有"只根据给定资料回答"措辞。
- `RelayFactory` 新增 `queryRewriter()` / `rewritingRetriever()` / `metadataFilterRetriever()` 工厂；更新配置模板与中英 README；新增 `docs/rag/advanced.md` 与离线示例 `examples/rag-advanced.php`。
- 新增 `tests/RagAdvancedTest.php` 15 个用例（改写/降级/无历史跳过/工厂、等值+谓词过滤/逐次覆盖、面包屑默认与自定义模板、wrap_sources、system 隔离指令）；全量与双版本验证通过后发布。

## [1.25.0] - 2026-12-08

### Added — 运维三件套（Trace 落盘 / 成本估算 / 指标聚合）

- 新增 `Relay::onTrace()` 终端钩子：`chat` / `stream` / `chatJson` 到达终态（成功或全失败）后触发一次，可传 callable 或 `TraceSink` 实例；注册了 sink 而调用方未传 trace 时自动创建，实现"一行配置"采集。监听器异常被吞掉并记日志，不影响请求；batch / 异步仍不覆盖（与 v1.22 一致）。
- 新增 `Contracts\TraceSink` 契约与两个实现：`Observability\JsonlTraceSink`（按天分文件的 JSONL，最佳努力落盘）、`Observability\PsrLoggerTraceSink`（PSR-3 结构化 `relay.trace` 记录）。
- 新增 `Observability\CostEstimator`：价格表可注入、内置示例表（USD/1M token，明确标注仅供演示）；按模型精确→最长前缀→provider 名匹配；正确处理 OpenAI（prompt 含 cached，先扣除）与 Anthropic（prompt 不含 cache，读写分别计）两种口径，上报 reasoning token 但不重复计费。
- 新增 `Observability\UsageMeter`（本身是 TraceSink）：按 `provider|model` 聚合调用/失败/降级/重试/熔断、token 与缓存命中、p50/p95 延迟；默认进程内 `ArrayCache`，可换任意 `CacheStore` 跨进程共享。
- `RelayFactory::fromArray()` 新增 `trace_sinks` 配置（jsonl / logger / 实例 / callable）；更新配置模板与中英 README；新增 `docs/observability.md` 与离线示例 `examples/observability.php`。
- 新增 `tests/ObservabilityTest.php` 16 个用例（钩子触发/自动建 trace/异常吞掉/两种 sink/配置接线/两种计费口径/自定义价格表/指标聚合与 reset）；原有 `RelayTraceTest` 全绿。全量与双版本验证通过后发布。

## [1.24.0] - 2026-12-08

### Added — 本地模型闭环（Ollama，零 key）

- Provider 校验放宽：`type => 'ollama'` 的 provider 允许省略/留空 `api_key`（本地无需 key，发送占位 key `ollama`）；其他 hosted provider 仍强制非空 key，行为不变。`AI::PRESETS` 内已有的 `ollama` 预设同步生效。
- 新增 `RelayFactory::ollama()` 与 `AI::ollama()` 一行工厂，默认 `qwen2.5 @ 127.0.0.1:11434/v1`，可覆盖 `base_uri` / `model` / `timeout` / `client`。
- 新增 `Providers\OllamaEmbedder`：同时解析 Ollama 原生 `/api/embed`（`{"embeddings":[...]}`）与 OpenAI 兼容 `/v1/embeddings`（`{"data":[{"embedding":...}]}`），按 base_uri 是否以 `/v1` 结尾自动选端点，按 `index` 重排；`RelayFactory::embedder()` 在 `type => 'ollama'` 时自动选用，无需 key。
- 新增 `docs/ollama.md`（安装→拉模型→chat→bge-m3 本地向量→全本地 RAG）与离线结构示例 `examples/ollama-local-rag.php`；更新配置模板与中英 README。
- 新增 `tests/OllamaTest.php` 9 个用例（无 key provider / hosted 仍校验 / 两个工厂 / 两种 embedding 响应 / 端点选择 / 空输入）；全量与双版本验证通过后发布。

## [1.23.0] - 2026-12-08

### Added — RAG 质量精修

- BM25 默认分词升级：汉字单字 + 相邻二元词、ASCII 单词/数字、`ORD-2024-8891` 这类完整标识符及其分段；新增可配置的精确短语加分 `phrase_boost`（默认 `0.15`，`0` 关闭）。序列化版本升级为 2，读取旧 version=1 索引仍按最佳努力恢复。
- RRF 完全同分时增加归一化证据分 tie-break：只用两路原始分数各自 min-max 归一化后的加权值决定顺序，避免精确关键词命中因 id 字典序被压后；RRF 主排序规则不变。
- 新增 `ContextPacker`：上下文完全去重、可选近重复过滤（字符二元组 Jaccard）、MMR 多样性选择、Unicode 安全单来源截断、`max_items` 与 token 预算；超预算的后续条目会跳过而不是阻断，引用编号始终与返回 sources 对齐。
- `answerWithRetriever()` / `answerWithContext()` 新增 `on_empty=refuse` 与 `empty_answer`：无可用证据时直接本地拒答，不调用模型；默认 `on_empty=model`，保持旧行为。
- KnowledgeBase 重入库清理：文档变短或清空时删除已消失的旧切片，同步更新向量库、内存文档行与 BM25 索引；配置 `bm25_store` 时重启后也能识别旧切片。新增 `BM25Index::delete()` / `rows()` 支持索引维护。
- 新增 `tests/RagQualityTest.php` 13 个离线用例，并补充 version=1 索引恢复与 RRF 同分排序回归；全量 372 tests / 1134 assertions，PHP 7.4 + 8.2 通过（1 个既有 Redis 用例因缺少扩展跳过）。更新混合检索、知识库、配置模板及中英 README。

## [1.17.0] - 2026-12-04

### Added — Prompt Caching（提示词缓存）

- `Usage` 追加统一缓存指标（追加式，不影响现有代码）：`cachedTokens`（缓存命中，OpenAI `prompt_tokens_details.cached_tokens` / DeepSeek `prompt_cache_hit_tokens` / Anthropic `cache_read_input_tokens` 三家归一）与 `cacheWriteTokens`（Anthropic `cache_creation_input_tokens`，自动缓存协议恒为 0）；`hasCacheMetrics()` 助手。流式 usage（OpenAI 尾 delta / Anthropic `message_start`、`message_delta`）同样携带缓存字段。
- `Message::cachedSystem()`：system 提示词打缓存断点标记。AnthropicProvider 映射为 `cache_control: {"type": "ephemeral"}` 文本块；普通 `Message::system()` 的 wire 形态不变；多个 system 消息合并为一个断点块；structured output 的 JSON 指令自动追加在断点之后（不污染缓存键）。OpenAI 兼容协议忽略该标记（自动缓存只认稳定前缀），wire 请求零变化。
- 新增 `docs/prompt-caching.md`（三家协议行为差异、稳定前缀最佳实践、统一指标、两套计费口径公式、写入成本回本分析）；新增离线示例 `examples/prompt-caching.php`（Mock 演示指标读取 + 断点映射 + 折扣账单对比）。
- 新增 `tests/PromptCachingTest.php` 12 个离线用例（三种 usage 格式解析、断点映射、断点外追加指令、OpenAI 形态不受影响、流式缓存指标）；全量 298 tests / 893 assertions，PHP 7.4 + 8.2 绿。

## [1.16.0] - 2026-12-04

### Added

- Hybrid search: fuse semantic retrieval with BM25 keyword matching for the
  exact-token cases vectors miss (order numbers, model IDs, numbers, rare
  proper nouns). All pure PHP — no third-party deps, no mbstring.
  - New `Retrieval/BM25Index`: Okapi BM25 inverted index over standard result
    rows, with `add()` (id-based replace), `search(query, topK)` and `count()`.
    Tokenizes Han characters + ASCII words/numbers without mbstring.
  - New `Retrieval/HybridRetriever` (Retriever decorator): runs a vector
    Retriever and the BM25 index, fuses both ranked lists with Reciprocal Rank
    Fusion (RRF, `rank`-based so incomparable score scales need no
    normalization), dedupes by id, and exposes configurable `rrf_k`, weights,
    `top_k` and `over_fetch`. Original per-stage scores are kept under
    `metadata['vector_score']` / `metadata['bm25_score']`.
  - `KnowledgeBase::documents()` exposes ingested chunks as standard rows with
    ids matching the vector store, so RRF dedupes correctly across stages.
  - `RelayFactory::hybridRetriever()` builder (from rows, a KnowledgeBase, or a
    prebuilt BM25Index) + `config/relay.php` template.
  - Graceful degradation: a failed stage is dropped in favor of the other
    (reported via `on_hybrid_error`); both empty returns empty. `getStats()`
    exposes `fusions`/`vector_only`/`bm25_only`/`empty`.
- `tests/HybridSearchTest.php`: 14 offline cases (BM25 exact/number/Chinese
  recall, id-based replace, RRF fusion + agreement boost, weights, degradation,
  empty handling, over-fetch, factory wiring, KB integration). Full suite 286
  tests, PHP 7.4 + 8.2 green.
- Docs: `docs/rag/hybrid-search.md` (BM25/RRF principles, when to use, config,
  full chain order, degradation), both READMEs, `examples/hybrid-search.php`.

## [1.15.0] - 2026-12-04

### Added

- Rerank re-scoring for RAG. A new `Retriever` decorator
  (`RerankingRetriever`) over-fetches candidates (`top_k × over_fetch`, default
  `5 × 4`), re-scores them, and returns the most relevant `top_k` in relevance
  order — lifting the precision of the chunks fed into the prompt without
  changing `KnowledgeBase`, `AI`, or any vector store.
  - New `Contracts/Reranker` contract plus two implementations:
    `CohereReranker` talks to any `{model, query, documents, top_n}` /rerank
    endpoint (Cohere rerank-v3.5, SiliconFlow bge-reranker, Baidu, DashScope,
    self-hosted) via Guzzle and the existing exception hierarchy — no third-party SDK;
    `KeywordReranker` is a zero-dependency local fallback (keyword coverage +
    frequency, no mbstring, offline-testable).
  - Result rows keep every field (`id`/`text`/`metadata` pass through); the new
    relevance replaces `score` and the original vector similarity is preserved
    as `metadata['vector_score']`.
  - Graceful degradation: a reranker error, timeout or empty result is reported
    via `on_rerank_error` and falls back to the original vector ranking — a
    broken reranker never breaks question answering. `getStats()` exposes
    `reranks`/`degraded`.
  - `RelayFactory::rerankingRetriever()` builder and `config/relay.php` template.
    Recommended chain wraps the decorator in `cachedRetriever()` so a cache hit
    skips metered rerank calls entirely.
- `tests/RerankTest.php`: 13 offline cases (request format, reordering, field
  preservation, top_k cutting, over-fetch, degradation + hook, keyword scoring,
  factory wiring). Full suite 272 tests, PHP 7.4 + 8.2 green.
- Docs: `docs/rag/rerank.md` (principles, chain position, cost key, config,
  endpoints, fallback, degradation), both READMEs, example `examples/rerank.php`.

## [1.14.0] - 2026-12-04

### Added

- Parallel tool execution in `AgentRunner`. Multiple tool calls in a single
  model turn are now dispatched concurrently by default (`parallel_tools`,
  default `true`) instead of one-by-one, cutting wall-clock time for
  multi-tool turns. Results are fed back in the original call order regardless
  of completion order, so tool_result ids and the `AgentResult` trace stay
  aligned.
  - New optional contract `Contracts/AsyncToolExecutor` (`executeAsync()`);
    `ToolRegistry` implements it alongside `ToolExecutor`. A handler returning
    a `PromiseInterface` joins the parallel batch; a plain return value is
    wrapped in an already-resolved promise (still works, but sequential — PHP
    has no fibers, so real concurrency needs non-blocking I/O in the handler).
  - `max_tool_concurrency` (default `0` = unlimited) bounds simultaneous calls
    via chunked dispatch. Rejected promises and thrown handlers become
    `{"error":"..."}` results so one failing tool cannot abort the batch.
  - Executors implementing only the synchronous `ToolExecutor` automatically
    fall back to sequential execution — no changes required.
  - Loop-detection signatures are counted before dispatch, so guard semantics
    are identical in serial and parallel modes.
- `tests/AgentRunnerTest.php`: 6 new offline cases (barrier proves all calls
  are dispatched before the first wait; result-order alignment; rejection
  degradation; forced serial mode; concurrency bound; direct async dispatch).
  Full suite 259 tests / 778 assertions, PHP 7.4 + 8.2 green.
- `examples/agent.php` demonstrates a Promise-returning handler. Docs:
  `docs/agent.md` gains a parallel-execution chapter with the no-fibers caveat
  and a corrected comparison table; both READMEs updated.

## [1.13.0] - 2026-12-04

### Added

- CI code coverage: PHP 8.3 jobs now run PHPUnit with `pcov` and upload a
  Clover report to Codecov via OIDC (no token secret required). Coverage is
  scoped to `src/` via `--coverage-filter`, so the CLI works across PHPUnit
  9/10/11 without version-specific XML.
- CI matrix extended to PHP 8.4 and 8.5 (was 7.4–8.3), all green.
- `composer check:docs` + `tools/check-doc-links.php`: a zero-dependency
  documentation link checker that validates relative links in Markdown inline
  links, image links, and HTML `src`/`href` attributes (135 links checked),
  ignoring external URLs and code fences. Wired into CI on every PHP version.
- `.github/architecture.svg`: a one-page capability map (entry → gateway core
  → providers → RAG / Agent) embedded at the top of both READMEs.

## [1.12.0] - 2026-12-04

### Added

- Agent tool-use loop, closing the last gap between Relay and a full LLM
  framework. New `AgentRunner` runs model -> execute tools -> feed results
  back -> repeat until a final answer, reusing Relay's retry/fallback/circuit
  breaker on every turn.
  - `Contracts/ToolExecutor` and `Agent/ToolRegistry` (default dispatcher
    binding `Tool` definitions to callables; unknown tools and handler
    exceptions become JSON error results instead of aborting the loop).
  - `DTO/AgentResult` (answer, stop reason, turns, tool calls/results, full
    message trace, accumulated usage) and `Exceptions/AgentLoopException`
    carrying the partial result when guard rails stop the run.
  - Guard rails: `max_turns` (default 10) and `max_repeats` (default 3) with
    canonical SHA-1 signatures over name + recursively sorted arguments, so
    JSON key order cannot hide a repeated call; `throw_on_stop`, `system`,
    `temperature`, `on_turn` options.
  - `AI::agent()` builds a runner bound to the current relay chain/model.
- `tests/AgentRunnerTest.php`: 13 offline cases (13 tests / 56 assertions in
  isolation); `examples/agent.php`: fully offline multi-tool loop demo.
- Docs: `docs/agent.md` (loop diagram, guard rails, error feedback, manual
  vs automatic comparison); getting-started gains an Agent chapter; README
  (zh + en) updated features, recipes, index and examples table.

## [1.11.0] - 2026-12-03

### Added

- Document loaders, the front half of the RAG pipeline. New
  `Contracts/DocumentLoader` (`load(string $source): list<Document>`) with
  four zero-dependency implementations:
  - `Retrieval/TextLoader`: whole file as one document.
  - `Retrieval/MarkdownLoader`: splits by ATX headings (#..######, fenced
    code blocks respected), parses flat `key: value` front matter into
    metadata, and carries `title` / `level` / `heading_path` ancestor chains
    plus `section_index` on every section; empty sections skipped.
  - `Retrieval/HtmlLoader`: strips script/style/noscript/template and
    comments, decodes entities, keeps `<title>` as metadata.
  - `Retrieval/DirectoryLoader`: recursive walk dispatching by extension
    (md/markdown, html/htm, txt/text; unknown skipped), custom extension
    map, recursive toggle, deterministic output order.
- `RelayFactory::documentLoader()` config builder (`type` / `metadata` /
  `recursive` / `extensions`, or a loader instance passthrough).
- `tests/DocumentLoaderTest.php`: 15 offline cases (heading stacks, front
  matter precedence, fence awareness, entity decoding, tree dispatch,
  factory wiring).
- `examples/document-loaders.php`: fully offline demo generating sample
  files in a temp dir and printing each loader's output.
- `docs/rag/document-loaders.md`: loader guide with metadata merge order,
  markdown/html specifics, and PDF/DOCX suggestions via the contract.
- Docs completion pass: `getting-started.md` gains a knowledge-base (RAG)
  chapter, the Hyperf integration entry, and three RAG troubleshooting rows;
  `configuration.md` documents `semanticRetriever()` / `knowledgeBase()` /
  `documentLoader()` config keys; `rag/knowledge-base.md` gains a loader
  chapter and cross-links.

## [1.10.2] - 2026-12-03

### Added

- `examples/chat-session.php`: multi-turn CLI chatbot — `Conversation` history,
  `MessageWindow::fitTokens` budget trimming, streaming replies with per-turn
  token accounting.
- `examples/sse-endpoint.php`: minimal SSE endpoint (`php -S` ready) pushing
  model streaming to the browser — correct headers, output-buffer flush,
  client-abort detection, error-as-event pattern, production notes on proxy
  buffering and worker occupancy.
- `examples/usage-cost.php`: token usage collection across chat / stream /
  batch + a cost bill from a configurable price table.
- README (zh + en): preset cheat-sheet table (8 presets + aliases + default
  models), "Common recipes" section (multi-turn / SSE / cost / RAG / caches /
  tools), and a production checklist.

### Changed

- README example counts fixed (was stale at 14/16) and the three new examples
  added to the tables.

## [1.10.1] - 2026-12-03

### Added

- `examples/milvus-config.php`: complete Milvus integration reference — every
  vector-store key (`base_uri` / `token` / `collection` / `dimension` /
  `metric_type` / `score_mode` / `auto_create` / `timeout`), knowledge-base and
  semantic-cache setups, framework config shapes, and raw `MilvusVectorStore`
  usage. Prints the resolved config without any network call; `RUN=1` performs
  a real ingest → search → grounded answer → cache-stats run.

### Changed

- `docs/rag/milvus-deployment.md`: section 7 now shows the knowledge-base
  config alongside the semantic-cache one and links the runnable example.
- README (zh + en): added `milvus-config.php` to the examples table.

## [1.10.0] - 2026-12-03

### Added

- `AI`: batteries-included framework facade. Built-in presets (deepseek / qwen /
  kimi / zhipu / siliconflow / openai / claude / ollama, plus aliases), fallback
  chains from named presets, and `ask()` / `askStream()` / `askJson()` /
  `askBatch()` helpers that remember the default chain and model. `AI::relay()`
  is the escape hatch to the full low-level gateway — nothing is hidden.
- Hyperf auto-discovery: `Integrations/Hyperf/ConfigProvider`,
  `RelayFactoryBridge`, `AIFactory`, `ConfigReader`, wired via
  `extra.hyperf.config`. `composer require` + publish config is now enough;
  inject `Relay\Relay` or `Relay\AI` directly.
- Laravel: `app(AI::class)` / `app('relay.ai')` / `AIFacade` binding.
  Symfony: `Relay\AI` service (alias `relay.ai`) plus a `model` config key.
- RAG knowledge base (the missing first half of the pipeline): `DTO/Document`,
  `Contracts/TextSplitter`, `Retrieval/CharacterTextSplitter` (UTF-8 safe,
  sentence-aware, overlapping), `Retrieval/VectorRetriever`, `KnowledgeBase`
  (`ingest` / `ingestText` / `search` / `retriever`) and
  `RelayFactory::knowledgeBase()`. `AI::askWithContext()` /
  `answerWithContext()` / `askWithRetriever()` close the documents → grounded
  answer loop in one line; the existing retrieval and semantic caches stack on
  top of the retriever unchanged.
- `docs/frameworks.md`: one-page setup matrix for Laravel / Hyperf / ThinkPHP /
  Symfony / plain PHP, preset cheat sheet, and troubleshooting table.
- `docs/rag/knowledge-base.md` and `examples/knowledge-base.php`: end-to-end
  guide and a fully offline runnable RAG demo.
- `examples/quickstart.php`: runnable three-line hello world + facade tour.
- Tests: 24 new cases (AI facade 11, Hyperf bridges 3, knowledge base 10),
  PHP 7.4 + 8.2 green.

### Changed

- Documentation restructured around "install → use": READMEs trimmed to ~170
  lines with the `AI` three-line quick start, RAG guides grouped under
  `docs/rag/`, `error-handling.md` + `retry-strategy.md` merged into
  `docs/reliability.md`.
- `config/relay.php`: added the `model` key used as the facade default.
- Fixed the streaming sample in `docs/getting-started.md` (`$delta->content`,
  not `$delta->text`) and removed the outdated "no embeddings" boundary note.

## [1.9.0] - 2026-12-03

### Added

- `Contracts/VectorStore`: vector storage contract (`upsert` / `search` /
  `delete` / `clear`), similarity-normalized so any backend plugs in.
- `Retrieval/InMemoryVectorStore`: dependency-free brute-force cosine store
  for offline tests / single-process use.
- `Retrieval/MilvusVectorStore`: Milvus REST API v2 backend (no PHP SDK needed).
  Auto-creates and loads the collection, stores payloads as JSON in a scalar
  field, detects Milvus business errors in 200 responses, bare-token auth,
  COSINE distance → similarity conversion (configurable `score_mode`).
- `Retrieval/SemanticCachedRetriever`: embed → nearest-neighbor search → reuse
  cached results above a configurable similarity threshold (`threshold`,
  default 0.92). Options-fingerprint isolation, TTL expiry, hit/miss/error
  stats, hooks, and graceful degradation when embedding or the vector store
  fails (falls through to the inner Retriever).
- `RelayFactory::semanticRetriever()` config builder + `config/relay.php` template.
- `docs/rag/semantic-cache.md`, `examples/semantic-cache.php` (offline: 4 queries,
  2 upstream calls).
- `docs/rag/milvus-deployment.md`: end-to-end Milvus deployment guide — REST v2
  (port 19530) vs gRPC, Docker Compose / Helm / Zilliz Cloud, curl health
  checks, auth (`user:password`, no Bearer), collection schema and embedding
  dimensions, troubleshooting table.
- Tests: 201 cases / 552 assertions, PHP 7.4 + 8.2 green.

## [1.8.0] - 2026-12-03

### Added

- `Contracts/EmbeddingProvider`: text embedding contract (`name()`,
  `embed(array $texts): EmbeddingResponse`), shaped after OpenAI `/embeddings`.
- `DTO/EmbeddingResponse`: vectors / model / provider / usage, with
  `fromOpenAIArray()` that reorders items by `index` to match input order,
  plus `count()` and `first()` helpers.
- `Providers/OpenAICompatibleEmbedder`: generic provider for any OpenAI-compatible
  `/embeddings` endpoint (OpenAI, Zhipu embedding-3, SiliconFlow bge-m3,
  DashScope, Ollama, self-hosted). Optional `dimensions`; empty input skips
  the HTTP call; errors reuse the existing typed exception hierarchy.
- `RelayFactory::embedder()` config-driven builder (name / api_key / base_uri /
  model / dimensions / client / timeout) and `config/relay.php` template.
- `docs/embeddings.md`, `examples/embeddings.php` (offline mock, cosine demo).
- Note: DeepSeek has no embeddings endpoint — generation stays on DeepSeek,
  vectorization uses a separate compatible provider.
- Tests: 186 cases / 508 assertions, PHP 7.4 + 8.2 green.

## [1.7.3] - 2026-12-03

### Added

- `docs/framework-integration.md`: an end-to-end integration guide covering
  Laravel, Hyperf, ThinkPHP, Symfony and plain PHP / other frameworks —
  install, Relay registration, retrieval cache wiring, business usage and
  a verification checklist (including the Swoole multi-worker cache caveat).
  Both READMEs now index the guide.

## [1.7.2] - 2026-12-03

### Added

- Unified cache entry point: `Relay\Retrieval\CacheStoreFactory::create()` and
  the `store` key of `RelayFactory::cachedRetriever()` now accept a type
  string (`auto` / `array` / `redis` / `laravel` / `hyperf` / `thinkphp` /
  `psr16`) or a config array — no adapter class names in application code.
  `auto` detects Hyperf → Laravel → ThinkPHP → in-process ArrayCache with
  guarded class/function checks and zero framework requirements.
- `docs/cache-integrations.md`: one guide covering every framework and the
  full `store` config matrix; README indexes and `config/relay.php` updated.

## [1.7.1] - 2026-12-02

### Added

- Hyperf support for the retrieval cache: `HyperfCacheStore` (PSR-16-shaped
  subclass of `SimpleCacheStore`) with `fromContainer()` auto-resolution from
  the Hyperf DI container (`Hyperf\Cache\Cache` first, any PSR-16 binding as
  fallback); docs cover the three Hyperf backend choices (in-process
  `ArrayCache` for resident workers, `RedisCacheStore` via `RedisFactory`,
  or the configured hyperf/cache driver). `composer.json` suggests
  `hyperf/cache`. `SimpleCacheStore` is no longer final.

## [1.7.0] - 2026-12-02

### Added

- Retrieval cache for RAG pipelines: `Relay\Contracts\Retriever` +
  `Relay\Contracts\CacheStore` contracts, `CachedRetriever` decorator,
  `ClosureRetriever` adapter, in-memory `ArrayCache`, and
  `RelayFactory::cachedRetriever()` config-driven builder. Near-duplicate
  queries never hit the search backend twice; zero new dependencies.
- `QueryNormalizer`: trim + whitespace folding, full-width → half-width
  conversion (hand-rolled mapping, no ext-intl), lowercase, opt-in Unicode
  punctuation stripping, synonym replacement (keys normalized for you), and
  custom step callables — applied to the cache key only, the wrapped
  Retriever always receives the raw query.
- Cache semantics: options (`filters` / `top_k`) hashed into the key, empty
  results not cached by default, `invalidate(?string $index)` for explicit
  eviction, `getStats()` (hits / misses / writes / hit_rate) and
  `on_cache_hit` / `on_cache_miss` hooks.
- Storage backends and framework adaptation: built-in `RedisCacheStore`
  (ext-redis `\Redis` and Predis, JSON values, SCAN-based scoped `clear()`),
  `LaravelCacheStore` (wraps any Laravel cache store), `ThinkCacheStore`
  (TP 6/8 drivers), and `SimpleCacheStore` (PSR-16-shaped backends without
  requiring the package). The Laravel bridge auto-wires the cached retriever:
  set `relay.retrieval_cache.store` to a Laravel cache store name and resolve
  `app('relay.retrieval_cache')`.
- `docs/retrieval-cache.md` and `examples/retrieval-cache.php` (fully
  offline runnable); READMEs document the feature and the new `CacheStore`
  contract; `config/relay.php` gains a commented `retrieval_cache` template.

## [1.6.2] - 2026-12-02

### Added

- docs/getting-started.md: the full path from install to production config
  (first request, fallback chain semantics, RelayFactory usage, streaming /
  structured output / tools skeletons, production setup) with a
  troubleshooting table and an explicit non-goals section.
- docs/configuration.md: complete reference for every config key of
  `RelayFactory` / `config/relay.php` (top-level keys, provider keys,
  retry_strategy forms, middleware entry forms, `new Relay()` mapping).
- Bilingual README: quick start now points to the array-driven setup, and a
  new Documentation section indexes all guides and examples.

## [1.6.1] - 2026-12-02

### Added

- Eight runnable examples in `examples/`: retry strategies + typed exceptions +
  hooks, circuit breaker, structured output, context trimming (offline),
  middleware, concurrent batch, prompt helpers, and the Anthropic provider.
  README now carries an examples index table.

## [1.6.0] - 2026-12-02

### Added

- Prompt helpers: `Relay\Prompt::chat()` (one-shot system + user into a
  `ChatRequest`), `Prompt::fewShot()` (example pairs become alternating
  user/assistant messages), and `Prompt::template()` (`{{name}}` interpolation
  that throws on missing variables instead of sending a half-filled prompt).
- Fluent conversation builder: `Relay\Conversation` with `create()` /
  `fromMessages()` / `system()` / `user()` / `assistant()` / `append()`, reading
  out via `toMessages()` or wrapping into a request via `request()`.
- docs/prompt-helpers.md, bilingual README feature + section.
- 19 new tests; full suite 141 tests / 414 assertions on PHP 7.4 and 8.2.

## [1.5.0] - 2026-12-02

### Added

- Request-level middleware pipeline: `Relay\Contracts\Middleware` (onion-style
  `ChatRequest -> ChatRequest`), `Relay\Pipeline`, and `Relay::addMiddleware()`.
  Middlewares run on `chat` / `stream` / `chatJson` / `batch`, shared by sync and
  async paths. Built-in `CallbackMiddleware` and `RedactionMiddleware` (with
  `commonRules()` for phone / email / Chinese ID; optional `include_system`).
- Concurrent `Relay::batch($chain, $requests, $concurrency)` via Guzzle promises.
  Results are keyed like the input and returned as `BatchResult` objects with
  per-item error isolation. Optional concurrency cap; the middleware pipeline
  is applied to every item.
- Optional `Relay\Contracts\AsyncProvider` interface (`chatAsync()`), implemented
  by the built-in OpenAI-compatible and Anthropic providers for real concurrency.
  Plain `Provider` implementations still work in `batch()` (sequentially).
- `RelayFactory` / `config/relay.php` support a `middleware` config array
  (redaction preset/rules, Middleware instances or callables).
- `docs/middleware-and-batch.md` guide and bilingual README sections.

### Notes

- Async batch retries do not sleep (a blocking delay would stall the whole
  batch); the computed delay is still reported through logs, `onRetry` and
  `RateLimitException::$retryAfterMs`.
- Custom providers are backward compatible: `AsyncProvider` is optional and
  `Provider` continues to be the required contract.

## [1.4.0] - 2026-12-01

### Added

- Pluggable `RetryStrategy` contract (`Relay\Contracts\RetryStrategy`) for
  per-attempt backoff. Built-in `LinearRetryStrategy` (the default, preserving
  historical fixed-delay behaviour) and `ExponentialRetryStrategy`
  (base × multiplier^attempt, capped, with jitter, injectable random source
  for deterministic tests).
- `Relay` constructor accepts an optional `RetryStrategy` as its 6th argument;
  `RelayFactory::fromArray()` accepts `retry_strategy` as a string
  (`linear` / `exponential`), a config array or a strategy instance.
- A 429 `Retry-After` hint still overrides the chosen strategy.
- `docs/retry-strategy.md` guide, bilingual README sections and updated
  `config/relay.php` template.

## [1.3.0] - 2026-12-01

### Added

- Typed provider exception hierarchy: `AuthenticationException` (401/403),
  `RateLimitException` (429), `InvalidRequestException` (other 4xx),
  `TimeoutException` (transport timeout / 408 / 504) and `ServerException`
  (other 5xx), all extending `ProviderException` for backward-compatible catches.
- `ProviderException` now carries `statusCode`, `requestId` and `responseBody`;
  a shared `ProviderErrorMapper` classifies both thrown Guzzle exceptions and
  direct non-2xx responses, extracting request ids from headers/body.
- 429 retries now honor the server's `Retry-After` header (delta-seconds or
  HTTP-date), replacing the configured fixed delay for the upcoming retry;
  surfaced as `$delayMs` on `onRetry` and new `error_type` / `retry_after_ms` /
  `request_id` structured-log fields.
- `Relay\Context\MessageWindow`: trims chat history by count (`keepLast`),
  characters (`fitChars`) or approximate tokens (`fitTokens`), always keeping
  system messages and never splitting tool call/result pairs.
- `ChatRequest::withMessages()` for immutable message-list replacement.
- `docs/error-handling.md` and `docs/context-window.md` guides.

## [1.2.0] - 2026-12-01

### Changed

- No functional changes — this release validates the automated release
  workflow (tag push → GitHub Release with CHANGELOG-derived notes).

## [1.1.0] - 2026-12-01

### Added

- Function calling / tools: new `Tool` and `ToolCall` DTOs, `ChatRequest::$tools`
  / `$toolChoice`, `Message::assistantWithToolCalls()` / `Message::toolResult()`,
  and `ChatResponse::$toolCalls` / `$finishReason`.
- OpenAI-compatible tools serialization/parsing, including streaming tool-call
  fragments (`StreamDelta::$toolCallDeltas` + `ToolCall::accumulate()`).
- Anthropic tool use mapping: `input_schema`, `tool_use` blocks and
  `tool_result` messages; `tool_choice` normalization.
- Cross-protocol fallback with tool calls (Anthropic → OpenAI-compatible).
- `examples/tools.php` plus English/Chinese README sections.

## [1.0.0] - 2026-12-01

Stable API declaration. Public API is frozen: `Relay`, `RelayFactory`, the
`Provider` contract, all DTOs, `StructuredOutput`, `CircuitBreaker`, both
providers and the framework bridges. Breaking changes only in 2.0; new
features ship as optional parameters or new classes.

Scope boundary: this library does request orchestration only — no billing,
quotas or audit logic. Business logic belongs in the app via event hooks.

## [0.8.0] - 2026-12-01

### Added

- **Anthropic provider** (`AnthropicProvider`): Messages API protocol mapping
  (`x-api-key` auth, top-level `system`, required `max_tokens` with 4096
  default, content blocks joined, usage token mapping) and Anthropic SSE
  event parsing (`message_start` / `content_block_delta` / `message_delta`).
- Cross-protocol fallback: Anthropic and OpenAI-compatible providers
  interoperate in one retry / fallback chain (`chat` + `stream`).
- `RelayFactory`: provider config accepts `'type' => 'anthropic'`; unknown
  types throw.

## [0.7.0] - 2026-12-01

### Added

- **Framework-agnostic `RelayFactory`**: builds a Relay from a plain array
  config (providers, chain, retries, circuit breaker, timeout, hooks,
  logger).
- **Laravel bridge** (`RelayServiceProvider` + `RelayFacade`): auto-discovered
  via composer `extra.laravel.providers`, config published with
  `vendor:publish --tag=relay-config`, singleton `app('relay')`.
- **Symfony bridge** (`RelayBundle` + `RelayExtension`): factory service
  registered from `config/packages/relay.yaml` as `Relay\Relay` (alias
  `relay`), with a config validation tree.
- Framework dependencies (`illuminate/support`, `symfony/http-kernel`,
  `symfony/dependency-injection`, `symfony/config`) are `suggest`-only.
- Default config template `config/relay.php`.

## [0.6.0] - 2026-12-01

### Added

- **Event hooks**: `Relay::onRetry(fn(string $provider, int $attempt,
  Throwable $error, int $delayMs))` and `Relay::onFallback(fn(string $from,
  ?string $to, ?Throwable $error))`. Multiple listeners, fluent registration,
  applied to `chat()` / `chatJson()` / `stream()` (streaming hooks fire only
  before the first chunk). Listener exceptions are swallowed and logged as
  `relay.hook.error`.

### Fixed

- Single-chunk streaming: delegation no longer errors when the provider
  generator ends right after the first chunk (`valid()`-loop replaces
  `next()` + `yield from`).

## [0.5.0] - 2026-12-01

### Added

- **Structured output** (`chatJson()`): request carries
  `response_format: json_schema` (`JsonSchema` DTO); responses are validated
  client-side (`StructuredOutput` — type / required / properties / enum /
  items, recursive). Invalid JSON or schema violations count as normal
  failures and trigger the retry / fallback chain. `ChatRequest` accepts an
  optional `JsonSchema`; violations throw `SchemaViolationException` with the
  offending path. Markdown fences around JSON are tolerated.

## [0.4.0] - 2026-12-01

### Added

- **Optional circuit breaker** (`CircuitBreaker`): closed → open → half-open
  state machine. Tripped providers are skipped without network calls; one
  probe request after the cooldown; opened breakers immediately stop the
  current provider's remaining retries. Disabled by default
  (`failureThreshold = 0`); enabled via constructor. New log events
  `relay.circuit.open` / `relay.circuit.skip`.

## [0.3.0] - 2026-12-01

### Changed

- **PHP 7.4+ support**: PHP 8.0+ syntax removed (promoted properties,
  readonly, named arguments, nullsafe, trailing commas in declarations,
  `str_starts_with`, non-capturing catches, union types in tests); composer
  constraints widened (`php: ^7.4 || ^8.0`, psr/log `^1.1 || ^2.0 || ^3.0`,
  PHPUnit `^9.6 || ^10.5 || ^11.5`).

### Added

- **ThinkPHP log bridge** (`ThinkLogAdapter`): PSR-3 → `think\Log` adapter,
  duck-typed on `record()` (TP 6.x / 8.x), no static framework dependency,
  psr/log 1.x/2.x/3.x compatible.

## [0.2.0] - 2026-12-01

### Added

- **Streaming output** (`stream()`): SSE parsing into `StreamDelta`
  generators with `include_usage`. Retry / fallback only before the first
  chunk; once streaming starts the provider is locked — mid-stream failures
  surface to the caller instead of replaying content. New log events
  `relay.stream.ok` (with TTFB) / `relay.stream.retry`.

### Changed

- PHP 8.2-only syntax removed for PHP 8.1 support (`php: ^8.1`).

## [0.1.0] - 2026-11-27

### Added

- Initial release: framework-agnostic LLM gateway client.
- `OpenAICompatibleProvider` for any OpenAI `/chat/completions`-compatible
  vendor (OpenAI, DeepSeek, Qwen, Moonshot, Zhipu, Ollama, vLLM).
- Retry with linear backoff + ordered fallback chains.
- PSR-3 structured logging (`relay.chat.ok` / `relay.chat.retry`).
- Token usage on every response.
