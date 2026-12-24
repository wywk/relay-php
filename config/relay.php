<?php

// Template for config/relay.php in a Laravel app (published via vendor:publish),
// and a reference for Symfony packages/relay.yaml and plain PHP apps.

return [
    // OpenAI-compatible providers, tried by chain order on failure.
    'providers' => [
        [
            'name' => 'deepseek',
            'api_key' => env('DEEPSEEK_API_KEY', ''),
            'base_uri' => 'https://api.deepseek.com/v1',
        ],
        [
            'name' => 'qwen',
            'api_key' => env('DASHSCOPE_API_KEY', ''),
            'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1',
        ],
        // Anthropic Claude (protocol mapped by Relay\Providers\AnthropicProvider):
        // [
        //     'name' => 'claude',
        //     'type' => 'anthropic',
        //     'api_key' => env('ANTHROPIC_API_KEY', ''),
        //     'base_uri' => 'https://api.anthropic.com/v1',
        // ],
        // v2.13.0: network options for the built-in cURL transport (proxy / private CA / redirects):
        // 'client' => ['proxy' => 'http://10.0.0.1:8080', 'ca_bundle' => '/etc/ssl/certs/corp.pem',
        //              'verify' => true, 'follow_redirects' => false, 'timeout' => 60],
        // Local Ollama (OpenAI-compatible /v1; no api_key required):
        // [
        //     'name' => 'ollama',
        //     'type' => 'ollama',
        //     'base_uri' => 'http://127.0.0.1:11434/v1',
        // ],
        // Google Gemini native protocol (v2.9.0; base_uri optional):
        // [
        //     'name' => 'gemini',
        //     'type' => 'gemini',
        //     'api_key' => env('GEMINI_API_KEY', ''),
        //     // 'headers' => ['X-Tenant' => 'acme'],
        // ],
        // Azure OpenAI preset (v2.9.0): deployment URL + api-version + api-key header
        // [
        //     'name' => 'azure',
        //     'type' => 'azure',
        //     'api_key' => env('AZURE_OPENAI_KEY', ''),
        //     'resource' => 'my-resource',
        //     'deployment' => 'gpt-4o-mini',
        //     // 'api_version' => '2024-10-21',
        // ],
        // Any provider accepts custom headers (case-insensitive merge; null removes a default):
        // 'headers' => ['X-Tenant' => 'acme', 'X-Gateway-Signature' => 'sig'],
    ],

// Explicit chain; defaults to the provider order above.
'chain' => ['deepseek', 'qwen'],

// Default model for the AI facade (Relay\AI::ask / askStream / askJson / askBatch).
// Override it per call with the $model argument; see docs/frameworks.md.
'model' => 'deepseek-chat',

// Retries per provider. retry_delay_ms is the fixed delay, and also the
    // base when an exponential strategy is selected.
    'max_retries' => 2,
    'retry_delay_ms' => 300,

    // Backoff strategy: 'linear' (default, fixed delay) or 'exponential'
    // (base * multiplier^attempt with jitter). Can also be a RetryStrategy
    // instance or a config array, e.g.:
    // 'retry_strategy' => [
    //     'type' => 'exponential',
    //     'base_delay_ms' => 300,
    //     'multiplier' => 2.0,
    //     'max_delay_ms' => 30000,
    //     'jitter_ratio' => 0.2,
    // ],
    'retry_strategy' => 'linear',

    // Circuit breaker: 0 disables. N consecutive failures skip the provider
    // for reset_timeout_ms, then one probe request is allowed.
    'failure_threshold' => 3,
    'reset_timeout_ms' => 60000,

    // Optional: persist breaker state across requests/processes so the circuit
    // survives PHP-FPM's per-request Relay rebuild. Accepts a CacheStore
    // instance, a type string ('array'/'redis'/...) or a config array — same
    // shapes as CacheStoreFactory::create(). Only built when failure_threshold > 0.
    // Each process handling a request must share the SAME store (e.g. Redis).
    // 'circuit_store' => ['type' => 'redis', 'host' => '127.0.0.1', 'prefix' => 'relay:cb:'],

    // Optional: clamp a server's 429 Retry-After hint (ms) to avoid hanging on
    // an absurd value. 0 = unlimited (server hint always wins, historical behaviour).
    // 'max_retry_after_ms' => 60000,

    // Optional: automatic history trimming when a provider rejects the prompt
    // as too long (ContextLengthException). Keeps system messages and tool
    // call/result pairs, retries the same provider without consuming retries,
    // and never counts toward the circuit breaker. See docs/reliability.md.
    // true = defaults (max_attempts 2); or ['max_attempts' => 2, 'trimmer' => callable].
    // 'auto_trim' => true,

    // Optional: exact-match response cache for Relay::chat() (zero spend on a
    // hit; skipped Guards; fail-open on store errors). Only requests with an
    // explicit temperature <= 0 are cached unless allow_any_temperature is true.
    // See docs/response-cache.md.
    // 'response_cache' => [
    //     'store' => ['type' => 'redis', 'host' => '127.0.0.1'],  // any CacheStoreFactory spec
    //     'ttl' => 3600,
    //     'prefix' => 'relay.response.',
    //     'allow_any_temperature' => false,
    //     // 'chat_json' => true,            // v2.8.0: cache chatJson() (default off)
    //     // 'stream' => true,               // v2.8.0: cache/replay stream() (default off)
    //     // 'stream_replay_chunk_size' => 200,
    //     // v2.17.0: semantic layer (exact lookup first, then embedding similarity):
    //     // 'semantic' => [
    //     //     'embedder' => ['name' => 'embedding', 'api_key' => env('EMBEDDING_API_KEY', ''), 'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
    //     //     'vector_store' => ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333', 'collection' => 'response_cache'],
    //     //     'threshold' => 0.93,
    //     //     'top_k' => 3,
    //     //     'ttl' => 3600,
    //     // ],
    // ],

    // Optional: JSON auto-repair for chatJson(). Locally cleans markdown fences,
    // trailing commas and surrounding prose (no extra model call); when still
    // invalid, optionally re-asks the model with the validation error.
    // false (default) = off. See docs/getting-started.md "结构化输出".
    // 'json_repair' => [
    //     'repair_prompt' => true,
    //     'max_repair_attempts' => 1,
    //     'trailing_commas' => true,
    //     'strip_markdown' => true,
    //     'strip_comments' => false,
    // ],

    // Request timeout in seconds (total, streaming included). Used by the
    // built-in cURL transport, or by the Guzzle client when you pass one.
    'timeout' => 30,

    // PSR-3 logger instance (Laravel: new ThinkLogAdapter-less — use the
    // framework logger directly, or Relay\Integrations\ThinkPHP\ThinkLogAdapter on TP).
    // 'logger' => app('log'),

    // Event hooks (callables). See README "事件钩子".
    // 'on_retry' => null,
    // 'on_fallback' => null,

    // Trace sinks (opt-in observability): fired once per finished CallTrace
    // on chat / stream / chatJson. When set, a trace is auto-created per call
    // even if you never pass one. See docs/observability.md.
    // 'trace_sinks' => [
    //     ['type' => 'jsonl', 'directory' => storage_path('logs/relay'), 'prefix' => 'relay'],
    //     ['type' => 'logger', 'level' => 'info'],   // uses the 'logger' above
    //     // OTLP/HTTP JSON export (OpenTelemetry Collector / Jaeger / Tempo / Datadog):
    //     // ['type' => 'otlp', 'endpoint' => 'http://127.0.0.1:4318', 'service_name' => 'my-app',
    //     //  'headers' => ['Authorization' => 'Bearer ...'], 'timeout' => 5],
    //     // or any Relay\Contracts\TraceSink instance / callable(CallTrace)
    //
    //     // Optional PII redaction before the trace is written: true = the
    //     // full PiiRules preset, or a custom ['/regex/' => 'replacement']
    //     // array. Keeps persisted traces in sync with RedactionMiddleware,
    //     // since a trace's "error" can echo the user's input back.
    //     // ['type' => 'jsonl', 'directory' => storage_path('logs/relay'), 'redact' => true],
    // ],

    // Request-level middleware pipeline, applied in order on every call.
    // Each item may be a Middleware instance, a callable, or a config array:
    // 'middleware' => [
    //     ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],
    //     ['type' => 'redaction', 'rules' => ['/\d{4}-\d{4}/' => '[MASKED]']],
    // ],
    // 'middleware' => [],

    // Call-level guards, run before/after every provider attempt. Unlike
    // middleware they can see the provider name and the actual usage, and can
    // veto a call. A throttled provider falls through to the next one; an
    // exhausted budget aborts the whole chain. See docs/guardrails.md.
    // 'guards' => [
    //     // capacity = burst, refill_per_second = sustained rate per provider.
    //     // Pass 'store' to share one bucket across workers (best effort).
    //     ['type' => 'rate_limit', 'capacity' => 60, 'refill_per_second' => 1.0],
    //     // Hard spend ceiling in USD; period = 'total' | 'day' | 'month' (UTC).
    //     ['type' => 'budget', 'limit' => 5.0, 'period' => 'day', 'prices' => [
    //         // 'gpt-4o' => ['input' => 2.50, 'output' => 10.00, 'protocol' => 'openai'],
    //     ]],
    // ],

    // Retrieval cache (RAG): normalize queries and cache retrieval results
    // so repeated / near-duplicate questions never hit the search backend.
    // Built with RelayFactory::cachedRetriever(); see docs/rag/retrieval-cache.md.
    // On Laravel, "store" is a Laravel cache store name (e.g. 'redis', or
    // null for the app default) — the bridge wraps it in LaravelCacheStore
    // automatically and app('relay.retrieval_cache') is ready to use.
    // 'retrieval_cache' => [
    //     'inner' => function (string $query, array $options): array {
    //         return $knowledgeBase->search($query, $options);
    //     },
    //     'store' => 'auto',         // 统一入口：auto / array / redis / laravel /
    //                               // hyperf / thinkphp / psr16，或 CacheStore 实例，
    //                               // 或 ['type' => 'redis', 'host' => ...] 配置数组。
    //                               // Laravel 直填缓存 store 名（如 'redis'）。
    //                               // 详见 docs/rag/cache-integrations.md
    //     'index' => 'default',      // namespace, part of the cache key
    //     'ttl' => 300,
    //     'cache_empty' => false,    // cache empty result sets
    //     'normalizer' => [
    //         'strip_punctuation' => false,
    //         'synonyms' => ['怎么做' => '如何'],
    //     ],
    //     // 'on_cache_hit'  => function (string $index, string $key, string $query, array $results) {},
    //     // 'on_cache_miss' => function (string $index, string $key, string $query) {},
    // ],

    // Embeddings (semantic cache / vector retrieval): any OpenAI-compatible
    // /embeddings endpoint. Built with RelayFactory::embedder(); see docs/rag/embeddings.md.
    // DeepSeek has NO embeddings endpoint — use e.g. SiliconFlow / Zhipu / DashScope.
    // 'embedder' => [
    //     'name' => 'siliconflow',
    //     'api_key' => 'sk-...',
    //     'base_uri' => 'https://api.siliconflow.cn/v1',
    //     'model' => 'BAAI/bge-m3',
    //     // 'dimensions' => 1024,   // optional, model-dependent
    //     // 'timeout' => 30,
    //     // v2.12.0: text-level vector cache (CachedEmbedder); also allowed on reliable providers
    //     // 'cache' => ['store' => 'redis', 'ttl' => null, 'prefix' => 'relay:embedding:'],
    // ],
    // Local Ollama embedding (no api_key; auto-selects /api/embed or /v1/embeddings):
    // 'embedder' => [
    //     'type' => 'ollama',
    //     'name' => 'ollama',
    //     'base_uri' => 'http://127.0.0.1:11434',
    //     'model' => 'bge-m3',
    // ],
    // Reliable embedding wrapper (v2.8.0): retry + fallback + optional circuit breaker.
    // 'embedder' => [
    //     'type' => 'reliable',
    //     'providers' => [
    //         ['name' => 'primary', 'api_key' => 'sk-...', 'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
    //         ['name' => 'backup', 'api_key' => 'sk-...', 'base_uri' => 'https://dashscope.aliyuncs.com/compatible-mode/v1', 'model' => 'text-embedding-v3'],
    //     ],
    //     'max_retries' => 2,
    //     'failure_threshold' => 0,       // >0 enables the per-provider circuit breaker
    //     // 'circuit_store' => 'redis',
    // ],

    // Semantic cache: embed the query, find the nearest cached query in a
    // vector store, reuse its retrieval results above a similarity threshold.
    // Built with RelayFactory::semanticRetriever(); see docs/rag/semantic-cache.md.
    // 'semantic_cache' => [
    //     'inner' => function (string $query, array $options): array {
    //         return $knowledgeBase->search($query, $options);
    //     },
    //     'embedder' => [                    // or an EmbeddingProvider instance
    //         'name' => 'siliconflow',
    //         'api_key' => 'sk-...',
    //         'base_uri' => 'https://api.siliconflow.cn/v1',
    //         'model' => 'BAAI/bge-m3',
    //     ],
    //     'vector_store' => [                // or 'memory' (in-process, zero deps)
    //         'type' => 'milvus',            // or 'qdrant' / 'pgvector' (docs/rag/vector-stores.md)
    //         'base_uri' => 'http://127.0.0.1:19530',
    //         'token' => '',                 // Authorization header (no Bearer prefix)
    //         'collection' => 'relay_semantic_cache',
    //         'dimension' => 1024,           // must match the embedding model
    //         'metric_type' => 'COSINE',
    //         // 'score_mode' => 'cosine',   // cosine | ip | identity
    //         // 'auto_create' => true,      // auto-create + load the collection
    //     ],
    //     // Qdrant example: ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333',
    //     //   'collection' => 'relay_semantic_cache', 'api_key' => '', 'vector_size' => 1024],
    //     // PgVector example: ['type' => 'pgvector', 'pdo' => $pdo, 'table' => 'relay_semantic',
    //     //   'dimensions' => 1024],
    //     'threshold' => 0.92,               // similarity gate, 0..1
    //     'top_k' => 1,
    //     'ttl' => 300,                      // 0 = no expiry
    //     // 'on_semantic_hit'  => function (string $index, string $id, float $score, string $query, array $results) {},
    //     // 'on_semantic_miss' => function (string $index, string $query, array $options) {},
    //     // 'on_semantic_error'=> function (\Throwable $e) {},
    // ],

    // Reranking: over-fetch from a retriever, re-score with a reranker, keep
    // the best top_k. Built with RelayFactory::rerankingRetriever(); see
    // docs/rag/rerank.md. Wrap in cachedRetriever()/semanticRetriever() so a
    // cache hit skips the (metered) rerank endpoint entirely.
    // 'reranking_retriever' => [
    //     'inner' => $kb->retriever(),       // Retriever or callable(query, options)
    //     'reranker' => [                    // or ['type' => 'keyword'] (zero-dep local)
    //         'type' => 'cohere',            // Cohere / SiliconFlow / Baidu / any compatible /rerank
    //         'name' => 'cohere',
    //         'api_key' => 'sk-...',
    //         'base_uri' => 'https://api.cohere.com/v2',
    //         'model' => 'rerank-v3.5',
    //         // 'timeout' => 30,
    //     ],
    //     'top_k' => 5,
    //     'over_fetch' => 4,                 // recall top_k * 4 candidates first
    //     // 'on_rerank_error' => function (\Throwable $e) {},  // degrade to vector ranking
    // ],

    // Hybrid search: fuse vector recall + BM25 keyword matches via RRF.
    // Built with RelayFactory::hybridRetriever(); see docs/rag/hybrid-search.md.
    // 'hybrid_retriever' => [
    //     'inner' => $kb->retriever(),       // semantic stage (Retriever or callable)
    //     'documents' => $kb,                // KnowledgeBase (ingested chunks) or a list of rows
    //         // 'bm25' => new \Relay\Retrieval\BM25Index($rows),  // or a prebuilt index
    //     'top_k' => 5,
    //     'over_fetch' => 4,                 // each stage recalls top_k * 4, then fuse
    //     'rrf_k' => 60,                     // RRF rank constant
    //     'vector_weight' => 1.0,            // boost one stage (e.g. 2.0 for semantic-heavy)
    //     'bm25_weight' => 1.0,
    //     // 'on_hybrid_error' => function (\Throwable $e, string $stage) {},
    // ],

    // Knowledge base: documents -> chunks -> vectors -> grounded answers.
    // Built with RelayFactory::knowledgeBase(); see docs/rag/knowledge-base.md.
    // When set, AI::askWithContext() / answerWithContext() work out of the box.
    // 'knowledge_base' => [
    //     'embedder' => [                    // same shape as 'embedder' above
    //         'name' => 'siliconflow',
    //         'api_key' => 'sk-...',
    //         'base_uri' => 'https://api.siliconflow.cn/v1',
    //         'model' => 'BAAI/bge-m3',
    //     ],
    //     'vector_store' => [                // or 'memory' (in-process, zero deps)
    //         'type' => 'milvus',            // or 'qdrant' / 'pgvector' (docs/rag/vector-stores.md)
    //         'base_uri' => 'http://127.0.0.1:19530',
    //         'token' => '',
    //         'collection' => 'my_knowledge',
    //         'dimension' => 1024,
    //         'auto_create' => true,
    //     ],
    //     // Qdrant:    ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333', 'collection' => 'my_knowledge', 'vector_size' => 1024]
    //     // PgVector:  ['type' => 'pgvector', 'pdo' => $pdo, 'table' => 'my_knowledge', 'dimensions' => 1024]
    //     // recursive = paragraph/sentence-aware splitting with overlap:
    //     'splitter' => ['type' => 'recursive', 'chunk_size' => 800, 'chunk_overlap' => 100],
    //     'index' => 'faq',                  // namespace when sharing one vector store
    //     'top_k' => 5,
    //     'min_score' => 0.01,               // filters out unrelated (orthogonal) hits
    //     // Optional durable BM25 index + tokenizer tuning:
    //     // 'bm25_store' => 'redis',
    //     // 'bm25_options' => ['k1' => 1.5, 'b' => 0.75, 'phrase_boost' => 0.15],
    //     // v2.12.0: incremental ingest manifest (defaults to bm25_store when omitted):
    //     // 'ingest_store' => 'redis',
    //     // 'ingest_options' => ['incremental' => true, 'manifest_key' => 'relay:kb:ingest:faq'],
    // ],

    // RAG advanced decorators — wrap any Retriever; see docs/rag/advanced.md.
    // Multi-turn query rewriting (needs an AI or a generator callable):
    // 'rewriting_retriever' => [
    //     'inner' => $retriever,
    //     'ai' => $ai,                       // or 'generator' => fn($q, $history) => $q
    //     'locale' => 'zh', 'max_history' => 6,
    // ],
    // Metadata filtering (over-fetch -> filter -> top_k):
    // 'metadata_filter_retriever' => [
    //     'inner' => $retriever,
    //     'where' => ['category' => 'faq'],  // or a callable predicate
    //     'top_k' => 5, 'over_fetch' => 4,
    // ],
    // Context options on AI::answerWithContext($q, ..., [], $contextOptions):
    //   ['show_source' => true, 'source_format' => '[{title}]', 'wrap_sources' => true]
];
