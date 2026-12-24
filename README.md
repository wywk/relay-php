# Relay

<p align="center"><img src="./.github/social-preview.png" alt="Relay — framework-agnostic LLM gateway client for PHP" width="640"></p>

<p align="center"><a href="./.github/architecture.svg"><img src="./.github/architecture.svg" alt="Relay architecture at a glance" width="760"></a></p>

[![CI](https://github.com/wywk/relay-php/actions/workflows/ci.yml/badge.svg)](https://github.com/wywk/relay-php/actions/workflows/ci.yml)
[![Packagist Version](https://img.shields.io/packagist/v/relay-php/relay)](https://packagist.org/packages/relay-php/relay)
[![Total Downloads](https://img.shields.io/packagist/dt/relay-php/relay)](https://packagist.org/packages/relay-php/relay/stats)
[![PHP](https://img.shields.io/packagist/dependency-v/relay-php/relay/php)](https://packagist.org/packages/relay-php/relay)
[![GitHub Stars](https://img.shields.io/github/stars/wywk/relay-php?style=social)](https://github.com/wywk/relay-php/stargazers)
[![GitHub Issues](https://img.shields.io/github/issues/wywk/relay-php)](https://github.com/wywk/relay-php/issues)
[![License](https://img.shields.io/packagist/l/relay-php/relay)](./LICENSE)

**English** | [简体中文](./README.zh-CN.md)

A framework-agnostic, production-ready LLM gateway client for PHP. Built for backend services: Chinese LLM providers first, with retries, fallback chains and structured logging baked in.

## Why this exists

Existing PHP AI libraries leave two gaps:

- **openai-php/client** is bound to OpenAI — switching providers means rewriting code.
- **prism-php** is nice, but only runs inside Laravel, and focuses on overseas models.

If you write plain PHP / Symfony / Slim backend APIs and want DeepSeek, Qwen or Kimi with automatic failover — there was no good option. Relay fills that gap.

## How it compares

| | **Relay** | openai-php/client | Prism |
| --- | --- | --- | --- |
| **What it is** | Production gateway client: failover, guards, RAG, observability | Thin client for the OpenAI API | LLM toolkit for Laravel |
| **PHP** | 7.4 – 8.x | 8.2+ | 8.2+ |
| **Framework lock-in** | None — Laravel / Symfony / Hyperf / ThinkPHP bridges are optional | None | Laravel 11+ |
| **Runtime dependencies** | `psr/log` only — HTTP is built-in cURL; Guzzle/PSR-18 optional | PSR-18 + `php-http/discovery` | Laravel / `illuminate/*` |
| **Providers** | Presets for DeepSeek, Qwen, Kimi, Zhipu, SiliconFlow, OpenAI, Claude, Gemini, Azure OpenAI, Ollama | OpenAI protocol; any compatible `base_uri` | Multi-driver (OpenAI, Anthropic, Gemini, Ollama, …) |
| **Automatic failover chain** | Built in: retry → fallback → circuit breaker | — | — |
| **Client-side rate limit / USD budget** | `RateLimitGuard` + `BudgetGuard` | — | — |
| **Structured output** | JSON Schema + local repair + re-ask | — | JSON Schema |
| **Agent tool loop** | `AgentRunner`: parallel tools, approval hook, streaming, session persistence | — | Tools; the loop is yours |
| **RAG / hybrid retrieval / rerank** | BM25 + vector + RRF + rerank + semantic cache | — | — |
| **Trace / cost / usage metrics** | `CallTrace` + `CostEstimator` + `UsageMeter` | — | — |

`—` means the capability is outside that package's documented scope, not that it is impossible. openai-php and Prism are deliberately thin, and for many projects that is the right call. Choose Relay when one client has to span vendors with failover and production guards in plain PHP; choose openai-php for a minimal OpenAI client; choose Prism on Laravel 11+ if you want a fluent, framework-native API. Based on public documentation as of December 2026 — check the current docs before deciding.

## Installation

```bash
composer require relay-php/relay
```

Requires PHP 7.4+ (8.1+ recommended). ThinkPHP 6.x / 8.x works out of the box — see the integration section below.

## Quick start

Install, set `DEEPSEEK_API_KEY`, and you are three lines away from a working LLM client:

```php
require 'vendor/autoload.php';

use Relay\AI;

$ai = AI::preset('deepseek', getenv('DEEPSEEK_API_KEY'));
echo $ai->ask('Hello');
```

`AI` is the framework-level facade: it remembers the provider chain and the default
model, so you never hand-build `ChatRequest` / `Message` objects for simple calls.
Presets cover DeepSeek, Qwen, Kimi, Zhipu, SiliconFlow, OpenAI, Claude and Ollama —
no `base_uri` or model name to memorise.

**Fallback chain** (named presets, cross-protocol mixing included):

```php
$ai = AI::chain([
    'deepseek' => getenv('DEEPSEEK_API_KEY'),
    'qwen'     => getenv('DASHSCOPE_API_KEY'),
]);
echo $ai->ask('用三句话介绍 PHP', '你是一个简洁的老师');
```

**Streaming** and **structured output** share the same retry / fallback chain:

```php
foreach ($ai->askStream('写一句 PHP 口号') as $chunk) {
    echo $chunk;                       // text chunks only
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

**Full control when you need it** — `AI::relay()` is the original low-level gateway,
so nothing is locked away:

```php
$response = $ai->relay()->chat($ai->chainNames(), $ai->request('Hi'));
```

`AI::make($config)` accepts the same array as `RelayFactory::fromArray()` plus an
optional `model` key. Protocol differences (`x-api-key` auth, top-level system
prompt, content blocks, SSE events) are mapped away at the provider layer.

**Preset cheat sheet** (names usable in `preset()` / `chain()`, aliases included):

| Preset | Built-in base_uri | Default model |
| --- | --- | --- |
| `deepseek` | `https://api.deepseek.com/v1` | `deepseek-chat` |
| `qwen` (alias `dashscope`) | `https://dashscope.aliyuncs.com/compatible-mode/v1` | `qwen-plus` |
| `kimi` (alias `moonshot`) | `https://api.moonshot.cn/v1` | `moonshot-v1-8k` |
| `zhipu` (alias `glm`) | `https://open.bigmodel.cn/api/paas/v4` | `glm-4` |
| `siliconflow` | `https://api.siliconflow.cn/v1` | `Qwen/Qwen2.5-7B-Instruct` |
| `openai` | `https://api.openai.com/v1` | `gpt-4o-mini` |
| `claude` (alias `anthropic`) | `https://api.anthropic.com/v1` | `claude-3-5-sonnet-latest` |
| `ollama` (local) | `http://127.0.0.1:11434/v1` | `qwen2.5` |

Override the model with `preset($name, $key, $model)` or `make(['model' => ...])`.

Framework-specific zero-boilerplate setup (Laravel / Hyperf / ThinkPHP / Symfony /
plain PHP): [docs/frameworks.md](./docs/frameworks.md)（中文）.
Full install → production path: [docs/getting-started.md](./docs/getting-started.md)（中文）;
every config key: [docs/configuration.md](./docs/configuration.md)（中文）.

## Streaming

`stream()` shares the same retry + fallback chain as `chat()`, but yields SSE chunks one by one:

```php
foreach ($relay->stream(
    ['deepseek', 'qwen'],
    new ChatRequest('deepseek-chat', [Message::user('Introduce PHP in three sentences')]),
) as $delta) {
    if ($delta->content !== null) {
        echo $delta->content;
    }
    if ($delta->usage !== null) {
        echo PHP_EOL.'[tokens] '.$delta->usage->totalTokens.PHP_EOL;
    }
}
```

Retry semantics differ slightly from `chat()`: failures **before the first chunk** are retried and fall through; once output has started, the provider is locked — a mid-stream failure surfaces to the caller instead of replaying already-emitted content.

## Common recipes

**Multi-turn chatbot** (history + auto-trimming; full version in [chat-session.php](./examples/chat-session.php)):

```php
use Relay\Conversation;
use Relay\Context\MessageWindow;

$conv = Conversation::create('You are a concise assistant');
$conv->user($userMessage);
$trimmed = MessageWindow::fitTokens($conv->toMessages(), 4000); // drops oldest turns over budget
// ... after the request: $conv->assistant($answer); keeps memory intact
```

**Streaming to the browser** (SSE endpoint; full version in [sse-endpoint.php](./examples/sse-endpoint.php), runs on `php -S`):

```php
header('Content-Type: text/event-stream');
header('X-Accel-Buffering: no');            // disable buffering behind Nginx
foreach ($ai->askStream($question) as $chunk) {
    echo "data: ".json_encode(['delta' => $chunk])."\n\n";
    flush();                                 // push chunk by chunk
    if (connection_aborted()) break;         // stop the upstream when the client leaves
}
```

**Cost accounting** (token collection + price conversion; full version in [usage-cost.php](./examples/usage-cost.php)):

```php
$u = $response->usage;                       // chat / batch responses all carry it
// Streaming: usage rides the last delta — stream() / askStream() normalize this
// Accumulate at [input, output] prices (per 1M tokens) for a bill; see usage-cost.php
```

**Knowledge base in one line** (configurable setup in [docs/rag/knowledge-base.md](./docs/rag/knowledge-base.md)):

```php
$ai = AI::make(['providers' => [...], 'knowledge_base' => [...]]);
echo $ai->askWithContext('What is the return policy?');        // answer only
$r = $ai->answerWithContext('What is the return policy?');     // answer + cited sources
```

**Caching stack**: the retrieval cache absorbs duplicate queries (`RelayFactory::cachedRetriever()`), the semantic cache absorbs paraphrases (`RelayFactory::semanticRetriever()`); both stack on the knowledge base unchanged — config in [docs/rag/semantic-cache.md](./docs/rag/semantic-cache.md).

**Tool calling**: protocol-neutral `Tool` / `ToolCall` DTOs, both protocols supported; complete loop in [docs/function-calling.md](./docs/function-calling.md) and [tools.php](./examples/tools.php).

**Agent tool loop** (model calls tools → auto-execute → feed back → continue, with guard rails; full version in [agent.php](./examples/agent.php)):

```php
$agent = $ai->agent(['max_turns' => 8, 'max_repeats' => 3]);
$agent->register($weatherTool, fn(array $args): string => 'Sunny 28C');
$result = $agent->run('Weather in Beijing?');   // answer / stopReason / turns / toolCalls / usage
```

See [docs/agent.md](./docs/agent.md) (loop detection, error feedback, multiple tools, history, session persistence).

## Production checklist

- **Timeouts**: set `timeout` / `read_timeout` separately; raise `read_timeout` for streaming (see `streaming.php`)
- **Circuit breaker**: enable in production — `failure_threshold > 0` (e.g. 5) + `reset_timeout_ms`, so a dead upstream doesn't burn retries on every request
- **Monitoring**: hook `onRetry` / `onFallback` into alerting; the PSR-3 `relay.chat.retry` event is queryable as-is
- **Redaction**: user input may contain phone numbers / secrets — add `RedactionMiddleware` (see `middleware.php`)
- **Cost**: record `usage` + keep the price table in config (template in [usage-cost.php](./examples/usage-cost.php)); remember retries are billed too — log them via `onRetry`
- **Multi-worker / multi-host**: back the retrieval and semantic caches with Redis / Milvus, never the in-process `array` store
- **Dimension consistency**: when switching embedding models, update `dimension` and drop the old collection so relay rebuilds it

## Features

- **One-line setup with `AI`** — presets for DeepSeek / Qwen / Kimi / Zhipu / SiliconFlow / OpenAI / Claude / Ollama; `ask()` / `askStream()` / `askJson()` / `askBatch()` remember the default chain and model, and drop down to the low-level `Relay` at any time.
- **Framework-agnostic** — HTTP through Relay's own transport layer (cURL, streaming and real concurrency included) with Guzzle / PSR-18 as optional drop-ins; since v2.13.0 `client` also accepts a **network options array** (`proxy` / `ca_bundle` / `verify` / `follow_redirects` / `timeout`, …) for corporate egress and private CAs. Logging via PSR-3, never touches any framework's service container. See [HTTP transport](./docs/http-transport.md).
- **Laravel / Symfony bridges** — array-driven config, thin ServiceProvider / Bundle shells; framework packages are `suggest`-only, never forced.
- **One protocol, many models** — any vendor with an OpenAI-compatible `/chat/completions`: OpenAI, DeepSeek, Qwen, Moonshot, Zhipu, local Ollama/vLLM; plus a built-in Anthropic Messages provider (all Claude models), a **native Google Gemini provider** (streaming, tool calls, multimodal, reasoning/usage mapping) and an **Azure OpenAI preset** (deployment URL + `api-version` + `api-key`). Every provider accepts custom `headers` (gateway signatures, tenant routing) with case-insensitive overrides and `null` to remove a default header. See [Providers](./docs/providers.md).
- **Zero-key local loop (Ollama)** — `AI::ollama()` / `RelayFactory::ollama()` run chat with no API key; `OllamaEmbedder` handles both native `/api/embed` and OpenAI-compatible `/v1/embeddings`, so generation + vectorization + RAG stay fully offline and free. See [Ollama](./docs/ollama.md).
- **Retry + fallback chain** — pluggable backoff per provider (linear by default, exponential + jitter optional), automatic failover to the next one.
- **Event hooks** — `onRetry` / `onFallback` callbacks for monitoring, alerting or custom logic, without touching the library.
- **Observability** — `onTrace` terminal hook + pluggable `TraceSink`s (daily JSONL files / PSR-3 / since v2.6.0 **OTLP/HTTP JSON**), `CostEstimator` (injectable price table, protocol-aware cache billing) and `UsageMeter` (per provider/model calls, tokens, fallbacks, p50/p95) — all opt-in and zero-dependency. `OtlpTraceSink` exports each call as a standard OpenTelemetry span (retries / fallbacks / circuit skips / cache hits / trims become span events) for Collector / Jaeger / Tempo / Datadog, fail-open; `toPayload()` returns the JSON body for inspection or custom forwarding. Sinks can be wrapped with `RedactingTraceSink` (or `'redact' => true`) to mask PII using the same `PiiRules` as the outbound middleware. See [observability](./docs/observability.md).
- **Evaluation & regression (v2.11.0)** — `Relay\Evaluation`: run a fixed case suite through `text` / `json` / `rag` / `agent` / `custom` chains with built-in `contains` / `containsAny` / `notContains` / `regex` / `equals` / `schema` / `jsonPath` / `sourcesContain` / `toolsUsed` / `toolsNotUsed` assertions plus `custom()` callbacks; reports pass rate, per-check rates, tag groups, cost (`CostEstimator`), p50/p95 latency, tokens and trace retry/fallback/cache-hit counters; `compare()` diffs against a baseline over common cases and flags both case-level and check-level regressions; `tools/eval.php` writes JSON/Markdown reports, supports `--baseline` and exits 0/1/2/3 so it drops straight into CI. Zero new dependencies. See [evaluation](./docs/evaluation.md).
- **Rate limiting & budget guards** — `Guard` runs before and after every attempt, so it sees the provider name and the real usage. `RateLimitGuard` is a client-side token bucket (a throttled provider falls through to the next one); `BudgetGuard` is a hard USD ceiling computed from the same `CostEstimator` price table (`total` / `day` / `month`, UTC rollover) that aborts the whole chain once exhausted. Both can share a `CacheStore` across workers. See [guardrails](./docs/guardrails.md).
- **Circuit breaker (optional)** — a failing provider is removed automatically after a failure threshold, and probed back after a cooldown, so requests stop waiting on retries against a dead upstream. Optionally persist its state to any `CacheStore` (Redis / Laravel / …) so the circuit survives PHP-FPM's per-request rebuild; `max_retry_after_ms` clamps absurd 429 hints. See [reliability](./docs/reliability.md).
- **ThinkPHP compatible** — TP 6.x / 8.x (PHP 7.4+), with a built-in PSR-3 adapter for `think\Log`.
- **Streaming** — SSE parsed into `StreamDelta`s; retry/fallback before the first chunk, no replay once output started. `streamResponse()` folds the stream into a terminal `ChatResponse` (full text, usage, assembled tool calls) while still yielding every delta.
- **Structured output** — JSON Schema constrains model output; invalid JSON / violations trigger automatic retry and failover; `StructuredOutput::strictSchema()` recursively adds OpenAI strict-mode `additionalProperties: false` and completes `required` (v2.13.0). Optional `json_repair` first cleans markdown fences / trailing commas / prose locally (no extra model call) and can re-ask with the validation error, all within one attempt.
- **Function calling / tools** — protocol-neutral `Tool` / `ToolCall` DTOs; Relay transports the call intent, your app executes it. OpenAI tools and Anthropic tool use both supported, streaming included: `ToolCallAssembler` merges argument fragments that arrive across chunks.
- **Typed exceptions** — HTTP/auth/rate-limit/timeout/5xx failures are distinct `ProviderException` subtypes carrying status, request id and `Retry-After`; a 429 retry waits for the server-specified delay; prompt-too-long responses are classified as `ContextLengthException`.
- **Context-overflow auto-trim** — when a provider rejects the prompt as too long (OpenAI / Anthropic / Chinese-gateway wording), `autoTrim()` keeps system messages and tool call/result pairs, halves the non-system history and retries the same provider immediately; an oversized request is never retried blindly, never trips the circuit breaker, and falls through to the next provider when trimming cannot help. Custom `trimmer` hook supported (e.g. `MessageWindow::fitTokens`); applies to `chat()`, `stream()` (before first chunk) and `chatJson()`, with a `context_trim` trace event.
- **Response cache** — `ResponseCache` caches `chat()` answers by exact match: key covers provider chain + canonicalised request (associative key order irrelevant); only explicit `temperature <= 0` is cached by default; a hit skips providers and Guards (zero spend), records a `cache_hit` trace event with `providerUsed = 'cache'`, and works with any shared `CacheStore`; store errors are fail-open. v2.8.0 adds opt-in `chat_json` (cache validated `chatJson()` results) and `stream` (cache + replay deltas — `streamResponse()` / `runStreamed()` benefit too, sharing the `chat()` key), plus `forgetAll()` / `forgetModel()` / `forgetChain()` batch invalidation via an index. `batch()` still bypasses the cache. v2.17.0 adds **`SemanticResponseCache`** — wraps the exact cache with an embedding + `VectorStore` semantic layer (last plain-text user message embedded, similarity threshold, strict scope isolation for chain/model/params/system/history/namespace/embedder, exact-first then semantic, tool requests & tool_calls responses excluded by default, fail-open, lazy TTL, stats/callbacks, trace `cache_hit` with `source=semantic` + `similarity`). See [response-cache](./docs/response-cache.md) and [semantic-response-cache](./docs/semantic-response-cache.md).
- **Context window trimming** — `MessageWindow` trims history by count, characters or tokens, keeping system prompts and tool call/result pairs intact.
- **Pluggable retry strategy** — `RetryStrategy` interface with built-in linear and exponential+jitter implementations; 429 `Retry-After` always takes precedence.
- **Request middleware pipeline** — onion-style `Middleware` chain for redaction / header injection / message rewriting, shared by `chat()` and `batch()`; built-in `RedactionMiddleware`.
- **Concurrent `batch()`** — fan out many chat requests over non-blocking `curl_multi` transfers (or Guzzle promises, if you pass a Guzzle client) with per-item retry/fallback/error isolation and an optional concurrency cap.
- **Prompt helpers** — `Prompt::chat()` / `fewShot()` / `template()` and a fluent `Conversation` builder replace hand-written message arrays; they return plain DTOs, never hide them.
- **Agent tool loop** — `AgentRunner` executes the tools the model asks for and feeds results back until a final answer; guarded by `max_turns` + canonical-signature loop detection, tool exceptions are fed back instead of aborting, and every turn reuses retry/fallback/circuit-breaking. Multiple tools in one turn run concurrently by default (`parallel_tools` / `max_tool_concurrency`; real concurrency requires Promise-returning handlers). Tool results can be trimmed to a char/token budget (`max_result_chars` / `result_compressor`), dangerous tools gated by an `on_approval` hook (serial + parallel), and tool schemas auto-generated from a callable's signature via `Tool::fromCallable()`. `runStreamed()` pushes each turn's text out as it is generated, returning the same `AgentResult` as `run()`. Attach a `Session` (`'session' => new Session($store, $id)`) to persist the full trace — including tool-call and tool-result messages — to any `CacheStore` and resume it from a fresh runner on the next request; failed runs leave the saved history untouched.
- **MCP tools** — built-in MCP client (`Relay\Mcp\McpClient`) speaking JSON-RPC 2.0 over **stdio and Streamable HTTP** (JSON or SSE responses, `Mcp-Session-Id`, `MCP-Protocol-Version`): lazy `initialize` handshake, paginated `tools/list`, `tools/call` (`timeout` / `progress_token` / `on_progress`), `resources/list` + `resources/read`, `prompts/list` + `prompts/get`, per-request timeouts, process/session cleanup on `close()`. `McpToolBridge` maps MCP tools to Relay `Tool`s and registers a whole server on an `AgentRunner` in one call (`prefix` / `only` / `exclude`); `onNotification()` / `drainNotifications()` capture server notifications, and `sync()` / `syncIfDirty()` reconcile tools on `notifications/tools/list_changed` (AgentRunner re-reads tool definitions every turn and supports `before_turn`); `isError` results become normal tool-error feedback. v2.7.0 adds **server-initiated request handlers** (`onRequest` for `roots/list` / `sampling` / `elicitation`, built-in `ping`, error code mapping), **cancellation** (`notifications/cancelled` on timeout, `cancel_on_timeout` option, manual `cancel()`), and **HTTP GET SSE polling** (`HttpTransport::poll()` with `Last-Event-ID` reconnects + `McpClient::pollNotifications()`). v2.14.0 adds **OAuth** (`Relay\Mcp\OAuth\OAuthClient`: RFC 9728 / RFC 8414 / OIDC discovery, authorization code + PKCE S256, dynamic client registration, refresh-token rotation, client_credentials, `ArrayTokenStore` / `FileTokenStore`, automatic bearer injection and HTTP 401 refresh-and-retry across send / poll / async) and **concurrent requests** (`AsyncMcpTransport::sendRequestAsync()` over `curl_multi`, `McpClient::callToolAsync()` / `callTools()` / `callToolsSettled()` aligned by JSON-RPC id, and promise-returning `McpToolBridge` handlers so parallel Agent tool turns overlap on the wire). v2.15.0 adds the **server side** (`Relay\Mcp\McpServer` + `StdioServerTransport` + `McpServerHttp`) so Relay tools / resources / prompts can be exposed to external MCP clients over stdio or stateless Streamable HTTP. Zero new dependencies.
- **Multi-agent orchestration (v2.10.0)** — `CancellationToken` cooperative cancellation (checked before each turn/tool dispatch, inherited by nested `SubAgentTool` runs, wired via `withCancellation()` clones); `AgentPipeline` sequential handoff (stage input templated with `{{input}}` / `{{previous}}` / `{{outputs.<stage>}}` or a callable, `PipelineResult` aggregates usage and records the stopping stage); `AgentTeam` supervisor + named worker agents registered as sub-agent tools (`prefix`, description overrides, shared cancellation, captured worker results). See [multi-agent](./docs/multi-agent.md).
- **Resumable agents & deferred approvals** — `CheckpointStore` (any `CacheStore`) + `runResumable()` / `resumeRun()` / `resumeRunStreamed()`: checkpoints before turn 1 and after every completed turn, so a provider error or worker restart resumes without re-running completed turns; `defer_approvals` pauses before tool execution with `stopReason = awaiting_approval` and `pendingToolCalls`, then `resumeRun($runId, ['call_id' => true|false|'reason'])` applies decisions (missing decisions reject); `max_turns` and loop detection span pause/resume; `Session` is written only on final completion. Since v2.4.0 progress is saved per tool call (a crash mid-turn resumes without re-running finished tools or repeating side effects), runs hold a lease that rejects concurrent workers, `pending()` indexes runs awaiting approval, and checkpoints can be gzip-compressed with storage `stats()`. v2.10.0 adds **`ApprovalQueue`**: `approval_timeout` deadlines (expired approvals fail closed — every approval is ignored and all pending calls are rejected), a separate decision store (`approve`/`reject`/`decide`), `pending()` listing, `resume()`/`resumeAll()` with per-run failure isolation, `expireOverdue()` background sweep, and an `on_awaiting_approval` hook for notifications. v2.16.0 adds **selective deferred approvals** (`approval_required` filter so only sensitive tools pause while read-only tools in the same turn run immediately) and **`runResumableStreamed()`** (token streaming combined with checkpointed / deferred-approval runs). See [checkpointing](./docs/checkpointing.md) and [approval-queue](./docs/approval-queue.md).
- **Sub-agent as a tool** — `SubAgentTool` wraps an inner `AgentRunner` as a `Tool` (argument `prompt`) for the outer agent, returning the inner final answer; non-answer stops / exceptions surface as outer tool errors; `max_depth` (default 3) prevents recursion; `on_result` exposes inner usage.
- **Prompt caching** — unified across three protocols: OpenAI/DeepSeek auto-caching needs zero config, Anthropic gets a `cache_control` breakpoint via `Message::cachedSystem()` (JSON-schema instructions are appended outside the breakpoint); `Usage::cachedTokens` / `cacheWriteTokens` normalize cache-hit and cache-write metrics, billed at roughly 1/10 the input price for long system prompts + RAG context.
- **Knowledge base (end-to-end RAG)** — `Document` → `CharacterTextSplitter` / `RecursiveTextSplitter` → embeddings → vector store, plus `AI::askWithContext()` for one-line grounded answers with sources. Context packing adds exact deduplication, optional near-duplicate/diversity control, Unicode-safe source truncation, token budgeting and empty-evidence refusal; re-ingesting shorter documents removes stale chunks; since v2.12.0 **incremental ingestion** (`ingestWithReport()` keeps a per-chunk fingerprint manifest so only new/changed chunks are embedded and upserted — unchanged chunks cost nothing, metadata-only changes reuse text vectors via `CachedEmbedder`, and `resetIngestState()` forces a full rebuild). Zero new dependencies; the existing caches stack on top.
- **More vector stores & splitters (v2.5.0)** — `QdrantVectorStore` (REST via the built-in HTTP transport: lazy collection creation, deterministic UUID id mapping, delete/clear) and `PgVectorStore` (PostgreSQL + pgvector via PDO: lazy table creation, JSONB payloads, cosine `<=>` search); `RecursiveTextSplitter` splits paragraphs → lines → sentence punctuation with overlap. Both are wired into the `vector_store` / `splitter` config of `knowledge_base` and `semantic_cache`.
- **Document loaders** — `TextLoader` / `MarkdownLoader` (front matter + heading-level splitting with ancestor paths) / `HtmlLoader` (tag stripping) / `DirectoryLoader` (whole trees dispatched by extension), feeding files and directories straight into the knowledge base. All zero-dependency. v2.6.0 adds **optional-bridge `PdfLoader` / `DocxLoader`**: PDF picks `smalot/pdfparser` or the `pdftotext` CLI automatically (page-split Documents with page numbers), DOCX bridges to `phpoffice/phpword`; neither requires a hard dependency and both accept a custom `extractor` callable. v2.8.0 adds zero-dependency **`JsonLoader` / `CsvLoader`** for record-level JSON / JSONL / CSV ingestion (`text_field` / `text_fields` / `id_field` / `metadata_fields`, header normalization, GBK to UTF-8, quoted newlines).
- **Retrieval cache (RAG)** — query normalization (full/half-width, case, whitespace, synonyms) + result caching via a `CacheStore` contract; near-duplicate questions never hit the search backend twice. Zero new dependencies.
- **Embeddings** — generic `EmbeddingProvider` + `OpenAICompatibleEmbedder` for any OpenAI-compatible `/embeddings` endpoint (OpenAI / Zhipu / SiliconFlow / DashScope / Ollama); DeepSeek has no embeddings endpoint, so keep generation on DeepSeek and vectorize elsewhere. v2.8.0 adds **`ReliableEmbedder`**: retry + fallback + 429 Retry-After + optional circuit breaker, no same-provider retry on 401/400, wired via `RelayFactory::embedder(['type' => 'reliable', ...])` for knowledge bases and semantic caches. v2.12.0 adds **`CachedEmbedder`**: caches `model + text -> vector` in any `CacheStore`, dedupes within a batch, sends only misses upstream, fail-open; enable with `'cache' => [...]` on any embedder config (`reliable` wraps each leaf provider so primary/backup vector spaces stay isolated).
- **Semantic cache** — embed the query, reuse near-duplicate retrieval results from a vector store above a similarity threshold; Milvus REST v2 backend (auto-create collection) or zero-dependency in-memory store; options-isolated, TTL, stats, graceful degradation.
- **Rerank** — second-stage re-scoring after vector recall: over-fetch candidates → re-score each → keep the most relevant top_k; Cohere-compatible `/rerank` endpoint (SiliconFlow / Baidu / self-hosted) or a zero-dependency keyword fallback; fields pass through unchanged, failures degrade to the original vector ranking, and wrapping it in the cache skips metered rerank calls.
- **Hybrid search** — pure-PHP BM25 keyword index fused with vector semantics via RRF (rank-based, deduped by id); default tokenization combines Han unigrams/bigrams, ASCII terms, whole identifiers and identifier components, plus an exact-phrase boost; configurable weights/top_k, graceful per-stage degradation, zero dependencies, no mbstring.
- **RAG advanced** — multi-turn query rewriting (LLM or custom callable, degrades on failure), metadata `where` filtering (over-fetch → filter → top_k), source breadcrumbs in context, and prompt-injection isolation (`<sources>` envelope + hardened system prompt); all composable Retriever decorators / context options. See [advanced RAG](./docs/rag/advanced.md).
- **Structured logging** — `relay.chat.ok` / `relay.chat.retry` events with duration, attempt and token usage, ready for your log pipeline.
- **Token usage** — every response carries `usage`.

## Documentation

All guides are in Chinese; code samples are language-neutral.

**Start here**

- [Tutorial: build a support bot](./docs/tutorial.md) — end-to-end 11-step walkthrough: RAG → hybrid search → rerank → cache → tools/Agent → vision → streaming → production → deferred approval (refund gate + resume) → evaluation regression with baseline comparison (runnable offline: `examples/tutorial-support-bot.php` + `examples/support-bot-eval.php`)
- [Tutorial: ship the AI support service](./docs/tutorial-ai-service.md) — turn the bot into a real web AI customer-service app: runnable service with chat UI, SSE streaming + deferred approvals, real LLM or offline demo mode, persistent sessions/checkpoints, approval API, knowledge base, deployment notes (`examples/support-service/`)
- [Connect a real LLM](./docs/connect-real-llm.md) — copy-paste `.env` template for 12 providers (DeepSeek / Qwen / Kimi / Zhipu / SiliconFlow / OpenAI / OpenRouter / Volcengine Ark / Ollama / Claude / Gemini / Azure), `check-llm.php` connectivity + tool-calling self-check, troubleshooting table, and minimal `AI::make` code for your own project (`examples/support-service/env.example`)

**Core gateway**

- [Framework quick start](./docs/frameworks.md) — one-page setup for Laravel / Hyperf / ThinkPHP / Symfony / plain PHP
- [Getting started](./docs/getting-started.md) — install → production config, troubleshooting table
- [Configuration reference](./docs/configuration.md) — every config key of `RelayFactory` / `config/relay.php`
- [Providers](./docs/providers.md) — OpenAI-compatible / Anthropic / native Gemini / Azure OpenAI / Ollama; custom request headers and protocol mapping
- [HTTP transport](./docs/http-transport.md) — the three-method transport contract, cURL vs Guzzle vs PSR-18, cURL network options (proxy / CA / TLS / redirects), timeouts, custom transports
- [Upgrading to v2](./UPGRADING.md) — what changed when Guzzle became optional, and the four migration cases
- [Reliability](./docs/reliability.md) — typed exceptions, 429 Retry-After (+ clamp), linear / exponential retry strategies, circuit breaker with cross-request state persistence, context-overflow auto-trim
- [Response cache](./docs/response-cache.md) — exact-match `ResponseCache`: key rules, hit semantics, fail-open behaviour, Guard/trace interaction, boundaries; v2.8.0 chatJson / stream replay / batch invalidation
- [Semantic response cache](./docs/semantic-response-cache.md) — `SemanticResponseCache`: embedding-similarity answer reuse, scope isolation, threshold/TTL/stats/fail-open, tool & tool_calls safety
- [Guardrails](./docs/guardrails.md) — client-side token bucket, hard USD spend caps, fallback vs abort semantics
- [Function calling](./docs/function-calling.md) — complete tool-call loops, streaming tool calls included
- [Context window trimming](./docs/context-window.md) — trim history by count / chars / tokens
- [Middleware pipeline & batch](./docs/middleware-and-batch.md) — redaction, injection, concurrent `batch()`
- [Prompt helpers](./docs/prompt-helpers.md) — `Prompt` statics and the `Conversation` builder
- [Agent tool loop](./docs/agent.md) — auto-execute tools + max turns + loop detection + result trimming + approval hook + auto schemas + session persistence
- [Resumable agents & deferred approvals](./docs/checkpointing.md) — `CheckpointStore`, resumable runs, human approval flows, `SubAgentTool`
- [Async approval queue](./docs/approval-queue.md) — `ApprovalQueue`, fail-closed approval timeouts, decision store, background resume and sweep
- [Multi-agent orchestration](./docs/multi-agent.md) — `CancellationToken`, sequential `AgentPipeline`, supervisor-worker `AgentTeam`
- [MCP client](./docs/mcp.md) — connect MCP servers over stdio / Streamable HTTP: tool discovery, `tools/call`, resources & prompts, server requests, cancellation, GET SSE polling, OAuth (PKCE / refresh / discovery) and concurrent requests
- [MCP server](./docs/mcp-server.md) — expose Relay tools, resources and prompts to MCP clients over stdio or Streamable HTTP
- [OpenAPI tools](./docs/openapi.md) — turn an OpenAPI 3 JSON document into Relay Tool definitions + HTTP handlers (refs, bodies, security, ToolRegistry registration)
- [Prompt caching](./docs/prompt-caching.md) — prompt caching: breakpoints, unified cache metrics, discounted billing formulas
- [Vision](./docs/vision.md) — multimodal image input: `ImagePart` (path/base64/url/data URI), `Message::withImages()`, `AI::askVision()`
- [Reasoning](./docs/reasoning.md) — reasoning content & tokens: `reasoning_content` / `thinking` blocks, streamed reasoning deltas, unified usage metrics
- [Request trace](./docs/trace.md) — per-call `CallTrace`: retries, fallbacks, circuit skips, durations, token usage as a JSON-serializable timeline
- [Observability](./docs/observability.md) — trace sinks (JSONL / PSR-3), PII redaction before writing, cost estimation, per-provider metrics
- [OTLP / OpenTelemetry export](./docs/otlp.md) — `OtlpTraceSink`: OTLP/HTTP JSON spans, event/attribute mapping, fail-open semantics
- [Evaluation & regression](./docs/evaluation.md) — `Relay\Evaluation`: suites, assertions, report metrics, baseline diff and CLI/CI (v2.11.0)
- [Ollama (local)](./docs/ollama.md) — zero-key local loop: `AI::ollama()`, bge-m3 embeddings, fully offline RAG

**RAG / retrieval** ([docs/rag/](./docs/rag/))

- [Knowledge base](./docs/rag/knowledge-base.md) — documents → chunks → vectors → grounded answers+ incremental ingestion manifest and `CachedEmbedder` vector cache
- [Vector stores & splitters](./docs/rag/vector-stores.md) — Qdrant / PgVector stores and the recursive splitter
- [Document loaders](./docs/rag/document-loaders.md) — Markdown / HTML / TXT / JSON / JSONL / CSV / directory trees / PDF / DOCX → semantic sections (PDF & DOCX via optional bridge)
- [Incremental ingestion & embedding cache](./docs/rag/embeddings.md#八缓存包装cachedembeddev2120) — `CachedEmbedder` text-level cache and `KnowledgeBase` fingerprint manifest (v2.12.0)
- [Retrieval cache](./docs/rag/retrieval-cache.md) — query normalization + result caching
- [Cache integrations](./docs/rag/cache-integrations.md) — one `store` entry for Redis / Laravel / Hyperf / ThinkPHP / Symfony / plain PHP
- [Framework integration](./docs/rag/framework-integration.md) — end-to-end wiring for Laravel / Hyperf / ThinkPHP / Symfony / plain PHP
- [Embeddings](./docs/rag/embeddings.md) — generic provider for any OpenAI-compatible `/embeddings` endpoint; `ReliableEmbedder` retry / fallback / circuit breaking
- [Semantic cache](./docs/rag/semantic-cache.md) — similarity-based caching with Milvus / in-memory stores
- [Rerank](./docs/rag/rerank.md) — second-stage re-scoring after recall (Cohere-compatible endpoint / zero-dependency keyword fallback)
- [Hybrid search](./docs/rag/hybrid-search.md) — BM25 keywords + vector semantics fused by RRF, for order numbers / model IDs / proper nouns
- [Advanced RAG](./docs/rag/advanced.md) — query rewriting, metadata filtering, source breadcrumbs, prompt-injection isolation
- [Milvus deployment](./docs/rag/milvus-deployment.md) — Docker Compose / Helm / Zilliz Cloud, REST v2, auth, dimensions

**Other**

- [Runnable examples](./examples/) — 30 scripts covering every major feature

## Development

```bash
composer install
composer test
```

Runnable examples live in [`examples/`](./examples) — most need an API key in
the environment; `context-trimming.php` is fully offline:

| Example | Shows |
| --- | --- |
| `tutorial-support-bot.php` | end-to-end support bot: all 11 stages of the tutorial in one offline script (RAG, tools, approval resume, eval regression) |
| `support-bot-eval.php` | offline CLI eval suite for the support bot (text / rag / agent cases + baseline regression via `tools/eval.php`) |
| `support-service/` | runnable AI customer-service web app: chat page + SSE, `search_kb` / `lookup_order` / `refund_order` tools, selective deferred approval API, file-backed sessions; `php -S 127.0.0.1:8080 examples/support-service/server.php` |
| `support-service/setup.php` | interactive launcher: lists the 12 provider blocks from `env.example`, asks for one key, writes `.env` (0600) and starts the server (`--list` / `--provider=... --key=... --start` for non-interactive) |
| `support-service/env.example` + `check-llm.php` | copy-paste `.env` template for real LLM providers (DeepSeek / Qwen / OpenAI / Claude / Gemini / Azure / Ollama ...) plus a self-check CLI (connectivity, function calling, `--service` end-to-end) |
| `quickstart.php` | `AI` facade: preset, chain, ask / askStream / askJson / askBatch |
| `knowledge-base.php` | Offline end-to-end RAG: ingest → search → cache → grounded answer |
| `incremental-ingest.php` | Offline: incremental ingestion — zero calls on re-ingest, one paragraph re-embedded on edit, metadata change reuses vectors, stale cleanup and reset |
| `rag-production.php` | Offline: `RecursiveTextSplitter` + knowledge-base search (swappable for Qdrant / PgVector) |
| `document-loaders.php` | Offline: Markdown/HTML/TXT/directory loading, front matter and ancestor-path metadata |
| `pdf-docx.php` | Offline: `PdfLoader` page-split / merge and `DocxLoader` (injected extractors; production bridges to smalot/phpword/pdftotext) |
| `structured-loaders.php` | Offline: JSON / JSONL / CSV ingestion — text_field/id_field, header normalization, GBK to UTF-8 |
| `otlp-trace.php` | Offline: preview the OTLP/HTTP JSON span produced by `OtlpTraceSink` (no network) |
| `basic.php` | Minimal chat with retry + fallback chain |
| `streaming.php` | SSE streaming deltas |
| `chat-session.php` | Multi-turn chat: Conversation history + MessageWindow trimming + streaming replies |
| `sse-endpoint.php` | Push model streaming to the browser (SSE endpoint, runs on `php -S`) |
| `usage-cost.php` | Token collection across chat / stream / batch + cost-converted bill |
| `prompt-caching.php` | offline: unified cache metrics across three protocols + Anthropic breakpoint mapping + discounted bill |
| `vision.php` | offline: image sources + OpenAI/Anthropic multimodal mapping + `AI::askVision()` |
| `reasoning.php` | offline: reasoning text & tokens for DeepSeek/Claude, sync + stream, no-reasoning case |
| `trace.php` | offline: per-call `CallTrace` — clean / retry / fallback / circuit-skip / stream TTFB / failed call |
| `observability.php` | offline: trace sinks + cost estimation + per-provider metrics aggregation |
| `rag-pipeline.php` | offline: full RAG chain — hybrid → rerank → cache → budget/citations |
| `tools.php` | Function calling loop |
| `stream-tool-calls.php` | Offline: fragments → assembled tool calls, `streamResponse()` terminal response, Agent typewriter output |
| `agent.php` | Offline agent loop: multi-tool calls + result feedback + loop detection |
| `agent-tooling.php` | Offline: auto-generated tool schema, result compression, approval hook |
| `agent-session.php` | Offline: `Session` persists across runs — tool-call history restored, system prompt not duplicated |
| `approval-flow.php` | Offline: deferred approval — `runResumable` pauses, human approves/rejects, `resumeRun` finishes |
| `approval-queue.php` | Offline: async approval queue — timeout rejection, decision store, background sweep and resume |
| `subagent.php` | Offline: `SubAgentTool` wraps an inner agent as a tool for the outer agent |
| `multi-agent.php` | Offline: sequential `AgentPipeline` handoff, `AgentTeam` delegation, `CancellationToken` |
| `checkpoint-hardening.php` | Offline: per-tool resume (finished tools not re-run), run lease rejects concurrent workers, gzip compression & stats |
| `mcp-tools.php` | Offline: MCP stdio client discovers tools from a live child server (`mcp-demo-server.php`), registers them on an Agent, runs calls |
| `mcp-oauth.php` | Offline: MCP OAuth — metadata discovery, PKCE exchange, 401 refresh-and-retry, concurrent `callTools` over a scripted transport |
| `mcp-server.php` | Offline: MCP server exposing a ToolRegistry + tools/resources/prompts via `McpServerHttp`; `--stdio` runs a real stdio server |
| `openapi-tools.php` | Offline: OpenAPI 3 → Relay tools (flattened JSON body, bearer security) against a scripted Pet API |
| `auto-trim.php` | Offline: 400 `context_length_exceeded` → history auto-trimmed and retried → `context_trim` trace event |
| `response-cache.php` | Offline: second identical request hits the cache (zero calls/tokens), temperature=0.7 bypasses it |
| `response-cache-ext.php` | Offline: chatJson cache, stream delta replay, batch invalidation |
| `semantic-response-cache.php` | Offline: exact hit then paraphrase semantic hit (source=semantic + similarity), scope-isolation miss, threshold miss |
| `eval-regression.php` | Offline: five-mode evaluation + Markdown report + baseline comparison with a simulated regression |
| `retry-fallback.php` | Exponential backoff + jitter, event hooks, typed exception handling |
| `circuit-breaker.php` | Automatic provider skip after repeated failures |
| `circuit-persistence.php` | Offline: breaker state survives a Relay rebuild via a shared store; Retry-After clamp |
| `structured-output.php` | JSON Schema constrained output via `chatJson()` |
| `json-repair.php` | Offline: JSON auto-repair — local clean / repair prompt / prose-trimming |
| `context-trimming.php` | Offline: trimming history by count / chars / tokens |
| `middleware.php` | Redaction + closure middlewares |
| `pii-redaction.php` | Offline: outbound PII masking + same rules applied to persisted traces |
| `guardrails.php` | Offline: token bucket exhaustion, throttle fallback, budget abort with zero requests sent |
| `batch.php` | Concurrent requests with per-item error isolation |
| `prompt-helpers.php` | `Prompt::chat/fewShot/template` + `Conversation` builder |
| `retrieval-cache.php` | retrieval cache + query normalization (fully offline) |
| `embeddings.php` | generic embedding provider + cosine similarity (fully offline) |
| `reliable-embedder.php` | Offline: embedding retry / fallback / Retry-After clamp / circuit skip |
| `ollama-local-rag.php` | zero-key local loop: Ollama chat + bge-m3 + RAG (requires local Ollama) |
| `semantic-cache.php` | semantic cache with in-memory vector store (fully offline) |
| `rerank.php` | two-stage re-scoring: keyword fallback + Cohere-compatible endpoint (mocked, fully offline) |
| `hybrid-search.php` | vector vs BM25 vs RRF fusion side-by-side (order-number recall, fully offline) |
| `rag-advanced.php` | offline: query rewriting + metadata filter + source breadcrumbs + injection isolation |
| `milvus-config.php` | complete Milvus config: all keys, knowledge base, semantic cache, framework shapes (preview only, no network) |
| `anthropic.php` | Anthropic provider with cross-protocol fallback |
| `provider-ecosystem.php` | Offline: custom headers, Azure OpenAI preset, native Gemini request/response/stream |

## API stability (v1.0)

As of v1.0.0 the public API is stable, following SemVer:

- `Relay` (chat / stream / chatJson / addProvider / onRetry / onFallback), `RelayFactory`, the `Provider` contract, all DTOs (Message / ChatRequest / ChatResponse / Usage / StreamDelta / JsonSchema), `StructuredOutput`, `CircuitBreaker`, both providers, and the ThinkPHP log bridge and Laravel / Symfony bridges — signatures will not change in breaking ways.
- `AI` (added in v1.10.0) follows the same promise: new convenience methods are additive, existing signatures stay stable. The Hyperf `ConfigProvider` / factories are additive too.
- Breaking changes only in 2.0; new features ship as optional parameters or new classes.
- Scope boundary: this library does request orchestration only (retries, fallback, circuit breaking, streaming, structured output, protocol adaptation) — no billing, quotas or audit logic. Implement those in your app via the `onRetry` / `onFallback` hooks.

## License

MIT
