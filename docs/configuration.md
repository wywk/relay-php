# 配置参考

> `RelayFactory::fromArray()` 与 Laravel / Symfony / `config/relay.php` 模板共用同一套配置键。所有键均可省略（除 `providers`），省略时使用默认值。

## 完整示例

```php
use Relay\RelayFactory;

$relay = RelayFactory::fromArray([
    'providers' => [
        [
            'name' => 'deepseek',
            'api_key' => getenv('DEEPSEEK_API_KEY'),
            'base_uri' => 'https://api.deepseek.com/v1',
            // 'type' => 'openai',        // 默认，可省略
            // 'client' => $guzzleClient,  // 可选，省略时用内建 cURL 传输
        ],
        [
            'name' => 'claude',
            'type' => 'anthropic',        // Anthropic 协议必须显式声明
            'api_key' => getenv('ANTHROPIC_API_KEY'),
            'base_uri' => 'https://api.anthropic.com/v1',
        ],
    ],
    'chain' => ['deepseek', 'claude'],  // 省略时按 providers 声明顺序
    'max_retries' => 2,
    'retry_delay_ms' => 300,
    'retry_strategy' => 'exponential',  // 或配置数组 / 策略实例
    'failure_threshold' => 3,
    'reset_timeout_ms' => 30000,
    'circuit_store' => ['type' => 'redis', 'host' => '127.0.0.1'],  // 可选：熔断状态跨请求共享
    'max_retry_after_ms' => 60000,  // 可选：429 Retry-After 上限，0 = 不限
    'auto_trim' => true,            // 可选：上下文超长时裁剪历史并重试（见 reliability.md）
    'response_cache' => [           // 可选：响应缓存（精确默认；见 response-cache.md）
        'store' => 'redis',
        'ttl' => 3600,
        // 'chat_json' => true,     // v2.8.0：缓存 chatJson() 结果（默认关闭）
        // 'stream' => true,        // v2.8.0：缓存并回放 stream()（默认关闭）
        // v2.17.0：包一层语义缓存（先精确、再 embedding 相似；见 semantic-response-cache.md）
        // 'semantic' => [
        //     'embedder' => ['name' => 'embedding', 'api_key' => '...', 'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
        //     'vector_store' => ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333', 'collection' => 'response_cache'],
        //     'threshold' => 0.93,
        //     'top_k' => 3,
        //     'ttl' => 3600,
        // ],
    ],
    'timeout' => 30,
    'middleware' => [
        ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],
    ],
    'on_retry' => function (string $provider, int $attempt, Throwable $e, int $delayMs): void { /* ... */ },
    'on_fallback' => function (string $from, ?string $to, ?Throwable $e): void { /* ... */ },
    'logger' => $psr3Logger,
]);

$chain = RelayFactory::defaultChain($config); // 从同一份配置取出默认链
$response = $relay->chat($chain, $request);
```

## 顶层配置键

| 键 | 类型 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `providers` | `list<array>` | **必填** | provider 定义列表，见下表 |
| `chain` | `list<string>` | providers 声明顺序 | 默认降级链；调用时可传别的链 |
| `max_retries` | `int` | `2` | 每个 provider 内部的最大重试次数 |
| `retry_delay_ms` | `int` | `300` | 线性重试的固定延迟（毫秒）；选 exponential 时作为默认 base |
| `retry_strategy` | `string\|array\|RetryStrategy` | `'linear'` | 重试策略，见下节 |
| `failure_threshold` | `int` | `0`（关闭） | 连续失败达到该值触发熔断；`0` 表示禁用 |
| `reset_timeout_ms` | `int` | `30000` | 熔断后的冷却时间（毫秒），到期放一次试探请求 |
| `circuit_store` | `CacheStore\|string\|array` | `null` | 可选；熔断状态持久化后端（实例 / 类型串 / 配置数组，走 `CacheStoreFactory`）。仅在 `failure_threshold > 0` 时构建，见 [reliability.md](./reliability.md) |
| `max_retry_after_ms` | `int` | `0`（不限） | 429 服务端 `Retry-After` 提示的毫秒上限，防止异常长等待挂死请求 |
| `json_repair` | `bool\|array` | `false`（关闭） | `chatJson()` 的 JSON 自动修复：本地清洗 + 可选 repair prompt 回灌，见 [getting-started](./getting-started.md#结构化输出) |
| `auto_trim` | `bool\|array` | `false`（关闭） | 上下文超长时自动裁剪历史并重试：`true` 或 `['max_attempts' => 2, 'trimmer' => callable]`，见 [reliability.md](./reliability.md) 第九节 |
| `response_cache` | `ResponseCacheInterface\|CacheStore\|array` | `null`（关闭） | 响应缓存：`['store' => CacheStoreFactory 规格, 'ttl' => 3600, 'prefix' => 'relay.response.', 'allow_any_temperature' => false, 'chat_json' => false, 'stream' => false, 'stream_replay_chunk_size' => 200]`；`chat_json` / `stream` 默认关闭，见 [response-cache.md](./response-cache.md)。v2.17.0 起可加 `'semantic' => ['embedder' => ..., 'vector_store' => ..., 'threshold' => 0.93, 'top_k' => 3, 'ttl' => 3600, ...]` 包一层语义缓存，见 [semantic-response-cache.md](./semantic-response-cache.md) |
| `timeout` | `float` | `30.0` | 请求总超时秒数（流式也算在内），交给内建 cURL 或你传入的 client |
| `middleware` | `list<mixed>` | `[]` | 中间件管道，按顺序应用，见下节 |
| `guards` | `list<mixed>` | `[]` | 限流 / 预算护栏：`['type' => 'rate_limit'\|'budget', ...]` 或 `Guard` 实例，见 [guardrails.md](./guardrails.md) |
| `on_retry` | `callable` | `null` | `fn(string $provider, int $attempt, Throwable $e, int $delayMs)` |
| `on_fallback` | `callable` | `null` | `fn(string $from, ?string $to, ?Throwable $e)`；`$to === null` 表示链耗尽 |
| `logger` | `LoggerInterface` | `null`（静默） | PSR-3；事件名 `relay.chat.ok` / `relay.chat.retry` / `relay.circuit.*` / `relay.hook.error` |
| `trace_sinks` | `list<mixed>` | `[]` | 终端 trace 落盘：`['type' => 'jsonl'\|'logger', ...]`、`TraceSink` 实例或 callable；条目可加 `'redact' => true` 在写盘前脱敏 PII，见 [observability.md](./observability.md) |
| `retrieval_cache` | `array` | — | RAG 检索缓存配置，**不传入 `fromArray()`**，用 `RelayFactory::cachedRetriever()` 单独构建，见下节 |

RAG 侧还有四个独立构建器（同样不进 `fromArray()`）：`semanticRetriever()` / `knowledgeBase()` / `documentLoader()` / `embedder()`，配置键见下文末尾三节。

## provider 配置键

| 键 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| `name` | `string` | ✓ | 链里引用的名字，如 `'deepseek'` |
| `api_key` | `string` | ✓ | 非空（`ollama` 可省略） |
| `base_uri` | `string` | 视 type | `openai`/`anthropic`/`ollama` 必填（OpenAI-compatible / Anthropic 填到 `/v1`）；`gemini` 默认 `https://generativelanguage.googleapis.com`；`azure` 可用 `resource` 或完整部署地址 |
| `type` | `string` | | `'openai'`（默认）/ `'anthropic'` / `'ollama'` / `'gemini'`（别名 `google`）/ `'azure'`；详见 [providers.md](./providers.md) |
| `headers` | `array` | | 自定义请求头（大小写不敏感覆盖默认头；值为 `null` 移除默认头），如 `['X-Tenant' => 'acme']` |
| `query` | `array` | | 追加到请求 URL 的查询参数（`openai`/`ollama`），如 `['api-version' => '...']` |
| `anthropic_version` | `string` | | `anthropic` 专用，默认 `2023-06-01` |
| `resource` / `deployment` / `api_version` | `string` | | `azure` 专用：资源名（拼 `https://<resource>.openai.azure.com`）、部署名、`api-version`（默认 `2024-10-21`） |
| `client` | `Transport\|array\|ClientInterface` | | 自定义 HTTP 客户端：任意 `Relay\Http\Transport`、Guzzle client、PSR-18 client，或 **cURL 网络选项数组**（`proxy` / `ca_bundle` / `verify` / `follow_redirects` / `timeout` / `curl_options` 等，v2.13.0）；省略时用内建 cURL。见 [http-transport.md](./http-transport.md) |

被 OpenAI-compatible 协议覆盖的服务：OpenAI、DeepSeek、通义（DashScope compatible-mode）、Moonshot、智谱、本地 Ollama / vLLM；另有 `type => 'azure'` 预设（Azure OpenAI）。原生协议支持 Anthropic Messages（`anthropic`）与 Google Gemini（`gemini`），均支持流式与工具调用。

## `retry_strategy` 取值

| 形式 | 行为 |
| --- | --- |
| 省略 / `'linear'` | 固定延迟 = `retry_delay_ms`（与历史行为一致） |
| `'exponential'` | `300 × 2^attempt`（base 取 `retry_delay_ms`），封顶 30s，±20% jitter |
| `['type' => 'exponential', 'base_delay_ms' => 500, 'multiplier' => 2.0, 'max_delay_ms' => 30000, 'jitter_ratio' => 0.2]` | 指数退避，全部参数可调 |
| `RetryStrategy` 实例 | 完全自定义，实现 `delayMs(int $attempt, ?Throwable $error): int` |

**429 例外**：响应带 `Retry-After` 时，服务端指定值永远覆盖策略延迟；若配置了 `max_retry_after_ms`，会先被 clamp 到该上限。详见 [docs/reliability.md](./reliability.md)。

## `middleware` 条目形式

| 形式 | 说明 |
| --- | --- |
| `Middleware` 实例 | 原样使用 |
| 任意 `callable` | 包装成 `CallbackMiddleware`；签名 `fn(ChatRequest $r, callable $next): ChatRequest` |
| `['type' => 'redaction', 'preset' => 'common']` | 内置规则：手机号 / 邮箱 / 身份证号 |
| `['type' => 'redaction', 'rules' => ['/regex/' => '[MASKED]']]` | 自定义规则，与 preset 合并（rules 优先） |
| `['type' => 'redaction', 'include_system' => false]` | 跳过 system 消息不脱敏（默认 `true`，即 system 也脱敏） |
| `['type' => 'callback', 'handler' => $callable]` | 同 callable 形式的数组写法 |

中间件按注册顺序应用，作用于 `chat()` / `stream()` / `chatJson()` / `batch()` 的每一路请求。

## `guards` 条目形式

| 形式 | 说明 |
| --- | --- |
| `Guard` 实例 | 原样使用 |
| `['type' => 'rate_limit', 'capacity' => 10, 'refill_per_second' => 1.0]` | 令牌桶：`capacity` 为突发上限，`refill_per_second` 为长期速率；可选 `store` / `key_prefix` / `per_model` |
| `['type' => 'budget', 'limit' => 5.0, 'period' => 'day']` | 花费上限（USD）；`period` 取 `total` / `day` / `month`（UTC 归零）；可选 `prices` / `store` / `key_prefix` |

护栏在每次 provider 尝试前后运行，`chat` / `stream` / `chatJson` / `AgentRunner` 全部生效。被节流的 provider 会降级到下一个；预算耗尽则整体中止。详见 [guardrails.md](./guardrails.md)。

## 与 `new Relay()` 构造参数的对应

`new Relay(maxRetries, retryDelayMs, ?LoggerInterface, failureThreshold, resetTimeoutMs, ?RetryStrategy)` 与配置键一一对应；provider、middleware、guards、hooks 只能通过 `addProvider` / `addMiddleware` / `addGuard` / `onRetry` / `onFallback` 运行时注册；`auto_trim` 与 `response_cache` 分别用 `autoTrim($config)` / `responseCache(new ResponseCache($store, $options))` 挂到手动构造的实例上。手动构造适合一次性脚本，生产建议统一走 `RelayFactory`。

- `auto_trim`：`true` 或 `['max_attempts' => 2, 'trimmer' => callable(array $messages, int $round): array]`；细节与裁剪规则见 [reliability.md](./reliability.md) 第九节。
- `response_cache`：`ResponseCacheInterface` 实例（`ResponseCache` / `SemanticResponseCache`）、`CacheStore` 实例，或 `['store' => CacheStoreFactory 规格, 'ttl' => ?int, 'prefix' => string, 'allow_any_temperature' => bool, 'chat_json' => bool, 'stream' => bool, 'stream_replay_chunk_size' => int, 'semantic' => [...]]`；v2.8.0 的 `chat_json` / `stream` 默认关闭，批量失效用 `forgetAll()` / `forgetModel()` / `forgetChain()`；细节与边界见 [response-cache.md](./response-cache.md) 与 [semantic-response-cache.md](./semantic-response-cache.md)。

## `retrieval_cache`（RAG 检索缓存）

检索缓存独立于 Relay 实例，用 `RelayFactory::cachedRetriever()` 构建（完整说明见 [docs/retrieval-cache.md](./rag/retrieval-cache.md)）：

```php
use Relay\RelayFactory;

$cached = RelayFactory::cachedRetriever([
    'inner' => function (string $query, array $options): array {
        return $kb->search($query, $options);   // 你的检索实现（必填）
    },
    'store' => null,          // CacheStore 实例（RedisCacheStore / LaravelCacheStore /
                              // ThinkCacheStore / SimpleCacheStore）；Laravel 桥接下为
                              // Laravel 缓存 store 名（如 'redis'）；null = 内存 ArrayCache
    'index' => 'faq',         // 命名空间，参与缓存键
    'ttl' => 300,             // 缓存秒数；0 = 不过期
    'cache_empty' => false,   // 是否缓存空结果（默认不缓存，防负面缓存）
    'normalizer' => [         // QueryNormalizer 选项，全部可省略
        'strip_punctuation' => false,
        'synonyms' => ['怎么做' => '如何'],
        'steps' => [],        // 自定义 callable(string): string 步骤
    ],
    'on_cache_hit' => null,   // fn(string $index, string $key, string $query, array $results)
    'on_cache_miss' => null,  // fn(string $index, string $key, string $query)
]);

$results = $cached->retrieve('怎么退货？', ['top_k' => 5]);
$cached->invalidate('faq');   // 知识库更新后主动失效
$cached->getStats();          // hits / misses / writes / hit_rate
```

## `semanticRetriever()`（语义相似缓存）

近似重复的提问（换了措辞、错别字）直接返回缓存结果。独立构建，完整说明见 [docs/rag/semantic-cache.md](./rag/semantic-cache.md)：

```php
use Relay\RelayFactory;

$semantic = RelayFactory::semanticRetriever([
    'inner' => $kb->retriever(),   // 必填：真实检索逻辑（Retriever 或 callable）
    'embedder' => [                // 必填：EmbeddingProvider 实例或 embedder() 配置数组
        'name' => 'siliconflow',
        'api_key' => getenv('SILICONFLOW_API_KEY'),
        'base_uri' => 'https://api.siliconflow.cn/v1',
        'model' => 'BAAI/bge-m3',
    ],
    'vector_store' => null,        // null = 内存实现；Milvus / Qdrant / PgVector 见下
    'index' => 'default',          // 命名空间（统计/钩子用）
    'threshold' => 0.92,           // 余弦相似度门槛（0..1），高于它才算命中
    'top_k' => 1,
    'ttl' => 300,                  // 秒；0 = 不过期
    'cache_empty' => false,        // 是否缓存空结果
    // 钩子：on_semantic_hit / on_semantic_miss / on_semantic_error
]);
```

`vector_store` 传 Milvus（语义缓存建议独立 collection，与知识库分开）：

```php
'vector_store' => ['type' => 'milvus', 'base_uri' => 'http://127.0.0.1:19530',
                   'token' => 'root:Milvus', 'collection' => 'relay_semantic',
                   'dimension' => 1024, 'auto_create' => true],
```

其他后端（v2.5.0 起）：

```php
// Qdrant REST（零新增依赖，经内建 HTTP 传输）
'vector_store' => ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333',
                   'collection' => 'relay_semantic', 'api_key' => '',
                   'vector_size' => 1024, 'auto_create' => true],

// PostgreSQL + pgvector（PDO；或提供 dsn/username/password）
'vector_store' => ['type' => 'pgvector', 'pdo' => $pdo,
                   'table' => 'relay_semantic', 'dimensions' => 1024],
```

细节见 [vector-stores.md](./rag/vector-stores.md)。

embedding 或向量库异常时自动降级走 `inner`，主流程不受影响。命中/未命中统计：`$semantic->getStats()`。

## `knowledgeBase()`（知识库）

文档 → 切分 → 向量化 → 检索 → 生成的一条龙，配置说明见 [docs/rag/knowledge-base.md](./rag/knowledge-base.md)：

```php
use Relay\RelayFactory;

$kb = RelayFactory::knowledgeBase([
    'embedder' => [...],           // 必填，同上
    'vector_store' => null,        // null = 内存实现；或 Milvus / Qdrant / PgVector 配置（见上节）
    'splitter' => [                // 兜底切长段；省略时默认 character 800/100
        'type' => 'recursive',     // v2.5.0：递归切分；也可用 'character'
        'chunk_size' => 800,
        'chunk_overlap' => 100,
        // 'separators' => ["\n\n", "\n", '。', ' '],  // 可选
    ],
    'index' => 'faq',              // 共享一个向量库时的命名空间
    'top_k' => 5,                  // 检索条数
    'min_score' => 0.3,            // 相似度下限，过滤无关结果
    'bm25_store' => 'redis',       // 可选：BM25 索引持久化
    'ingest_store' => 'redis',     // v2.12.0：增量入库清单存储（省略时回退 bm25_store）
    'ingest_options' => [          // v2.12.0
        // 'incremental' => true,   // null=自动（有存储即开启）/ false=强制全量
        // 'manifest_key' => 'relay:kb:ingest:faq',
        // 'manifest_ttl' => null,
    ],
]);

$kb->ingest($documents);          // Document[]；重复 id 覆盖不重复；开启增量后返回本次写入数
$kb->ingestWithReport($documents); // v2.12.0：返回 IngestReport（total / written / skipped / removed）
$kb->ingestText('纯文本内容', ['category' => 'faq']);
$results = $kb->search('怎么退货？');
$retriever = $kb->retriever();    // 标准 Retriever，可套任何缓存层
```

## `documentLoader()`（文档加载器）

把文件/目录读成语义完整的 `Document[]`，交给 `ingest()` 兜底切分，见 [docs/rag/document-loaders.md](./rag/document-loaders.md)：

| 键 | 适用类型 | 默认值 | 说明 |
| --- | --- | --- | --- |
| `type` | 全部 | `'text'` | `'text'` / `'markdown'` / `'html'` / `'pdf'` / `'docx'` / `'json'` / `'jsonl'` / `'csv'` / `'directory'`（别名 `txt` `md` `word` `ndjson` `dir`） |
| `metadata` | 全部 | `[]` | 合并进每个 Document 的元数据（如 `['category' => 'docs']`） |
| `loader` | 全部 | — | 直接传 `DocumentLoader` 实例，其余键忽略 |
| `recursive` | `directory` | `true` | 是否递归子目录 |
| `extensions` | `directory` | `md/html/txt` | 扩展名 → type 映射，如 `['md' => 'markdown', 'pdf' => 'pdf']`；未列出的扩展名跳过 |
| `driver` | `pdf` / `docx` | `'auto'` | pdf: `auto`/`smalot`/`pdftotext`；docx: `auto`/`phpword` |
| `split_pages` | `pdf` | `true` | true 每页一个 Document（带 `page`/`page_count`）；false 合并 |
| `pdftotext_bin` | `pdf` | `'pdftotext'` | pdftotext CLI 路径或命令名 |
| `timeout` | `pdf` | `30` | pdftotext CLI 超时秒数 |
| `extractor` | `pdf` / `docx` | — | 自定义提取 callable，优先于 driver（测试或换其他解析库） |
| `format` | `json` | `'auto'` | `auto` / `json` / `jsonl` |
| `text_field` | `json` / `jsonl` | — | 指定字段作为正文（缺省整条记录渲染为 `key: value` 行） |
| `text_fields` | `csv` | 全部列 | 只渲染这些列（按给定顺序） |
| `id_field` | `json` / `jsonl` / `csv` | — | 写入 `metadata['id']` |
| `metadata_fields` | `json` / `jsonl` / `csv` | `[]` | 指定字段/列复制到 metadata |
| `delimiter` / `enclosure` / `escape` | `csv` | `,` / `"` / `\` | 单字符分隔符、包裹符、转义符 |
| `header` | `csv` | `true` | false 时列名为 `column_1..` |
| `input_encoding` | `csv` | `'UTF-8'` | 如 `GBK` / `GB18030`，自动转 UTF-8 |
| `skip_empty` | `csv` | `true` | 跳过全空行 |

```php
$loader = RelayFactory::documentLoader(['type' => 'directory', 'metadata' => ['category' => 'faq']]);
$kb->ingest($loader->load('/path/to/docs'));
```

## `embedder()` 可靠性包装（v2.8.0）

`RelayFactory::embedder(['type' => 'reliable', 'providers' => [...]])` 会构建 `ReliableEmbedder`：按顺序重试与降级、429 `Retry-After`（可钳制）、401/400 不重试同 provider、可选熔断与跨进程状态；`knowledgeBase()` / `semanticRetriever()` / `'semantic_cache'` 的 `embedder` 配置直接支持该形态。

```php
'embedder' => [
    'type' => 'reliable',
    'providers' => [
        ['name' => 'primary', 'api_key' => 'sk-...', 'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
        ['name' => 'backup', 'api_key' => 'sk-...', 'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1', 'model' => 'text-embedding-v3'],
    ],
    'max_retries' => 2,
    'retry_delay_ms' => 300,
    'retry_strategy' => 'exponential',  // 或 'linear' / 配置数组 / RetryStrategy / callable
    'max_retry_after_ms' => 60000,
    'failure_threshold' => 5,           // 0 = 关闭熔断
    'reset_timeout_ms' => 30000,
    'circuit_store' => 'redis',         // 可选：跨进程共享熔断状态
],
```

完整参数与行为规则见 [docs/rag/embeddings.md](./rag/embeddings.md#七可靠性包装reliableembeddev280)。

## `embedder()` 缓存包装（v2.12.0）

任意 embedder 配置（含 `type => reliable` 的每个叶 provider）支持 `cache` 键，构建 `CachedEmbedder`：文本级向量缓存，重复文本不再调用 embedding 接口。

```php
// 普通 provider
'embedder' => [
    'name' => 'siliconflow', 'api_key' => 'sk-...',
    'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3',
    'cache' => ['store' => 'redis', 'ttl' => null, 'prefix' => 'relay:embedding:']
        // 或直接传 CacheStore 实例 / CacheStoreFactory 规格字符串
],
// Reliable：顶层 cache 自动分别包到每个叶 provider（不会混主备向量空间）
'embedder' => [
    'type' => 'reliable',
    'cache' => ['store' => 'redis'],
    'providers' => [ [...], [...] ],
],
```

`cache` 的数组形态：`store`（CacheStore 实例或 `CacheStoreFactory` 规格，必填）、`ttl`（秒，null 不过期）、`prefix`（默认 `relay:embedding:`）、`namespace`（默认取 embedder 的 `cacheNamespace()` / `name()`）、`logger`（PSR-3）。行为、fail-open 与 `ReliableEmbedder` 组合顺序见 [docs/rag/embeddings.md](./rag/embeddings.md#八缓存包装cachedembeddev2120)。

## cURL 传输网络选项（v2.13.0）

任意接受 `client` 的地方（provider / embedder / Cohere reranker / Milvus·Qdrant 向量库 / OTLP sink）都可以传选项数组，构建带网络选项的内建 `CurlTransport`：

```php
'client' => [
    'proxy' => 'http://10.0.0.1:8080',       // 代理 URL（支持 socks5h://）
    'proxy_auth' => 'user:pass',              // 可选：代理认证
    'verify' => true,                         // TLS 证书/主机校验，默认 true
    'ca_bundle' => '/etc/ssl/certs/ca.pem',   // 自定义 CA PEM（构造时校验存在）
    'follow_redirects' => false,              // 默认 false
    'max_redirects' => 5,
    'connect_timeout' => 10,                  // 建连秒数
    'timeout' => 60,                          // 覆盖 provider 的 timeout 参数
    'user_agent' => 'my-app/1.0',
    'curl_options' => [CURLOPT_TCP_KEEPALIVE => 1],   // 高级逃生口
],
```

完整选项表与校验规则见 [docs/http-transport.md](./http-transport.md#五curl-网络选项代理--ca--tls--重定向v2130)。
