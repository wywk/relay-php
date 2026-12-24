# Relay

<p align="center"><img src="./.github/social-preview.png" alt="Relay — PHP 框架无关 LLM 网关客户端" width="640"></p>

<p align="center"><a href="./.github/architecture.svg"><img src="./.github/architecture.svg" alt="Relay 能力架构图" width="760"></a></p>

[![CI](https://github.com/wywk/relay-php/actions/workflows/ci.yml/badge.svg)](https://github.com/wywk/relay-php/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/relay-php/relay)](https://packagist.org/packages/relay-php/relay)
[![Total Downloads](https://img.shields.io/packagist/dt/relay-php/relay)](https://packagist.org/packages/relay-php/relay/stats)
[![PHP](https://img.shields.io/packagist/dependency-v/relay-php/relay/php)](https://packagist.org/packages/relay-php/relay)
[![GitHub Stars](https://img.shields.io/github/stars/wywk/relay-php?style=social)](https://github.com/wywk/relay-php/stargazers)
[![GitHub Issues](https://img.shields.io/github/issues/wywk/relay-php)](https://github.com/wywk/relay-php/issues)
[![License](https://img.shields.io/packagist/l/relay-php/relay)](./LICENSE)

[English](./README.md) | **简体中文**

框架无关的生产级 LLM 网关客户端。为 PHP 后台服务设计：国内模型优先，内置重试、降级链和结构化日志。

## 为什么做这个

现有的 PHP AI 库有两个空白：

- **openai-php/client** 只绑定 OpenAI，切模型要重写代码。
- **prism-php** 好用，但只在 Laravel 里跑得起来，且以海外模型为主。

如果你写的是原生 PHP / Symfony / Slim 后台 API，想接 DeepSeek、通义、Kimi 还能自动降级——没有趁手的选择。Relay 填这个坑。

## 横向对比

| | **Relay** | openai-php/client | Prism |
| --- | --- | --- | --- |
| **定位** | 生产级网关客户端：降级、护栏、RAG、可观测性 | 面向 OpenAI API 的薄客户端 | Laravel 的 LLM 工具包 |
| **PHP** | 7.4 – 8.x | 8.2+ | 8.2+ |
| **框架绑定** | 无 —— Laravel / Symfony / Hyperf / ThinkPHP 桥接均为可选 | 无 | 必须 Laravel 11+ |
| **运行时依赖** | 只有 `psr/log` —— HTTP 走内建 cURL，Guzzle / PSR-18 可选 | PSR-18 + `php-http/discovery` | Laravel / `illuminate/*` |
| **Provider** | 内置 DeepSeek、通义、Kimi、智谱、硅基流动、OpenAI、Claude、Gemini、Azure OpenAI、Ollama 预设 | OpenAI 协议；可用自定义 `base_uri` 接兼容端点 | 多驱动（OpenAI、Anthropic、Gemini、Ollama 等） |
| **自动降级链** | 内建：重试 → 降级 → 熔断 | — | — |
| **客户端限流 / 预算上限** | `RateLimitGuard` + `BudgetGuard` | — | — |
| **结构化输出** | JSON Schema + 本地修复 + 重问 | — | JSON Schema |
| **Agent 工具循环** | `AgentRunner`：并行工具、审批钩子、流式、会话持久化 | — | 支持工具，循环需自写 |
| **RAG / 混合检索 / 精排** | BM25 + 向量 + RRF + 精排 + 语义缓存 | — | — |
| **Trace / 成本 / 用量指标** | `CallTrace` + `CostEstimator` + `UsageMeter` | — | — |

`—` 表示该能力不在对应包的公开范围内，而非无法实现。openai-php 和 Prism 是刻意做薄的，很多项目这样反而更合适。需要在一个客户端里跨厂商切换、带降级与生产护栏，选 Relay；只要一个最小的 OpenAI 客户端，选 openai-php；在 Laravel 11+ 上想要贴合框架的流畅 API，选 Prism。以上基于 2026 年 12 月的公开文档，实际选型前请以各自最新文档为准。

## 安装

```bash
composer require relay-php/relay
```

要求 PHP 7.4+（推荐 8.1+）。ThinkPHP 6.x / 8.x 开箱即用，见下方集成说明。

## 快速开始

装好包、设好 `DEEPSEEK_API_KEY`，三行代码就能跑通：

```php
require 'vendor/autoload.php';

use Relay\AI;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('你好');
```

`AI` 是框架级入口：它记住 provider 链和默认模型，简单调用不用再手写 `ChatRequest` / `Message`。
内置预设覆盖 DeepSeek、通义、Kimi、智谱、硅基流动、OpenAI、Claude 和 Ollama——不用记 `base_uri` 和模型名。

**降级链**（用预设名，支持跨协议混排）：

```php
$ai = AI::chain([
    'deepseek' => getenv('DEEPSEEK_API_KEY'),
    'qwen'     => getenv('DASHSCOPE_API_KEY'),
]);
echo $ai->ask('用三句话介绍 PHP', '你是一个简洁的老师');
```

**流式输出**和**结构化输出**共用同一套重试 / 降级链：

```php
foreach ($ai->askStream('写一句 PHP 口号') as $chunk) {
    echo $chunk;                       // 只有文本块
}

$person = $ai->askJson('编一个开发者', [
    'type' => 'object',
    'properties' => [
        'name' => ['type' => 'string'],
        'years' => ['type' => 'integer'],
    ],
    'required' => ['name', 'years'],
]);
```

**需要完全控制时**——`AI::relay()` 就是原来的底层网关，什么都没有藏起来：

```php
$response = $ai->relay()->chat($ai->chainNames(), $ai->request('再说一句'));
```

`AI::make($config)` 接受和 `RelayFactory::fromArray()` 一样的数组，只多一个可选的 `model` 键。
协议差异（`x-api-key` 认证、顶层 system、content blocks、SSE 事件）由 provider 层映射掉。

**预设速查表**（`preset()` / `chain()` 直接用名字，别名也可用）：

| 预设名 | 内置 base_uri | 默认模型 |
| --- | --- | --- |
| `deepseek` | `https://api.deepseek.com/v1` | `deepseek-chat` |
| `qwen`（别名 `dashscope`） | `https://dashscope.aliyuncs.com/compatible-mode/v1` | `qwen-plus` |
| `kimi`（别名 `moonshot`） | `https://api.moonshot.cn/v1` | `moonshot-v1-8k` |
| `zhipu`（别名 `glm`） | `https://open.bigmodel.cn/api/paas/v4` | `glm-4` |
| `siliconflow` | `https://api.siliconflow.cn/v1` | `Qwen/Qwen2.5-7B-Instruct` |
| `openai` | `https://api.openai.com/v1` | `gpt-4o-mini` |
| `claude`（别名 `anthropic`） | `https://api.anthropic.com/v1` | `claude-3-5-sonnet-latest` |
| `ollama`（本地） | `http://127.0.0.1:11434/v1` | `qwen2.5` |

模型名用 `preset($name, $key, $model)` 或 `make(['model' => ...])` 覆盖。

各框架零样板接入（Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP）：[docs/frameworks.md](./docs/frameworks.md)。
从安装到生产的完整路径见 [docs/getting-started.md](./docs/getting-started.md)，全部配置键见 [docs/configuration.md](./docs/configuration.md)。

## 流式输出

`stream()` 与 `chat()` 共用同一套重试 + 降级链，但按 SSE 逐块产出：

```php
foreach ($relay->stream(
    ['deepseek', 'qwen'],
    new ChatRequest('deepseek-chat', [Message::user('用三句话介绍一下 PHP')]),
) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
    if ($delta->usage !== null) {
        echo PHP_EOL.'[tokens] '.$delta->usage->totalTokens.PHP_EOL;
    }
}
```

重试语义与 `chat()` 略有不同：**拿到首个增量块之前**失败会重试、降级；一旦开始输出就锁定 provider——流中途断掉会把异常抛给调用方，绝不重放已输出的内容。

## 常用场景速查

**多轮对话机器人**（记历史 + 自动裁剪，完整版 [chat-session.php](./examples/chat-session.php)）：

```php
use Relay\Conversation;
use Relay\Context\MessageWindow;

$conv = Conversation::create('你是简洁的中文助手');
$conv->user($userMessage);
$trimmed = MessageWindow::fitTokens($conv->toMessages(), 4000); // 超预算自动丢旧轮次
// ... 发起请求后：$conv->assistant($answer); 写回历史
```

**把流式输出推给浏览器**（SSE 端点，完整版 [sse-endpoint.php](./examples/sse-endpoint.php)，`php -S` 即可起）：

```php
header('Content-Type: text/event-stream');
header('X-Accel-Buffering: no');            // Nginx 反代时禁用缓冲
foreach ($ai->askStream($question) as $chunk) {
    echo "data: ".json_encode(['delta' => $chunk])."\n\n";
    flush();                                 // 逐块直吐
    if (connection_aborted()) break;         // 客户端断开即停止上游
}
```

**成本核算**（tokens 采集 + 单价换算，完整版 [usage-cost.php](./examples/usage-cost.php)）：

```php
$u = $response->usage;                       // chat / batch 每项响应都带
// 流式：usage 在最后一个 delta 上，stream() / askStream() 已统一处理
// 按 [输入, 输出] 单价（元/1M tokens）累加即可出账单，示例见 usage-cost.php
```

**知识库问答一行版**（配置化构建见 [docs/rag/knowledge-base.md](./docs/rag/knowledge-base.md)）：

```php
$ai = AI::make(['providers' => [...], 'knowledge_base' => [...]]);
echo $ai->askWithContext('几天内可以退货？');              // 只要答案
$r = $ai->answerWithContext('几天内可以退货？');            // 答案 + 引用来源
```

**缓存栈**：检索缓存挡重复查询（`RelayFactory::cachedRetriever()`），语义缓存挡相似问法（`RelayFactory::semanticRetriever()`），叠在知识库上零改动，配置见 [docs/rag/semantic-cache.md](./docs/rag/semantic-cache.md)。

**工具调用**：`Tool` / `ToolCall` 协议中立 DTO，双协议支持，完整闭环见 [docs/function-calling.md](./docs/function-calling.md) 和 [tools.php](./examples/tools.php)。

**Agent 工具循环**（模型调工具 → 自动执行 → 回填 → 继续，带护栏，完整版 [agent.php](./examples/agent.php)）：

```php
$agent = $ai->agent(['max_turns' => 8, 'max_repeats' => 3]);
$agent->register($weatherTool, fn(array $args): string => "晴 28°C");
$result = $agent->run('北京天气？');    // answer / stopReason / turns / toolCalls / usage
```

详见 [docs/agent.md](./docs/agent.md)（循环检测、异常回填、多工具、续接历史、会话持久化）。

## 生产上线清单

- **超时**：`timeout` / `read_timeout` 分开设，流式调大 `read_timeout`（示例见 `streaming.php`）
- **熔断**：生产必开——`failure_threshold > 0`（如 5）+ `reset_timeout_ms`，避免上游宕机时每请求白等重试耗尽；PHP-FPM 下再配 `circuit_store`（如 Redis）让状态跨请求存活，否则每请求重建 Relay 等于没开
- **监控告警**：`onRetry` / `onFallback` 钩子接告警；PSR-3 日志的 `relay.chat.retry` 事件直接可查
- **脱敏**：用户输入里可能有手机号/密钥，上 `RedactionMiddleware`（示例见 `middleware.php`）
- **成本**：`usage` 记账 + 单价表进配置中心（模板见 [usage-cost.php](./examples/usage-cost.php)）；`onRetry` 记住重试也计费
- **多 worker / 多机**：检索缓存与语义缓存的存储用 Redis / Milvus 共享，不要用进程内 `array`
- **维度一致性**：换 embedding 模型时 `dimension` 必须同步改，并 drop 旧 collection 让 relay 重建

## 特性

- **一行接入的 `AI` 门面** — 内置 DeepSeek / 通义 / Kimi / 智谱 / 硅基流动 / OpenAI / Claude / Ollama 预设；`ask()` / `askStream()` / `askJson()` / `askBatch()` 自动记住默认链和模型，随时用 `relay()` 回到底层网关。
- **框架无关** — HTTP 走 Relay 自己的传输层（内建 cURL，含流式与真并发），Guzzle / PSR-18 只作可选替换；v2.13.0 起 `client` 可传**网络选项数组**（`proxy` / `ca_bundle` / `verify` / `follow_redirects` / `timeout` 等，适配企业出口与私有 CA）；日志遵循 PSR-3；不碰任何框架的服务容器。见 [HTTP 传输层](./docs/http-transport.md)。
- **Laravel / Symfony 桥接** — 数组配置驱动，ServiceProvider / Bundle 薄壳注册，框架类依赖走 suggest 不强制安装。
- **一家协议，多家模型** — 凡是兼容 OpenAI `/chat/completions` 的厂商都能接：OpenAI、DeepSeek、通义、Moonshot、智谱、本地 Ollama/vLLM；也内置 Anthropic Messages（Claude 全系）、**Google Gemini 原生协议**（流式、工具调用、多模态、推理/usage 映射）与 **Azure OpenAI 预设**（部署 URL + `api-version` + `api-key`）。所有 provider 支持自定义 `headers`（企业网关签名、租户路由），大小写不敏感覆盖默认头、`null` 移除默认头。见 [Provider 接入](./docs/providers.md)。
- **零 key 本地闭环（Ollama）** — `AI::ollama()` / `RelayFactory::ollama()` 无需 key 即可对话；`OllamaEmbedder` 同时兼容原生 `/api/embed` 与 OpenAI `/v1/embeddings`，生成、向量化、RAG 全部离线免费。见 [Ollama 文档](./docs/ollama.md)。
- **重试 + 降级链** — 每个 provider 失败后按可插拔策略退避重试（默认固定延迟，可选指数退避 + jitter），仍失败则自动切下一个。
- **事件钩子** — `onRetry` / `onFallback` 回调，挂钩子做监控、告警或自定义熔断逻辑，不侵入库本身。
- **可观测性** — `onTrace` 终端钩子 + 可插拔 `TraceSink`（按天 JSONL 文件 / PSR-3 / v2.6.0 **OTLP/HTTP JSON**）、`CostEstimator`（可注入价格表、按协议区分缓存计费）、`UsageMeter`（按 provider/model 聚合调用数与 token、p50/p95 延迟）；全部 opt-in、零依赖。`OtlpTraceSink` 把每次调用导出为标准 OpenTelemetry Span（重试/降级/熔断/缓存/超长裁剪变成 span events），直接对接 Collector / Jaeger / Tempo / Datadog；发送失败 fail-open 不影响请求。sink 可套 `RedactingTraceSink`（或配置 `'redact' => true`），与出站中间件共用 `PiiRules` 一套规则做 PII 掩码。见[可观测性文档](./docs/observability.md)。
- **评测回归（v2.11.0）** — `Relay\Evaluation`：用固定用例集跑 `text` / `json` / `rag` / `agent` / `custom` 链路，内置 `contains` / `containsAny` / `notContains` / `regex` / `equals` / `schema` / `jsonPath` / `sourcesContain` / `toolsUsed` / `toolsNotUsed` 断言与 `custom()` 回调；汇总通过率、逐断言通过率、tag 分组、成本（`CostEstimator`）、延迟 p50/p95、token 与 trace 重试/降级/缓存命中计数；`compare()` 按共同用例对比基线并同时标出用例级与断言级回归；`tools/eval.php` 输出 JSON/Markdown 报告、`--baseline` 对比与 0/1/2/3 退出码，可直接挂 CI。零新增依赖。见[评测文档](./docs/evaluation.md)。
- **限流与预算护栏** — `Guard` 在每次尝试前后运行，因此拿得到 provider 名与真实 usage。`RateLimitGuard` 是客户端令牌桶（被节流的 provider 自动降级到下一个）；`BudgetGuard` 是基于同一套 `CostEstimator` 价格表的美元硬上限（`total` / `day` / `month`，按 UTC 归零），耗尽后中止整条链。两者都可共享 `CacheStore` 跨进程。见[护栏文档](./docs/guardrails.md)。
- **熔断器（可选）** — 连续失败达到阈值后自动摘除故障 provider，冷却期后试探恢复，避免每次请求都白等重试耗尽。可选把状态持久化到任意 `CacheStore`（Redis / Laravel / …），让熔断跨请求存活、扛住 PHP-FPM 每请求重建 Relay；`max_retry_after_ms` 给异常的 429 提示封顶。见[可靠性文档](./docs/reliability.md)。
- **ThinkPHP 兼容** — 支持 TP 6.x / 8.x（PHP 7.4+），内置 think\Log 的 PSR-3 桥接适配器。
- **流式输出** — SSE 解析产出 `StreamDelta`，首个块前支持重试/降级，开始输出后不重放。`streamResponse()` 在照常 yield 每个增量的同时，把整条流折成终态 `ChatResponse`（全量文本、usage、装配好的工具调用）。
- **结构化输出** — JSON Schema 约束模型输出，坏 JSON / 校验失败自动重试降级；`StructuredOutput::strictSchema()` 递归补全 OpenAI strict 模式要求的 `additionalProperties: false` 与 `required`（v2.13.0）。可选 `json_repair` 先本地清洗（剥代码块 / 去尾随逗号 / 去寒暄，不额外调模型），仍不合法再把校验错误回灌重问，全程计入同一个 attempt。
- **Function calling / tools** — 协议中立的 `Tool` / `ToolCall` DTO；Relay 只传输调用意图，执行权在你的应用。OpenAI tools 和 Anthropic tool use 双协议支持，含流式：`ToolCallAssembler` 把分块到达的参数碎片拼成完整调用。
- **细分异常体系** — HTTP / 鉴权 / 限流 / 超时 / 5xx 各有独立的 `ProviderException` 子类，携带状态码、request id 与 `Retry-After`；429 重试会按服务端指定时间等待；上下文超长单独归类为 `ContextLengthException`。
- **上下文超长自动裁剪** — provider 报 prompt 超长（OpenAI / Anthropic / 国产网关常见文案）时，`autoTrim()` 保留 system 与工具调用/结果对、成组减半历史并立即重试同一 provider；不盲目重试超长请求、不计熔断，裁剪不可行时直接降级下一个 provider。可用自定义 `trimmer`（如 `MessageWindow::fitTokens`），`chat()` / `stream()`（首块前）/ `chatJson()` 生效，trace 记 `context_trim`。
- **对话级响应缓存** — `ResponseCache` 对 `chat()` 做精确匹配缓存：键含 provider 链 + 规范化请求（关联数组键序无关）；默认只缓存显式 `temperature <= 0`；命中零上游调用、零 token、跳过 Guard，trace 记 `cache_hit` 且 `providerUsed = 'cache'`；store 故障 fail-open；支持任意 `CacheStore` 跨进程共享。v2.8.0 新增可选开启的 `chat_json`（缓存 `chatJson()` 校验后结果）与 `stream`（缓存并回放增量，`streamResponse()` / `runStreamed()` 同样命中，与 `chat()` 共用键）；新增 `forgetAll()` / `forgetModel()` / `forgetChain()` 批量失效（索引方案）。`batch()` 仍不走响应缓存。v2.17.0 新增 **`SemanticResponseCache`**——在精确缓存外套一层 embedding + `VectorStore` 语义匹配（对最后一条纯文本用户消息做相似检索；阈值与 scope 指纹严格隔离 chain / model / 参数 / system / 历史 / namespace / embedder；先精确后语义；默认跳过带 tools 的请求与含 tool_calls 的响应；fail-open、TTL 惰性过期、stats / 回调；trace `cache_hit` 带 `source=semantic` 与 `similarity`）。见 [response-cache](./docs/response-cache.md) 与 [semantic-response-cache](./docs/semantic-response-cache.md)。
- **上下文窗口裁剪** — `MessageWindow` 按条数 / 字符 / token 裁剪历史，保留 system 提示与工具调用/结果配对不被拆散。
- **可插拔重试策略** — `RetryStrategy` 接口，内置固定延迟与指数退避 + jitter 两种实现；429 的 `Retry-After` 永远优先。
- **请求中间件管道** — onion 式 `Middleware` 链，做脱敏 / 注入 header / 改写消息，`chat()` 与 `batch()` 共用；内置 `RedactionMiddleware`。
- **并发 `batch()`** — 用非阻塞 `curl_multi` 并发发多个请求（传入 Guzzle client 时改走 Guzzle promise），每路独立重试/降级/错误隔离，可选并发上限。
- **Prompt 构造助手** — `Prompt::chat()` / `fewShot()` / `template()` 和链式 `Conversation` builder，替代手写 message 数组；只产出普通 DTO，不隐藏它们。
- **Agent 工具循环** — `AgentRunner` 自动执行模型请求的工具并回填结果，跑到最终答案；`max_turns` + 规范化签名循环检测双护栏，工具异常自动回填不中断循环，每轮复用重试/降级/熔断。一轮内多个工具默认并发执行（handler 返回 Promise 时真并发），可配 `parallel_tools` / `max_tool_concurrency`。工具结果可按字符/token 预算裁剪（`max_result_chars` / `result_compressor`），危险工具经 `on_approval` 钩子审批（串行/并行均生效），工具 Schema 可用 `Tool::fromCallable()` 从函数签名自动生成。`runStreamed()` 把每轮文本实时推出，返回的 `AgentResult` 与 `run()` 一致。挂上 `Session`（`'session' => new Session($store, $id)`）即可把完整轨迹（含工具调用与工具结果消息）落到任意 `CacheStore`，新请求里重建 runner 自动续接；失败的运行不会改动已保存的历史。
- **MCP 工具接入** — 内建 MCP 客户端（`Relay\Mcp\McpClient`），JSON-RPC 2.0：stdio 与 **Streamable HTTP**（JSON/SSE、`Mcp-Session-Id`、`MCP-Protocol-Version`）；懒握手 `initialize`、分页 `tools/list`、`tools/call`（`timeout` / `progress_token` / `on_progress`）、`resources/list` / `resources/read`、`prompts/list` / `prompts/get`、单请求超时、`close()` 回收子进程/会话。`McpToolBridge` 把 MCP 工具映射为 Relay `Tool` 一次注册到 `AgentRunner`（`prefix` / `only` / `exclude`）；`onNotification()` / `drainNotifications()` 捕获通知，`sync()` / `syncIfDirty()` 在 `notifications/tools/list_changed` 后增量同步工具集（配合 `before_turn` 每轮生效，AgentRunner 每轮重读工具定义）；`isError` 结果按工具异常回填给模型。v2.7.0 新增 **server 发起请求回调**（`onRequest`：`roots/list` / `sampling` / `elicitation`，内建 `ping`，错误码映射）、**取消**（超时自动发 `notifications/cancelled`，可配 `cancel_on_timeout`）、**HTTP GET SSE 轮询**（`HttpTransport::poll()` + `Last-Event-ID` 重连 + `McpClient::pollNotifications()`）。v2.14.0 新增 **OAuth**（`Relay\Mcp\OAuth\OAuthClient`：RFC 9728 / RFC 8414 / OIDC 元数据发现、授权码 + PKCE S256、动态客户端注册、refresh token 轮换、client_credentials、`ArrayTokenStore` / `FileTokenStore`，自动注入 Bearer 并在 HTTP 401 时刷新重试一次，覆盖 send / poll / 异步三条路径）与 **并发请求**（`AsyncMcpTransport::sendRequestAsync()` 走 `curl_multi`；`McpClient::callToolAsync()` / `callTools()` / `callToolsSettled()` 按 JSON-RPC id 对齐结果；`McpToolBridge` handler 返回 Promise，Agent 并行工具轮真正同时发出请求）。v2.15.0 新增 **MCP Server 端**（`Relay\Mcp\McpServer` + `StdioServerTransport` + `McpServerHttp`），把 Relay 的工具 / 资源 / 提示词发布给外部 MCP 客户端（stdio 或无状态 Streamable HTTP）。零新增依赖。
- **多 Agent 编排（v2.10.0）** — `CancellationToken` 协作式取消（每轮/工具派发前检查、`SubAgentTool` 内层自动继承、`withCancellation()` 克隆接线）；`AgentPipeline` 顺序流水线（阶段输入模板 `{{input}}` / `{{previous}}` / `{{outputs.<stage>}}` 或回调、`PipelineResult` 聚合 usage 与停止阶段）；`AgentTeam` 主管-工作者（把具名 worker 注册为子 Agent 工具、`prefix`/描述覆盖、共享取消令牌、捕获 worker 结果）。见 [multi-agent.md](./docs/multi-agent.md)。
- **Agent 断点续跑与延迟审批** — `CheckpointStore`（任意 `CacheStore`）+ `runResumable()` / `resumeRun()` / `resumeRunStreamed()`：第一轮前与每轮完成后保存检查点，provider 异常或 worker 重启后从断点继续、不重放已完成轮次；`defer_approvals` 在工具执行前暂停，返回 `stopReason = awaiting_approval` 与 `pendingToolCalls`，`resumeRun($runId, ['call_id' => true|false|'拒绝原因'])` 应用决策（缺省按拒绝）；`max_turns` 与循环检测跨暂停累计。`Session` 仅在最终完成时落盘。v2.4.0 起进度细化到每个工具调用（工具执行中途崩溃恢复时不重跑已完成的工具、副作用只发生一次）、自动运行租约防并发写、`pending()` 待审批运行索引、可选 gzip 压缩与 `stats()` 体积统计。v2.10.0 新增 **`ApprovalQueue`**：`approval_timeout` 审批截止时间（过期 fail-closed，忽略所有批准并全部拒绝）、独立决策存储（`approve`/`reject`/`decide`）、`pending()` 待审批列表、`resume()`/`resumeAll()` 逐 run 隔离恢复、`expireOverdue()` 后台清扫；`on_awaiting_approval` 钩子用于发通知。v2.16.0 新增 **选择性延迟审批**（`approval_required` 过滤器只让敏感工具暂停，同一轮里的只读工具直接执行）与 **`runResumableStreamed()`**（流式 token + 断点/延迟审批运行）。见 [checkpointing.md](./docs/checkpointing.md) 与 [approval-queue.md](./docs/approval-queue.md)。
- **子 Agent 作为工具** — `SubAgentTool` 把内层 `AgentRunner` 包成 `Tool`（参数 `prompt`）注册给外层，返回内层最终答案；内层非 answer 停止/异常转为外层工具错误回填；`max_depth`（默认 3）防递归；`on_result` 可观察内层 usage。
- **Prompt Caching** — 统一三家协议的提示词缓存：OpenAI/DeepSeek 自动缓存零配置，Anthropic 用 `Message::cachedSystem()` 打 `cache_control` 断点（JSON 指令自动追加在断点外）；`Usage::cachedTokens` / `cacheWriteTokens` 统一缓存命中与写入指标，缓存价约原价 1/10，长 system + RAG 上下文场景直接降本。
- **知识库问答（端到端 RAG）** — `Document` → `CharacterTextSplitter` / `RecursiveTextSplitter` → 向量化 → 向量库，`AI::askWithContext()` 一行拿到带来源依据的回答；上下文打包支持去重、多样性、Unicode 安全截断、token 预算和空证据拒答，文档重入库会清理旧切片，v2.12.0 起支持**增量入库**（`ingestWithReport()` 指纹清单只对新增/变更的 chunk 做 embed 与 upsert，未变 chunk 与 metadata 变更配合 `CachedEmbedder` 时零 provider 调用，`resetIngestState()` 可强制全量重建）；零新增依赖，已有的检索缓存可以直接叠加。
- **更多向量库与切分器（v2.5.0）** — `QdrantVectorStore`（REST，经内建 HTTP 传输，自动建 collection、UUID id 映射）与 `PgVectorStore`（PostgreSQL + pgvector，PDO，懒建表、JSONB payload）；`RecursiveTextSplitter` 按段落 → 换行 → 句末标点递归切分并带 overlap，`knowledge_base` / `semantic_cache` 的 `vector_store` 与 `splitter` 配置已支持。
- **文档加载器** — `TextLoader` / `MarkdownLoader`（front matter + 标题层级切分 + 祖先链）/ `HtmlLoader`（剥标签）/ `DirectoryLoader`（整目录按扩展名分发），把文件与目录直接喂给知识库；全部零第三方依赖。v2.6.0 新增 **`PdfLoader` / `DocxLoader` 可选依赖桥接**：PDF 自动选 `smalot/pdfparser` 或 `pdftotext` CLI（按页拆 Document、带页码），DOCX 桥接 `phpoffice/phpword`；都不装也能通过自定义 `extractor` 接入任意解析器。v2.8.0 新增零依赖 **`JsonLoader` / `CsvLoader`**：JSON / JSONL / CSV 记录级入库（`text_field` / `text_fields` / `id_field` / `metadata_fields`、表头规范化、GBK 转 UTF-8、引号内换行）。
- **检索缓存（RAG）** — 查询归一化（全角半角 / 大小写 / 空白 / 同义词）+ 结果缓存，基于自研 `CacheStore` 契约；近似重复提问不再重复打检索后端，零新增依赖。
- **Embeddings（向量化）** — 通用 `EmbeddingProvider` + `OpenAICompatibleEmbedder`，接入任意兼容 OpenAI `/embeddings` 的端点（OpenAI / 智谱 / 硅基流动 / 百炼 / Ollama）；DeepSeek 没有 embeddings 接口，生成继续走 DeepSeek，向量化换别家即可。v2.8.0 新增 **`ReliableEmbedder`**：embedding 调用支持重试 / 降级 / 429 Retry-After / 可选熔断，401/400 不重试同 provider，`RelayFactory::embedder(['type' => 'reliable', ...])` 直接接入知识库与语义缓存。v2.12.0 新增 **`CachedEmbedder`**：按 `model + text` 在任意 `CacheStore` 缓存文本向量，批内去重、部分命中只发未命中文本、fail-open；embedder 配置加 `'cache' => [...]` 即可启用（`reliable` 自动按叶 provider 隔离命名空间）。
- **语义相似缓存** — query 向量化后从向量库复用相似问法的检索结果，相似度阈值可配；Milvus REST v2 后端（自动建表）或零依赖内存实现；options 隔离、TTL、统计、故障降级。
- **Rerank 重排序** — 向量召回后二次精排：over-fetch 候选 → 逐条重打分 → 取最相关的 top_k；Cohere 兼容 `/rerank` 端点（硅基流动/百度/自托管）或零依赖关键词兜底；字段原样透传、精排失败自动降级为向量排序，缓存包外层可省掉按次计费。
- **混合检索** — 纯 PHP BM25 关键词索引 + 向量语义两路召回，用 RRF 按名次融合去重；默认分词联合汉字单字/二元词、ASCII 词、完整标识符及分段，并加入精确短语加分，补订单号/型号/数字/专有名词命中；权重与 top_k 可配，单路故障自动降级，零依赖、不依赖 mbstring。
- **RAG 进阶** — 多轮查询改写（LLM 或自定义 callable，失败自动降级原问题）、元数据 `where` 过滤（over-fetch → 过滤 → 截断）、引用面包屑、Prompt Injection 隔离（`<sources>` 包裹 + 强化 system 指令）；均为可组合的 Retriever 装饰器 / context 选项。见[进阶 RAG 文档](./docs/rag/advanced.md)。
- **结构化日志** — 每次调用输出 `relay.chat.ok` / `relay.chat.retry`，含耗时、attempt、token 用量，直接对接你的日志系统。
- **Token 统计** — 响应里带 `usage`，方便做成本控制。

## 文档

**从这里开始**

- [实战教程：搭建客服助手](./docs/tutorial.md) — 端到端 11 步：RAG → 混合检索 → 精排 → 缓存 → 工具/Agent → 视觉 → 流式 → 生产 → 延迟审批（退款暂停/恢复）→ 评测回归基线对比（附可离线运行的 `examples/tutorial-support-bot.php` 与 `examples/support-bot-eval.php`）
- [实战教程（二）：把客服机器人上线成可用的 AI 客服](./docs/tutorial-ai-service.md) — 可运行 Web 服务：聊天页 + SSE 流式 + 退款审批接口、真实 LLM 或离线演示模式、跨请求会话/检查点、知识库与工具、部署说明（`examples/support-service/`）
- [接入真实模型：照着配](./docs/connect-real-llm.md) — 12 个厂商可直接复制的 `.env` 模板（DeepSeek / 通义 / Kimi / 智谱 / 硅基流动 / OpenAI / OpenRouter / 火山方舟 / Ollama / Claude / Gemini / Azure）、`check-llm.php` 连通性与工具调用自检、报错排查表，以及自己项目里的最小 `AI::make` 接入代码（`examples/support-service/env.example`）

**网关核心**

- [各框架接入总览](./docs/frameworks.md) — Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP 一页式接入矩阵
- [快速上手指南](./docs/getting-started.md) — 从安装到生产配置的完整路径，含常见问题排查表
- [配置参考](./docs/configuration.md) — `RelayFactory` / `config/relay.php` 全部配置键
- [Provider 接入](./docs/providers.md) — OpenAI-compatible / Anthropic / Gemini 原生 / Azure OpenAI / Ollama；自定义请求头与协议映射
- [HTTP 传输层](./docs/http-transport.md) — 三方法传输契约、cURL / Guzzle / PSR-18 三实现对比、cURL 网络选项（代理 / CA / TLS / 重定向）、超时、自定义传输
- [升级到 v2](./UPGRADING.md) — Guzzle 变成可选后有哪些变化，四类需要动手的情况
- [可靠性（异常 / 重试）](./docs/reliability.md) — 细分异常体系、429 Retry-After（可设上限）、linear / exponential 重试策略、熔断状态跨请求持久化、上下文超长自动裁剪
- [对话级响应缓存](./docs/response-cache.md) — `ResponseCache` 精确匹配缓存：键规则、命中语义、fail-open、与 Guard/trace 的关系、边界；v2.8.0 的 chatJson / stream 回放 / 批量失效
- [语义级响应缓存](./docs/semantic-response-cache.md) — `SemanticResponseCache`：embedding 相似问法复用、scope 隔离、阈值/TTL/统计/fail-open、tools 安全边界
- [限流与预算护栏](./docs/guardrails.md) — 客户端令牌桶、美元花费硬上限、降级与中止的语义差异
- [Function calling](./docs/function-calling.md) — 工具调用完整闭环与多轮循环（含流式工具调用）
- [上下文窗口裁剪](./docs/context-window.md) — `MessageWindow` 按条数 / 字符 / token 裁剪
- [中间件管道与批量并发](./docs/middleware-and-batch.md) — 脱敏、注入、`batch()` 并发
- [Prompt 构造助手](./docs/prompt-helpers.md) — `Prompt` 静态助手与 `Conversation` builder
- [Agent 工具循环](./docs/agent.md) — 自动执行工具 + 最大轮数 + 循环检测 + 结果裁剪 + 审批钩子 + 自动 Schema + 流式输出 + 会话持久化
- [Agent 断点续跑与延迟审批](./docs/checkpointing.md) — `CheckpointStore`、可恢复运行、人工审批恢复、`SubAgentTool`
- [异步审批队列](./docs/approval-queue.md) — `ApprovalQueue`、审批超时 fail-closed、决策存储、后台恢复与清扫
- [多 Agent 编排](./docs/multi-agent.md) — `CancellationToken`、`AgentPipeline` 顺序流水线、`AgentTeam` 主管-工作者
- [MCP 客户端](./docs/mcp.md) — stdio / Streamable HTTP 接入 MCP server：工具发现、`tools/call`、资源与提示词、server 请求回调、取消、GET SSE 轮询、OAuth（PKCE / 刷新 / 发现）与并发请求
- [MCP server](./docs/mcp-server.md) — 把 Relay 工具、资源与提示词发布成 MCP server（stdio / Streamable HTTP）
- [OpenAPI 工具](./docs/openapi.md) — 把 OpenAPI 3 JSON 文档转成 Relay Tool 定义 + HTTP handler（$ref、请求体、安全方案、ToolRegistry 注册）
- [Prompt Caching](./docs/prompt-caching.md) — 提示词缓存：断点标记、统一缓存指标、折扣计费口径
- [Vision 多模态](./docs/vision.md) — 图片输入：`ImagePart`（路径/base64/URL/data URI）、`Message::withImages()`、`AI::askVision()`
- [推理内容解析](./docs/reasoning.md) — 推理文本与 token：`reasoning_content` / `thinking` 块、流式推理增量、统一 usage 指标
- [请求级追踪](./docs/trace.md) — `CallTrace` 调用画像：重试、降级、熔断跳过、耗时、token 用量，可 JSON 序列化
- [可观测性](./docs/observability.md) — Trace 落盘（JSONL / PSR-3）、落盘前 PII 脱敏、成本估算、按 provider 聚合指标
- [OTLP / OpenTelemetry 导出](./docs/otlp.md) — `OtlpTraceSink`：OTLP/HTTP JSON Span、事件与属性映射、fail-open 语义
- [评测回归](./docs/evaluation.md) — `Relay\Evaluation`：用例集、断言、报告指标、基线对比与 CLI/CI（v2.11.0）
- [Ollama 本地模型](./docs/ollama.md) — 零 key 本地闭环：`AI::ollama()`、bge-m3 向量化、全离线 RAG

**RAG / 检索**（[docs/rag/](./docs/rag/)）

- [知识库问答](./docs/rag/knowledge-base.md) — 文档 → 切片 → 向量 → 带依据的回答；增量入库指纹清单与 `CachedEmbedder` 向量缓存
- [向量库与切分器](./docs/rag/vector-stores.md) — Qdrant / PgVector 存储与 RecursiveTextSplitter 递归切分
- [文档加载器](./docs/rag/document-loaders.md) — Markdown / HTML / TXT / JSON / JSONL / CSV / 目录树 / PDF / DOCX → 语义分段（PDF/DOCX 为可选依赖桥接）
- [增量入库与向量缓存](./docs/rag/embeddings.md#八缓存包装cachedembeddev2120) — `CachedEmbedder` 文本级缓存与 `KnowledgeBase` 指纹清单（v2.12.0）
- [检索缓存](./docs/rag/retrieval-cache.md) — 查询归一化与结果缓存
- [缓存接入统一指南](./docs/rag/cache-integrations.md) — 一个 `store` 配置接入 Redis / Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP
- [各框架接入指南](./docs/rag/framework-integration.md) — Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP 端到端接入
- [Embeddings（向量化）](./docs/rag/embeddings.md) — 接入任意兼容 OpenAI `/embeddings` 的端点；`ReliableEmbedder` 重试 / 降级 / 熔断
- [语义相似缓存](./docs/rag/semantic-cache.md) — 基于相似度阈值的检索缓存（Milvus / 内存实现）
- [Rerank 重排序](./docs/rag/rerank.md) — 召回后二次精排（Cohere 兼容端点 / 零依赖关键词兜底）
- [混合检索](./docs/rag/hybrid-search.md) — BM25 关键词 + 向量语义经 RRF 融合，补订单号/型号/专有名词命中
- [进阶 RAG](./docs/rag/advanced.md) — 查询改写、元数据过滤、引用面包屑、Prompt Injection 隔离
- [Milvus 部署指南](./docs/rag/milvus-deployment.md) — Docker Compose / Helm / Zilliz Cloud、REST v2、鉴权、维度

**其他**

- [可运行示例](./examples/) — 30 个覆盖全部主要功能的示例脚本

## 开发

```bash
composer install
composer test
```

可运行示例在 [`examples/`](./examples) 目录——大多数需要环境变量里配置 API key；`context-trimming.php` 完全离线可直接运行：

| 示例 | 演示内容 |
| --- | --- |
| `tutorial-support-bot.php` | 端到端客服助手：教程 11 个阶段串在一个离线脚本里（RAG、工具、审批恢复、评测回归） |
| `support-bot-eval.php` | 离线 CLI 评测套件：客服机器人 text / rag / agent 用例 + `tools/eval.php` 基线回归 |
| `support-service/` | 可运行的 AI 客服 Web 应用：聊天页 + SSE、search_kb / lookup_order / refund_order 工具、选择性延迟审批接口、文件持久化会话；`php -S 127.0.0.1:8080 examples/support-service/server.php` |
| `support-service/setup.php` | 一键启动器：逐条列出 `env.example` 里 12 家厂商配置，选编号填 key，生成 `.env`（0600）并启动服务（非交互用 `--list` / `--provider=... --key=... --start`） |
| `support-service/env.example` + `check-llm.php` | 真实模型照抄配置模板（DeepSeek / 通义 / OpenAI / Claude / Gemini / Azure / Ollama 等 12 家）+ 自检 CLI（连通性、function calling、`--service` 全链路） |
| `quickstart.php` | `AI` 门面：预设、降级链、ask / askStream / askJson / askBatch |
| `knowledge-base.php` | 离线端到端 RAG：入库 → 检索 → 缓存 → 带依据的回答 |
| `incremental-ingest.php` | 离线：增量入库——重复入库零调用、改一段只算一段、metadata 变更复用向量、删段清理与 reset |
| `rag-production.php` | 离线：RecursiveTextSplitter 递归切分 + 知识库检索（可无缝换 Qdrant / PgVector） |
| `rerank.php` | 离线：关键词兜底 + Cohere 兼容端点（Mock）两路精排对比 |
| `hybrid-search.php` | 离线：纯向量 vs 纯 BM25 vs RRF 融合对比（订单号命中） |
| `rag-advanced.php` | 离线：查询改写 + 元数据过滤 + 引用面包屑 + 注入隔离 |
| `document-loaders.php` | 离线：Markdown/HTML/TXT/目录加载，front matter 与祖先链元数据 |
| `pdf-docx.php` | 离线：PDF 按页拆 / 合并、DOCX 文本加载（注入 extractor 演示；生产自动桥接 smalot/phpword/pdftotext） |
| `structured-loaders.php` | 离线：JSON / JSONL / CSV 结构化入库——text_field/id_field、表头规范化、GBK 转 UTF-8 |
| `otlp-trace.php` | 离线：`OtlpTraceSink` 生成的标准 OTLP/HTTP JSON span 预览（不联网） |
| `basic.php` | 最小化 chat + 重试/降级链 |
| `streaming.php` | SSE 流式增量 |
| `chat-session.php` | 多轮对话：Conversation 记历史 + MessageWindow 裁剪 + 流式回复 |
| `sse-endpoint.php` | 把模型流式输出推给浏览器（SSE 端点，`php -S` 可跑） |
| `usage-cost.php` | 三种调用形态的 token 采集 + 成本换算账单 |
| `prompt-caching.php` | 离线：三家协议缓存指标统一读取 + Anthropic 断点映射 + 折扣账单 |
| `vision.php` | 离线：图片三种来源 + OpenAI/Anthropic 多模态映射 + `AI::askVision()` |
| `reasoning.php` | 离线：DeepSeek/Claude 推理文本与 token，同步+流式+无推理场景 |
| `trace.php` | 离线：`CallTrace` 调用画像——干净/重试/降级/熔断跳过/流式 TTFB/全失败 |
| `observability.php` | 离线：Trace 落盘 + 成本估算 + 按 provider 聚合指标 |
| `rag-pipeline.php` | 离线：RAG 全链路 — 混合检索 → 精排 → 缓存 → 预算/引用 |
| `tools.php` | Function calling 完整闭环 |
| `stream-tool-calls.php` | 离线：碎片装配成工具调用、`streamResponse()` 终态、Agent 打字机输出 |
| `agent.php` | 离线 Agent 循环：多工具调用 + 结果回填 + 循环检测 |
| `agent-tooling.php` | 离线：自动生成工具 Schema、结果压缩、审批钩子 |
| `agent-session.php` | 离线：`Session` 跨 run 续聊——工具调用历史还原、system 不重复 |
| `approval-flow.php` | 离线：延迟审批——`runResumable` 暂停 → 人工批准/拒绝 → `resumeRun` 完成 |
| `approval-queue.php` | 离线：异步审批队列——approval_timeout 过期拒绝、决策存储、后台清扫与恢复 |
| `subagent.php` | 离线：`SubAgentTool` 把内层 Agent 包成工具交给外层调用 |
| `multi-agent.php` | 离线：`AgentPipeline` 顺序交接、`AgentTeam` 主管委派、`CancellationToken` 取消 |
| `checkpoint-hardening.php` | 离线：工具级断点恢复（不重跑已完成工具）、运行租约拒并发、gzip 压缩与统计 |
| `mcp-tools.php` | 离线：MCP stdio 客户端从真实子进程 server（`mcp-demo-server.php`）发现工具、注册到 Agent 并调用 |
| `mcp-oauth.php` | 离线：MCP OAuth——元数据发现、PKCE 换令牌、401 刷新重试、并发 `callTools`（脚本化传输） |
| `mcp-server.php` | 离线：MCP server 经 `McpServerHttp` 暴露 ToolRegistry + 工具/资源/提示词；`--stdio` 直接当真实 stdio server 运行 |
| `openapi-tools.php` | 离线：OpenAPI 3 → Relay 工具（扁平 JSON 请求体、Bearer 安全方案）调用脚本化 Pet API |
| `auto-trim.php` | 离线：400 `context_length_exceeded` → 自动裁剪历史并重试 → trace `context_trim` |
| `response-cache.php` | 离线：第二次相同请求命中缓存（零调用/零 token），temperature=0.7 绕过缓存 |
| `response-cache-ext.php` | 离线：chatJson 缓存、stream 增量回放、批量失效 |
| `semantic-response-cache.php` | 离线：精确命中后再换问法语义命中（source=semantic + similarity）、scope 隔离未命中、阈值未命中 |
| `eval-regression.php` | 离线：五种模式评测 + Markdown 报告 + 模拟回归的基线对比 |
| `retry-fallback.php` | 指数退避 + jitter、事件钩子、细分异常捕获 |
| `circuit-breaker.php` | 连续失败后自动熔断跳过 provider |
| `circuit-persistence.php` | 离线：熔断状态经共享 store 跨 Relay 实例存活；Retry-After 上限 |
| `structured-output.php` | `chatJson()` 的 JSON Schema 约束输出 |
| `json-repair.php` | 离线：JSON 自动修复——本地清洗 / repair prompt / 去寒暄 |
| `context-trimming.php` | 离线：按条数 / 字符 / token 裁剪历史 |
| `middleware.php` | 脱敏 + 闭包中间件 |
| `pii-redaction.php` | 离线：出站 PII 掩码 + 同一套规则同步用于 trace 落盘 |
| `guardrails.php` | 离线：令牌桶耗尽、节流降级、预算中止（零请求发出） |
| `batch.php` | 并发请求与单路错误隔离 |
| `prompt-helpers.php` | `Prompt::chat/fewShot/template` + `Conversation` builder |
| `retrieval-cache.php` | 检索缓存 + 查询归一化（完全离线） |
| `embeddings.php` | 通用向量化 provider + 余弦相似度（完全离线） |
| `reliable-embedder.php` | 离线：Embedding 重试 / 降级 / Retry-After 钳制 / 熔断跳过 |
| `ollama-local-rag.php` | 零 key 本地闭环：Ollama 对话 + bge-m3 + RAG（需本地 Ollama） |
| `semantic-cache.php` | 语义相似缓存 + 内存向量库（完全离线） |
| `milvus-config.php` | Milvus 完整配置：全部配置键、知识库、语义缓存、框架配置形态（默认只打印，不联网） |
| `anthropic.php` | Anthropic provider 与跨协议降级 |
| `provider-ecosystem.php` | 离线：自定义请求头、Azure OpenAI 预设、Gemini 原生协议请求/响应/流式 |

## API 稳定性（v1.0）

自 v1.0.0 起，公开 API 进入稳定期，遵循 SemVer：

- `Relay`（chat / stream / chatJson / addProvider / onRetry / onFallback）、`RelayFactory`、`Provider` 接口、全部 DTO（Message / ChatRequest / ChatResponse / Usage / StreamDelta / JsonSchema）、`StructuredOutput`、`CircuitBreaker`、两个 Provider 实现、ThinkPHP 日志桥接与 Laravel / Symfony 桥接——签名不再破坏性变更
- `AI` 门面（v1.10.0 新增）遵循同样的承诺：只追加便利方法，已有签名不变；Hyperf `ConfigProvider` 与工厂同样是追加式新增
- 破坏性改动只出现在 2.0；新增功能以可选参数 / 新类追加
- 定位边界：本库只做请求编排（重试、降级、熔断、流式、结构化输出、多协议适配），不做计费、配额、审计等业务逻辑——那些请通过 `onRetry` / `onFallback` 钩子在应用侧实现

## License

MIT
