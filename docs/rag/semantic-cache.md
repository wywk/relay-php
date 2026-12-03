# 语义相似缓存

> 适用版本：v1.9.0+ · 离线示例：`examples/semantic-cache.php`
> 前置：向量化用 [Embeddings](./embeddings.md)，本层负责「相似 query 复用检索结果」。
> 部署 Milvus：见 [Milvus 部署指南](./milvus-deployment.md)（Docker Compose / Helm / Zilliz Cloud、REST v2 验证、鉴权、维度匹配）。

## 一、它解决什么

[检索缓存](./retrieval-cache.md)靠归一化做**精确匹配**——`怎么退货` 和 `如何退货` 经同义词归一后是同一 key。但 `申请退货流程` 这种没配同义词的问法就漏了。语义缓存把 query 变成向量，找**语义相近**的历史 query，命中就直接复用它的检索结果。

```
query → embed → 在向量库找最相似的 N 条 → 相似度 ≥ 阈值 → 复用缓存结果
                                        └→ 否则 → 走检索上游 → 回填向量+结果
```

两层可以叠用：`CachedRetriever`（精确，便宜）在前，`SemanticCachedRetriever`（语义，要调 embedding）在后。精确命中就不产生向量调用。

## 二、快速使用（Milvus）

```php
use Relay\RelayFactory;

$cached = RelayFactory::semanticRetriever([
    // 你的检索实现（必填）：Retriever 实例或 callable
    'inner' => fn (string $q, array $o) => $knowledgeBase->search($q, $o),

    // 向量化：任意 OpenAI 兼容 /embeddings 端点
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
    ],

    // 向量库：Milvus REST API v2（自动建表 + 加载）
    'vector_store' => [
        'type' => 'milvus',
        'base_uri' => 'http://127.0.0.1:19530',
        'token' => '',                       // 有认证才填；Authorization 不带 Bearer
        'collection' => 'relay_semantic_cache',
        'dimension' => 1024,                 // 必须与 bge-m3 输出维度一致
        'metric_type' => 'COSINE',
        'auto_create' => true,
    ],

    'threshold' => 0.92,
    'top_k' => 1,
    'ttl' => 300,
]);

$results = $cached->retrieve('申请退货流程', ['top_k' => 5]);
$cached->invalidate();          // 清空向量缓存（知识库更新后调用）
$cached->getStats();            // hits / misses / writes / errors / hit_rate
```

**不想部署 Milvus**：`'vector_store' => 'memory'` 用进程内存，零依赖，适合单 worker / CLI / Swoole 常驻场景（多 worker 各自独立，命中率会按 worker 数下降）。

## 三、配置项

### 装饰器

| 键 | 默认值 | 说明 |
|---|---|---|
| `index` | `'default'` | 命名空间，用于钩子/统计标识 |
| `threshold` | `0.92` | 相似度阈值（0..1），越大越严格；超范围自动 clamp |
| `top_k` | `1` | 最多返回几个匹配；一般 1 就够 |
| `ttl` | `300` | 秒，0 = 永不过期；过期条目删除后回填 |
| `cache_empty` | `false` | 是否缓存空结果 |
| `on_semantic_hit` | — | `fn(index, id, score, query, results)` |
| `on_semantic_miss` | — | `fn(index, query, options)` |
| `on_semantic_error` | — | `fn(Throwable $e)`，embedding/向量库出问题时触发 |

### MilvusVectorStore

| 键 | 默认值 | 说明 |
|---|---|---|
| `base_uri` | 必填 | 如 `http://127.0.0.1:19530` |
| `token` | 必填 | `Authorization` 头值，**不带 Bearer** |
| `collection` | 必填 | collection 名 |
| `dimension` | 必填 | 向量维度，必须匹配 embedding 模型 |
| `metric_type` | `COSINE` | 距离度量 |
| `score_mode` | `cosine` | `cosine`（1-distance）/ `ip` / `identity`（原样返回） |
| `auto_create` | `true` | 首次使用时自动建表并 load |
| `client` | — | 自定义 Guzzle ClientInterface |
| `timeout` | `30` | 秒 |

## 四、四个必须知道的坑

1. **维度必须匹配**：`dimension` 写错（bge-m3 是 1024），Milvus 插入会报业务错误。换 embedding 模型时同步改这里并重建 collection。
2. **HTTP 200 ≠ 成功**：Milvus 在 200 响应体里用 `code` 字段报错。本实现会检查 `code`，非 0 抛 `ProviderException`——别只看 HTTP 状态码。
3. **options 隔离**：缓存条目带 options 指纹，`top_k=5` 的结果不会喂给 `top_k=10` 的请求；但不同 options 会各自占一条向量条目。
4. **缓存层不能搞挂主流程**：embedding 或 Milvus 出问题时，自动降级直接走 `inner`，并触发 `on_semantic_error`——问答不会因此失败，但这一轮不缓存。

## 五、调参建议

- **阈值**：先设 `0.90` 跑一段时间，用 `on_semantic_hit` 记录 score 和 query 对。若出现「答非所问」的误命中，逐步上调到 0.95；若命中率太低，下调到 0.85。中文 bge-m3 的语义相近问法通常在 0.85–0.95 之间。
- **缓存的是检索结果，不是答案**：命中时复用的是「上次那个 query 检索到的 chunks」，再由 LLM 重新生成答案——所以即使误命中，也是用相近资料回答，风险可控；这和直接缓存「答案文本」相比更安全。
- **失效**：知识库更新后调 `invalidate()`（清整个 collection 的向量）；或靠 `ttl` 自然过期。多集合场景用不同 `collection` 名隔离。
- **成本**：每次 miss 多一次 embedding 调用（要钱）。前面挂一层精确缓存能挡掉大量重复问法，显著降低向量调用量。

## 六、自定义 VectorStore

实现 `Relay\Contracts\VectorStore` 四个方法即可接入 Qdrant / PgVector / Redis Vector Set 等：

```php
interface VectorStore
{
    public function upsert(string $id, array $vector, array $payload): void;
    /** @return list<array{id: string, score: float, payload: array}> 按相似度降序 */
    public function search(array $vector, int $topK, float $minScore): array;
    public function delete(string $id): void;
    public function clear(): void;
}
```

`score` 统一用**相似度**（1.0 = 完全相同，越大越像），底层距离度量由实现自己转换。
