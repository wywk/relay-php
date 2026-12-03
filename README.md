# Relay

<p align="center"><img src="./.github/social-preview.png" alt="Relay — framework-agnostic LLM gateway client for PHP" width="640"></p>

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

## Installation

```bash
composer require relay-php/relay
```

Requires PHP 7.4+ (8.1+ recommended). ThinkPHP 6.x / 8.x works out of the box — see the integration section below.

## Quick start

```php
use GuzzleHttp\Client;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

$http = new Client(['timeout' => 30]);

$relay = (new Relay(2, 300))
    ->addProvider(new OpenAICompatibleProvider(
        'deepseek', getenv('DEEPSEEK_API_KEY'), 'https://api.deepseek.com/v1', $http
    ))
    ->addProvider(new OpenAICompatibleProvider(
        'qwen', getenv('DASHSCOPE_API_KEY'), 'https://dashscope.aliyuncs.com/compatible-mode/v1', $http
    ))
    ->addProvider(new AnthropicProvider(
        'claude', getenv('ANTHROPIC_API_KEY'), 'https://api.anthropic.com/v1', $http
    ));

$response = $relay->chat(
    ['deepseek', 'qwen', 'claude'], // priority order, protocols can be mixed
    new ChatRequest('deepseek-chat', [Message::user('Hello')]),
);

echo $response->content;
```

Protocol differences (`x-api-key` auth, top-level system prompt, content blocks, SSE events) are mapped away at the provider layer — the orchestration layer only knows the `Provider` contract.

For production code prefer the array-driven `RelayFactory::fromArray()` (framework-agnostic). The full path from install to production config: [docs/getting-started.md](./docs/getting-started.md)（中文）; every config key: [docs/configuration.md](./docs/configuration.md)（中文）.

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

## Features

- **Framework-agnostic** — HTTP via Guzzle, logging via PSR-3, never touches any framework's service container.
- **Laravel / Symfony bridges** — array-driven config, thin ServiceProvider / Bundle shells; framework packages are `suggest`-only, never forced.
- **One protocol, many models** — any vendor with an OpenAI-compatible `/chat/completions`: OpenAI, DeepSeek, Qwen, Moonshot, Zhipu, local Ollama/vLLM; plus a built-in Anthropic Messages provider (all Claude models).
- **Retry + fallback chain** — pluggable backoff per provider (linear by default, exponential + jitter optional), automatic failover to the next one.
- **Event hooks** — `onRetry` / `onFallback` callbacks for monitoring, alerting or custom logic, without touching the library.
- **Circuit breaker (optional)** — a failing provider is removed automatically after a failure threshold, and probed back after a cooldown, so requests stop waiting on retries against a dead upstream.
- **ThinkPHP compatible** — TP 6.x / 8.x (PHP 7.4+), with a built-in PSR-3 adapter for `think\Log`.
- **Streaming** — SSE parsed into `StreamDelta`s; retry/fallback before the first chunk, no replay once output started.
- **Structured output** — JSON Schema constrains model output; invalid JSON / violations trigger automatic retry and failover.
- **Function calling / tools** — protocol-neutral `Tool` / `ToolCall` DTOs; Relay transports the call intent, your app executes it. OpenAI tools and Anthropic tool use both supported.
- **Typed exceptions** — HTTP/auth/rate-limit/timeout/5xx failures are distinct `ProviderException` subtypes carrying status, request id and `Retry-After`; a 429 retry waits for the server-specified delay.
- **Context window trimming** — `MessageWindow` trims history by count, characters or tokens, keeping system prompts and tool call/result pairs intact.
- **Pluggable retry strategy** — `RetryStrategy` interface with built-in linear and exponential+jitter implementations; 429 `Retry-After` always takes precedence.
- **Request middleware pipeline** — onion-style `Middleware` chain for redaction / header injection / message rewriting, shared by `chat()` and `batch()`; built-in `RedactionMiddleware`.
- **Concurrent `batch()`** — fan out many chat requests via Guzzle promises with per-item retry/fallback/error isolation and an optional concurrency cap.
- **Prompt helpers** — `Prompt::chat()` / `fewShot()` / `template()` and a fluent `Conversation` builder replace hand-written message arrays; they return plain DTOs, never hide them.
- **Retrieval cache (RAG)** — query normalization (full/half-width, case, whitespace, synonyms) + result caching via a `CacheStore` contract; near-duplicate questions never hit the search backend twice. Zero new dependencies.
- **Embeddings** — generic `EmbeddingProvider` + `OpenAICompatibleEmbedder` for any OpenAI-compatible `/embeddings` endpoint (OpenAI / Zhipu / SiliconFlow / DashScope / Ollama); DeepSeek has no embeddings endpoint, so keep generation on DeepSeek and vectorize elsewhere.
- **Structured logging** — `relay.chat.ok` / `relay.chat.retry` events with duration, attempt and token usage, ready for your log pipeline.
- **Token usage** — every response carries `usage`.

## Documentation

All guides are in Chinese; code samples are language-neutral.

- [Getting started](./docs/getting-started.md) — the full path from install to production config, with a troubleshooting table
- [Framework integration](./docs/framework-integration.md) — end-to-end wiring for Laravel / Hyperf / ThinkPHP / Symfony / plain PHP
- [Configuration reference](./docs/configuration.md) — every config key of `RelayFactory` / `config/relay.php`
- [Function calling](./docs/function-calling.md) — complete tool-call loops
- [Error handling](./docs/error-handling.md) — typed exception hierarchy and 429 Retry-After
- [Context window trimming](./docs/context-window.md) — trim history by count / chars / tokens
- [Retry strategy](./docs/retry-strategy.md) — linear / exponential+jitter / custom
- [Middleware pipeline & batch](./docs/middleware-and-batch.md) — redaction, injection, concurrent `batch()`
- [Prompt helpers](./docs/prompt-helpers.md) — `Prompt` statics and the `Conversation` builder
- [Retrieval cache](./docs/retrieval-cache.md) — query normalization + result caching for RAG
- [Cache integrations](./docs/cache-integrations.md) — one `store` entry for Redis / Laravel / Hyperf / ThinkPHP / Symfony / plain PHP
- [Embeddings](./docs/embeddings.md) — generic embedding provider for semantic cache / vector retrieval
- [Runnable examples](./examples/) — 13 scripts covering every major feature

## Circuit breaker

Disabled by default. Pass `failureThreshold` to enable; a tripped provider is skipped entirely (no network call), then allowed one probe request after a cooldown (default 30 s):

```php
// maxRetries, retryDelayMs, logger, failureThreshold, resetTimeoutMs
// trip after 3 consecutive failures, probe after 60 s
$relay = new Relay(2, 300, $psr3Logger, 3, 60000);
```

State machine: `closed → open (cooling) → half-open (probe) → closed / open again`. Log events: `relay.circuit.open` (breaker tripped), `relay.circuit.skip` (provider skipped). When every provider in the chain is broken, it throws `All providers in the chain are currently circuit-broken.` without any network request. Note: an open breaker (including a failed probe re-opening it) immediately stops the current provider's remaining retries.

## Event hooks

`onRetry` / `onFallback` cover `chat()` / `chatJson()` / `stream()` (streaming hooks fire only before the first chunk). Register multiple listeners, chainable:

```php
$relay = new Relay(2, 300)
    ->onRetry(function (string $provider, int $attempt, Throwable $error, int $delayMs): void {
        // fired before every retry; $delayMs is the upcoming wait in ms
        error_log("retrying {$provider} attempt #{$attempt}: {$error->getMessage()}");
    })
    ->onFallback(function (string $from, ?string $to, ?Throwable $error): void {
        // fell through from $from to $to; $to is null when the chain is exhausted
        if ($to === null) {
            error_log("chain exhausted at {$from}");
        }
    });
```

Exceptions thrown by listeners are swallowed and logged as `relay.hook.error` — they never break the request flow. Hooks are for side-channel logic (monitoring, alerting, bookkeeping); put strict pre-request validation in your own code instead.

## Structured output (JSON Schema)

`chatJson()` constrains model output with a JSON Schema: the request carries `response_format: json_schema` (supported by OpenAI, DeepSeek, Qwen, vLLM and more), and the response is validated client-side (type / required / properties / enum / items, recursive). Invalid JSON or violations are treated like network errors — automatic retry, automatic failover:

```php
use Relay\DTO\JsonSchema;

$schema = [
    'type' => 'object',
    'properties' => [
        'name' => ['type' => 'string'],
        'age'  => ['type' => 'integer'],
        'role' => ['type' => 'string', 'enum' => ['admin', 'member']],
    ],
    'required' => ['name', 'age'],
];

// returns the validated array; a model that keeps emitting bad JSON throws RelayException
$data = $relay->chatJson(['deepseek', 'qwen'], $request, $schema);
echo $data['name'];

// to reuse one ChatRequest, attach the schema to it directly:
$request = new ChatRequest('deepseek-chat', [Message::user('...')], null, null, null,
    new JsonSchema('user_profile', $schema));
```

Schema-violation retries emit a `relay.chat_json.retry` log event with `schema_violation: true` — handy for monitoring model quality.

## Function calling / tools

> Full guide with runnable examples, multi-round loops, streaming and cross-protocol fallback: [docs/function-calling.md](./docs/function-calling.md)（中文）

Define tools with a JSON Schema, pass them on the request, and the model returns `ToolCall` intents — the same DTO shape for OpenAI-compatible vendors and Anthropic:

```php
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;

$tool = new Tool('get_weather', 'Get the current weather', [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string']],
    'required' => ['city'],
]);

$response = $relay->chat(
    ['deepseek', 'anthropic'],                    // cross-protocol chain works
    new ChatRequest('deepseek-chat', [Message::user('Weather in Beijing?')],
        null, null, null, null,
        [$tool],                                  // tools
        'auto'                                    // tool_choice: auto / none / required
    ),
);

if ($response->toolCalls !== []) {                // finishReason === "tool_calls"
    $messages[] = Message::assistantWithToolCalls($response->toolCalls);
    foreach ($response->toolCalls as $call) {
        $args = $call->argumentsArray();          // ['city' => 'Beijing']

        $result = /* your implementation */ 'Sunny, 28 C';

        $messages[] = Message::toolResult($call->id, $result);
    }
    $response = $relay->chat($chain, new ChatRequest('deepseek-chat', $messages, null, null, null, null, [$tool]));
}
```

Relay never executes tools — execution and result feedback stay in your code. Streaming carries raw fragments on `StreamDelta::$toolCallDeltas`; assemble them with `ToolCall::accumulate($fragments)`. See `examples/tools.php` for the full loop.

## Error handling

Provider failures are reported as a typed exception hierarchy — catch the whole family with `ProviderException`, or a specific subtype:

| Exception | When |
| --- | --- |
| `AuthenticationException` | HTTP 401 / 403 — invalid credentials |
| `RateLimitException` | HTTP 429 — carries `retryAfterMs` and `requestId` |
| `InvalidRequestException` | other 4xx — malformed / unsupported request |
| `TimeoutException` | transport timeout, HTTP 408 / 504 |
| `ServerException` | other 5xx — provider-side failure |

```php
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;

try {
    $response = $relay->chat($chain, $request);
} catch (RateLimitException $e) {
    error_log('rate limited, retry after '.$e->retryAfterMs.'ms, request '.$e->requestId);
} catch (ProviderException $e) {
    // any provider failure; $e->statusCode and $e->requestId available
    error_log(get_class($e).': '.$e->getMessage());
}
```

All subtypes extend `ProviderException`, so existing `catch (ProviderException $e)` blocks keep working. Retry/fallback behaviour is unchanged: every failure retries then falls through. On a 429 with a `Retry-After` header, the wait before the next attempt uses the server's value (delta-seconds or HTTP-date) instead of the configured fixed delay — visible on the `onRetry` hook as `$delayMs`. See [docs/error-handling.md](./docs/error-handling.md)（中文）.

## Context window trimming

`MessageWindow` trims a message list to fit a model's context window. Every `system` message is always kept; an assistant message with tool calls is grouped with its tool results so a pair is never split:

```php
use Relay\Context\MessageWindow;

// Keep system messages + the 8 most recent units
$trimmed = MessageWindow::keepLast($request->messages, 8);

// Or fit a budget: characters, or approximate tokens (CJK ≈ 1 token/char, ASCII ≈ 1/4)
$trimmed = MessageWindow::fitChars($request->messages, 12000);
$trimmed = MessageWindow::fitTokens($request->messages, 4000);

$request = $request->withMessages($trimmed);
```

Trimming is a pure, immutable helper — Relay never silently drops history for you; you decide the policy. See [docs/context-window.md](./docs/context-window.md)（中文）.

## Retry strategy

Retry backoff is pluggable via the `RetryStrategy` interface. The default is a fixed delay (unchanged from previous versions); opt into exponential backoff with jitter to spread retries from many instances over time:

```php
use Relay\Relay;
use Relay\Retry\ExponentialRetryStrategy;

// base 300ms, ×2 per attempt, capped at 30s, ±20% jitter
$strategy = new ExponentialRetryStrategy(300, 2.0, 30000, 0.2);
$relay = new Relay(2, 300, null, 0, 30000, $strategy);
```

Via array config (works in Laravel / Symfony too):

```php
$relay = RelayFactory::fromArray([
    'providers' => [/* ... */],
    'retry_strategy' => [
        'type' => 'exponential',
        'base_delay_ms' => 300,
        'multiplier' => 2.0,
        'max_delay_ms' => 30000,
        'jitter_ratio' => 0.2,
    ],
]);
```

A 429 with `Retry-After` always overrides the strategy. Implement `RetryStrategy` for custom logic. See [docs/retry-strategy.md](./docs/retry-strategy.md)（中文）.

## Middleware pipeline & batch

Register request-level middlewares for redaction, header injection or message rewriting. They run on every call (`chat` / `stream` / `chatJson` / `batch`), outermost first, and are shared by sync and async paths:

```php
use Relay\Middleware\RedactionMiddleware;

$relay->addMiddleware(new RedactionMiddleware(RedactionMiddleware::commonRules()));
```

Fan out requests concurrently — each item keeps its own retry/fallback/error handling and results are keyed like the input:

```php
use Relay\DTO\BatchResult;

$results = $relay->batch(['deepseek', 'qwen'], [
    'a' => new ChatRequest('deepseek-chat', [Message::user('Q1')]),
    'b' => new ChatRequest('deepseek-chat', [Message::user('Q2')]),
], 4); // concurrency cap

foreach ($results as $key => $result) {
    echo $result->ok ? $result->response->content : $result->error->getMessage();
}
```

One failed item never aborts the batch. Built-in providers use Guzzle `requestAsync()` for real concurrency; custom providers work too (sequentially unless they implement `AsyncProvider::chatAsync()`). Note: async retries do not sleep — see [docs/middleware-and-batch.md](./docs/middleware-and-batch.md)（中文）.

## Prompt helpers

Stop hand-writing message arrays. `Prompt` and `Conversation` return plain DTOs — Relay never hides them from you.

```php
use Relay\Conversation;
use Relay\Prompt;

// One-shot: optional system + one user turn, straight into a ChatRequest.
$request = Prompt::chat('deepseek-chat', '用一句话介绍 Relay', null, 0.7);

// Few-shot: example pairs become alternating user/assistant messages.
$messages = Prompt::fewShot('Translate "cat"', [['dog', '狗'], ['bird', '鸟']], '你是翻译器');

// Template interpolation — {{name}} / {{ name }}, missing variables throw.
$prompt = Prompt::template('总结发给 {{name}} 的邮件', ['name' => $name]);

// Fluent multi-turn builder.
$request = Conversation::create('你是一名翻译助手')
    ->user('hello')
    ->assistant('你好')
    ->user('goodbye')
    ->request('deepseek-chat', 0.3, 1024);
```

`Prompt::template()` throws on missing variables instead of silently sending a half-filled prompt. The `Conversation` builder also accepts pre-built messages via `fromMessages()` / `append()` — handy for tool call loops. See [docs/prompt-helpers.md](./docs/prompt-helpers.md)（中文）.

## Retrieval cache (RAG)

RAG retrieval is often slower and costlier than the LLM call itself, and users ask the same question in many spellings. `CachedRetriever` normalizes queries and caches retrieval results, so near-duplicate questions hit the search backend once:

```php
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\QueryNormalizer;

$cached = new CachedRetriever(
    new ClosureRetriever(fn (string $query, array $options): array => $kb->search($query, $options)),
    new QueryNormalizer(['synonyms' => ['怎么退货' => '退货']]),
    new ArrayCache(),                       // or any CacheStore (Redis, ...)
    ['index' => 'faq', 'ttl' => 300]
);

$results = $cached->retrieve('怎么退货？', ['top_k' => 5]);   // upstream
$results = $cached->retrieve('如何退货',  ['top_k' => 5]);   // cache hit

$cached->invalidate('faq');              // drop entries after a KB update
$stats = $cached->getStats();            // hits / misses / writes / hit_rate
```

Normalization (width / case / whitespace folding / optional synonyms and punctuation stripping) applies only to the cache key — your Retriever always receives the raw query. Options such as `filters` / `top_k` are hashed into the key, so different search parameters never share an entry. Empty results are not cached by default (negative-cache protection).

Storage: the built-in `ArrayCache` is per-process; for cross-request caching use the built-in `RedisCacheStore` (ext-redis or Predis), or the framework adapters — `LaravelCacheStore` (auto-wired by the Laravel bridge: set `'store' => 'redis'` in config and resolve `app('relay.retrieval_cache')`), `HyperfCacheStore::fromContainer()` (Hyperf 2.2/3.x, Swoole resident), `ThinkCacheStore` (TP 6/8), and `SimpleCacheStore` (any PSR-16-shaped backend, e.g. Symfony's `Psr16Cache`). No third-party package required. See [docs/retrieval-cache.md](./docs/retrieval-cache.md)（中文）.

## Laravel / Symfony bridges

The core is the framework-agnostic `RelayFactory` — it builds a Relay from a plain array config (validates providers, wires retries / breaker / hooks). Both framework bridges are thin shells over it, with identical config keys (see the `config/relay.php` template).

### Laravel (7.x–11.x, auto-discovered)

The ServiceProvider registers itself via composer `extra.laravel.providers`. Publish the config and use:

```bash
php artisan vendor:publish --tag=relay-config
```

```php
// fill providers / chain / breaker settings in config/relay.php
$relay = app('relay');                       // or app(Relay\Relay::class)
$response = $relay->chat(Relay\RelayFactory::defaultChain(config('relay')), $request);

// or via the facade
Relay\Integrations\Laravel\RelayFacade::chat($chain, $request);
```

Requires `illuminate/support` (composer suggest — you already have it if Laravel is installed).

### Symfony (5.4 / 6 / 7)

Register the bundle in `config/bundles.php`, configure in `config/packages/relay.yaml`:

```yaml
relay:
    providers:
        - { name: deepseek, api_key: '%env(DEEPSEEK_API_KEY)%', base_uri: 'https://api.deepseek.com/v1' }
        - { name: qwen, api_key: '%env(DASHSCOPE_API_KEY)%', base_uri: 'https://dashscope.aliyuncs.com/compatible-mode/v1' }
    chain: [deepseek, qwen]
    failure_threshold: 3
```

The container exposes `Relay\Relay` (alias `relay`). Event hooks and a PSR-3 logger are runtime objects — wire them with a compiler pass or decorator. Requires `symfony/http-kernel` + `symfony/dependency-injection` (+ `symfony/config` for config validation).

### Plain PHP / other frameworks

Use the factory directly:

```php
$relay = Relay\RelayFactory::fromArray([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => $key, 'base_uri' => 'https://api.deepseek.com/v1'],
        ['name' => 'claude', 'type' => 'anthropic', 'api_key' => $key2, 'base_uri' => 'https://api.anthropic.com/v1'],
    ],
    'failure_threshold' => 3,
]);
$relay->chat(Relay\RelayFactory::defaultChain($config), $request);
```

## ThinkPHP integration (6.x / 8.x)

Relay is framework-agnostic — composer install it into a TP project and use it. TP's official release lines are 5.0 / 5.1 / 6.0 / 8.0 (there is no 7.0); both current lines are verified:

- **TP 8.x** (PHP 8.0+): works out of the box
- **TP 6.x** (PHP 7.4+): works out of the box

Relay logs via PSR-3, while TP ships its own `think\Log`. The built-in adapter pipes Relay's structured logs (`relay.chat.ok` / `relay.chat.retry`) straight into TP's log system:

```php
use Relay\Integrations\ThinkPHP\ThinkLogAdapter;
use Relay\Relay;
use think\facade\Log;

// in a controller or service class:
$relay = (new Relay(2, 300, new ThinkLogAdapter(Log::instance())))
    ->addProvider($deepseek)
    ->addProvider($qwen);
```

The adapter never statically references `think\*` classes (it duck-types the `record()` API, whose signature is identical in TP6 and TP8), so it won't error even in projects without the framework. You can also resolve the logger with `app('log')`. TP log levels match PSR-3 (debug/info/warning/error/critical/alert/emergency) — no extra configuration.

## Development

```bash
composer install
composer test
```

Runnable examples live in [`examples/`](./examples) — most need an API key in
the environment; `context-trimming.php` is fully offline:

| Example | Shows |
| --- | --- |
| `basic.php` | Minimal chat with retry + fallback chain |
| `streaming.php` | SSE streaming deltas |
| `tools.php` | Function calling loop |
| `retry-fallback.php` | Exponential backoff + jitter, event hooks, typed exception handling |
| `circuit-breaker.php` | Automatic provider skip after repeated failures |
| `structured-output.php` | JSON Schema constrained output via `chatJson()` |
| `context-trimming.php` | Offline: trimming history by count / chars / tokens |
| `middleware.php` | Redaction + closure middlewares |
| `batch.php` | Concurrent requests with per-item error isolation |
| `prompt-helpers.php` | `Prompt::chat/fewShot/template` + `Conversation` builder |
| `retrieval-cache.php` | retrieval cache + query normalization (fully offline) |
| `embeddings.php` | generic embedding provider + cosine similarity (fully offline) |
| `anthropic.php` | Anthropic provider with cross-protocol fallback |

## API stability (v1.0)

As of v1.0.0 the public API is stable, following SemVer:

- `Relay` (chat / stream / chatJson / addProvider / onRetry / onFallback), `RelayFactory`, the `Provider` contract, all DTOs (Message / ChatRequest / ChatResponse / Usage / StreamDelta / JsonSchema), `StructuredOutput`, `CircuitBreaker`, both providers, and the ThinkPHP log bridge and Laravel / Symfony bridges — signatures will not change in breaking ways.
- Breaking changes only in 2.0; new features ship as optional parameters or new classes.
- Scope boundary: this library does request orchestration only (retries, fallback, circuit breaking, streaming, structured output, protocol adaptation) — no billing, quotas or audit logic. Implement those in your app via the `onRetry` / `onFallback` hooks.

## License

MIT
