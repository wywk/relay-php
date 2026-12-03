# 缓存接入统一指南

> 适用版本：v1.7.2+ · 完整示例：`examples/retrieval-cache.php` · 缓存行为细节：[docs/retrieval-cache.md](./retrieval-cache.md) · 装包到业务调用的端到端流程：[docs/framework-integration.md](./framework-integration.md)

从 v1.7.2 起，**不需要记住任何适配器类**。所有框架、所有后端都从同一个入口进：
`RelayFactory::cachedRetriever()` 的 `store` 配置键（或直接调用 `CacheStoreFactory::create()`）。

## 一、统一入口

```php
use Relay\RelayFactory;

$cached = RelayFactory::cachedRetriever([
    'inner' => fn (string $query, array $options): array => $kb->search($query, $options),
    'store' => 'auto',   // 唯一需要关心的开关
    'ttl' => 300,
]);

$results = $cached->retrieve('怎么退货', ['top_k' => 5]);
```

`store` 支持以下写法：

| 写法 | 行为 |
|---|---|
| `'auto'` / 省略 / `null` | 自动检测：Hyperf → Laravel → ThinkPHP → 内存 ArrayCache |
| `'array'` | 进程内存（CLI / Swoole 常驻场景最优） |
| `'redis'` | 直连 Redis，默认 `127.0.0.1:6379`，可用 `REDIS_HOST` / `REDIS_PORT` 环境变量 |
| `['type' => 'redis', 'host' => ..., 'port' => ..., 'password' => ..., 'database' => ..., 'prefix' => ...]` | 完整 Redis 连接配置；也可传 `'client'` 用现成的 `\Redis` / Predis 实例 |
| `'laravel'` / `['type' => 'laravel', 'store' => 'redis']` | Laravel 的 cache manager（跟随框架配置） |
| `'hyperf'` / `['type' => 'hyperf']` | Hyperf DI 容器里的缓存服务 |
| `'thinkphp'` / `['type' => 'thinkphp', 'store' => 'redis']` | ThinkPHP 的 `Cache::store()` |
| `'psr16'` / `'symfony'` + `['type' => ..., 'cache' => $psr16Cache]` | 任意 PSR-16 形状的对象 |
| `CacheStore` 实例 | 完全自定义，原样使用 |

也可以单独取 store：

```php
use Relay\Retrieval\CacheStoreFactory;

$store = CacheStoreFactory::create('auto');
$store = CacheStoreFactory::create(['type' => 'redis', 'host' => '10.0.0.5', 'prefix' => 'myapp:']);
```

## 二、各框架接入（都不用写适配器代码）

### Hyperf（你用的）

**零配置**：在 Swoole 常驻进程里直接省略 `store`，`auto` 会检测到 Hyperf 容器、
取到 `Hyperf\Cache\Cache`（跟随 `config/cache.php` 的 redis/memory/file 驱动）：

```php
$cached = RelayFactory::cachedRetriever([
    'inner' => fn ($q, $o) => $kb->search($q, $o),
    'ttl' => 300,
    // 'store' => 'auto',  // 可省略
]);
```

显式指定也可以：`'store' => 'hyperf'`，等价于
`HyperfCacheStore::fromContainer(ApplicationContext::getContainer())`。

**单机常驻的另两种选择**（按性能排序）：

```php
'store' => 'array',   // 内存跨请求存活，最快；worker 重启会丢缓存
'store' => ['type' => 'redis', 'client' => $redisFromFactory],   // 多机共享
```

### Laravel

```php
// config/relay.php
'retrieval_cache' => [
    'inner' => fn ($q, $o) => $kb->search($q, $o),
    'store' => 'redis',    // Laravel 缓存 store 名，走 LaravelCacheStore
    'ttl' => 300,
],
```

Laravel 桥接自动装配，任意位置解析：

```php
$cached = app('relay.retrieval_cache');
```

`'store' => null` 表示用应用默认缓存 store；连接、前缀全部复用 Laravel 配置。

### ThinkPHP 6/8

```php
'store' => 'thinkphp',                              // 用默认 store
'store' => ['type' => 'thinkphp', 'store' => 'redis'], // 指定 store
```

等价于 `new ThinkCacheStore(think\facade\Cache::store('redis'))`。

### Symfony / 任意 PSR-16 后端

Symfony 原生带 PSR-16 桥接，把缓存池转成 PSR-16 对象传进来即可：

```php
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;

'store' => [
    'type' => 'psr16',
    'cache' => new Psr16Cache(new RedisAdapter($redis, 'relay')),
],
```

### 原生 PHP / 其他框架（webman、Slim、Yii…）

```php
'store' => 'redis',   // 或 ['type' => 'redis', 'host' => '...']
```

这条路径不依赖任何框架容器，纯 PHP 直接可用。
若框架已有缓存对象但形状特殊，写一个 4 方法的 `CacheStore` 实例传给 `store` 即可：

```php
final class MyFrameworkCacheStore implements CacheStore
{
    public function __construct(private $cache) {}
    public function get(string $key) { return $this->cache->get($key); }
    public function set(string $key, $value, ?int $ttl = null): void { $this->cache->set($key, $value, $ttl); }
    public function delete(string $key): void { $this->cache->delete($key); }
    public function clear(): void { $this->cache->clear(); }
}

'store' => new MyFrameworkCacheStore($frameworkCache),
```

> PHP 7.4 写法：把构造器提升改成普通属性赋值即可，库本身兼容 7.4。

## 三、数据到底存哪里

| 后端 | 位置 | 跨请求 |
|---|---|---|
| `array` | 当前 PHP 进程内存 | 仅当进程常驻（Swoole / Octane / CLI 单次执行内） |
| `redis` | Redis 服务器 | ✅ 跨请求、跨机器 |
| 框架 store | 由框架缓存配置决定（Redis / Memcached / 文件 / 数据库…） | 跟随框架 |

默认缓存键前缀统一为 `relay:retrieval:`，`clear()` 只清这个前缀，不误伤其他数据。

## 四、自动检测的顺序与覆盖

`auto` 按 **Hyperf → Laravel → ThinkPHP → 内存** 检测，全部用 `class_exists` /
`function_exists` + try-catch 守护，没有对应框架就安静跳到下一项。
想跳过自动检测，显式写 `store` 即可（如 `'store' => 'redis'`）。

## 五、迁移说明

v1.7.0/1.7.1 的老写法继续有效，无需改动：

```php
new RedisCacheStore($redis);
new LaravelCacheStore(Cache::store('redis'));
HyperfCacheStore::fromContainer(ApplicationContext::getContainer());
new ThinkCacheStore(Cache::store('redis'));
new SimpleCacheStore($psr16Cache);
```

新代码推荐统一走 `store` 配置，框架差异全部消失。
