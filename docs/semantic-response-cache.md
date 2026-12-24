# 语义级响应缓存（`SemanticResponseCache`）

> v2.17.0 新增 · 零新增依赖（复用 `EmbeddingProvider` + `VectorStore` + 现有 `ResponseCache`）
> 相关：[response-cache.md](./response-cache.md)（精确缓存）、[retrieval-cache.md](./rag/retrieval-cache.md)（检索侧语义缓存）、[observability.md](./observability.md)（`cache_hit` 事件）、[configuration.md](./configuration.md)、[离线示例](../examples/semantic-response-cache.php)

`ResponseCache` 只做**精确匹配**：同一个问题换一种问法（"怎么退货？" / "如何申请退货？"）就会 miss，重新调用模型、重新计费。`SemanticResponseCache` 在精确缓存外面加一层**语义匹配**：把最后一条用户消息做 embedding，到 `VectorStore` 里找相似度达到阈值的历史问题，命中则直接返回当初的回答——零 provider 调用、零 token、跳过 Guard。

它和检索侧的 `SemanticCachedRetriever` 是两层不同的缓存：后者缓存**检索结果**，前者缓存**最终回答**（`Relay::chat()` / `stream()` 回放）。

## 1. 快速上手

### RelayFactory 配置（推荐）

在现有 `response_cache` 里加一个 `semantic` 子数组即可（外层仍负责精确缓存与 TTL/温度策略）：

```php
use Relay\RelayFactory;

$relay = RelayFactory::fromArray([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
    ],
    'chain' => ['deepseek'],
    'response_cache' => [
        'store' => 'redis',                 // 精确缓存：任意 CacheStoreFactory 规格
        'ttl' => 3600,
        'allow_any_temperature' => false,  // 温度策略与精确缓存共用
        'stream' => true,                  // 可选：让 stream() 也命中/回放（默认关闭）
        'semantic' => [
            'embedder' => [
                'name' => 'embedding',
                'api_key' => getenv('EMBEDDING_API_KEY'),
                'base_uri' => 'https://api.siliconflow.cn/v1', // 任意 OpenAI 兼容 embedding 端点
                'model' => 'BAAI/bge-m3',
            ],
            // 向量库：VectorStore 实例 | 'memory' | ['type' => 'milvus'|'qdrant'|'pgvector'|'memory', ...]
            'vector_store' => [
                'type' => 'qdrant',
                'base_uri' => 'http://127.0.0.1:6333',
                'collection' => 'response_cache',
            ],
            'threshold' => 0.93,     // 余弦相似度阈值 0..1（默认 0.93）
            'top_k' => 3,            // 每次搜索检查的候选数（默认 3）
            'ttl' => 3600,           // 语义条目 TTL 秒；null = 不过期；默认 3600
            // 'namespace' => 'tenant-a',   // 隔离命名空间；默认取精确缓存的 prefix
            // 'max_query_chars' => 4000,   // 参与 embedding 的最大字符数
            // 'allow_tools' => false,      // 默认跳过带 tools 的请求（见第 4 节）
            // 'clear_semantic_on_forget_all' => false, // forgetAll 时是否清空向量库（共享库勿开）
            // 'on_semantic_hit' / 'on_semantic_miss' / 'on_semantic_error' => callable,
        ],
    ],
]);
```

> `embedder` 可直接传 `EmbeddingProvider` 实例或配置数组（与 `RelayFactory::embedder()` 规格一致，支持 `reliable` 等）；`vector_store` 可直接传 `VectorStore` 实例或配置数组（与检索侧 `vector_store` 规格一致）。

### 手动构造

```php
use Relay\Cache\ResponseCache;
use Relay\Cache\SemanticResponseCache;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

$cache = new SemanticResponseCache(
    new ResponseCache(CacheStoreFactory::create('redis'), ['ttl' => 3600, 'stream' => true]),
    RelayFactory::embedder([
        'name' => 'embedding', 'api_key' => $key,
        'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3',
    ]),
    new InMemoryVectorStore(), // 生产换 Qdrant / Milvus / PgVector
    ['threshold' => 0.93, 'top_k' => 3, 'ttl' => 3600]
);

$relay = (new Relay(2, 300))
    ->addProvider($provider)
    ->responseCache($cache);
```

`Relay::responseCache()` 接受 `ResponseCacheInterface`（`ResponseCache` 与 `SemanticResponseCache` 都实现它），`RelayFactory` 的 `response_cache` 也可直接传 `SemanticResponseCache` 实例。`AI::ask()` / `AI::askWithTrace()` / `AI::send()` / `AgentRunner` 的非流式模型调用以及开启 `stream` 后的流式回放都会自动受益。

## 2. 命中流程

```
Relay::chat(chain, request)
  │
  ├─ 1. 精确缓存：ResponseCache::get(chain, request)
  │     命中 → 返回，trace: source=exact
  │
  ├─ 2. 精确 miss → 语义缓存（需 isCacheable + 可用 query + 非 tools）
  │     embed(最后一条用户消息) → VectorStore::search(vector, top_k, threshold)
  │     遍历候选：namespace 匹配 + scope_fp 匹配 + 未过期 → 命中返回
  │     trace: source=semantic, similarity=<score>
  │
  └─ 3. 都没命中 → 调 provider
        成功后 put()：写精确缓存 + embed 查询并 upsert 向量条目
```

- **query 提取**：只有**最后一条消息是纯文本 user 消息**（非空、非多模态）时才参与语义匹配；其它情况（assistant/tool 结尾、带图片、空文本）跳过语义层，但精确缓存照常工作。
- **scope 隔离指纹**（`scope_fp`）= `sha256(规范化 JSON)`，包含除最后一条用户消息以外的**所有**会影响回答的因素：
  - provider 链（顺序敏感）、model；
  - `temperature` / `max_tokens` / `response_format`（JSON Schema）/ `extra` / `tools` / `tool_choice`（即 `ChatRequest::toArray()` 中除最后一条消息外的全部内容）；
  - 历史消息与 system prompt；
  - `namespace`（默认等于精确缓存 `prefix`）与 embedding provider 的 `name()`。
- 只有 `payload.namespace` 与 `payload.scope_fp` 同时匹配、且向量相似度 ≥ `threshold` 才会命中。
- 命中时返回当初缓存的完整 `ChatResponse`（content / model / provider / usage / reasoning 等），但 trace 的 `usage` 置 `null`（本次零花费），`providerUsed = 'cache'`，`wasCacheHit() === true`。

## 3. 温度策略与 TTL

- **温度策略**完全继承精确缓存的 `isCacheable()`：默认只缓存显式 `temperature <= 0` 的请求；`allow_any_temperature => true` 才会缓存其它温度。temperature 未设置（null）默认绕过。
- **TTL** 独立配置（`semantic.ttl`，默认 3600 秒；`null` = 不过期）。过期条目在检索命中时被惰性删除并视为 miss；长期不访问的过期向量依赖向量库自身的清理策略，建议配与 `ttl` 匹配的向量库 TTL 或定期清理。
- 每次命中/写入都会计入 `stats()`（见第 5 节）。

## 4. 哪些请求不会走语义层（安全边界）

| 情形 | 行为 |
| --- | --- |
| 请求带 `tools` / `tool_choice` | 默认**跳过语义读写**，只走精确缓存（`allow_tools => true` 可放开读取/普通回答写入） |
| 响应包含 `tool_calls` | **永不写入语义缓存**（即使 `allow_tools => true`）；相似问法可能对应不同工具参数（例如不同订单号），精确语义复用会出错 |
| 多模态消息（`Message::withImages`） | 跳过语义层（精确缓存照常） |
| 最后一条不是 user 消息（assistant / tool 结尾）或内容为空 | 跳过语义层 |
| `chatJson()` | 语义层**不参与**，`getJson()` / `putJson()` 只委托精确缓存 |
| `batch()` | 不经过响应缓存（与 `ResponseCache` 一致） |

> 为什么默认跳过 tools：即使 scope 把 `tools` 定义纳入指纹，同一套工具下"查订单 ORD-1"与"查订单 ORD-2"的 embedding 也可能很接近，语义命中可能返回错误的业务数据。自然语言 FAQ / 客服政策类问答才是语义缓存的主场。

## 5. trace、日志、统计与回调

- **trace 事件**：命中时 `CallTrace` 记录 `cache_hit`，新增字段：
  - `source`: `'exact'` 或 `'semantic'`（普通 `ResponseCache` 也带 `source=exact`）
  - `similarity`: 语义命中时的相似度（0..1，4 位小数）
- **日志**：`relay.cache.hit` 的上下文包含同样的 `source` / `similarity`；写入失败等与精确缓存一致的 `relay.cache.error` 仍由 Relay 记录。
- **统计**（进程内计数，按实例）：

  ```php
  $cache->stats();
  // ['hits' => 3, 'exact_hits' => 5, 'misses' => 2, 'writes' => 4, 'errors' => 0]
  $cache->resetStats();
  ```

  `hits` 仅指语义命中；`exact_hits` 包含精确命中与 `getJson()` 精确命中；`misses` 是进入语义检索但未命中的次数；`writes` 是语义向量写入次数；`errors` 是 fail-open 吞掉的语义层错误数。
- **回调**：
  - `on_semantic_hit(fn(array $info))`：`$info = ['id', 'score', 'query', 'response', 'namespace']`
  - `on_semantic_miss(fn(array $info))`：`['query', 'namespace', 'threshold', 'candidates']`
  - `on_semantic_error(fn(\Throwable $e, string $operation))`：`$operation` 为 `get` / `put` / `clear`
  - 回调抛出的异常会被吞掉，不影响命中与主流程。
- 其它方法：`$cache->namespace()`、`$cache->threshold()`、`$cache->lastHitInfo()`（最近一次查询的 `source` / `similarity`）、`$cache->clearSemantic()`（清空底层向量库，**仅限专用向量库**）。

## 6. fail-open 与失效

- **fail-open**：embedding 请求失败、返回空向量、向量库 search/upsert 异常、缓存 payload 损坏，全部被捕获为一次语义 miss（`stats()['errors']++`，触发 `on_semantic_error`），请求照常走 provider；**不会**因为语义缓存故障而报错。精确缓存的读写异常仍由 Relay 按原逻辑记 `relay.cache.error` 并 fail-open。
- **失效**：
  - `forget(chain, request)`：删除精确条目 + 该请求对应的语义向量条目；
  - `forgetAll()`：清理精确缓存条目并返回删除数；默认**不清空**共享向量库（避免误删 RAG 文档），需要时显式开 `clear_semantic_on_forget_all => true` 或调用 `clearSemantic()`；
  - `forgetModel()` / `forgetChain()`：只清理精确缓存。`VectorStore` 没有按 payload 扫描删除的能力，语义条目靠 TTL 过期或 `forget()` / `clearSemantic()` 清理；
  - 模型权重、prompt 模板、知识库变化不会自动驱逐——靠 TTL、换 `namespace` / `prefix` 或手动清理。

## 7. 生产建议

- **向量库**：示例/默认 `'memory'` / `InMemoryVectorStore` 只在单进程内有效（PHP-FPM 多 worker 各自一份，跨请求基本不共享）；生产用 **Qdrant / Milvus / PgVector** 等共享向量库，并配置与 `ttl` 匹配的过期清理。多个缓存/业务共用一个向量库时，给 `semantic.namespace` 设独立值（默认的精确缓存 `prefix` 也能隔离；向量库层面建议单独 collection）。
- **租户隔离**：`namespace` 默认取精确缓存 `prefix`。多租户用不同 `prefix`（或直接设不同 `namespace`）即可隔离；把租户上下文放进 system prompt 也会进入 scope 指纹。
- **embedding 成本与延迟**：语义查询每次会多一次 embedding 调用（通常远便宜于生成模型）；`threshold` 建议从 0.93 起步，按业务抽样调优（FAQ 重复问法多可降到 0.90 左右，数据敏感场景可提高到 0.96+）。`top_k` 默认 3，用于跳过过期或 scope 不匹配的候选。
- **可观测**：`UsageMeter` / `CostEstimator` 看到的是实际计费调用；语义命中在 trace 里体现为 `cache_hit`（`usage = null`），可用 `source=semantic` 统计语义命中率，或用 `stats()` 上报自定义指标。

## 8. 明确不做的事（v2.17.0）

- **语义 `chatJson()`**：不参与，仅精确缓存。
- **`batch()` / 异步路径**：不参与（同 `ResponseCache`）。
- **向量库按模型/链批量失效**：`VectorStore` 无扫描能力，语义条目靠 TTL / `forget()` / `clearSemantic()`。
- **跨 provider 的语义合并**：scope 指纹含 chain 与 model，不同链/模型的缓存互不命中。
- **工具调用结果的语义复用**：默认彻底禁止，见第 4 节。

## 相关文档

- [对话级响应缓存](./response-cache.md) — 精确匹配、`chat_json` / `stream` 回放与批量失效
- [检索侧语义缓存](./rag/retrieval-cache.md) — `SemanticCachedRetriever`（缓存检索结果）
- [配置参考](./configuration.md) — `response_cache` 配置键
- [可观测性](./observability.md) — `CallTrace`、`UsageMeter` 与 OTLP
- [离线示例](../examples/semantic-response-cache.php) — 精确命中 / 语义命中 / scope 隔离 / 阈值未命中一次演示
