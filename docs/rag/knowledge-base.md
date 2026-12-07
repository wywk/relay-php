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
    'max_context_tokens' => 2000,  // 按相关性取前几条，超出即停；0 = 不限制
    'locale' => 'zh',              // 默认 zh；传 en 得到英文版引用指令
]);
// $result['sources'] 只包含真正进入 prompt 的条目，编号与 [n] 一一对应
```

资料按检索相关性排序，逐条累加 token 估算（复用 `MessageWindow::estimateTokens()`：中文一字一 token、ASCII 四字一 token），超预算即停止，且至少保留一条。默认 system 指令会要求模型用 `[n]` 标注引用来源，返回的 `sources` 已同步截断，前端渲染的脚标与模型引用对得上。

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

内置 `CharacterTextSplitter` 按 Unicode 字符切分（中文不会被切坏），优先在换行或句号处断句：

```php
$splitter = new CharacterTextSplitter(
    800,   // chunk_size
    100,   // chunk_overlap：相邻切片重叠，避免答案跨边界被切开
);

$kb = new KnowledgeBase($embedder, $store, $splitter, 'faq');
```

自定义切分实现 `Relay\Contracts\TextSplitter` 即可（比如按 Markdown 标题切）。每个切片都会
继承原文档的 metadata，并补上 `source` 和 `chunk_index`。

## 7. 参数与生产注意

| 参数 | 默认值 | 说明 |
| --- | --- | --- |
| `chunk_size` | 800 | 切片字符数。太小丢上下文，太大噪声多 |
| `chunk_overlap` | 100 | 相邻切片重叠字符数，防答案被切开 |
| `top_k` | 5 | 每次检索返回的切片数 |
| `min_score` | 0.01 | 相似度下限；默认已过滤完全无关的正交结果 |
| `index` | `default` | 命名空间。多知识库共用一个 Milvus collection 时必填不同值 |

- **重新入库**：id 用 `sha1(index + source + chunk_index)` 生成，同一文档重复 ingest 是覆盖，可以放心重跑。
- **维度一致**：`min_score` 的余弦相似度与向量维度无关，但 embedder 和向量库的 `dimension` 必须一致（Milvus 建表时定死）。
- **DeepSeek 没有 embeddings 接口**：生成继续用 DeepSeek，向量化换智谱 / 硅基流动 / 百炼 / Ollama。
- **空检索结果**：`answerWithContext()` 会把问题原样发给模型并带上"资料不足说不知道"的 system 提示，不会凭空编造上下文。

## 8. 相关文档

- [文档加载器](./document-loaders.md) — 文件/目录 → Document，按结构切分
- [Embeddings](../rag/embeddings.md) — 配置任意 OpenAI 兼容向量化端点
- [检索缓存](./retrieval-cache.md) — 归一化 + 结果缓存
- [语义相似缓存](./semantic-cache.md) — 基于相似度的缓存
- [Milvus 部署](./milvus-deployment.md) — 生产向量库部署
- [框架接入](../frameworks.md) — 各框架怎么拿到 `$ai` / `$kb`
