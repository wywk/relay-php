# 请求中间件管道与批量并发

Relay 在 v1.5.0 增加两个纯客户端能力：请求级中间件管道，以及 `batch()` 并发请求。两者都不碰业务逻辑、工具执行或计费，只负责让请求更干净地送达、更快地并发。

## 一、中间件管道

中间件是一个 `Relay\Contracts\Middleware`，签名：

```php
public function handle(ChatRequest $request, callable $next): ChatRequest;
```

它包裹在请求外层：可以对 `$request` 做任何变换（脱敏、注入、改写消息），再交给 `$next`。契约只做 `ChatRequest -> ChatRequest`，因此同一套中间件对同步 `chat()` 和异步 `batch()` 都生效。

注册顺序即执行顺序，先注册的在最外层：

```php
use Relay\Middleware\CallbackMiddleware;
use Relay\Middleware\RedactionMiddleware;

$relay->addMiddleware(
    new RedactionMiddleware(RedactionMiddleware::commonRules())
);

$relay->addMiddleware(new CallbackMiddleware(function ($request, $next) {
    // 注入自定义 header（通过 extra 透传给 provider）
    $extra = $request->extra ?? [];
    $extra['headers']['X-Tenant'] = 'acme';

    return $next($request);
    // 注意：要用 $request->withMessages(...) 等不可变方法构造新请求，
    //      不要直接改字段后再交给 next（DTO 是公开属性，但约定不可变）。
}));
```

> 注入 header 的正确姿势取决于 provider：`extra` 会经 `array_replace` 合入请求体。若要改 HTTP 头，用 `CallbackMiddleware` 包一个provider 变通，或直接用 `RedactionMiddleware` 只处理文本内容。Relay 不替你决定 header 语义。

### 内置：RedactionMiddleware

对消息文本做 `preg_replace` 脱敏，规则是 `正则 => 替换`：

```php
$relay->addMiddleware(new RedactionMiddleware([
    '/1[3-9]\d{9}/' => '[PHONE]',
    '/\b[\w.]+@[\w.]+\.\w+\b/' => '[EMAIL]',
]));
```

- `RedactionMiddleware::commonRules()` 提供手机号 / 邮箱 / 中国身份证三条常用规则。
- `RedactionMiddleware::piiRules()` 在其基础上再加银行卡与 15 位老身份证。
- 第二个参数 `includeSystem`（默认 `true`）：设为 `false` 可跳过 system 消息（system 常是刻意写的指令而非用户数据）。
- 原始 `ChatRequest` 不会被修改——中间件返回的是 `withMessages()` 构造的新实例。

两个静态方法都委托给 `Relay\Middleware\PiiRules`，规则只在一处定义。要让 **trace 落盘**用同一套口径（trace 里的 `error` 可能回显用户输入），用 `RedactingTraceSink` 包一层，或在 `trace_sinks` 里写 `'redact' => true`，详见 [observability.md](observability.md)。

这是客户端尽力而为的防护，不是合规工具；正则由调用方定义，敏感边界你自己把握。

### 独立使用 Pipeline

管道也可以脱离 Relay 单独跑：

```php
use Relay\Pipeline;

$pipeline = new Pipeline([$mw1, $mw2]);
$transformed = $pipeline->transform($request); // 只做变换，不发起请求
```

## 二、批量并发 `batch()`

```php
public function batch(array $chain, array $requests, int $concurrency = 0): array
```

- `$chain`：provider 名称列表，与 `chat()` 一致，每路请求独立走重试 / 降级 / 熔断。
- `$requests`：`ChatRequest` 数组，可以是 list 或带字符串 key 的关联数组；返回结果的 key 与输入一致。
- `$concurrency`：并发上限。`0` 表示不限制（全部同时发起）；`>0` 表示每批最多 N 个。
- 返回 `array<key, BatchResult>`。

```php
use Relay\DTO\BatchResult;

$results = $relay->batch(
    ['deepseek', 'qwen'],
    [
        'q1' => new ChatRequest('deepseek-chat', [Message::user('问题一')]),
        'q2' => new ChatRequest('deepseek-chat', [Message::user('问题二')]),
    ],
    concurrency: 4
);

foreach ($results as $key => $result) {
    if ($result->ok) {
        echo $key.': '.$result->response->content.PHP_EOL;
    } else {
        echo $key.' failed: '.$result->error->getMessage().PHP_EOL;
    }
}
```

`BatchResult` 字段：`ok`、`response`（成功时）、`error`（失败时）、`key`（输入 key）。**单路失败不会中断整批**——每一路都拿到自己的结果，由你决定如何处理部分失败。

### 并发是怎么实现的

- 内置的 `OpenAICompatibleProvider` / `AnthropicProvider` 实现了可选的 `AsyncProvider` 接口，用 Guzzle `requestAsync()` 真正并发。
- 第三方 provider 只要实现基础的 `Provider` 也可以用于 `batch()`：Relay 把同步 `chat()` 包成 promise，它们会顺序执行，但语义完全一致。想让自定义 provider 也真并发，实现 `AsyncProvider::chatAsync()` 即可。
- 中间件管道对每一路请求都会执行。

### 一个语义差异（重要）

异步路径下**重试不 sleep**：阻塞式等待会拖垮整批并发。计算出的延迟仍会通过 `relay.batch.retry` 日志、`onRetry` 钩子的 `$delayMs`、以及 `RateLimitException::$retryAfterMs` 上报，你可以据此自行处理。对延迟敏感的批量场景，建议把 `maxRetries` 设小。

## 三、Factory 配置

```php
$relay = RelayFactory::fromArray([
    'providers' => [ /* ... */ ],
    'middleware' => [
        ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],
        ['type' => 'redaction', 'rules' => ['/\d{4}-\d{4}/' => '[MASKED]']],
        // 也可以直接放 Middleware 实例或 callable
    ],
]);
```

`batch()` 本身是调用时的方法，不需要 factory 配置；`concurrency` 在调用时传入。
