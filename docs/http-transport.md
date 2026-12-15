# HTTP 传输层

Relay 把「怎么发 HTTP 请求」抽成了一个三方法的契约，`src/Http/` 下有三个实现。这层存在的理由只有一个：**把 Guzzle 从运行时依赖里拿掉，同时不丢掉流式与并发**。

## 一、为什么需要自己一层

v1 的实现直接依赖 Guzzle：`Provider` 里 `new Client([...])`，异步走 `GuzzleHttp\Promise`，流式走 `stream => true`。问题在于「兼容 PHP 7.4」和「零依赖」这两个卖点都撑不住——用户装一个 LLM 客户端，被迫多装一个 HTTP 客户端、三个 PSR 接口包和一整套 promise 库。

改走 PSR-18 是第一个念头，但 PSR-18 有两个结构性缺陷，恰好都在 Relay 的核心路径上：

| 能力 | PSR-18 | 为什么不行 |
| --- | --- | --- |
| 流式 | ✗ | `sendRequest()` 返回时 body 已经收完，没有「半截响应」这个概念。SSE 能解析，但 token 会在结束时一次性吐出，打字机效果消失 |
| 并发 | ✗ | 没有 promise / future，`batch()` 只能变成串行 for 循环 |

所以 Relay 自带一层传输：

```

   Provider / Embedder / Reranker / VectorStore
                    │
                    ▼
        Relay\Http\Transport  (3 methods)
        ├── CurlTransport     ← 默认，零依赖，流式 + 真并发
        ├── GuzzleTransport   ← 你已经有 Guzzle 时（中间件栈、MockHandler 全保留）
        └── Psr18Transport    ← 你已经有 PSR-18 client 时（同步，无流式）
```

## 二、三个实现

| | `CurlTransport`（默认） | `GuzzleTransport` | `Psr18Transport` |
| --- | --- | --- | --- |
| 第三方依赖 | 无（只要 `ext-curl`） | `guzzlehttp/guzzle` | 你的 PSR-18 client + 一个 PSR-7 实现 |
| 流式（边收边吐） | ✓ 手工 pump `curl_multi` | ✓ | ✗ 先收完再按行切 |
| 并发（`batch()`） | ✓ 共享 multi handle | ✓ | ✗ 串行 |
| 你的中间件 / 签名 / mTLS | 通过自定义 `Transport` 实现 | ✓ 原样复用 handler stack | ✓ 原样复用 client |
| 何时用 | 默认，别管它 | 已有 Guzzle 栈、依赖 `MockHandler` 写测试 | 已有 Symfony HttpClient 等 PSR-18 客户端 |

`GuzzleTransport` 存在的实际意义是**兼容**：v1 的代码 `new Client([...])` 一字不改继续工作，32 个基于 `MockHandler` 的测试也不动。

## 三、契约

```php
interface Transport
{
    public function send(HttpRequest $request): HttpResponse;
    public function stream(HttpRequest $request): StreamingResponse;
    public function sendAsync(HttpRequest $request): PromiseInterface;
}
```

- `HttpRequest`：非 PSR-7，只有 method / uri / headers / body / timeout / connectTimeout。刻意保持朴素——默认实现因此不需要任何第三方包。
- `HttpResponse`：`status()` / `headers()`（头名统一小写）/ `header()` / `body()` / `json()` / `isSuccessful()`。
- `StreamingResponse`：`lines(): \Generator` 逐行 yield（不带行尾换行），`status()` / `header()` 在收到响应头后可用。
- `PromiseInterface`：Relay 自己的 promise（`then` / `wait` / `getState`），`Relay\Async\Promise` 是默认实现，`Promise::all()` / `allSettled()` / `adapt()` 提供组合与外来 promise 归一。

**非 2xx 一律抛 `TransportException`**，而不是返回一个「成功」的响应对象。异常携带 `status()` / `headers()` / `responseBody()`，所以 429 的 `Retry-After`、上游的 `x-request-id`、错误体都不会在传输层丢掉——上层 `ProviderErrorMapper` 靠这些字段决定退避时间和异常子类。

流式接口的错误语义是「先 yield 完之后再抛」：状态码 ≥ 400 时不 yield 任何业务行，把错误体缓冲起来，迭代结束后抛 `TransportException`。调用方应当直接 `try { foreach (...) }`，而不是先查 `status()`。

## 四、怎么选（大多数情况：不用选）

构造 Provider / Embedder / Reranker 时，第 4 个参数（`$http`）接受三种东西：

```php
// 1. 省略或 null → 内建 cURL，零依赖（推荐）
new OpenAICompatibleProvider('deepseek', $key, 'https://api.deepseek.com/v1');

// 2. Guzzle client → 自动包成 GuzzleTransport
new OpenAICompatibleProvider('deepseek', $key, $base, new \GuzzleHttp\Client(['timeout' => 60]));

// 3. 任意 Transport 实现 → 原样使用
new OpenAICompatibleProvider('deepseek', $key, $base, new MySignedTransport());
```

`RelayFactory` 的 `client` 配置键同理（`'client' => null` 就是内建 cURL）。解析逻辑集中在 `TransportResolver::resolve()`，`Relay\Http\Transport` 会被原样返回，`GuzzleHttp\ClientInterface` 会被包一层，`null` 变成 `CurlTransport`，其他类型直接抛 `InvalidArgumentException`——不会静默降级到某个「默认」实现上。

**选型建议**：

- 只是接 LLM 接口 → 什么都不传。
- 公司统一出口要在 HTTP 层加签名 / 审计 / mTLS → 写一个 `Transport` 实现包住内建 cURL，或直接用已有的 PSR-18 client 走 `Psr18Transport`（但要接受 `batch()` 变串行）。
- 已经在用 Guzzle 的 handler stack，或者测试里靠 `MockHandler` 造响应 → 传 Guzzle client。

## 五、超时

两个超时，单位都是秒：

- `timeout`：整次请求的总时长（含连接 + 传输 + 读完 body）。默认 30。
- `connectTimeout`：只算 TCP/TLS 建连。默认 10。

Provider 构造函数的最后一个参数就是 `timeout`：

```php
new OpenAICompatibleProvider('deepseek', $key, $base, null, 120.0);  // 长回答 / 流式
```

流式调用尤其要调大：总超时是从请求发出算到最后一个字节的，30 秒可能不够一段长输出。`curl` 的超时用毫秒设置（`CURLOPT_TIMEOUT_MS`），所以 0.5 秒这种小数也生效。

## 六、不做的事

内建的 `CurlTransport` 刻意保持简单，以下几件事它不做，理由都写在代码注释里：

- **不跟随重定向**（`CURLOPT_FOLLOWLOCATION = false`）。API 端点返回 3xx 基本意味着 `base_uri` 配错了，让调用方看到 3xx 比静默跟随更好排查。
- **不重试**。重试是 Relay 的职责（`RetryStrategy` + 429 `Retry-After` 优先），传输层重试会和编排层重试叠成乘法。
- **不管代理**。需要代理就在系统层配 `https_proxy`，或自己写 `Transport`。
- **不校验 JSON**。传输层只搬字节，解析与异常映射在 Provider 层。

## 七、自定义传输

实现三个方法即可，不需要继承任何基类：

```php
final class AuditingTransport implements \Relay\Http\Transport
{
    private \Relay\Http\Transport $inner;

    public function __construct(\Relay\Http\Transport $inner)
    {
        $this->inner = $inner;
    }

    public function send(\Relay\Http\HttpRequest $request): \Relay\Http\HttpResponse
    {
        $this->audit($request);

        return $this->inner->send($request);
    }

    public function stream(\Relay\Http\HttpRequest $request): \Relay\Http\StreamingResponse
    {
        return $this->inner->stream($request);
    }

    public function sendAsync(\Relay\Http\HttpRequest $request): \Relay\Async\PromiseInterface
    {
        return $this->inner->sendAsync($request);
    }

    private function audit(\Relay\Http\HttpRequest $request): void
    {
        // 打点、脱敏、注入 header……
    }
}
```

包住 `CurlTransport` 就同时拿到了流式与并发，这是装饰器写法相对于「实现一个 PSR-18 client」的优势。完整可运行示例见 [`examples/custom-transport.php`](../examples/custom-transport.php)。

## 八、零依赖到底是什么意思

`composer.json` 的 `require` 只有两项：

```json
"require": {
    "php": "^7.4 || ^8.0",
    "psr/log": "^1.1 || ^2.0 || ^3.0"
}
```

- `ext-curl` 没有写进 `require`（写进去会让 `composer install` 在没装扩展的环境直接失败），但 `CurlTransport` 构造时会检查 `curl_init()` 是否存在，缺失时抛 `TransportException` 并说清原因。
- Guzzle、PSR-7/17/18、`guzzlehttp/psr7` 全部在 `suggest` 里，只有你真去用 `GuzzleTransport` / `Psr18Transport` 才需要装。
- CI 的依赖矩阵用 `config.platform.php = 7.4.33` 解析，保证 `composer.lock` 在任何版本的 PHP 上都能装上——否则一个开发依赖（`doctrine/instantiator` 2.x）就会让 PHP 7.4 的 job 直接失败。

验证方式不是「读 composer.json 相信它」，而是真的在只有 `relay` + `psr/log` 的环境里跑通 chat / stream / batch / streamResponse。`tests/HttpTransportTest.php` 里的流式与并发用例跑在真实 socket 上（`php -S` 与一个手写的最小并发服务器），因为这两件事用 mock 证明不了。

## 九、Hyperf / Swoole 协程

在没有协程的运行环境里 `CurlTransport` 是同步阻塞的：一个请求占住一个 worker。Hyperf（Swoole 协程）下的接入方式：

- `Relay\Integrations\Hyperf\RelayFactoryBridge`（v2.3.0 起）在容器里能解析 `Hyperf\Guzzle\ClientFactory` 时，会自动为未显式配置 `client` 的 provider 注入**协程版 Guzzle client**；请求经由现有的 `GuzzleTransport` 交给 Swoole 协程 HTTP handler，不再阻塞协程。没有安装 `hyperf/guzzle` 时保持原样（内建 `CurlTransport`），`composer.json` 也没有强制依赖它。
- 手动构造时同样可以直接把协程 client 传给第 4 个参数：`new OpenAICompatibleProvider(..., $hyperfGuzzleClient)` 或 `RelayFactory` 的 provider `'client'` 配置。

**尚未验证 / 未交付**：本地开发容器没有 `ext-swoole`，尚未实测「Hyperf 协程 Guzzle 在流式 SSE 下是否逐块增量返回」以及 `CurlTransport` 在 `SWOOLE_HOOK_ALL` 下的行为；如果协程 Guzzle 对流式做了整体缓冲，stream 仍会拿到完整响应但失去打字机时延（同步聊天、非流式调用与 `batch()` 的并发不受影响）。计划中的原生 `SwooleCoroutineTransport`（`ext-swoole` 可选实现，`stream()` 用协程 socket 逐行解析 chunked/SSE）留待有 Swoole 测试环境时再落地。若你在生产用 Hyperf，建议先按上面方式接入并观察流式行为。
