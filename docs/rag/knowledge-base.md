# 知识库问答（端到端 RAG）

> 补上 RAG 的前半段：**文档 → 切片 → 向量 → 检索 → 生成**。
> v1.10.0+ · 零新增依赖 · 完全离线可跑的示例见 [`examples/knowledge-base.php`](../../examples/knowledge-base.php)。

Relay 之前已经有向量化、向量库和两级检索缓存，但"把文档变成可检索知识库"这一步要自己写。
`KnowledgeBase` 补齐这一段，`AI::askWithContext()` 把检索和生成接成一行调用。

## 1. 最快上手（离线可跑）

```php
use Relay\AI;
use Relay\DTO\Document;
use Relay\KnowledgeBase;
use Relay\Retrieval\InMemoryVectorStore;

// 生产环境换成 RelayFactory::embedder([...])：智谱 / 硅基流动 / OpenAI / Ollama 都可以
$embedder = new MyEmbedder();

$kb = new KnowledgeBase($embedder, new InMemoryVectorStore(), null, 'faq');

// 入库：同一文档重复 ingest 会覆盖，不会重复
$kb->ingest([
    new Document('退货流程：登录账户后联系客服，寄回后 3 天内退款。', ['id' => 'faq-1']),
    new Document('密码重置：点击忘记密码，用手机验证码重置。', ['id' => 'faq-2']),
]);

// 直接检索
$hits = $kb->search('怎么退货', ['top_k' => 2]);
// hits[0] = ['id' => ..., 'score' => 0.81, 'text' => ..., 'metadata' => ['id' => 'faq-1', ...]]

// 一行问答：检索 → 拼上下文 → 生成
$answer = $ai->askWithContext('怎么退货？');
echo $answer;
```

需要引用来源时用 `answerWithContext()`：

```php
$result = $ai->answerWithContext('怎么退货？');
echo $result['answer'];                              // 模型回答
echo $result['sources'][0]['metadata']['source'];    // 命中文档的来源
```

## 2. 配置化构建（推荐给框架项目）

```php
use Relay\RelayFactory;

$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
        'dimensions' => 1024,
    ],
    'vector_store' => [
        'type' => 'milvus',
        'base_uri' => 'http://127.0.0.1:19530',
        'token' => '',
        'collection' => 'my_knowledge',
        'dimension' => 1024,
        'metric_type' => 'COSINE',
        'auto_create' => true,
    ],
    'splitter' => [
        'type' => 'character',
        'chunk_size' => 800,
        'chunk_overlap' => 100,
    ],
    'index' => 'faq',
    'top_k' => 5,
    'min_score' => 0.01,
]);
```

各框架里 `$kb` 和 `$ai` 一样：交给容器单例，业务代码注入即可。见 [frameworks.md](../frameworks.md)。

## 3. 接入 AI 门面

配置里直接写 `knowledge_base`，`askWithContext()` 开箱即用：

```php
$ai = AI::make([
    'providers' => [
        ['name' => 'deepseek', 'api_key' => getenv('DEEPSEEK_API_KEY'), 'base_uri' => 'https://api.deepseek.com/v1'],
    ],
    'model' => 'deepseek-chat',
    'knowledge_base' => [
        'embedder' => [/* 同上 */],
        'vector_store' => ['type' => 'milvus', /* ... */],
    ],
]);

echo $ai->askWithContext('怎么退货？');
```

已经建好的门面可以挂知识库（返回新实例，原对象不变）：

```php
$ai = $ai->withKnowledgeBase($kb);
```

## 4. 叠加检索缓存

`VectorRetriever` 实现标准 `Retriever` 契约，所以之前做的缓存可以原样套上去：

```php
// 精确缓存：归一化后的相同问法直接命中
$cached = RelayFactory::cachedRetriever([
    'inner' => $kb->retriever(),
    'store' => 'hyperf',   // 多 worker 必须用 Redis / hyperf，不能用 array
    'ttl' => 300,
]);

// 语义缓存：不同问法但语义相近也能复用检索结果
$semantic = RelayFactory::semanticRetriever([
    'inner' => $kb->retriever(),
    'embedder' => [/* 向量化配置 */],
    'vector_store' => [/* Milvus 配置 */],
    'threshold' => 0.92,
]);

// 两种缓存都能直接喂给 AI
echo $ai->askWithRetriever('退货怎么办', $cached);
echo $ai->askWithRetriever('商品怎么退', $semantic);
```

也可以把缓存后的 retriever 交给 `withKnowledgeBase()` 之外的路径：
`AI::answerWithRetriever()` 接受任意 `Retriever`，是给自定义检索源留的口子。

## 3.1 默认链路用上混合检索与精排

上面第 3 节的 `askWithContext()` 走的是纯向量检索。如果想让默认问答链路也享受 BM25 混合召回、Rerank 精排和缓存，在配置里加一个 `rag` 段即可：

```php
$ai = AI::make([
    'providers' => [/* ... */],
    'model' => 'deepseek-chat',
    'knowledge_base' => [
        'embedder' => [/* ... */],
        'vector_store' => [/* ... */],
        'bm25_store' => 'redis',   // 可选：把关键词索引持久化到缓存后端
    ],
    'rag' => [
        'hybrid' => ['top_k' => 5, 'over_fetch' => 4, 'rrf_k' => 60],
        // 'reranker' => ['type' => 'cohere', /* ... */], // 可选：开启精排
        // 'cache' => ['store' => 'redis', 'ttl' => 300],  // 可选：缓存最终结果
    ],
]);

echo $ai->askWithContext('怎么退货？');   // 现在走 hybrid（+ 可选 rerank/cache）
```

`rag` 的装配顺序是 `向量 → 混合(RRF) → [精排] → [缓存]`，缓存放在最外层，命中时连向量和精排都不调用。**默认只开混合检索**：本地关键词精排与 BM25 同源、收益低，托管精排又有额外延迟，所以精排和缓存都需要显式配置才启用。

已经建好的门面可以用 `withRetriever()` 挂任意装配好的链路：

```php
$chain = RelayFactory::ragRetriever($kb, ['reranker' => ['type' => 'cohere']]);
$ai = $ai->withRetriever($chain);
```

## 3.2 上下文预算与引用编号

`answerWithContext()` / `answerWithRetriever()` 支持第 5 个参数 `$contextOptions`，用于控制拼进 prompt 的资料量：

```php
$result = $ai->answerWithContext('怎么退货？', null, null, [], [
    'max_context_tokens' => 2000,  // 0 = 不限制
    'max_items' => 5,              // 0 = 不限制
    'max_source_chars' => 1200,    // 0 = 不限制；按 Unicode 字符安全截断
    'dedupe_threshold' => 0.85,    // 0 = 只去完全重复；0~1 控制近重复过滤
    'diversity' => 0.2,            // 0~1；适度降低重叠切片占位
    'on_empty' => 'refuse',        // model（默认，兼容旧行为）| refuse
    'locale' => 'zh',              // 默认 zh；传 en 得到英文版拒答/引用指令
]);
// $result['sources'] 只包含真正进入 prompt 的条目，编号与 [n] 一一对应
```

上下文打包由 `ContextPacker` 完成：先去掉空内容和完全重复片段，再按“相关性 − 多样性惩罚”选择候选，最后恢复检索顺序渲染引用。token 仍复用 `MessageWindow::estimateTokens()` 估算；超预算的后续条目会被跳过，让更小的相关片段有机会补位，但至少保留一条非空资料。近重复使用与语言无关的字符二元组 Jaccard 相似度，默认关闭（`dedupe_threshold=0`），需要时再开启。

`on_empty=refuse` 时，如果检索或打包后没有任何资料，直接返回本地拒答文案，不调用模型；也可用 `empty_answer` 自定义文案。默认仍是 `model`，保持旧调用行为不变。

## 5. 从文件入库：文档加载器

真实语料通常是文件或目录。加载器负责**按结构切好段**（Markdown 按标题层级、HTML 剥标签、目录递归分发），
`ingest()` 对超长段落再兜底切分。四种内置加载器全部零依赖：

```php
use Relay\RelayFactory;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\MarkdownLoader;

// 直接用（最常见：整个 docs 目录一次性入库）
$kb->ingest((new DirectoryLoader())->load('/path/to/docs'));

// 单个 Markdown：front matter 并入 metadata，每段带 heading_path 祖先链
$kb->ingest((new MarkdownLoader(['category' => 'faq']))->load('/docs/faq.md'));

// 配置化构建
$loader = RelayFactory::documentLoader([
    'type' => 'directory',       // text | markdown | html | directory
    'metadata' => ['category' => 'docs'],
    'recursive' => true,
    'extensions' => ['md' => 'markdown', 'html' => 'html', 'txt' => 'text'],
]);
$kb->ingest($loader->load('/path/to/docs'));
```

加载器的完整行为（front matter 解析、`heading_path` 祖先链、代码块防误切、扩展名映射）
见 [document-loaders.md](./document-loaders.md)；离线示例 [`examples/document-loaders.php`](../../examples/document-loaders.php)。

## 6. 切分策略

内置两种切分器（都按 Unicode 字符长度计算，中文不会被切坏）：

```php
use Relay\Retrieval\CharacterTextSplitter;
use Relay\Retrieval\RecursiveTextSplitter;

// 1) 固定窗口 + 窗口后半段优先找换行/句号断点
$splitter = new CharacterTextSplitter(800, 100);

// 2) v2.5.0 推荐：递归字符切分——段落 → 换行 → 句子标点 → 空格 → 硬切，
//    尽量保持自然段完整，相邻切片带 overlap
$splitter = new RecursiveTextSplitter(
    800,    // chunk_size
    100,    // chunk_overlap：相邻切片重叠，避免答案跨边界被切开
    null,   // separators（可选）：自定义分隔符优先级
    null    // length_function（可选）：fn(string $text): int，可按 token 估算
);

$kb = new KnowledgeBase($embedder, $store, $splitter, 'faq');
```

配置化构建同样支持：

```php
'splitter' => ['type' => 'recursive', 'chunk_size' => 800, 'chunk_overlap' => 100],
```

自定义切分实现 `Relay\Contracts\TextSplitter` 即可（比如按 Markdown 标题切）。每个切片都会
继承原文档的 metadata，并补上 `source` 和 `chunk_index`。切分器与向量库的更完整说明见
[vector-stores.md](./vector-stores.md)。

## 6.1 增量入库与向量缓存（v2.12.0）

重复入库同一批文档时，没有变化的 chunk 不应该再花钱调用 embedding、也不应该重复写向量库。这里有两层独立能力，可以单用也可以叠加：

| 层 | 作用 | 入口 |
| --- | --- | --- |
| `CachedEmbedder` | 文本级向量缓存：同一段文本命中缓存、不发请求（跨来源/跨知识库/跨进程共享） | `new CachedEmbedder($embedder, $store)` 或 embedder 配置 `'cache' => [...]` |
| `KnowledgeBase` 增量入库 | chunk 级清单：正文 + metadata 指纹没变的 chunk **整个跳过**（连 embed 都不调用、也不 upsert），并清理陈旧 chunk | 构造参数 `$ingestStore` / `$ingestOptions`，工厂键 `ingest_store` / `ingest_options` |

```php
use Relay\Retrieval\ArrayCache;
use Relay\RelayFactory;

$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'name' => 'siliconflow',
        'api_key' => 'sk-...',
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
        // 文本级向量缓存（跨进程建议 redis）：
        'cache' => ['store' => 'redis', 'ttl' => null, 'prefix' => 'relay:embedding:'],
    ],
    'vector_store' => ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333',
                       'collection' => 'my_knowledge', 'vector_size' => 1024],
    'ingest_store' => 'redis',          // 增量清单存储；省略时回退 bm25_store
    'ingest_options' => [
        // 'incremental' => true,        // 默认 null=自动：有存储即开启；false 强制关闭
        // 'manifest_key' => 'relay:kb:ingest:faq',
        // 'manifest_ttl' => null,       // 秒；null = 不过期
    ],
]);
```

手动构造（追加在 `$bm25Options` 之后的两个参数）：

```php
new KnowledgeBase($embedder, $store, $splitter, 'faq', 5, 0.01,
    $bm25Store, '', [], $ingestStore, ['incremental' => true]);
```

### 行为

- **指纹**：`sha1(text . "\0" . canonicalJson(metadata))`。正文或 metadata 任一变化即视为变更；`source` / `chunk_index` 注入后再计算，metadata 关联键顺序不影响指纹。
- **跳过**：指纹与清单一致的 chunk 不进入 `embed()`、不 `upsert`；但仍然进入进程内 `documentRows` 与 BM25 索引，所以新进程做一次增量入库后 `documents()` / 混合检索依旧完整。
- **写入范围**：只 embed / upsert 新增或变更的 chunk；文档变短或清空时删除陈旧 chunk（向量库 + BM25 + 清单项一起清理）。
- **metadata 只变、正文不变**：会重写 payload；配合 `CachedEmbedder` 时 embed 命中缓存、**不产生 provider 调用**。
- **报告**：`ingestWithReport($documents)` 返回 `IngestReport`：`total` / `written` / `skipped` / `removed`（`toArray()` 同名字段）；`ingest()` 仍返回 `int`，含义为**本次实际写入的 chunk 数**（全部未变时为 0）。
- **开关解析**：显式 `ingest_store` > 回退 `bm25_store` > 都没有则默认关闭。传 `'incremental' => true` 且没有存储时清单只存在当前实例内存中（不持久化）；`'incremental' => false` 强制全量。
- **重置**：`resetIngestState(?string $source = null): int` 删除全部或指定来源的指纹并返回删除条数——**当你在 `KnowledgeBase` 之外清空/重建向量库时调用它**，否则下一次入库会以为数据还在而跳过。
- **清单**：键 `relay:kb:ingest:<index>`（可改 `manifest_key`），内容只有 `source => chunkId => fingerprint`，不含正文与向量；损坏或缺失按空清单处理，退化为全量入库。
- **并发**：清单为读改写，best-effort；并发写同一索引丢失的条目只会让下次多算一遍（不丢数据）。清单与向量库是两套状态，外部直接改向量库同样需要 `resetIngestState()`。
- **清单 TTL**：`manifest_ttl` 过期后旧指纹消失，下一次入库按全量处理（安全方向）。

离线示例：[`examples/incremental-ingest.php`](../../examples/incremental-ingest.php)（首次入库 → 重复入库 0 写入 → 改一段只算一段 → metadata 变更复用向量 → 删一段清理 → reset 后全量重建）。

## 7. 参数与生产注意

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `chunk_size` | 800 | 切片字符数。太小丢上下文，太大噪声多 |
| `chunk_overlap` | 100 | 相邻切片重叠字符数，防答案被切开 |
| `top_k` | 5 | 每次检索返回的切片数 |
| `min_score` | 0.01 | 相似度下限；默认已过滤完全无关的正交结果 |
| `index` | `default` | 命名空间。多知识库共用一个 Milvus collection 时必填不同值 |

- **重新入库**：id 用 `sha1(index + source + chunk_index)` 生成，同一文档重复 ingest 是覆盖；文档变短或清空时，旧切片会从向量库和 BM25 索引删除。配置了 `bm25_store` 时，重启后也能根据持久化索引识别旧切片；未配置持久化索引时，跨进程清理范围限于当前进程已知的文档行。
- **维度一致**：`min_score` 的余弦相似度与向量维度无关，但 embedder 和向量库的 `dimension` 必须一致（Milvus 建表时定死）。
- **DeepSeek 没有 embeddings 接口**：生成继续用 DeepSeek，向量化换智谱 / 硅基流动 / 百炼 / Ollama。
- **空检索结果**：默认会把问题原样发给模型并带上“资料不足说不知道”的 system 提示；生产环境可设 `on_empty=refuse`，无资料时直接本地拒答，节省一次模型调用并避免自由发挥。

## 8. 相关文档

- [文档加载器](./document-loaders.md) — 文件/目录 → Document，按结构切分
- [Embeddings](../rag/embeddings.md) — 配置任意 OpenAI 兼容向量化端点
- [检索缓存](./retrieval-cache.md) — 归一化 + 结果缓存
- [语义相似缓存](./semantic-cache.md) — 基于相似度的缓存
- [Milvus 部署](./milvus-deployment.md) — 生产向量库部署
- [向量库与切分器](./vector-stores.md) — QdrantVectorStore / PgVectorStore / RecursiveTextSplitter
- [增量入库示例](../../examples/incremental-ingest.php) — 指纹清单 + 向量缓存：改一段只算一段
- [框架接入](../frameworks.md) — 各框架怎么拿到 `$ai` / `$kb`
