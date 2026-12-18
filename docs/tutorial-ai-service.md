# 实战教程（二）：把客服机器人上线成可用的 AI 客服

> v2.16.0 新增 · 零新增依赖 · 配套可运行服务：[`examples/support-service/`](../examples/support-service/)
> 前置阅读：[客服机器人全链路教程](./tutorial.md)（RAG / 工具 / 审批 / 评测的基本原理）

上一篇教程是**离线脚本**：模型响应由 MockHandler 硬编码，跑完就结束。这一篇把它变成**真正能用的 AI 客服服务**：

- 浏览器打开一个聊天页，就能像用真实客服一样提问、看流式回答、点"批准/拒绝"退款
- 有 API key 时自动接入真实模型（DeepSeek / 任意 OpenAI 兼容网关）；没有 key 时进入**离线演示模式**，不用配任何东西就能完整跑通
- 会话历史、检查点、审批决策、检索缓存都跨 HTTP 请求持久化
- RAG 作为工具接入 Agent：知识库检索、订单查询是只读工具直接执行，**只有退款工具暂停等人工审批**
- 附带部署说明（Nginx SSE、PHP-FPM、生产替换清单）和 ASCII 架构图

## 0. 先跑起来

```bash
# 离线演示模式（无需 API key，内置脚本化模型）
php -S 127.0.0.1:8080 examples/support-service/server.php
# 浏览器打开 http://127.0.0.1:8080/
```

也可以先看命令行接口：

```bash
curl -s http://127.0.0.1:8080/api/health
curl -s -X POST http://127.0.0.1:8080/api/chat \
  -H 'Content-Type: application/json' \
  -d '{"session_id":"demo","message":"七天无理由退货怎么操作？"}'

# SSE 流式（能看到 delta 事件逐块推送）
curl -N -X POST http://127.0.0.1:8080/api/chat/stream \
  -H 'Content-Type: application/json' \
  -d '{"session_id":"demo","message":"运费怎么算？"}'
```

接入真实模型（照着配即可）：

```bash
# 一键交互式：逐条列出 12 家厂商配置 → 选编号 → 填 key → 生成 .env 并启动
php examples/support-service/setup.php

# 也可以手动三步：
cp examples/support-service/env.example examples/support-service/.env   # 1) 复制模板并填 key
php examples/support-service/check-llm.php --service                     # 2) 自检：连通性 + 工具调用 + 完整客服链路
php -S 127.0.0.1:8080 examples/support-service/server.php                # 3) 启动
```

也可以直接用环境变量（覆盖 `.env`），支持 OpenAI 兼容协议、Anthropic Claude、Google Gemini、Azure OpenAI 与本地 Ollama：

```bash
# DeepSeek（默认 base_uri https://api.deepseek.com/v1，model deepseek-chat）
DEEPSEEK_API_KEY=sk-xxx php -S 127.0.0.1:8080 examples/support-service/server.php

# 任意 OpenAI 兼容服务（Qwen / OpenAI / OpenRouter / 自建网关）
LLM_API_KEY=sk-xxx LLM_BASE_URI=https://dashscope.aliyuncs.com/compatible-mode/v1 \
LLM_MODEL=qwen-plus php -S 127.0.0.1:8080 examples/support-service/server.php
```

| 环境变量 | 作用 |
| --- | --- |
| `DEEPSEEK_API_KEY` / `LLM_API_KEY` | 配置任一即进入真实模型模式（`LLM_API_KEY` 优先）；都为空则离线演示 |
| `LLM_TYPE` | 协议：`openai`（默认）/ `anthropic` / `gemini` / `azure` / `ollama` |
| `LLM_BASE_URI` / `LLM_MODEL` | 真实模型端点与模型名（默认 DeepSeek） |
| `LLM_TIMEOUT` / `LLM_MAX_RETRIES` / `LLM_HEADERS` | 超时（默认 60s）、重试次数（默认 2）、额外请求头 JSON |
| `LLM_AZURE_RESOURCE` / `LLM_AZURE_DEPLOYMENT` / `LLM_AZURE_API_VERSION` | `LLM_TYPE=azure` 用 |
| `SUPPORT_OFFLINE=1` | 即使配了 key 也强制离线演示（调试 UI/流程时方便） |
| `SUPPORT_DATA_DIR` | 会话/检查点/审批/缓存数据目录，默认系统临时目录 `relay-support-service` |
| `SUPPORT_ENV_FILE` | 不用同目录 `.env` 时指定路径 |

各厂商的 `base_uri` / 模型名对照表、自检脚本说明、报错排查与**在自己项目里接真实模型的最小代码**见 [接入真实模型：照着配](./connect-real-llm.md)。

启动后右上角徽章会显示"离线演示模式"或"已接入模型"；`/api/health` 返回 `mode`、模型、知识段落数与待审批数量。

## 1. 整体架构

```
浏览器 chat 页 (public/index.html)
   │  POST /api/chat/stream (SSE) 或 POST /api/chat (JSON)
   ▼
server.php（路由：/api/chat、/api/chat/stream、/api/approvals、/api/approvals/decide、/api/health）
   │
   ▼
SupportService (app.php)
   ├── AI（离线 SupportDemoProvider 或真实 OpenAI-compatible provider）
   ├── AgentRunner
   │     ├── session        Session(FileCacheStore)  跨请求多轮记忆
   │     ├── checkpoints    CheckpointStore           暂停/恢复/租约
   │     ├── defer_approvals + approval_required     只对 refund_order 延迟审批
   │     └── tools
   │           ├── search_kb   → HybridRetriever(RAG) + CachedRetriever + KeywordReranker
   │           ├── lookup_order→ 订单数据（演示用内存数据，生产接你的订单系统）
   │           └── refund_order→ 写入退款记录（需主管审批后才执行）
   └── ApprovalQueue         待审批列表、approve/reject 决策、resume
```

几个关键设计选择：

- **RAG 也是工具**（`search_kb`）：由系统提示词要求模型在回答政策/流程问题前先检索；相比每轮盲目把 top-k 塞进 system prompt，它避免了无关问题也注入长上下文，且 Agent 天然支持"查订单 + 查政策"混合推理。真实业务里也可以换成 `AI::answerWithRetriever()` 等预检索方案。
- **只对敏感工具延迟审批**：`defer_approvals => true` 配合 `approval_required` 过滤器（v2.16.0 新增）：`refund_order` 暂停等待主管批准，`search_kb` / `lookup_order` 在同一轮里立即执行，不会因为查个知识库也让用户干等审批。
- **流式与审批共存**：用 `runResumableStreamed()`（v2.16.0 新增）在 SSE 里逐 token 推送；遇到退款工具暂停时推送 `approval_required` 事件并关闭流，审批通过后用恢复接口继续完成对话。
- **状态都用文件 CacheStore 持久化**：`Session`、`CheckpointStore`、`ApprovalQueue`、`CachedRetriever` 全部复用同一个 `CacheStore` 接口；示例用文件实现（零依赖、跨请求共享），生产换 Redis/数据库只改一行构造。
- **无状态 HTTP 层**：每个请求新建 `SupportService`（PHP-FPM / 多 worker 下也安全），状态完全放在持久化存储与 `session_id` 里；LLM 调用失败有重试退避配置。

## 2. 一次对话的完整生命周期

以"订单 ORD-2024-8891 商品破损，我要申请退款"为例：

```
1. POST /api/chat/stream {session_id: "web-abc", message: "..."}
2. server.php → SupportService::chat(sessionId, message, stream=true, onDelta)
3. makeRunner(sessionId):
     Session 从 FileCacheStore 读历史（首轮为空）
     AgentRunner 配置 session + checkpoints + defer_approvals + approval_required
4. runResumableStreamed(runId="support:web-abc:<rand>", message, [], onDelta)
   ├─ turn 1：模型返回 tool_calls: refund_order({order_id: ORD-2024-8891, reason: ...})
   ├─ approval_required 过滤器判定 refund_order=true → 需要审批
   ├─ 落盘 awaiting_approval 检查点（含待审批调用与原始消息）
   └─ 返回 AgentResult(stopReason=awaiting_approval, pendingToolCalls=[refund_order])
5. SSE 推送 event: approval_required {run_id, calls:[...]}  → 前端渲染审批卡片
6. 主管点击"批准" → POST /api/approvals/decide {run_id, call_id, decision:"approve"}
7. SupportService::decide():
     ApprovalQueue::approve(runId, callId) → 写入决策
     runner.resumeRun(runId, decisions) → 执行 refund_order → 回填工具结果
     turn 2：模型基于工具结果生成最终答复
     完整轨迹写入 Session（下一轮可继续聊）
     返回 JSON {type:"answer", answer:"已为您提交订单 ... 的退款申请（退款单号 ...）"}
```

如果模型在**同一轮**里同时请求 `lookup_order` 和 `refund_order`：`lookup_order` 立即执行并把结果写入检查点 `pendingOutputs`，只有 `refund_order` 进入待审批；审批恢复后按模型原始调用顺序回填两个结果。若审批被拒绝，工具不会执行，模型收到 `{"error":"Tool \"refund_order\" was rejected by the approval policy: <原因>"}` 并据此改口。

如果模型只请求 `search_kb` 或 `lookup_order`（政策问答、物流查询）：`approval_required` 返回 false，本轮直接执行工具并继续下一轮，SSE 里只会看到最终的 `delta` 流与 `done`，不会出现 `approval_required`。

## 3. 接口说明

| 方法与路径 | 请求体 / 说明 | 响应 |
| --- | --- | --- |
| `GET /` | 无 | `public/index.html` 聊天页 |
| `GET /api/health` | 无 | `{status, mode: demo\|live, provider, model, knowledge_docs, pending_approvals, server_time}` |
| `POST /api/chat` | `{session_id?, message}` | `{type: "answer", answer, sources, tools, session_id}` 或 `{type: "awaiting_approval", approval: {run_id, calls: [{id, name, arguments}]}, ...}` |
| `POST /api/chat/stream` | `{session_id?, message}` | SSE 事件（见下） |
| `GET /api/approvals` | 无 | `{pending: [{run_id, since, deadline, expired, calls}]}` |
| `POST /api/approvals/decide` | `{run_id, call_id, decision: "approve"\|"reject", reason?}` | 与 `/api/chat` 的 answer / awaiting_approval 结构一致；决定后恢复运行 |

`session_id` 不传时服务端生成并以 `session_id` 返回；浏览器端存在 `localStorage`，刷新页面仍保留会话；点"新会话"换新 id。不传 `session_id` 的 `curl` 用法每次都是新会话，想测多轮记忆请显式传同一个 id（例如先问订单号，再说"那帮我申请退款"）。

SSE 事件格式（`data` 为 JSON，最后以 `data: [DONE]` 结束）：

| event | data | 说明 |
| --- | --- | --- |
| `start` | `{session_id}` | 流已建立 |
| `delta` | `{text, turn}` | 模型增量文本（工具轮无文本，不发送） |
| `done` | `{session_id, answer, sources, tools}` | 最终答案、引用来源、调用过的工具名 |
| `approval_required` | `{session_id, approval, tools}` | 有工具需要审批，前端弹出批准/拒绝卡片 |
| `error` | `{message}` | 模型/服务异常（SSE 流内错误，不中断 HTTP 连接） |

## 4. 代码导览：关键实现

### 4.1 装配 AgentRunner（`app.php::makeRunner`）

```php
$session = new Session(
    $cache,
    'support:'.$sessionId,
    86400,
    static fn(array $messages): array => MessageWindow::fitTokens($messages, 3500)
);

$runner = $this->ai->agent([
    'system'            => self::SYSTEM_PROMPT,
    'session'           => $session,
    'checkpoints'       => $this->checkpoints,
    'defer_approvals'   => true,
    // v2.16.0：只让敏感工具暂停；search_kb / lookup_order 立即执行
    'approval_required' => static fn(Tool $tool, array $args): bool => $tool->name === 'refund_order',
    'approval_timeout'  => 1800,
    'max_turns'         => 6,
    'max_repeats'       => 2,
    'max_result_chars'  => 4000,
]);
$runner->register(/* search_kb / lookup_order / refund_order */);
```

`AI::agent()` 用当前 `AI` 的 provider 链与模型构造 `AgentRunner`；`session` 负责跨请求历史，`checkpoints` 负责暂停/恢复，`approval_required` 决定哪些工具需要人工审批。真实模型模式里 `AI::make()` 配了 `max_retries => 2` 与指数退避，临时 429/5xx 会自动重试。

### 4.2 知识库与混合检索（`buildRetriever`）

- 启动每个请求时从 `knowledge/*.md` 用 `MarkdownLoader` 按标题切段（12 个段落），把标题路径拼进索引文本让小节标题可被检索命中。
- **注意一个坑**：`KnowledgeBase` 用 `(index, source, chunk_index)` 生成向量 id，同一个 `source` 下每个 Markdown 小节都是独立 `Document` 且 `chunk_index` 从 0 开始——必须给每个小节唯一 source（示例用 `文件名#小节序号`），并另存 `metadata['file']` 作为展示文件名，否则后一个小节会覆盖前一个。
- 零依赖 `SupportLocalEmbedder`（字符 n-gram 哈希向量）+ BM25 混合（`RelayFactory::ragRetriever`，`vector_weight` 0.35 / `bm25_weight` 1.0）+ `KeywordReranker` 关键词精排 + `CachedRetriever` 300 秒缓存（落在同一个 `FileCacheStore` 上）。
- 生产替换：`SupportLocalEmbedder` → `OpenAICompatibleEmbedder`（如硅基流动 bge-m3）；`InMemoryVectorStore` → `MilvusVectorStore` / `QdrantVectorStore` / `PgVectorStore`；`KeywordReranker` → Cohere 兼容的 `CohereReranker`；知识库可在启动脚本里统一 `ingest` 而不是每请求重建（配 `bm25_store` + 持久化向量库）。

### 4.3 三种工具

| 工具 | 参数 | 行为 | 是否审批 |
| --- | --- | --- | --- |
| `search_kb` | `query` | 调混合检索，返回最多 3 条 `{source, title, text, score}`，同时把命中来源记入响应 `sources` | 否 |
| `lookup_order` | `order_id` | 查订单状态/物流（示例 3 笔订单，生产替换成你的订单服务） | 否 |
| `refund_order` | `order_id`, `reason?` | 写入退款记录到持久化存储并返回退款单号 | **是**（`approval_required`） |

### 4.4 持久化文件版 CacheStore

`SupportFileCacheStore` 实现 `Relay\Contracts\CacheStore`（`get/set/delete/clear`）：一个 key 一个 JSON 文件（文件名 `sha1(key)`），写入走临时文件 + 原子 rename，`set` 支持 TTL 过期清理。示例里它同时承载：

- `Session`（`relay.session.*`）
- `CheckpointStore`（运行检查点、租约、待审批索引、决策）
- `ApprovalQueue`
- `CachedRetriever` 检索缓存

一个警告：多 PHP-FPM worker 并发写同一个 `session_id` 是"最后写入胜出"；生产建议按会话粘性路由，或把 `CacheStore` 换成带原子操作的 Redis/数据库实现（并在会话层面加锁）。

### 4.5 离线演示模型（`SupportDemoProvider`）

没有 API key 时用它驱动完整 Agent 循环，方便本地调试与 CI：

- 从消息历史定位最后一条用户消息，识别意图（退款申请 / 查订单 / 政策咨询 / 问候），必要时从更早的用户消息里找回订单号（演示多轮上下文）
- 发起真实工具调用（流式输出 `tool_calls` 片段），工具结果回来后再生成回答
- 文本回答按 12 段切分流式返回（带 12ms 间隔），让 SSE 与前端打字机效果可见

它只在没有配置模型 key（或 `SUPPORT_OFFLINE=1`）时启用；配了 key 后自动替换成真实模型，业务代码（`SupportService`）完全不用改。

## 5. 前端聊天页（`public/index.html`）

单文件、零外部资源（离线可用），包含：

- 用 `fetch('/api/chat/stream')` + `ReadableStream` 读取 SSE，按 `\n\n` 切分事件、更新助手气泡文本
- 收到 `approval_required` 时在气泡内渲染审批卡片（订单号、原因、批准/拒绝按钮），点击调用 `/api/approvals/decide` 并展示最终结果或下一张审批卡
- 页面加载时请求 `/api/approvals` 展示待审批列表（例如刷新页面后仍可处理之前暂停的退款）
- `sessionStorage`/`localStorage` 保存 `session_id`，"新会话"按钮换新 id
- 展示引用来源（`source` + `title` tooltip）和调用过的工具标签；动态内容一律 `textContent` 渲染避免 XSS

## 6. 上生产要换什么

| 示例实现 | 生产建议 |
| --- | --- |
| `SupportDemoProvider`（脚本模型） | 配置真实 `AI::make`（可加多 provider 降级链、`max_retries`、`failure_threshold` 熔断、`BudgetGuard`/`RateLimitGuard`） |
| `SupportLocalEmbedder` + `InMemoryVectorStore` | bge-m3 / text-embedding-3 + Milvus / Qdrant / PgVector；统一离线入库并配 `bm25_store` |
| `SupportFileCacheStore` | Redis / 数据库 / 框架缓存实现 `CacheStore`；会话读写加锁或按 session 粘性路由 |
| 示例订单数组 / 内存退款记录 | 接真实订单/退款服务（加超时、鉴权、审计日志） |
| 无鉴权路由 | 网关/应用层加登录或 API Key、每用户限流、`Relay\Middleware\RedactionMiddleware` 脱敏、HTTPS |
| PHP 内置服务器 | Nginx + PHP-FPM（见下方 SSE 配置），长流式建议独立进程/Swoole |

**Nginx + PHP-FPM 关键配置（SSE 不被缓冲）**：

```nginx
location /api/chat/stream {
    proxy_buffering off;
    proxy_cache off;
    proxy_read_timeout 300s;
    fastcgi_buffering off;   # 走 fastcgi 时关闭缓冲
    add_header X-Accel-Buffering no;
    # 其余照常 fastcgi_pass / try_files
}
```

SSE 会占用一个 PHP-FPM worker 直到响应结束：为 `/api/chat/stream` 单独调大 `request_terminate_timeout` 与 worker 数，或对高并发聊天前端走独立长驻进程。审批接口 `/api/approvals/decide` 是普通 JSON 请求，可正常放在 Web 进程；超时清扫可以交给 cron 调 `ApprovalQueue::expireOverdue()` 或定时任务扫待审批。

**稳定性与可观测**：

- 模型调用配 `max_retries` / 降级 provider，超时时间按首 token 延迟设
- 在 `SupportService` 或 `Relay` 上挂 `onTrace` / `Logger`，或配 OTLP 导出到 Jaeger/Tempo（见 [observability.md](./observability.md)、[otlp.md](./otlp.md)）
- 用 `Relay\Evaluation` 给客服准备固定评测集，改 Prompt/模型后跑基线回归（套件写法可参考 [`examples/support-bot-eval.php`](../examples/support-bot-eval.php)），CI 退出码 `0/2/3` 作为门禁
- 审批超时 fail-closed：`approval_timeout` 过期后即使补批准也会被拒绝，适合退款这类高风险操作

## 7. 排障

| 现象 | 原因 / 处理 |
| --- | --- |
| 页面显示"离线演示模式" | 没有检测到 `DEEPSEEK_API_KEY` / `LLM_API_KEY`，或 `SUPPORT_OFFLINE=1`；配 key 后重启服务 |
| SSE 在浏览器/反代后一次性出现而不是逐字 | 检查 Nginx `proxy_buffering off` / `fastcgi_buffering off` / `X-Accel-Buffering: no`；关闭输出压缩 |
| 多轮记忆丢失 | 每次请求的 `session_id` 不一致（curl 未传 `session_id`、或清空了 `SUPPORT_DATA_DIR` / 临时目录被清理） |
| 审批后接口返回 404/报错 | `run_id` 已过期（`approval_timeout`）或检查点已被清理；刷新页面看 `/api/approvals` 是否仍有该条 |
| 真实模型不调用工具 / 答非所问 | 模型需支持 function calling；可先用 `LLM_MODEL=deepseek-chat` 验证，再调整 `SYSTEM_PROMPT` 与工具描述 |
| 数据目录不可写 | 设置 `SUPPORT_DATA_DIR` 到可写目录（默认系统临时目录） |

## 相关文档

- [实战教程（一）：电商客服助手全链路](./tutorial.md) — RAG / 混合检索 / 缓存 / 工具 / 审批 / 评测回归的离线分步讲解
- [断点续跑与延迟审批](./checkpointing.md) — `approval_required`、`runResumableStreamed`、检查点与租约细节
- [异步审批队列](./approval-queue.md) — `ApprovalQueue`、超时 fail-open/fail-closed 与后台恢复
- [Agent 工具循环](./agent.md) — 工具注册、并行执行、错误回填、会话持久化
- [RAG 知识库](./rag/knowledge-base.md) — 切分、增量入库、混合检索与向量库
- [可观测性](./observability.md) — trace、成本、usage 与 OTLP 导出
- [评测回归](./evaluation.md) — 固定用例集、基线对比与 CI 门禁
- 配套示例代码：[`examples/support-service/`](../examples/support-service/)（`server.php` / `app.php` / `public/index.html` / `knowledge/`）
- [接入真实模型：照着配](./connect-real-llm.md) — `setup.php` 一键生成 .env 并启动、`env.example` 模板、12 个厂商配置表、`check-llm.php` 自检与最小接入代码
