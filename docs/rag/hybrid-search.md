# 混合检索（BM25 + 向量）

> 适用版本：v1.16.0+ · 离线示例：`examples/hybrid-search.php`
> 前置：向量检索见 [知识库问答](./knowledge-base.md)；精排见 [Rerank 重排序](./rerank.md)。
> 零第三方依赖：BM25 与 RRF 融合均为纯 PHP 实现，不依赖 mbstring。

## 一、它解决什么

两种检索各有盲区：

- **向量检索**懂语义，但对**精确 token** 很弱——订单号 `ORD-2024-8891`、产品型号、数字、ID、稀有专有名词，向量把它们模糊成一团近似。
- **BM25 关键词检索**正相反——精确命中极强，但同义/ paraphrase（`怎么退货` vs `如何退货`）无能为力。

混合检索两路都跑，再用 **RRF（Reciprocal Rank Fusion）** 按名次融合：

```
query ─┬─→ 向量 Retriever  → 按语义排序的候选 ─┐
       └─→ BM25 索引       → 按关键词排序的候选 ─┴─→ RRF 融合（按名次去重累加）→ top_k
```

**什么时候最有效**：查询里同时含"语义描述"和"精确标识"（如"订单 ORD-2024-8891 物流"），或你的文档里有大量型号/编号/专有名词。纯语义问答场景收益有限。

## 二、快速使用

### 从 KnowledgeBase 一行构建

KnowledgeBase 在 `ingest()` 时保留与向量库同 id 的文档行，`documents()` 即可喂给 BM25——**两路 id 一致，RRF 才能正确去重**：

```php
use Relay\RelayFactory;

$kb = RelayFactory::knowledgeBase([
    'embedder' => [/* OpenAI 兼容 /embeddings 配置 */],
    'vector_store' => ['type' => 'milvus', /* ... */],
]);
$kb->ingest($documents);

$hybrid = RelayFactory::hybridRetriever([
    'inner' => $kb->retriever(),   // 语义路
    'documents' => $kb,            // 关键词路：自动取 $kb->bm25Index()（必要时从缓存恢复）
    'top_k' => 5,
    'over_fetch' => 4,             // 每路先召回 5×4=20 条再融合
]);

$results = $hybrid->retrieve('订单 ORD-2024-8891 物流');
```

### 让 BM25 索引跨进程存活

向量路在 Milvus 里天然持久，但 BM25 索引默认只在内存里——服务重启后混合检索会静默退化成纯向量。给 KnowledgeBase 配一个缓存后端即可让关键词路也持久：

```php
$kb = RelayFactory::knowledgeBase([
    'embedder' => [/* ... */],
    'vector_store' => ['type' => 'milvus', /* ... */],
    'bm25_store' => 'redis',        // 或 ['type' => 'redis', 'prefix' => 'myapp:bm25:']
    'bm25_key' => 'myapp:bm25:docs', // 可选，默认 relay:bm25:{index}
    'bm25_options' => [
        'k1' => 1.5, 'b' => 0.75,
        // 'tokenizer' => fn(string $t): array => ..., // 可选：挂 jieba 等分词
    ],
]);
$kb->ingest($documents);   // 入库后立即把索引写进缓存

// 模拟重启：新进程里没有 ingest 过，但仍能恢复关键词路
$kb2 = RelayFactory::knowledgeBase([/* 同样的 bm25_store / bm25_key */]);
$hybrid = RelayFactory::hybridRetriever([
    'inner' => $kb2->retriever(),
    'documents' => $kb2,   // 内部取 $kb2->bm25Index()，从缓存恢复
]);
```

`BM25Index::toArray()` / `fromArray()` 负责序列化（当前 version=2，含 `phrase_boost`；读取旧 version=1 索引仍按最佳努力恢复），tokenizer 闭包不序列化——重建时用同一份 `bm25_options` 即可。持久化写入失败会被静默忽略，不影响检索本身。

### 显式文档行 / 预建索引

```php
// 用标准结果数组建索引（id/text/metadata 必需，score 会被 BM25 忽略）
$index = new \Relay\Retrieval\BM25Index($rows, ['k1' => 1.5, 'b' => 0.75]);

$hybrid = RelayFactory::hybridRetriever([
    'inner' => $kb->retriever(),
    'bm25' => $index,              // 传预建索引，或改传 'documents' => $rows
    'top_k' => 5,
]);
```

BM25Index 也可**单独使用**（不融合）：`new BM25Index($rows)->search($query, 5)`，返回标准结果数组，`score` 为 BM25 分。

## 三、RRF 融合怎么算

$$
\text{RRF}(d) = \sum_{\text{每一路}} \frac{\text{weight}}{\text{rrf\_k} + \text{rank}(d)}
$$

- `rank` 从 1 开始，`rrf_k` 默认 60（抑制头部名次差距）。
- 两路都命中的文档**累加两边贡献**，自然获得更高分——"两边都同意"就是强信号。
- 融合只看**名次、不看原始分数**，所以向量相似度（0–1）和 BM25 分（可 >1）两个不同量纲无需归一化。
- 返回行保留胜出一路的 `id`/`text`/`metadata`，`score` 换成 RRF 融合分；两路原分存进 `metadata['vector_score']` / `metadata['bm25_score']` 便于调试。

**RRF 同分时**先用两路原始分数各自做 min-max 归一化后的加权证据分 tie-break，仍同分才按 id（字典序）。原始分数不参与 RRF 主排序，只在完全同分时避免“精确订单号命中”被任意 id 顺序压后；结果仍然确定。

## 四、配置项

`RelayFactory::hybridRetriever([...])`：

| 键 | 默认 | 作用 |
|---|---|---|
| `inner` | 必填 | 语义路：`Retriever` 或 `callable(query, options)`，通常是 `$kb->retriever()` |
| `bm25` | — | 预建的 `BM25Index`（与 `documents` 二选一） |
| `documents` | — | `KnowledgeBase` 或 `list<{id,text,metadata}>`，用于构建 BM25 索引 |
| `top_k` | `5` | 融合后保留条数；运行期 `retrieve($q, ['top_k'=>N])` 可覆盖 |
| `over_fetch` | `4` | 每路先召回 `top_k × over_fetch` 条再融合 |
| `rrf_k` | `60` | RRF 名次常数 |
| `vector_weight` / `bm25_weight` | `1.0` | 两路权重；如重物化检索可设 `bm25_weight` 更高 |
| `bm25_options` | — | `['k1'=>1.5, 'b'=>0.75, 'phrase_boost'=>0.15]`，BM25 参数；`phrase_boost=0` 可关闭精确短语加分 |
| `on_hybrid_error` | — | `callable(\Throwable $e, string $stage)`，`stage` 为 `vector`/`bm25` |

## 五、降级组合建议

和 Rerank、缓存的完整链路，推荐这样叠（从内到外）：

```
向量 Retriever + BM25  →  HybridRetriever  →  RerankingRetriever  →  CachedRetriever  →  AI
    （两路召回）          （RRF 融合）         （精排 top_k）         （缓存省钱）      （带依据回答）
```

- **混合检索**补召回：语义 + 精确标识都不漏。
- **Rerank** 补精度：融合后的候选再精排一次（见 [rerank.md](./rerank.md)）。
- **缓存**包最外层：命中就直接拿已融合+精排的结果，两路检索和按次计费的 rerank 全部跳过。

**降级语义**：任一路抛错只丢该路结果、返回另一路（经 `on_hybrid_error` 上报）；两路都空才返回空。所以向量服务抖动时关键词检索仍可用，反之亦然。`getStats()` 返回 `fusions` / `vector_only` / `bm25_only` / `empty`，可接监控。

## 六、实现说明

- **分词**：默认同时索引汉字单字、相邻汉字二元词、ASCII 单词/数字，以及 `ORD-2024-8891` 这类完整标识符和它的分段。单字保召回、二元词提精度、完整标识符强化精确命中；全部纯 PHP，无需 mbstring 或 jieba。
- **精确短语加分**：查询与文档归一化后存在连续短语时，额外加 `phrase_boost`（默认 `0.15`，设为 `0` 关闭）。它只奖励已经命中 BM25 词项的文档，不会把完全无关文档带进结果。
- **BM25 公式**：Okapi 标准式，IDF = `ln(1 + (N - df + 0.5)/(df + 0.5))`，词频含 `k1`/`b` 长度归一化；`add()` 同 id 覆盖、`delete()` 删除都会正确更新 df 与文档总词数。
- **索引维护**：`rows()` 可导出标准检索行，`delete($id)` 可删除单条。KnowledgeBase 重入库时会用它们清理已经消失的旧切片。
- **id 一致性**：KnowledgeBase 用 `sha1(index|source|chunk_index)` 作为 id，BM25 行与向量库共用同一 id，融合去重依赖这一点——若你自建 BM25 行，请确保 id 与向量检索返回的一致。
