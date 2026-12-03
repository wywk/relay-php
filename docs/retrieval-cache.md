# 检索缓存与查询归一化

> 适用版本：v1.7.0+ · 完整示例：`examples/retrieval-cache.php`（完全离线可跑）

RAG 场景里，检索（知识库搜索 / 向量库查询）往往比 LLM 调用本身更贵、更慢，
而用户的提问方式又高度重复：「怎么退货」「如何退货」「 怎么退货？ 」本质是同一个问题。
Relay 提供一层**检索缓存装饰器**：先归一化查询，再缓存检索结果，让近似重复的提问只打一次上游。

## 一、整体链路

```
原始 query ──> QueryNormalizer 归一化 ──> 生成缓存键 ──> CacheStore 查缓存
                                                    ├─ 命中 ──> 直接返回
                                                    └─ 未命中 ──> Retriever 检索 ──> 回填缓存(TTL) ──> 返回
```

## 二、快速上手

```php
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\QueryNormalizer;

$cached = new CachedRetriever(
    new ClosureRetriever(function (string $query, array $options): array {
        return $knowledgeBase->search($query, $options);   // 你的检索实现
    }),
    new QueryNormalizer([
        'synonyms' => ['怎么退货' => '退货'],
    ]),
    new ArrayCache(),                                      // 或任何 CacheStore 实现
    ['index' => 'faq', 'ttl' => 300]
);

$results = $cached->retrieve('怎么退货？', ['top_k' => 5]);
```

或走工厂（从配置数组构建，便于框架接入）：

```php
use Relay\RelayFactory;

$cached = RelayFactory::cachedRetriever([
    'inner' => function (string $query, array $options): array {
        return $knowledgeBase->search($query, $options);
    },
    'store' => null,          // null = 内置内存 ArrayCache
    'index' => 'faq',
    'ttl' => 300,
    'normalizer' => ['synonyms' => ['怎么做' => '如何']],
]);
```

## 三、归一化规则（QueryNormalizer）

| 步骤 | 默认 | 说明 |
|---|---|---|
| 空白折叠 | 开 | trim + 连续空白折成单空格 |
| 全角 → 半角 | 开 | `ＡＢＣ１２３？！` → `ABC123?!`，全角空格 → 空格（手写映射，不依赖 ext-intl） |
| 小写化 | 开 | `mb_strtolower` |
| 标点剔除 | **关** | Unicode `\p{P}\p{S}` 替换为空格（开启后 `C++`、产品型号等会被破坏，慎用） |
| 同义词替换 | 无 | `strtr`，键会自动按同一套规则归一化 |
| 自定义步骤 | 无 | `steps` 里的 callable 依次最后执行 |

```php
$normalizer = new QueryNormalizer([
    'collapse_whitespace' => true,
    'convert_width'       => true,
    'lowercase'           => true,
    'strip_punctuation'   => false,
    'synonyms'            => ['怎么做' => '如何'],
    'steps'               => [fn (string $q) => str_replace('亲', '', $q)],
]);
```

明确不做的事：繁简转换、拼音、分词——依赖重，且容易误伤产品型号、人名等精确匹配词。

## 四、缓存行为

**缓存键**：`relay:retrieval:{index}:{sha1(归一化query + '|' + 排序后的options json)}`
——`filters` / `top_k` 等检索参数参与键，不同参数不会串缓存。

| 行为 | 默认 | 说明 |
|---|---|---|
| TTL | 300 秒 | `ttl => 0` 表示不过期 |
| 空结果 | 不缓存 | `cache_empty => true` 可开启，避免知识库冷启动期的负面缓存 |
| 主动失效 | — | `invalidate(?string $index)`，知识库更新后调用 |
| 统计 | — | `getStats()` 返回 `hits / misses / writes / hit_rate` |

```php
$cached->invalidate('faq');          // 清空 faq 索引的本实例缓存
$cached->invalidate();               // 清空全部
$stats = $cached->getStats();        // ['hits'=>12, 'misses'=>3, 'writes'=>3, 'hit_rate'=>0.8]
```

> 注意：`invalidate()` 基于**当前实例**记录的键（进程内）。跨进程/跨机器的失效以 TTL
> 为主要机制，或在你自己的 Redis `CacheStore` 里按前缀批量删除。

## 五、存储后端：Redis 与框架自动适配

> v1.7.2 起推荐统一入口：**不用选适配器类**，`RelayFactory::cachedRetriever()` 的
> `store` 配置写 `'auto'` / `'redis'` / `'laravel'` / `'hyperf'` 即可自动适配。
> 各框架完整接法见 [docs/cache-integrations.md](./cache-integrations.md)。本节保留底层类说明。

默认的 `ArrayCache` 存在**当前进程内存**里（请求结束即失效，适合 CLI / 常驻进程）。
跨请求、跨机器要换后端——实现 `CacheStore` 四个方法即可，库里已内置：

### 5.1 RedisCacheStore（直连 Redis）

```php
use Relay\Retrieval\RedisCacheStore;

// ext-redis（phpredis）
$redis = new \Redis();
$redis->connect('127.0.0.1', 6379);
$store = new RedisCacheStore($redis, 'relay:retrieval:');

// Predis 客户端
$store = new RedisCacheStore(new \Predis\Client(['host' => '127.0.0.1']), 'relay:retrieval:');
```

- 值以 JSON 序列化（检索结果天然是数组，无需额外格式）
- 所有键落在统一前缀下，`clear()` 用 SCAN 只清 Relay 自己的键
- TTL 通过 `SETEX` 落到 Redis，跨进程共享同一份缓存

### 5.2 Laravel：自动适配（推荐）

只需在 `config/relay.php` 里把 `store` 写成 **Laravel 缓存 store 名**，桥接会自动
包成 `LaravelCacheStore`——连接、前缀、序列化全部复用 Laravel 已有配置，无需装任何新包：

```php
// config/relay.php
'retrieval_cache' => [
    'inner' => function (string $query, array $options): array {
        return $kb->search($query, $options);
    },
    'store' => 'redis',      // Laravel cache store 名；null = 应用默认 store
    'ttl' => 300,
    'cache_empty' => false,
],
```

```php
// 任意地方解析，已自动装配
$cached = app('relay.retrieval_cache');
$results = $cached->retrieve('怎么退货', ['top_k' => 5]);
```

Laravel 的任何缓存驱动都通用：`redis` / `memcached` / `apc` / `database` / `file` / `array`。

### 5.3 ThinkPHP 6/8：ThinkCacheStore

```php
use Relay\Retrieval\ThinkCacheStore;
use think\facade\Cache;

$store = new ThinkCacheStore(Cache::store('redis'));   // 或 memcached / file
$cached = RelayFactory::cachedRetriever(['inner' => ..., 'store' => $store, 'ttl' => 300]);
```

### 5.4 Hyperf（Swoole 常驻）：HyperfCacheStore

hyperf/cache 的驱动原生实现 PSR-16，专门适配器只是显式命名 + 自动从容器解析：

```php
use Hyperf\Utils\ApplicationContext;
use Relay\Retrieval\HyperfCacheStore;

$store = HyperfCacheStore::fromContainer(ApplicationContext::getContainer());
// 等价于 new SimpleCacheStore($container->get(\Hyperf\Cache\Cache::class))
// 自动跟随 config/cache.php 配置的驱动（redis / memory / file ...）
```

Hyperf 场景的三种选型：

| 场景 | 后端 |
|---|---|
| 单进程常驻（大部分情况） | 内置 `ArrayCache`——Swoole worker 内存跨请求存活，连 Redis 都省了 |
| 多机共享 | `RedisCacheStore` 包 `Hyperf\Redis\RedisFactory` 拿到的 `\Redis` |
| 跟随 hyperf/cache 配置 | `HyperfCacheStore::fromContainer()` |

### 5.5 Symfony：SimpleCacheStore（PSR-16 通用适配）

Symfony 原生带 PSR-16 桥接，任意缓存池即成后端：

```php
use Relay\Retrieval\SimpleCacheStore;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Cache\Psr16Cache;

$store = new SimpleCacheStore(new Psr16Cache(new RedisAdapter($redis, 'relay')));
```

`SimpleCacheStore` 鸭子类型实现 PSR-16 形状（get/set/delete/clear），**不依赖
psr/simple-cache 包**——Laravel 的 Psr16Adapter、任何 PSR-16 v1/v2/v3 实现都能直接接。

## 六、事件钩子

```php
new CachedRetriever($inner, $normalizer, $store, [
    'on_cache_hit'  => function (string $index, string $key, string $query, array $results): void {},
    'on_cache_miss' => function (string $index, string $key, string $query): void {},
]);
```

适合接监控打点：命中率下跌通常意味着知识库更新或用户问法漂移。

## 七、config/relay.php 集成

```php
'retrieval_cache' => [
    'inner' => function (string $query, array $options): array {
        return $kb->search($query, $options);
    },
    'store' => null,
    'index' => 'default',
    'ttl' => 300,
    'cache_empty' => false,
    'normalizer' => [
        'strip_punctuation' => false,
        'synonyms' => ['怎么做' => '如何'],
    ],
],
```

## 八、边界说明

- 本层是**精确归一化匹配**缓存：语义相似（「退款」vs「退货流程」）需要 embedding
  相似度，属于后续版本的语义缓存，本层不处理。
- 上游检索带随机性（如召回排序抖动）时，请调大 TTL 或关闭缓存。
- 归一化**只作用于缓存键**，传给 Retriever 的仍是原始 query——你的检索实现拿到的输入不变。
