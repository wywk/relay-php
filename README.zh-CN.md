# Relay

<p align="center"><img src="./.github/social-preview.png" alt="Relay — PHP 框架无关 LLM 网关客户端" width="640"></p>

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

## 安装

```bash
composer require relay-php/relay
```

要求 PHP 7.4+（推荐 8.1+）。ThinkPHP 6.x / 8.x 开箱即用，见下方集成说明。

## 快速开始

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
    ['deepseek', 'qwen', 'claude'], // 按优先级降级，跨协议混排
    new ChatRequest('deepseek-chat', [Message::user('你好')]),
);

echo $response->content;
```

协议差异（`x-api-key` 认证、顶层 system、content blocks、SSE 事件）由 provider 层映射掉，编排层只认 `Provider` 接口。

推荐生产代码用配置化构建（`RelayFactory::fromArray()`，纯数组配置、框架无关），完整路径见 [docs/getting-started.md](./docs/getting-started.md)，全部配置键见 [docs/configuration.md](./docs/configuration.md)。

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

## 特性

- **框架无关** — HTTP 层基于 Guzzle，日志遵循 PSR-3，不碰任何框架的服务容器。
- **Laravel / Symfony 桥接** — 数组配置驱动，ServiceProvider / Bundle 薄壳注册，框架类依赖走 suggest 不强制安装。
- **一家协议，多家模型** — 凡是兼容 OpenAI `/chat/completions` 的厂商都能接：OpenAI、DeepSeek、通义、Moonshot、智谱、本地 Ollama/vLLM；也内置 Anthropic Messages 协议（Claude 全系）。
- **重试 + 降级链** — 每个 provider 失败后按可插拔策略退避重试（默认固定延迟，可选指数退避 + jitter），仍失败则自动切下一个。
- **事件钩子** — `onRetry` / `onFallback` 回调，挂钩子做监控、告警或自定义熔断逻辑，不侵入库本身。
- **熔断器（可选）** — 连续失败达到阈值后自动摘除故障 provider，冷却期后试探恢复，避免每次请求都白等重试耗尽。
- **ThinkPHP 兼容** — 支持 TP 6.x / 8.x（PHP 7.4+），内置 think\Log 的 PSR-3 桥接适配器。
- **流式输出** — SSE 解析产出 `StreamDelta`，首个块前支持重试/降级，开始输出后不重放。
- **结构化输出** — JSON Schema 约束模型输出，坏 JSON / 校验失败自动重试降级。
- **Function calling / tools** — 协议中立的 `Tool` / `ToolCall` DTO；Relay 只传输调用意图，执行权在你的应用。OpenAI tools 和 Anthropic tool use 双协议支持。
- **细分异常体系** — HTTP / 鉴权 / 限流 / 超时 / 5xx 各有独立的 `ProviderException` 子类，携带状态码、request id 与 `Retry-After`；429 重试会按服务端指定时间等待。
- **上下文窗口裁剪** — `MessageWindow` 按条数 / 字符 / token 裁剪历史，保留 system 提示与工具调用/结果配对不被拆散。
- **可插拔重试策略** — `RetryStrategy` 接口，内置固定延迟与指数退避 + jitter 两种实现；429 的 `Retry-After` 永远优先。
- **请求中间件管道** — onion 式 `Middleware` 链，做脱敏 / 注入 header / 改写消息，`chat()` 与 `batch()` 共用；内置 `RedactionMiddleware`。
- **并发 `batch()`** — 用 Guzzle promise 并发发多个请求，每路独立重试/降级/错误隔离，可选并发上限。
- **Prompt 构造助手** — `Prompt::chat()` / `fewShot()` / `template()` 和链式 `Conversation` builder，替代手写 message 数组；只产出普通 DTO，不隐藏它们。
- **检索缓存（RAG）** — 查询归一化（全角半角 / 大小写 / 空白 / 同义词）+ 结果缓存，基于自研 `CacheStore` 契约；近似重复提问不再重复打检索后端，零新增依赖。
- **Embeddings（向量化）** — 通用 `EmbeddingProvider` + `OpenAICompatibleEmbedder`，接入任意兼容 OpenAI `/embeddings` 的端点（OpenAI / 智谱 / 硅基流动 / 百炼 / Ollama）；DeepSeek 没有 embeddings 接口，生成继续走 DeepSeek，向量化换别家即可。
- **结构化日志** — 每次调用输出 `relay.chat.ok` / `relay.chat.retry`，含耗时、attempt、token 用量，直接对接你的日志系统。
- **Token 统计** — 响应里带 `usage`，方便做成本控制。

## 文档

- [快速上手指南](./docs/getting-started.md) — 从安装到生产配置的完整路径，含常见问题排查表
- [各框架接入指南](./docs/framework-integration.md) — Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP 端到端接入
- [配置参考](./docs/configuration.md) — `RelayFactory` / `config/relay.php` 全部配置键
- [Function calling](./docs/function-calling.md) — 工具调用完整闭环与多轮循环
- [异常处理](./docs/error-handling.md) — 细分异常体系与 429 Retry-After
- [上下文窗口裁剪](./docs/context-window.md) — `MessageWindow` 按条数 / 字符 / token 裁剪
- [重试策略](./docs/retry-strategy.md) — linear / exponential+jitter / 自定义
- [中间件管道与批量并发](./docs/middleware-and-batch.md) — 脱敏、注入、`batch()` 并发
- [Prompt 构造助手](./docs/prompt-helpers.md) — `Prompt` 静态助手与 `Conversation` builder
- [检索缓存](./docs/retrieval-cache.md) — RAG 场景的查询归一化与结果缓存
- [缓存接入统一指南](./docs/cache-integrations.md) — 一个 `store` 配置接入 Redis / Laravel / Hyperf / ThinkPHP / Symfony / 原生 PHP
- [Embeddings（向量化）](./docs/embeddings.md) — 语义缓存 / 向量检索的通用向量化 provider
- [可运行示例](./examples/) — 13 个覆盖全部主要功能的示例脚本

## 熔断器

默认关闭。构造时传 `failureThreshold`（连续失败阈值）开启；provider 被熔断后直接跳过，不发请求，冷却期（默认 30 秒）后放一次试探请求，成功即恢复：

```php
// maxRetries, retryDelayMs, logger, failureThreshold, resetTimeoutMs
// 连续失败 3 次熔断，60 秒后试探恢复
$relay = new Relay(2, 300, $psr3Logger, 3, 60000);
```

状态流转：`closed → open（冷却中）→ half-open（试探）→ closed / 重新 open`。对应日志事件：`relay.circuit.open`（熔断打开）、`relay.circuit.skip`（跳过被熔断的 provider）。整条降级链全被熔断时抛 `All providers in the chain are currently circuit-broken.`，不会发起任何网络请求。注意：熔断打开（含试探失败重新打开）会立即终止当前 provider 的剩余重试。

## 事件钩子

`onRetry` / `onFallback` 覆盖 `chat()` / `chatJson()` / `stream()` 三个入口（流式只在首块前触发），可以注册多个监听器、链式调用：

```php
$relay = new Relay(2, 300)
    ->onRetry(function (string $provider, int $attempt, Throwable $error, int $delayMs): void {
        // 每次重试前触发；$delayMs 是即将等待的毫秒数
        error_log("retrying {$provider} attempt #{$attempt}: {$error->getMessage()}");
    })
    ->onFallback(function (string $from, ?string $to, ?Throwable $error): void {
        // 从 $from 降级切到 $to；链条耗尽时 $to 为 null
        if ($to === null) {
            error_log("chain exhausted at {$from}");
        }
    });
```

监听器抛出的异常会被吞掉并记为 `relay.hook.error` 日志，**不会打断请求流程**——钩子适合做旁路逻辑（监控、告警、记账），业务上强依赖的校验请放在请求前。

## 结构化输出（JSON Schema）

`chatJson()` 用 JSON Schema 约束模型输出：请求自动带上 `response_format: json_schema`（OpenAI、DeepSeek、通义、vLLM 等均支持），响应做客户端校验（type / required / properties / enum / items，递归）。校验失败或非法 JSON 与网络错误同等对待——自动重试、自动切下一个 provider：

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

// 返回校验通过的数组；模型连续吐坏 JSON 会抛 RelayException
$data = $relay->chatJson(['deepseek', 'qwen'], $request, $schema);
echo $data['name'];

// 想复用同一个 ChatRequest，也可以把 schema 直接挂在请求上：
$request = new ChatRequest('deepseek-chat', [Message::user('...')], null, null, null,
    new JsonSchema('user_profile', $schema));
```

校验失败的重试会在日志里输出 `relay.chat_json.retry` 事件，带 `schema_violation: true`，方便监控模型质量。

## Function calling / tools

> 完整指南（可运行示例、多轮循环、流式、跨协议降级）：[docs/function-calling.md](./docs/function-calling.md)

用 JSON Schema 定义工具，随请求传入，模型返回 `ToolCall` 调用意图——OpenAI 兼容厂商和 Anthropic 都是同一套 DTO：

```php
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;

$tool = new Tool('get_weather', '查询当前天气', [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string']],
    'required' => ['city'],
]);

$response = $relay->chat(
    ['deepseek', 'anthropic'],                    // 跨协议降级链照常工作
    new ChatRequest('deepseek-chat', [Message::user('北京天气怎么样？')],
        null, null, null, null,
        [$tool],                                  // tools
        'auto'                                    // tool_choice: auto / none / required
    ),
);

if ($response->toolCalls !== []) {                // finishReason === "tool_calls"
    $messages[] = Message::assistantWithToolCalls($response->toolCalls);
    foreach ($response->toolCalls as $call) {
        $args = $call->argumentsArray();          // ['city' => '北京']

        $result = /* 你的工具实现 */ '晴，28 度';

        $messages[] = Message::toolResult($call->id, $result);
    }
    $response = $relay->chat($chain, new ChatRequest('deepseek-chat', $messages, null, null, null, null, [$tool]));
}
```

Relay 不执行工具——执行和结果回传都在你的代码里。流式场景下 `StreamDelta::$toolCallDeltas` 携带原始片段，用 `ToolCall::accumulate($fragments)` 拼装成完整的 `ToolCall`。完整闭环见 `examples/tools.php`。

## 异常处理

Provider 的失败按类型抛出细分异常——可以用 `ProviderException` 一把梭捕获全部，也可以捕获具体子类：

| 异常 | 触发场景 |
| --- | --- |
| `AuthenticationException` | HTTP 401 / 403——凭证无效 |
| `RateLimitException` | HTTP 429——携带 `retryAfterMs` 与 `requestId` |
| `InvalidRequestException` | 其他 4xx——请求格式错误 / 不被支持 |
| `TimeoutException` | 传输层超时，HTTP 408 / 504 |
| `ServerException` | 其他 5xx——Provider 侧故障 |

```php
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;

try {
    $response = $relay->chat($chain, $request);
} catch (RateLimitException $e) {
    error_log('被限流，' . $e->retryAfterMs . 'ms 后重试，request ' . $e->requestId);
} catch (ProviderException $e) {
    // 任意 provider 失败；可取 $e->statusCode 与 $e->requestId
    error_log(get_class($e) . ': ' . $e->getMessage());
}
```

所有子类都继承 `ProviderException`，已有的 `catch (ProviderException $e)` 代码无需改动。重试 / 降级行为不变：失败后先重试再切下一个 provider。遇到带 `Retry-After` 头的 429 时，下一次重试前的等待时间改用服务端指定值（支持秒数与 HTTP 日期），而非配置的固定延迟——在 `onRetry` 钩子里体现为 `$delayMs`。详见 [docs/error-handling.md](./docs/error-handling.md)。

## 上下文窗口裁剪

`MessageWindow` 裁剪消息列表以适配模型上下文窗口。所有 `system` 消息永远保留；带工具调用的 assistant 消息会与其工具结果合并成一组，绝不被拆散：

```php
use Relay\Context\MessageWindow;

// 保留 system 消息 + 最近 8 组
$trimmed = MessageWindow::keepLast($request->messages, 8);

// 或按预算裁剪：字符数，或近似 token（中日韩 ≈ 1 token/字，ASCII ≈ 1/4）
$trimmed = MessageWindow::fitChars($request->messages, 12000);
$trimmed = MessageWindow::fitTokens($request->messages, 4000);

$request = $request->withMessages($trimmed);
```

裁剪是纯函数式、不可变的辅助方法——Relay 绝不擅自丢弃你的历史，裁剪策略由你决定。详见 [docs/context-window.md](./docs/context-window.md)。

## 重试策略

重试退避通过 `RetryStrategy` 接口插拔。默认是固定延迟（与旧版完全一致）；想让多实例的重试时间散开、避免同时打爆刚恢复的上游，可换成指数退避 + jitter：

```php
use Relay\Relay;
use Relay\Retry\ExponentialRetryStrategy;

// base 300ms，每次 ×2，上限 30s，±20% 抖动
$strategy = new ExponentialRetryStrategy(300, 2.0, 30000, 0.2);
$relay = new Relay(2, 300, null, 0, 30000, $strategy);
```

数组配置（Laravel / Symfony 同样适用）：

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

遇到带 `Retry-After` 的 429 时，服务端指定时间永远覆盖策略。自定义逻辑实现 `RetryStrategy` 接口即可。详见 [docs/retry-strategy.md](./docs/retry-strategy.md)。

## 中间件管道与批量并发

注册请求级中间件做脱敏、注入 header 或改写消息，每次调用（`chat` / `stream` / `chatJson` / `batch`）都会经过，先注册的在最外层，同步与异步路径共用：

```php
use Relay\Middleware\RedactionMiddleware;

$relay->addMiddleware(new RedactionMiddleware(RedactionMiddleware::commonRules()));
```

并发发起多个请求——每路独立重试/降级/错误隔离，结果 key 与输入一致：

```php
use Relay\DTO\BatchResult;

$results = $relay->batch(['deepseek', 'qwen'], [
    'a' => new ChatRequest('deepseek-chat', [Message::user('问题一')]),
    'b' => new ChatRequest('deepseek-chat', [Message::user('问题二')]),
], 4); // 并发上限

foreach ($results as $key => $result) {
    echo $result->ok ? $result->response->content : $result->error->getMessage();
}
```

单路失败不会中断整批。内置 provider 用 Guzzle `requestAsync()` 真并发；自定义 provider 也能用（除非实现 `AsyncProvider::chatAsync()`，否则顺序执行）。注意：异步路径的重试不 sleep，详见 [docs/middleware-and-batch.md](./docs/middleware-and-batch.md)。

## Prompt 构造助手

不再手写 message 数组。`Prompt` 和 `Conversation` 只返回普通 DTO——Relay 不会对你隐藏它们。

```php
use Relay\Conversation;
use Relay\Prompt;

// 单轮：可选 system + 一次 user 提问，直接包成 ChatRequest。
$request = Prompt::chat('deepseek-chat', '用一句话介绍 Relay', null, 0.7);

// Few-shot：示例对转成交替的 user/assistant 消息。
$messages = Prompt::fewShot('Translate "cat"', [['dog', '狗'], ['bird', '鸟']], '你是翻译器');

// 占位符插值——{{name}} / {{ name }}，变量缺失直接抛异常。
$prompt = Prompt::template('总结发给 {{name}} 的邮件', ['name' => $name]);

// 链式多轮 builder。
$request = Conversation::create('你是一名翻译助手')
    ->user('hello')
    ->assistant('你好')
    ->user('goodbye')
    ->request('deepseek-chat', 0.3, 1024);
```

`Prompt::template()` 遇到缺失变量会抛异常，而不是静默发送半填的 prompt。`Conversation` builder 也能通过 `fromMessages()` / `append()` 接收预构建消息——工具调用循环的典型组合。详见 [docs/prompt-helpers.md](./docs/prompt-helpers.md)。

## 检索缓存（RAG）

RAG 检索往往比 LLM 调用本身更贵更慢，而用户的问法高度重复。`CachedRetriever` 先归一化查询、再缓存检索结果，近似重复的提问只打一次上游：

```php
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\QueryNormalizer;

$cached = new CachedRetriever(
    new ClosureRetriever(fn (string $query, array $options): array => $kb->search($query, $options)),
    new QueryNormalizer(['synonyms' => ['怎么退货' => '退货']]),
    new ArrayCache(),                        // 或任何 CacheStore 实现（Redis 等）
    ['index' => 'faq', 'ttl' => 300]
);

$results = $cached->retrieve('怎么退货？', ['top_k' => 5]);   // 未命中 -> 上游
$results = $cached->retrieve('如何退货',  ['top_k' => 5]);   // 命中缓存

$cached->invalidate('faq');              // 知识库更新后主动失效
$stats = $cached->getStats();            // hits / misses / writes / hit_rate
```

归一化（全角半角、大小写、空白折叠、可选同义词与标点剔除）只作用于缓存键——你的
Retriever 拿到的永远是原始 query；`filters` / `top_k` 等参数参与键，不同参数不串缓存。
空结果默认不缓存（防负面缓存）。

存储后端：内置 `ArrayCache` 是进程内存（适合 CLI / 常驻进程）；跨请求用内置的
`RedisCacheStore`（ext-redis / Predis 直连），或框架适配器——Laravel 桥接自动装配
（配置里写 `'store' => 'redis'`，`app('relay.retrieval_cache')` 直接用）、
`HyperfCacheStore::fromContainer()`（Hyperf 2.2/3.x，Swoole 常驻）、
`ThinkCacheStore`（TP 6/8）、`SimpleCacheStore`（任意 PSR-16 后端，Symfony 用）。
零第三方依赖。详见 [docs/retrieval-cache.md](./docs/retrieval-cache.md)。

## Laravel / Symfony 桥接

核心是框架无关的 `RelayFactory`——从纯数组配置构建 Relay（校验 providers、装配重试/熔断/钩子），两个框架的桥接只是它的薄壳，配置项完全一致（见 `config/relay.php` 模板）。

### Laravel（7.x–11.x 自动发现）

composer 安装后 ServiceProvider 自动注册（`extra.laravel.providers`）。发布配置并使用：

```bash
php artisan vendor:publish --tag=relay-config
```

```php
// config/relay.php 里填 providers / chain / 熔断参数
$relay = app('relay');                       // 或 app(Relay\Relay::class)
$response = $relay->chat(Relay\RelayFactory::defaultChain(config('relay')), $request);

// 或 facade 方式
Relay\Integrations\Laravel\RelayFacade::chat($chain, $request);
```

需要 `illuminate/support`（composer suggest，装了 Laravel 就有）。

### Symfony（5.4 / 6 / 7）

`config/bundles.php` 注册 bundle，`config/packages/relay.yaml` 写配置：

```yaml
relay:
    providers:
        - { name: deepseek, api_key: '%env(DEEPSEEK_API_KEY)%', base_uri: 'https://api.deepseek.com/v1' }
        - { name: qwen, api_key: '%env(DASHSCOPE_API_KEY)%', base_uri: 'https://dashscope.aliyuncs.com/compatible-mode/v1' }
    chain: [deepseek, qwen]
    failure_threshold: 3
```

容器内即为 `Relay\Relay`（别名 `relay`）。事件钩子和 PSR-3 logger 是运行时对象，用 compiler pass 或 decorator 配置。需要 `symfony/http-kernel` + `symfony/dependency-injection`（+ `symfony/config` 做配置校验）。

### 纯 PHP / 其他框架

直接用工厂：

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

## ThinkPHP 集成（6.x / 8.x）

Relay 框架无关，composer 装进 TP 项目即可使用。TP 官方版本线为 5.0 / 5.1 / 6.0 / 8.0（没有 7.0），本库对两条线均已验证：

- **TP 8.x**（PHP 8.0+）：直接使用
- **TP 6.x**（PHP 7.4+）：直接使用

Relay 的日志走 PSR-3，TP 的日志系统是自己的 `think\Log`。内置适配器把 Relay 的结构化日志（`relay.chat.ok` / `relay.chat.retry`）直接写进 TP 日志：

```php
use Relay\Integrations\ThinkPHP\ThinkLogAdapter;
use Relay\Relay;
use think\facade\Log;

// 控制器或服务层中：
$relay = (new Relay(2, 300, new ThinkLogAdapter(Log::instance())))
    ->addProvider($deepseek)
    ->addProvider($qwen);
```

适配器不静态引用任何 `think\*` 类（按 `record()` API duck-typing，TP6 与 TP8 签名一致），所以即使你的项目里没有装 think 框架也不会报错。也可以用 `app('log')` 从容器取日志服务。TP 日志级别与 PSR-3 一致（debug/info/warning/error/critical/alert/emergency），无需额外配置。

## 开发

```bash
composer install
composer test
```

可运行示例在 [`examples/`](./examples) 目录——大多数需要环境变量里配置 API key；`context-trimming.php` 完全离线可直接运行：

| 示例 | 演示内容 |
| --- | --- |
| `basic.php` | 最小化 chat + 重试/降级链 |
| `streaming.php` | SSE 流式增量 |
| `tools.php` | Function calling 完整闭环 |
| `retry-fallback.php` | 指数退避 + jitter、事件钩子、细分异常捕获 |
| `circuit-breaker.php` | 连续失败后自动熔断跳过 provider |
| `structured-output.php` | `chatJson()` 的 JSON Schema 约束输出 |
| `context-trimming.php` | 离线：按条数 / 字符 / token 裁剪历史 |
| `middleware.php` | 脱敏 + 闭包中间件 |
| `batch.php` | 并发请求与单路错误隔离 |
| `prompt-helpers.php` | `Prompt::chat/fewShot/template` + `Conversation` builder |
| `retrieval-cache.php` | 检索缓存 + 查询归一化（完全离线） |
| `embeddings.php` | 通用向量化 provider + 余弦相似度（完全离线） |
| `anthropic.php` | Anthropic provider 与跨协议降级 |

## API 稳定性（v1.0）

自 v1.0.0 起，公开 API 进入稳定期，遵循 SemVer：

- `Relay`（chat / stream / chatJson / addProvider / onRetry / onFallback）、`RelayFactory`、`Provider` 接口、全部 DTO（Message / ChatRequest / ChatResponse / Usage / StreamDelta / JsonSchema）、`StructuredOutput`、`CircuitBreaker`、两个 Provider 实现、ThinkPHP 日志桥接与 Laravel / Symfony 桥接——签名不再破坏性变更
- 破坏性改动只出现在 2.0；新增功能以可选参数 / 新类追加
- 定位边界：本库只做请求编排（重试、降级、熔断、流式、结构化输出、多协议适配），不做计费、配额、审计等业务逻辑——那些请通过 `onRetry` / `onFallback` 钩子在应用侧实现

## License

MIT
