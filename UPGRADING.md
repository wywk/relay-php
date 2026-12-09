# 升级到 v2.0.0

v2 只做了一件事：**把 Guzzle 从运行时依赖里拿掉**。为了让这件事成立，HTTP 层换成了 Relay 自己的实现，于是有几处类型签名变了。

先给结论：

> **大多数项目一行都不用改。** 如果你的代码只是 `new Relay(...)`、`addProvider(...)`、`chat()` / `stream()` / `batch()`，把 `composer.json` 的版本约束改成 `^2.0` 就结束了。

需要动手的只有两类：**直接持有过 Guzzle promise 的代码**，以及**测试里依赖 `MockHandler` 但没把 Guzzle 装成开发依赖的项目**。

## 一、运行时依赖

```diff
 "require": {
     "php": "^7.4 || ^8.0",
-    "guzzlehttp/guzzle": "^7.9",
-    "psr/http-client": "^1.0",
-    "psr/http-message": "^1.0 || ^2.0",
-    "psr/log": "^1.1 || ^2.0 || ^3.0"
+    "psr/log": "^1.1 || ^2.0 || ^3.0"
 }
```

Guzzle、PSR-7/17/18 全部挪到 `suggest`。

**你需要做什么**：

- 生产代码里没有 `use GuzzleHttp\...` → 什么都不用做。
- 生产代码里**有** `use GuzzleHttp\...`（自己造了 client 传进来、自己写了中间件）→ 你自己的代码仍然需要 Guzzle，请在你自己的 `composer.json` 里 `require` 它。Relay 不再替你装。
- 测试里用 `MockHandler` / `HandlerStack` 造响应 → 加 `composer require --dev guzzlehttp/guzzle`。这类测试继续原样工作，因为 `GuzzleTransport` 是把调用**委托**给 Guzzle，而不是替换它。

## 二、构造函数第 4 个参数（类型放宽，二进制兼容）

`Provider` / `Embedder` / `Reranker` / `VectorStore` 的 `$http` 参数从 `?ClientInterface` 放宽为「`Transport` | `ClientInterface` | `null`」：

```php
// PHP 7.4 没有 union type，所以签名上不写类型，靠 TransportResolver 判断
public function __construct(string $name, string $apiKey, string $baseUri, $http = null, float $timeout = 30.0)
```

以下三种写法都有效：

```php
new OpenAICompatibleProvider($n, $k, $base);                                  // 内建 cURL
new OpenAICompatibleProvider($n, $k, $base, new Client(['timeout' => 60]));   // Guzzle
new OpenAICompatibleProvider($n, $k, $base, new MyTransport());               // 自定义
```

**唯一会咬到你的场景**：你继承了 `OpenAICompatibleProvider` 并覆写了构造函数，且在第 4 个参数上写了 `?ClientInterface` 类型声明。子类构造函数的参数类型不能比父类更窄，PHP 会报 fatal。去掉那个类型声明即可。

`AnthropicProvider` 在后面多了一个 `$anthropicVersion` 参数（`'2023-06-01'`），新增的 `timeout` 排在最后：

```php
// v1
new AnthropicProvider($name, $key, $base, $client);
// v2（两种都对，$http 仍然可以是 Guzzle client）
new AnthropicProvider($name, $key, $base);
new AnthropicProvider($name, $key, $base, null, '2023-06-01', 60.0);
```

## 三、Promise 类型（唯一真正的 breaking change）

`AsyncProvider::chatAsync()` 与 `AsyncToolExecutor::executeAsync()` 的返回类型**从 `PromiseInterface` 去掉了**，docblock 写的是「Relay 的 promise 或 Guzzle 的 promise」。

为什么去掉而不是改成 `Relay\Async\PromiseInterface`：PHP 允许实现类比接口返回更具体的类型，但**不允许更宽**。如果接口写成 Relay 的 `PromiseInterface`，v1 里那些声明 `: GuzzleHttp\Promise\PromiseInterface` 的自定义 provider 会直接 fatal——正是我们想避免的。去掉类型则新旧实现都能编译，`Promise::adapt()` 在运行时把外来 promise 归一。

**受影响的是消费方**，看这段是否眼熟：

```php
// v1 里常见，v2 会炸：Relay 的 promise 没有 otherwise()
$promise = $provider->chatAsync($request)->otherwise($fallback);
```

对照表：

| v1（Guzzle promise） | v2（Relay promise） |
| --- | --- |
| `$p->otherwise($fn)` | `$p->then(null, $fn)` |
| `$p->then($ok, $err)` | 同名同义 |
| `$p->wait()` | 同名同义 |
| `GuzzleHttp\Promise\Utils::all($ps)` | `Relay\Async\Promise::all($ps)` |
| `GuzzleHttp\Promise\Utils::settle($ps)` | `Relay\Async\Promise::allSettled($ps)` |
| `GuzzleHttp\Promise\Create::promiseFor($v)` | `Relay\Async\Promise::value($v)` |
| `GuzzleHttp\Promise\Create::rejectionFor($e)` | `Relay\Async\Promise::error($e)` |

`allSettled()` 的形状和 Guzzle 的 `settle()` 不同，注意改写：

```php
// Guzzle settle()
['fulfilled' => [...], 'rejected' => [...]]

// Relay allSettled()：按输入 key 保序，每项 {state, value|reason}
['a' => ['state' => 'fulfilled', 'value' => ...], 'b' => ['state' => 'rejected', 'reason' => $e]]
```

如果你根本没用过 `chatAsync()` / `executeAsync()`（绝大多数人用不到），这一节可以整段跳过。

## 四、超时

`timeout` 配置键语义不变（秒），但它现在是**传输层**的参数，不再是「构造 Guzzle client 时的选项」：

```php
RelayFactory::fromArray([
    'timeout' => 60,          // 仍然有效：内建 cURL 的总超时
    'client'  => $guzzle,     // 仍然有效：传了就用 Guzzle
]);
```

差别在于 **`read_timeout` 不再有对应物**。Guzzle 区分「等第一个字节」和「读完整个 body」，内建 cURL 只有一个总超时（`CURLOPT_TIMEOUT_MS`）+ 一个连接超时（`CURLOPT_CONNECTTIMEOUT_MS`）。原来写 `['timeout' => 60, 'read_timeout' => 120]` 的地方，直接给一个够大的总超时（`120.0`）就行——流式场景本来也该这么设。

## 五、异常与错误上下文

外部看到的异常类型不变：`AuthenticationException` / `RateLimitException` / `TimeoutException` / `InvalidRequestException` / `ServerException`，字段 `statusCode` / `requestId` / `responseBody` 也都在。

新增的是传输层的 `Relay\Http\TransportException`（`RuntimeException` 子类），它只在 `Provider` 内部短暂存在，随即被 `ProviderErrorMapper::fromTransport()` 映射成上面那些类型。**除非你直接用了 `Relay\Http\*` 的类，否则不会看到它。**

一个细节变化：v1 里 Guzzle 的 `http_errors` 默认是 `true`，429 会先被 Guzzle 抛成 `ClientException` 再被 Relay 解包；v2 的 `GuzzleTransport` 显式设 `http_errors = false`，由 Relay 自己判状态码。行为一致，但异常链里少了一层 Guzzle 异常。

## 六、检查清单

- [ ] `composer.json` 版本约束改成 `^2.0`
- [ ] `composer update` 后确认 `vendor/guzzlehttp` 是否还在（在 = 还有别的东西依赖它，不是问题）
- [ ] 全项目搜 `GuzzleHttp\Promise`：命中就按第三节对照表改写
- [ ] 全项目搜 `new Client(`：留着能用，但可以删掉——不传就是内建 cURL
- [ ] 测试里搜 `MockHandler`：把 `guzzlehttp/guzzle` 加进 `require-dev`
- [ ] 跑一遍 `phpunit`；`batch()` 与 `AgentRunner` 的并行路径值得单独看一眼

## 七、为什么值得一次 breaking change

PSR-18 是「标准 HTTP 客户端」，但它没有流式、没有并发——这两个能力恰好是 Relay 的 `stream()` 与 `batch()` 的地基。想同时做到「零第三方依赖」和「保留流式 + 真并发」，只能自己写传输层（约 400 行 curl 代码），再用适配器接住 Guzzle 与 PSR-18 的用户。

代价是一次大版本号；收益是 `composer require relay-php/relay` 从此只多装一个 `psr/log`。传输层的设计与取舍见 [docs/http-transport.md](./docs/http-transport.md)。
