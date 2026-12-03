# 各框架接入指南（端到端）

> 适用版本：v1.7.3+ · 本文把「装包 → 注册 Relay → 接检索缓存 → 业务调用」串成完整闭环。
> 缓存后端的配置矩阵见 [cache-integrations.md](./cache-integrations.md)，
> 全部配置键见 [configuration.md](../configuration.md)，从零入门见 [getting-started.md](../getting-started.md)。

Relay 核心是框架无关的；各框架只是「怎么把对象交给容器」不同。统一流程：

```
composer 安装 → 配置 providers/chain → 构建 Relay（工厂/桥接） → 构建 CachedRetriever（可选） → 业务代码注入使用
```

---

## 0. 安装（所有框架通用）

```bash
composer require relay-php/relay:^1.7
```

若包尚未上 Packagist，先在应用 `composer.json` 加 VCS 源：

```json
"repositories": [
  {"type": "vcs", "url": "https://github.com/wywk/relay-php.git"}
]
```

最低 PHP 7.4。核心只依赖 Guzzle + PSR-3，框架包均为 `suggest`，不强制安装。

---

## 1. Laravel（7.x–11.x，自动发现）

### 1.1 发布配置

```bash
php artisan vendor:publish --tag=relay-config
```

`config/relay.php` 中填 providers / chain（模板里每个键都有注释）：

```php
'providers' => [
    ['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
],
'chain' => ['deepseek'],
'failure_threshold' => 3,
```

### 1.2 使用 Relay

```php
use Relay\Relay;
use Relay\RelayFactory;

$relay = app('relay');                       // 或 app(Relay::class)
$chain = RelayFactory::defaultChain(config('relay'));
$response = $relay->chat($chain, $request);

// 门面写法
Relay\Integrations\Laravel\RelayFacade::chat($chain, $request);
```

ServiceProvider 由 composer 自动发现（`extra.laravel.providers`），无需手动注册。

### 1.3 检索缓存（自动装配）

```php
// config/relay.php
'retrieval_cache' => [
    'inner' => fn (string $q, array $o) => app(KnowledgeBase::class)->search($q, $o),
    'store' => 'redis',   // Laravel 缓存 store 名；null = 默认 store
    'ttl' => 300,
],
```

```php
$cached = app('relay.retrieval_cache');      // 已自动装配的 CachedRetriever
$chunks = $cached->retrieve('怎么退货', ['top_k' => 5]);
```

连接、前缀全部复用 Laravel 的 Redis 配置，不需要装新包。

---

## 2. Hyperf（2.2 / 3.x，Swoole 常驻）

### 2.1 建 Relay 工厂

`app/Factory/RelayFactoryBridge.php`：

```php
<?php
declare(strict_types=1);

namespace App\Factory;

use Psr\Container\ContainerInterface;
use Relay\Relay;
use Relay\RelayFactory;

class RelayFactoryBridge
{
    public function __invoke(ContainerInterface $container): Relay
    {
        return RelayFactory::fromArray([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
            'chain' => ['deepseek'],
            'failure_threshold' => 3,
        ]);
    }
}
```

### 2.2 建检索缓存工厂

`app/Factory/CachedRetrieverFactory.php`：

```php
<?php
declare(strict_types=1);

namespace App\Factory;

use App\Service\KnowledgeBase;
use Psr\Container\ContainerInterface;
use Relay\RelayFactory;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;

class CachedRetrieverFactory
{
    public function __invoke(ContainerInterface $container): CachedRetriever
    {
        return RelayFactory::cachedRetriever([
            'inner' => new ClosureRetriever(
                fn (string $q, array $o) => $container->get(KnowledgeBase::class)->search($q, $o)
            ),
            'store' => 'hyperf',   // 取 Hyperf 容器里的缓存，跟随 config/cache.php
            'ttl' => 300,
            'normalizer' => ['synonyms' => ['怎么退货' => '退货']],
        ]);
    }
}
```

### 2.3 绑定容器

`config/autoload/dependencies.php`：

```php
return [
    Relay\Relay::class                     => App\Factory\RelayFactoryBridge::class,
    Relay\Retrieval\CachedRetriever::class => App\Factory\CachedRetrieverFactory::class,
];
```

### 2.4 业务注入使用

```php
use Relay\Prompt;
use Relay\Relay;
use Relay\Retrieval\CachedRetriever;

class ChatService
{
    public function __construct(
        private Relay $relay,
        private CachedRetriever $retriever
    ) {}

    public function answer(string $question): string
    {
        $chunks = $this->retriever->retrieve($question, ['top_k' => 5]);
        $context = implode("\n", array_column($chunks, 'text'));

        $request = Prompt::chat(
            'deepseek-chat',
            "参考资料：\n{$context}\n\n问题：{$question}",
            '只根据资料回答，资料不足就说不知道。'
        );

        return $this->relay->chat(['deepseek'], $request)->content;
    }
}
```

> **多 worker 警告**：Swoole 每个 worker 进程内存独立，`'store' => 'array'` 会变成 N 份缓存、命中率掉到 1/N。
> 多 worker 一律用 `'store' => 'hyperf'`（走 `config/cache.php` 的 Redis）或 `'store' => ['type' => 'redis', ...]`。
> 只有单 worker / CLI 脚本才用 `'array'`。

---

## 3. ThinkPHP（6.x / 8.x）

TP 6（PHP 7.4+）和 TP 8（PHP 8.0+）均开箱可用。Relay 用 PSR-3 打日志，
TP 自带 `think\Log`，用内置适配器接通：

```php
use Relay\Integrations\ThinkPHP\ThinkLogAdapter;
use Relay\Relay;
use Relay\RelayFactory;
use think\facade\Log;

$relay = RelayFactory::fromArray([
    'providers' => [['name' => 'deepseek', 'api_key' => env('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1']],
    'logger' => new ThinkLogAdapter(Log::getLogger()),   // 结构化日志进 TP 日志系统
]);
```

可在应用服务类里建一个单例方法返回 `CachedRetriever`：

```php
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;

public function cachedRetriever(): CachedRetriever
{
    return RelayFactory::cachedRetriever([
        'inner' => new ClosureRetriever(fn ($q, $o) => app(KnowledgeBase::class)->search($q, $o)),
        'store' => ['type' => 'thinkphp', 'store' => 'redis'],  // 跟随 TP 缓存配置
        'ttl' => 300,
    ]);
}
```

---

## 4. Symfony（5.4 / 6 / 7）

### 4.1 注册 Bundle

`config/bundles.php`：

```php
return [
    // ...
    Relay\Integrations\Symfony\RelayBundle::class => ['all' => true],
];
```

### 4.2 配置 Relay

`config/packages/relay.yaml`：

```yaml
relay:
    providers:
        - { name: deepseek, api_key: '%env(DEEPSEEK_API_KEY)%', base_uri: 'https://api.deepseek.com/v1' }
        - { name: qwen, api_key: '%env(DASHSCOPE_API_KEY)%', base_uri: 'https://dashscope.aliyuncs.com/compatible-mode/v1' }
    chain: [deepseek, qwen]
    failure_threshold: 3
```

容器暴露 `Relay\Relay`（别名 `relay`）。事件钩子和 PSR-3 logger 是运行时对象，用 compiler pass / decorator 注入。

### 4.3 检索缓存服务

建一个应用工厂 `src/Factory/CachedRetrieverFactory.php`，返回
`RelayFactory::cachedRetriever([...])`，其中 `store` 用 PSR-16 后端：

```php
use Relay\Retrieval\SimpleCacheStore;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;

'store' => new SimpleCacheStore(new Psr16Cache(new RedisAdapter($redis, 'relay'))),
```

在 `config/services.yaml` 里把该工厂声明为 `CachedRetriever` 的 factory，即可注入业务服务。

---

## 5. 原生 PHP / 其他框架（webman、Slim、Yii、Octane…）

没有桥接也能用，直接走统一工厂：

```php
require 'vendor/autoload.php';

use Relay\RelayFactory;

$config = [
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
    ],
];

$relay = RelayFactory::fromArray($config);
$cached = RelayFactory::cachedRetriever([
    'inner' => fn ($q, $o) => $kb->search($q, $o),
    'store' => 'redis',   // 纯 PHP 直连，不依赖任何容器
    'ttl' => 300,
]);

$response = $relay->chat(RelayFactory::defaultChain($config), $request);
```

`store => 'auto'` 会依次探测 Hyperf → Laravel → ThinkPHP → 内存缓存；
其他框架显式写 `'redis'` / `'array'` 或自定义 `CacheStore` 实例即可，详见
[cache-integrations.md](./cache-integrations.md)。

---

## 6. 验收清单（接完先跑一遍）

| 检查项 | 方法 |
|---|---|
| 配置正确 | `RelayFactory::fromArray()` 不抛异常；provider 名非空 |
| 网关可用 | 发一条 `Prompt::chat()` 请求，确认拿到 `ChatResponse` |
| 缓存命中 | 同一问题问两次，`$cached->getStats()` 的 `hits >= 1`；上游检索计数不增加 |
| 缓存位置 | `$cached->retrieve()` 后到 Redis / 框架缓存里查 `relay:retrieval:*` 前缀 |
| 缓存失效 | `$cached->invalidate()` 后再次检索会重新打上游 |
| 多 worker | Hyperf 下确认使用的是 Redis / hyperf/cache，不是进程内 array |

---

## 7. 常见问题

| 现象 | 原因 / 处理 |
|---|---|
| 缓存永远不命中 | 在 FPM 多请求场景下用了 `array` 后端；换 Redis |
| Hyperf 命中率约 1/N | 多 worker 各自持有 `array` 缓存；换 `hyperf` / `redis` |
| 命中率偏低 | 问法差异大；加 `normalizer.synonyms` 或开启 `strip_punctuation`（注意会伤产品型号） |
| 搜到旧内容 | TTL 未到；知识库更新后调 `invalidate()` |
| 缓存串结果 | 检索参数不同；确认 `top_k` / `filters` 参与缓存键（默认已参与） |
| `store` 配置报错 | 类型拼错；可选值只有 `auto/array/redis/laravel/hyperf/thinkphp/psr16` |
