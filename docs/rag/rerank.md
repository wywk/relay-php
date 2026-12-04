# Rerank 重排序

> 适用版本：v1.15.0+ · 离线示例：`examples/rerank.php`
> 前置：向量检索见 [知识库问答](./knowledge-base.md)；本层负责「召回之后按真实相关性重排」。
> 零第三方依赖：远端走 Guzzle + 现有异常体系，本地兜底纯 PHP 实现。

## 一、它解决什么

向量检索是**第一阶段的粗召回**——快，但排序不够准：一个词频高却答非所问的 chunk 可能因为向量近似排到前面。Rerank 是**第二阶段的精排**：把 query 和每个候选**一起**送进 cross-encoder / rerank 模型，得到针对当前问题的真实相关性，再据此重排。

```
query → 向量召回 top_k×4（广撒网） → rerank 逐条打分 → 取前 top_k → 喂给 LLM
                                        └→ 失败/超时 → 退回原始向量排序（绝不中断问答）
```

**什么时候最有效**：召回够广、但排序不准。若候选集本身就没有正确答案（召回阶段漏了），rerank 救不回来——所以 `over_fetch` 要给够。

## 二、快速使用

### 零依赖本地兜底（KeywordReranker）

按查询词覆盖率 + 词频打分，无需网络，适合离线、没有 rerank 端点、或作为远端故障时的 fallback：

```php
use Relay\RelayFactory;

$reranked = RelayFactory::rerankingRetriever([
    'inner' => $knowledgeBase->retriever(),   // 任意 Retriever 或 callable
    'reranker' => ['type' => 'keyword'],      // 默认就是 keyword，可省略
    'top_k' => 5,
    'over_fetch' => 4,                        // 先召回 5×4=20 条再精排
]);

$results = $reranked->retrieve('如何申请退款');
```

### 远端 rerank 端点（CohereReranker）

任意接受 `{model, query, documents, top_n}`、返回 `{results: [{index, relevance_score}]}` 的服务都可用——Cohere、硅基流动 bge-reranker、百度千帆、DashScope、自托管服务：

```php
$reranked = RelayFactory::rerankingRetriever([
    'inner' => $knowledgeBase->retriever(),
    'reranker' => [
        'type' => 'cohere',
        'name' => 'cohere',
        'api_key' => getenv('COHERE_API_KEY'),
        'base_uri' => 'https://api.cohere.com/v2',   // 硅基流动: https://api.siliconflow.cn/v1
        'model' => 'rerank-v3.5',                    // 硅基流动: BAAI/bge-reranker-v2-m3
    ],
    'top_k' => 5,
    'over_fetch' => 4,
    'on_rerank_error' => function (\Throwable $e) {
        error_log('rerank failed: '.$e->getMessage());  // 已自动降级，这里只做告警
    },
]);
```

**成本关键**：把 rerank 包在缓存**内层**，让缓存挡在最外面：

```php
$chain = RelayFactory::cachedRetriever([
    'inner' => $reranked,              // 命中缓存直接拿已精排结果，不再付费调 rerank
    'store' => 'auto',                 // Redis / Laravel / Hyperf / ThinkPHP / 原生 PHP
    'ttl' => 300,
]);
// 再把 $chain 传给 AI::askWithContext() / answerWithContext()
```

缓存命中时返回的就是已精排的结果，是按次收费端点省钱的核心手段。

## 三、配置项

`RelayFactory::rerankingRetriever([...])`：

| 键 | 默认 | 作用 |
|---|---|---|
| `inner` | 必填 | `Retriever` 实例或 `callable(query, options): array`，提供第一阶段的候选 |
| `reranker` | `['type'=>'keyword']` | `Reranker` 实例、`['type'=>'keyword']`、`['type'=>'cohere', ...]`，或省略（默认 keyword） |
| `top_k` | `5` | 精排后保留的条数；运行期可用 `retrieve($q, ['top_k'=>N])` 覆盖 |
| `over_fetch` | `4` | 先向 `inner` 召回 `top_k × over_fetch` 条；`0`/`1` 表示不放大 |
| `on_rerank_error` | — | `callable(\Throwable $e)`，降级时被调用，仅用于告警/统计 |

Cohere reranker 子配置：`api_key` / `base_uri` / `model` 必填，`name`（日志前缀，默认 `cohere`）、`client`（注入 `ClientInterface`，便于测试）、`timeout`（默认 30s）可选。

## 四、字段约定与降级

- **字段不丢**：每条结果仍是 `{id, score, text, metadata}`，`id`/`text`/`metadata` 原样透传，`answerWithContext()` 的来源引用不受影响。
- **分数改写**：`score` 被替换为新的相关性分数（越大越相关），原始向量相似度存到 `metadata['vector_score']`，便于对比与调试。
- **优雅降级**：reranker 抛错、超时、返回空，都会上报 `on_rerank_error` 并退回**原始向量排序的前 top_k**——和语义缓存一样的哲学：精排故障绝不让整个问答挂掉。
- **统计**：`getStats()` 返回 `['reranks'=>int, 'degraded'=>int]`，可接入监控。

## 五、两种 Reranker 怎么选

| | KeywordReranker | CohereReranker |
|---|---|---|
| 依赖 | 零依赖、离线 | 需可用端点 + API key |
| 相关性质量 | 词面覆盖，适合关键词/专有名词 | 语义级 cross-encoder，质量最高 |
| 成本 | 0 | 按调用计费 |
| 适用 | 兜底、离线、无端点、低成本场景 | 追求准确率、有预算 |

实践中常组合：远端端点不可用时自动退回 keyword——给 `rerankingRetriever` 传一个自定义 `Reranker`，内部先试 Cohere、catch 后转 KeywordReranker 即可。

## 六、专线说明

- 中文分词：KeywordReranker 不依赖 mbstring，按单个汉字 + ASCII 词切分，`strtolower` 只影响 ASCII（中文 UTF-8 字节不变），因此中英文都能打分。
- 端点兼容：只要响应里带 `results[].index` 和 `results[].relevance_score` 就能用；端点未返回的候选保留在队尾、维持原分数。
- 鉴权：使用 `Authorization: Bearer <api_key>`；若你的服务用自定义鉴权头，可传入自己的 `ClientInterface`（用 Guzzle 默认 headers 配置）或直接实现 `Reranker` 契约。
