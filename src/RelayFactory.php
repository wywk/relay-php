<?php

declare(strict_types=1);

namespace Relay;

use Psr\Log\LoggerInterface;
use Relay\Cache\ResponseCache;
use Relay\Contracts\ResponseCacheInterface;
use Relay\Cache\SemanticResponseCache;
use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\DocumentLoader as DocumentLoaderContract;
use Relay\Contracts\Guard;
use Relay\Contracts\Middleware;
use Relay\Contracts\VectorStore as VectorStoreContract;
use Relay\Contracts\Provider as ProviderContract;
use Relay\Contracts\Reranker as RerankerContract;
use Relay\Contracts\Retriever as RetrieverContract;
use Relay\Contracts\RetryStrategy;
use Relay\Contracts\TextSplitter;
use Relay\Contracts\TraceSink;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Guard\BudgetGuard;
use Relay\Guard\RateLimitGuard;
use Relay\Middleware\CallbackMiddleware;
use Relay\Middleware\RedactionMiddleware;
use Relay\Middleware\PiiRules;
use Relay\Observability\CostEstimator;
use Relay\Observability\JsonlTraceSink;
use Relay\Observability\OtlpTraceSink;
use Relay\Observability\PsrLoggerTraceSink;
use Relay\Observability\RedactingTraceSink;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\CachedEmbedder;
use Relay\Providers\GeminiProvider;
use Relay\Providers\OllamaEmbedder;
use Relay\Providers\OpenAICompatibleEmbedder;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Providers\ReliableEmbedder;
use Relay\Retrieval\CacheStoreFactory;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\CharacterTextSplitter;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\CsvLoader;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\DocxLoader;
use Relay\Retrieval\HtmlLoader;
use Relay\Retrieval\InMemoryVectorStore;
use Relay\Retrieval\JsonLoader;
use Relay\Retrieval\MarkdownLoader;
use Relay\Retrieval\MilvusVectorStore;
use Relay\Retrieval\PdfLoader;
use Relay\Retrieval\PgVectorStore;
use Relay\Retrieval\QdrantVectorStore;
use Relay\Retrieval\RecursiveTextSplitter;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\CohereReranker;
use Relay\Retrieval\HybridRetriever;
use Relay\Retrieval\KeywordReranker;
use Relay\Retrieval\MetadataFilterRetriever;
use Relay\Retrieval\QueryRewriter;
use Relay\Retrieval\RewritingRetriever;
use Relay\Retrieval\QueryNormalizer;
use Relay\Retrieval\RerankingRetriever;
use Relay\Retrieval\SemanticCachedRetriever;
use Relay\Retrieval\TextLoader;
use Relay\Retry\ExponentialRetryStrategy;
use Relay\Retry\LinearRetryStrategy;

/**
 * Builds a Relay instance from a plain array config, so framework bridges
 * (Laravel, Symfony) and plain PHP apps share one code path.
 *
 * Config shape:
 * [
 *     'providers' => [
 *         ['name' => 'deepseek', 'api_key' => '...', 'base_uri' => 'https://api.deepseek.com/v1'],
 *         ['name' => 'qwen', 'api_key' => '...', 'base_uri' => '...', 'client' => ?ClientInterface],
 *         ['name' => 'claude', 'type' => 'anthropic', 'api_key' => '...', 'base_uri' => 'https://api.anthropic.com/v1'],
 *         ['name' => 'gemini', 'type' => 'gemini', 'api_key' => '...'],  // base_uri optional
 *         ['name' => 'azure', 'type' => 'azure', 'api_key' => '...', 'resource' => 'my-resource',
 *          'deployment' => 'gpt-4o-mini', 'api_version' => '2024-10-21'],  // or base_uri
 *         // any provider also accepts 'headers' => ['X-Tenant' => '...'] (null removes a default header)
 *     ],
 *     'chain' => ['deepseek', 'qwen'],        // optional, defaults to providers order
 *     'max_retries' => 2,
 *     'retry_delay_ms' => 300,                // fixed delay; used as exponential base when selected
 *     'retry_strategy' => 'linear',           // 'linear' | 'exponential' | RetryStrategy instance | config array
 *     'failure_threshold' => 0,               // > 0 enables the circuit breaker
 *     'reset_timeout_ms' => 30000,
 *     'circuit_store' => null,                 // optional CacheStore (instance|type|array): persists breaker state across requests
 *     'max_retry_after_ms' => 0,               // 0 = unlimited; clamps a server's Retry-After hint
 *     'json_repair' => false,                  // true | ['repair_prompt'=>true,'max_repair_attempts'=>1,'trailing_commas'=>true,...]
 *     'auto_trim' => false,                    // true | ['max_attempts'=>2,'trimmer'=>callable]: shrink history on context-length errors
 *     'response_cache' => null,                // ResponseCache|SemanticResponseCache|CacheStore|['store'=>CacheStoreFactory spec,'ttl'=>3600,'prefix'=>'relay.response.','allow_any_temperature'=>false,'chat_json'=>false,'stream'=>false,'stream_replay_chunk_size'=>200,'semantic'=>['embedder'=>..., 'vector_store'=>..., 'threshold'=>0.93, 'top_k'=>3, 'ttl'=>3600, ...]]
 *     'guards' => [                            // call-level guards: rate limiting / spend caps
 *         ['type' => 'rate_limit', 'capacity' => 10, 'refill_per_second' => 1.0,
 *          'store' => ['type' => 'redis', ...], 'per_model' => false],
 *         ['type' => 'budget', 'limit' => 5.0, 'period' => 'day', 'prices' => [...]],
 *         $guardInstance,                      // any Relay\Contracts\Guard
 *     ],
 *     'timeout' => 30,                        // request timeout seconds (cURL or Guzzle)
 *     'logger' => ?LoggerInterface,
 *     'on_retry' => ?callable(string $provider, int $attempt, Throwable $e, int $delayMs),
 *     'on_fallback' => ?callable(string $from, ?string $to, ?Throwable $e),
 *     'trace_sinks' => [                       // opt-in observability, fired on each finished CallTrace
 *         ['type' => 'jsonl', 'directory' => '/var/log/relay', 'prefix' => 'relay'],
 *         ['type' => 'logger', 'level' => 'info'],  // uses the logger above
 *         ['type' => 'otlp', 'endpoint' => 'http://127.0.0.1:4318', 'service_name' => 'my-app',
 *          'headers' => ['Authorization' => 'Bearer ...'], 'resource' => ['deployment.environment' => 'prod'],
 *          'timeout' => 5],
 *         ['type' => 'jsonl', 'directory' => '...', 'redact' => true],  // mask PII before writing
 *         $traceSinkInstance,                    // any TraceSink
 *         fn($trace) => ...,                     // any callable(CallTrace)
 *     ],
 *     'middleware' => [                        // optional request pipeline, applied in order
 *         ['type' => 'redaction', 'preset' => 'common', 'include_system' => false],
 *         ['type' => 'redaction', 'rules' => ['/\d{4}-\d{4}/' => '[MASKED]']],
 *         $middlewareInstance,                  // any Middleware
 *         function ($request, $next) { ... },   // any callable
 *     ],
 * ]
 */
final class RelayFactory
{
    /**
     * @param array<string, mixed> $config
     */
    public static function fromArray(array $config): Relay
    {
        $providers = isset($config['providers']) && is_array($config['providers'])
            ? $config['providers']
            : null;

        if ($providers === null || $providers === []) {
            throw new RelayException('Relay config error: "providers" must be a non-empty array.');
        }

        $logger = isset($config['logger']) && $config['logger'] instanceof LoggerInterface
            ? $config['logger']
            : null;

        $retryDelayMs = isset($config['retry_delay_ms']) ? (int) $config['retry_delay_ms'] : 300;
        $retryStrategy = self::buildRetryStrategy($config, $retryDelayMs);

        // Only build a circuit store when circuit breaking is actually enabled.
        $breakerStore = null;
        if ((isset($config['failure_threshold']) ? (int) $config['failure_threshold'] : 0) > 0
            && isset($config['circuit_store'])) {
            $breakerStore = CacheStoreFactory::create($config['circuit_store']);
        }

        $relay = new Relay(
            isset($config['max_retries']) ? (int) $config['max_retries'] : 2,
            $retryDelayMs,
            $logger,
            isset($config['failure_threshold']) ? (int) $config['failure_threshold'] : 0,
            isset($config['reset_timeout_ms']) ? (int) $config['reset_timeout_ms'] : 30000,
            $retryStrategy,
            $breakerStore,
            isset($config['max_retry_after_ms']) ? (int) $config['max_retry_after_ms'] : 0,
            $config['json_repair'] ?? null
        );

        if (isset($config['auto_trim']) && $config['auto_trim'] !== false) {
            $relay->autoTrim($config['auto_trim']);
        }

        if (isset($config['response_cache']) && $config['response_cache'] !== false) {
            $relay->responseCache(self::buildResponseCache($config['response_cache']));
        }

        foreach (array_values($providers) as $index => $item) {
            $relay->addProvider(self::buildProvider($item, $index, $config));
        }

        if (isset($config['middleware']) && is_array($config['middleware'])) {
            foreach ($config['middleware'] as $spec) {
                $relay->addMiddleware(self::buildMiddleware($spec));
            }
        }

        if (isset($config['guards']) && is_array($config['guards'])) {
            foreach ($config['guards'] as $spec) {
                $guard = self::buildGuard($spec, $logger);
                if ($guard !== null) {
                    $relay->addGuard($guard);
                }
            }
        }

        if (isset($config['on_retry']) && is_callable($config['on_retry'])) {
            $relay->onRetry($config['on_retry']);
        }
        if (isset($config['on_fallback']) && is_callable($config['on_fallback'])) {
            $relay->onFallback($config['on_fallback']);
        }

        if (isset($config['trace_sinks']) && is_array($config['trace_sinks'])) {
            foreach ($config['trace_sinks'] as $spec) {
                $relay->onTrace(self::buildTraceSink($spec, $logger));
            }
        }

        return $relay;
    }

    /**
     * Build a guard from a Guard instance or a config array.
     *
     * Config types:
     *   ['type' => 'rate_limit', 'capacity' => 10, 'refill_per_second' => 1.0,
     *    'store' => <CacheStore spec>, 'per_model' => false]
     *   ['type' => 'budget', 'limit' => 5.0, 'period' => 'day',
     *    'prices' => [...], 'store' => <CacheStore spec>]
     *
     * @param mixed $spec
     */
    private static function buildGuard($spec, ?LoggerInterface $logger): ?Guard
    {
        if ($spec instanceof Guard) {
            return $spec;
        }

        if (! is_array($spec)) {
            return null;
        }

        $type = strtolower((string) ($spec['type'] ?? ''));

        if ($type === 'rate_limit' || $type === 'ratelimit') {
            $store = isset($spec['store']) ? CacheStoreFactory::create($spec['store']) : null;

            return new RateLimitGuard(
                isset($spec['capacity']) ? (int) $spec['capacity'] : 10,
                isset($spec['refill_per_second']) ? (float) $spec['refill_per_second'] : 1.0,
                $store,
                isset($spec['key_prefix']) ? (string) $spec['key_prefix'] : 'relay:ratelimit:',
                (bool) ($spec['per_model'] ?? false)
            );
        }

        if ($type === 'budget') {
            $store = isset($spec['store']) ? CacheStoreFactory::create($spec['store']) : null;
            $estimator = new CostEstimator(isset($spec['prices']) && is_array($spec['prices'])
                ? $spec['prices']
                : null);

            return new BudgetGuard(
                isset($spec['limit']) ? (float) $spec['limit'] : 1.0,
                $estimator,
                $store,
                isset($spec['period']) ? (string) $spec['period'] : 'total',
                $logger,
                isset($spec['key_prefix']) ? (string) $spec['key_prefix'] : 'relay:budget:'
            );
        }

        return null;
    }

    /**
     * Build a trace sink from a TraceSink instance, a callable, or a config
     * array. Config types: 'jsonl' (file), 'logger' (PSR-3), 'otlp' (OTLP/HTTP JSON).
     *
     * @param mixed $spec
     */
    private static function buildTraceSink($spec, ?LoggerInterface $logger): callable
    {
        if ($spec instanceof TraceSink) {
            return self::sinkToCallable($spec);
        }
        if (is_callable($spec)) {
            return $spec;
        }
        if (is_array($spec)) {
            $type = isset($spec['type']) ? strtolower((string) $spec['type']) : 'jsonl';

            if ($type === 'jsonl') {
                if (! isset($spec['directory']) || ! is_string($spec['directory']) || trim($spec['directory']) === '') {
                    throw new RelayException('Relay config error: jsonl trace sink requires a non-empty "directory".');
                }

                return self::wrapTraceRedaction(
                    self::sinkToCallable(new JsonlTraceSink(
                        $spec['directory'],
                        isset($spec['prefix']) ? (string) $spec['prefix'] : 'relay',
                        $logger
                    )),
                    $spec
                );
            }
            if ($type === 'logger') {
                if ($logger === null) {
                    throw new RelayException('Relay config error: logger trace sink requires a "logger" to be configured.');
                }

                return self::wrapTraceRedaction(
                    self::sinkToCallable(new PsrLoggerTraceSink(
                        $logger,
                        isset($spec['level']) ? (string) $spec['level'] : 'info',
                        isset($spec['message']) ? (string) $spec['message'] : 'relay.trace'
                    )),
                    $spec
                );
            }
            if ($type === 'otlp' || $type === 'otlp_http') {
                if (! isset($spec['endpoint']) || ! is_string($spec['endpoint']) || trim($spec['endpoint']) === '') {
                    throw new RelayException('Relay config error: otlp trace sink requires a non-empty "endpoint".');
                }

                return self::wrapTraceRedaction(
                    self::sinkToCallable(new OtlpTraceSink(
                        $spec['endpoint'],
                        [
                            'service_name' => isset($spec['service_name']) ? (string) $spec['service_name'] : 'relay',
                            'resource' => isset($spec['resource']) && is_array($spec['resource']) ? $spec['resource'] : [],
                            'headers' => isset($spec['headers']) && is_array($spec['headers']) ? $spec['headers'] : [],
                            'timeout' => isset($spec['timeout']) ? (float) $spec['timeout'] : 5.0,
                            'client' => $spec['client'] ?? null,
                            'logger' => $logger,
                        ]
                    )),
                    $spec
                );
            }

            throw new RelayException(sprintf(
                'Relay config error: unknown trace sink type "%s" (expected "jsonl", "logger" or "otlp").',
                $type
            ));
        }

        throw new RelayException('Relay config error: trace sink must be a TraceSink, a callable or a config array.');
    }

    private static function sinkToCallable(TraceSink $sink): callable
    {
        return static function (\Relay\Observability\CallTrace $trace) use ($sink): void {
            $sink->write($trace);
        };
    }

    /**
     * Optionally wrap a trace sink callable with PII redaction.
     *
     * `redact` accepts: true (PiiRules::piiRules()), a custom regex=>replacement
     * array, or false/absent (no redaction — the historical behaviour).
     *
     * @param array<string, mixed> $spec
     */
    private static function wrapTraceRedaction(callable $inner, array $spec): callable
    {
        $redact = $spec['redact'] ?? null;
        if ($redact === null || $redact === false) {
            return $inner;
        }

        $rules = is_array($redact) ? $redact : PiiRules::piiRules();

        return self::sinkToCallable(new RedactingTraceSink($inner, $rules));
    }

    /**
     * The provider chain to use for calls: explicit "chain" config, or the
     * provider order as declared.
     *
     * @param array<string, mixed> $config
     * @return list<string>
     */
    public static function defaultChain(array $config): array
    {
        if (isset($config['chain']) && is_array($config['chain']) && $config['chain'] !== []) {
            return array_values($config['chain']);
        }

        $providers = isset($config['providers']) && is_array($config['providers'])
            ? $config['providers']
            : [];

        $names = [];
        foreach ($providers as $item) {
            if (is_array($item) && isset($item['name']) && is_string($item['name']) && $item['name'] !== '') {
                $names[] = $item['name'];
            }
        }

        if ($names === []) {
            throw new RelayException('Relay config error: cannot derive a provider chain.');
        }

        return $names;
    }

    /**
     * Build one middleware from a config item. Accepts:
     *  - a Middleware instance (used as-is);
     *  - any callable (wrapped in CallbackMiddleware);
     *  - ['type' => 'redaction', 'preset' => 'common'|null, 'rules' => [...],
     *     'include_system' => bool];
     *  - ['type' => 'callback', 'handler' => callable].
     *
     * @param mixed $spec
     */
    private static function buildMiddleware($spec): Middleware
    {
        if ($spec instanceof Middleware) {
            return $spec;
        }
        if (is_callable($spec)) {
            return new CallbackMiddleware($spec);
        }
        if (is_array($spec)) {
            $type = isset($spec['type']) && is_string($spec['type']) ? $spec['type'] : 'redaction';

            if ($type === 'redaction') {
                $preset = isset($spec['preset']) && $spec['preset'] === 'common'
                    ? RedactionMiddleware::commonRules()
                    : [];
                $rules = isset($spec['rules']) && is_array($spec['rules'])
                    ? array_replace($preset, $spec['rules'])
                    : $preset;

                return new RedactionMiddleware(
                    $rules,
                    isset($spec['include_system']) ? (bool) $spec['include_system'] : true
                );
            }

            if ($type === 'callback' && isset($spec['handler']) && is_callable($spec['handler'])) {
                return new CallbackMiddleware($spec['handler']);
            }

            throw new RelayException(sprintf(
                'Relay config error: unknown middleware type "%s".',
                $type
            ));
        }

        throw new RelayException('Relay config error: middleware item must be a Middleware, a callable or a config array.');
    }

    /**
     * One-line setup for a local Ollama runtime — no API key required.
     * Ollama's /v1 endpoints are OpenAI-compatible, so chat goes through the
     * standard provider and embeddings use {@see OllamaEmbedder} (which also
     * understands Ollama's native /api/embed response shape).
     *
     * Config shape (all optional):
     * [
     *     'name'     => 'ollama',
     *     'base_uri' => 'http://127.0.0.1:11434/v1',
     *     'model'    => 'qwen2.5',           // default generation model
     *     'timeout'  => 120,                 // local inference can be slow
     *     'client'   => ?ClientInterface,
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function ollama(array $config = []): Relay
    {
        $provider = [
            'name' => isset($config['name']) ? (string) $config['name'] : 'ollama',
            'type' => 'ollama',
            'api_key' => 'ollama',
            'base_uri' => isset($config['base_uri'])
                ? (string) $config['base_uri']
                : 'http://127.0.0.1:11434/v1',
        ];
        if (isset($config['client']) && is_object($config['client'])) {
            $provider['client'] = $config['client'];
        }

        $relayConfig = $config;
        $relayConfig['providers'] = [$provider];

        return self::fromArray($relayConfig);
    }

    /**
     * Convenience: build a single Message::user from plain text.
     */
    public static function userMessage(string $content): Message
    {
        return Message::user($content);
    }

    /**
     * Build a CachedRetriever (retrieval cache with query normalization)
     * from a plain array config. Config shape:
     * [
     *     'inner'        => Retriever | callable(string $query, array $options): array,  (required)
     *     'store'        => ?CacheStore | 'auto'|'array'|'redis'|'laravel'|'hyperf'|'thinkphp'|'psr16'
     *                       | ['type' => 'redis', 'host' => '127.0.0.1', ...],
     *                       // null/'auto' detects the framework; see docs/cache-integrations.md
     *     'index'        => 'default',          // namespace, part of the cache key
     *     'ttl'          => 300,                // seconds, 0 = no expiry
     *     'cache_empty'  => false,              // cache empty result sets
     *     'normalizer'   => [                   // QueryNormalizer options
     *         'strip_punctuation' => false,
     *         'synonyms' => ['怎么做' => '如何'],
     *         'steps' => [callable(string): string, ...],
     *     ],
     *     'on_cache_hit'  => ?callable(string $index, string $key, string $query, array $results),
     *     'on_cache_miss' => ?callable(string $index, string $key, string $query),
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function cachedRetriever(array $config): CachedRetriever
    {
        if (isset($config['inner']) && $config['inner'] instanceof RetrieverContract) {
            $inner = $config['inner'];
        } elseif (isset($config['inner']) && is_callable($config['inner'])) {
            $inner = new ClosureRetriever($config['inner']);
        } else {
            throw new RelayException(
                'Relay config error: cached_retriever requires "inner" (a Retriever or a callable).'
            );
        }

        $store = CacheStoreFactory::create(isset($config['store']) ? $config['store'] : null);

        return new CachedRetriever(
            $inner,
            new QueryNormalizer(
                isset($config['normalizer']) && is_array($config['normalizer'])
                    ? $config['normalizer']
                    : []
            ),
            $store,
            $config
        );
    }

    /**
     * Build an EmbeddingProvider from a plain array config. Config shape:
     * [
     *     'name'      => 'siliconflow',                  // required, non-empty
     *     'api_key'   => 'sk-...',                       // required, non-empty
     *     'base_uri'  => 'https://api.siliconflow.cn/v1',// required, non-empty
     *     'model'     => 'BAAI/bge-m3',                  // required, non-empty
     *     'dimensions'=> 1024,                           // optional; some models support it
     *     'client'    => ?Transport|?ClientInterface,    // optional, defaults to the built-in cURL transport
     *     'timeout'   => 30,                             // request timeout seconds
     *     'cache'     => CacheStore | 'redis' | ['store' => CacheStoreFactory spec,
     *                     'ttl' => ?int, 'prefix' => 'relay:embedding:', 'namespace' => ?string,
     *                     'logger' => ?LoggerInterface],   // v2.12.0: CachedEmbedder wrapper
     * ]
     *
     * Reliability wrapper (v2.8.0):
     * [
     *     'type'      => 'reliable',
     *     'providers' => [                             // required, non-empty; each is an
     *                                                  // EmbeddingProvider or an embedder config
     *         ['name' => 'primary', 'api_key' => '...', 'base_uri' => '...', 'model' => '...'],
     *         ['name' => 'backup',  'api_key' => '...', 'base_uri' => '...', 'model' => '...'],
     *     ],
     *     'max_retries' => 2, 'retry_delay_ms' => 300,
     *     'retry_strategy' => 'linear' | 'exponential' | RetryStrategy | callable,
     *     'max_retry_after_ms' => 0, 'failure_threshold' => 0,
     *     'reset_timeout_ms' => 30000, 'circuit_store' => ?CacheStore | CacheStoreFactory spec,
     *     'on_retry' => ?callable, 'on_fallback' => ?callable, 'logger' => ?LoggerInterface,
     *     'cache' => ...same as above...,              // v2.12.0: wraps each leaf provider
     *                                                  // (never the ReliableEmbedder itself, so
     *                                                  // primary and backup vector spaces stay apart)
     * ]
     *
     * Any provider exposing an OpenAI-compatible /embeddings endpoint works:
     * OpenAI, Zhipu (embedding-3), SiliconFlow (bge-m3), DashScope, Ollama, etc.
     * DeepSeek has no embeddings endpoint — use it for generation only.
     *
     * @param array<string, mixed> $config
     */
    public static function embedder(array $config): EmbeddingProvider
    {
        $type = isset($config['type']) && is_string($config['type'])
            ? strtolower($config['type'])
            : 'openai';
        $cacheSpec = array_key_exists('cache', $config) ? $config['cache'] : null;

        if ($type === 'reliable') {
            $specs = $config['providers'] ?? null;
            if (! is_array($specs) || $specs === []) {
                throw new RelayException('Relay config error: reliable embedder requires a non-empty "providers" array.');
            }
            $providers = [];
            foreach (array_values($specs) as $index => $item) {
                if ($item instanceof EmbeddingProvider) {
                    $provider = $item;
                    if ($cacheSpec !== null && ! $provider instanceof CachedEmbedder) {
                        $provider = self::wrapEmbedderCache($provider, $cacheSpec);
                    }
                    $providers[] = $provider;
                } elseif (is_array($item)) {
                    $hasOwnCache = array_key_exists('cache', $item) && $item['cache'] !== null;
                    $provider = self::embedder($item);
                    if ($cacheSpec !== null && ! $hasOwnCache && ! $provider instanceof CachedEmbedder) {
                        $provider = self::wrapEmbedderCache($provider, $cacheSpec);
                    }
                    $providers[] = $provider;
                } else {
                    throw new RelayException(sprintf(
                        'Relay config error: reliable embedder providers[%d] must be an EmbeddingProvider or a config array.',
                        $index
                    ));
                }
            }

            $options = $config;
            unset($options['type'], $options['providers'], $options['cache']);
            if (array_key_exists('circuit_store', $options) && $options['circuit_store'] !== null) {
                $options['circuit_store'] = $options['circuit_store'] instanceof CacheStore
                    ? $options['circuit_store']
                    : CacheStoreFactory::create($options['circuit_store']);
            }

            return new ReliableEmbedder($providers, $options);
        }

        foreach (['name', 'base_uri', 'model'] as $required) {
            if (! isset($config[$required]) || ! is_string($config[$required]) || trim($config[$required]) === '') {
                throw new RelayException(
                    sprintf('Relay config error: embedder requires a non-empty "%s".', $required)
                );
            }
        }
        // Hosted embedders need a key; Ollama runs locally and does not.
        $hasKey = isset($config['api_key']) && is_string($config['api_key']) && trim($config['api_key']) !== '';
        if ($type !== 'ollama' && ! $hasKey) {
            throw new RelayException('Relay config error: embedder requires a non-empty "api_key".');
        }
        $apiKey = $hasKey ? $config['api_key'] : 'ollama';

        $http = $config['client'] ?? null;
        $timeout = isset($config['timeout']) ? (float) $config['timeout'] : 30.0;
        $headers = $config['headers'] ?? [];
        if (! is_array($headers)) {
            throw new RelayException('Relay config error: embedder "headers" must be an array.');
        }

        // Ollama's native /api/embed endpoint returns {"embeddings": [...]} —
        // a shape the OpenAI parser cannot read. The dedicated embedder speaks
        // both native and OpenAI-compatible endpoints transparently.
        if ($type === 'ollama') {
            $provider = new OllamaEmbedder(
                $config['name'],
                $config['base_uri'],
                $config['model'],
                $http,
                null,
                $timeout,
                $headers
            );
        } else {
            $provider = new OpenAICompatibleEmbedder(
                $config['name'],
                $apiKey,
                $config['base_uri'],
                $config['model'],
                $http,
                isset($config['dimensions']) ? (int) $config['dimensions'] : null,
                $timeout,
                $headers
            );
        }

        return $cacheSpec === null ? $provider : self::wrapEmbedderCache($provider, $cacheSpec);
    }

    /**
     * Wrap a concrete embedder in CachedEmbedder from the "cache" config key:
     * a CacheStore instance, a CacheStoreFactory spec (string/array without
     * "store"), or an options array ['store' => spec, 'ttl' => ?, 'prefix' => ?,
     * 'namespace' => ?, 'logger' => ?].
     *
     * @param mixed $cacheSpec
     */
    private static function wrapEmbedderCache(EmbeddingProvider $embedder, $cacheSpec): EmbeddingProvider
    {
        if ($embedder instanceof CachedEmbedder) {
            return $embedder;
        }
        if ($cacheSpec instanceof CacheStore) {
            return new CachedEmbedder($embedder, $cacheSpec);
        }
        if (is_string($cacheSpec)) {
            return new CachedEmbedder($embedder, CacheStoreFactory::create($cacheSpec));
        }
        if (is_array($cacheSpec)) {
            if (array_key_exists('store', $cacheSpec)) {
                $storeSpec = $cacheSpec['store'];
                if ($storeSpec === null || $storeSpec === '') {
                    throw new RelayException('Relay config error: embedder "cache" requires a non-empty "store".');
                }
                $options = $cacheSpec;
                unset($options['store']);

                return new CachedEmbedder($embedder, CacheStoreFactory::create($storeSpec), $options);
            }

            return new CachedEmbedder($embedder, CacheStoreFactory::create($cacheSpec));
        }

        throw new RelayException(
            'Relay config error: embedder "cache" must be a CacheStore instance, a CacheStoreFactory spec, or an options array with "store".'
        );
    }

    /**
     * Build a SemanticCachedRetriever from a plain array config. Config shape:
     * [
     *     'inner'     => Retriever | callable(string $query, array $options): array,  (required)
     *     'embedder'  => EmbeddingProvider | config array for embedder(),  (required)
     *     'vector_store' => VectorStore | 'memory'
     *                       | ['type' => 'milvus', 'base_uri' => ..., 'token' => ...,
     *                          'collection' => ..., 'dimension' => 1024, ...]
     *                       | ['type' => 'qdrant', 'base_uri' => ..., 'collection' => ...]
     *                       | ['type' => 'pgvector', 'pdo' => PDO|'dsn' => ..., ...],
     *                       // defaults to in-memory InMemoryVectorStore
     *     'index'     => 'default',      // namespace for stats / hooks
     *     'threshold' => 0.92,           // cosine similarity gate (0..1)
     *     'top_k'     => 1,
     *     'ttl'       => 300,            // seconds, 0 = no expiry
     *     'cache_empty' => false,
     *     'on_semantic_hit'  => ?callable(string $index, string $id, float $score, string $query, array $results),
     *     'on_semantic_miss' => ?callable(string $index, string $query, array $options),
     *     'on_semantic_error'=> ?callable(\Throwable $e),
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function semanticRetriever(array $config): SemanticCachedRetriever
    {
        if (isset($config['inner']) && $config['inner'] instanceof RetrieverContract) {
            $inner = $config['inner'];
        } elseif (isset($config['inner']) && is_callable($config['inner'])) {
            $inner = new ClosureRetriever($config['inner']);
        } else {
            throw new RelayException(
                'Relay config error: semantic_retriever requires "inner" (a Retriever or a callable).'
            );
        }

        $embedderSpec = $config['embedder'] ?? null;
        if ($embedderSpec instanceof EmbeddingProvider) {
            $embedder = $embedderSpec;
        } elseif (is_array($embedderSpec)) {
            $embedder = self::embedder($embedderSpec);
        } else {
            throw new RelayException(
                'Relay config error: semantic_retriever requires "embedder" (an EmbeddingProvider or a config array).'
            );
        }

        $store = self::buildVectorStore($config['vector_store'] ?? null);

        return new SemanticCachedRetriever($inner, $embedder, $store, $config);
    }

    /**
     * Build a RerankingRetriever: over-fetch from the inner Retriever, re-score
     * with a Reranker, return the best top_k in relevance order. Config shape:
     * [
     *     'inner'      => Retriever | callable(string $query, array $options): array,  (required)
     *     'reranker'   => Reranker
     *                     | ['type' => 'keyword']
     *                     | ['type' => 'cohere', 'name' => 'cohere', 'api_key' => '...',
     *                        'base_uri' => 'https://api.cohere.com/v2', 'model' => 'rerank-v3.5',
     *                        'client' => ?ClientInterface],
     *                     // defaults to the zero-dependency keyword reranker
     *     'top_k'      => 5,
     *     'over_fetch' => 4,             // recall top_k * over_fetch candidates first
     *     'on_rerank_error' => ?callable(\Throwable $e),
     * ]
     *
     * Wrap the returned instance in cachedRetriever()/semanticRetriever() so a
     * cache hit skips the (often metered) rerank call entirely.
     *
     * @param array<string, mixed> $config
     */
    public static function rerankingRetriever(array $config): RerankingRetriever
    {
        if (isset($config['inner']) && $config['inner'] instanceof RetrieverContract) {
            $inner = $config['inner'];
        } elseif (isset($config['inner']) && is_callable($config['inner'])) {
            $inner = new ClosureRetriever($config['inner']);
        } else {
            throw new RelayException(
                'Relay config error: reranking_retriever requires "inner" (a Retriever or a callable).'
            );
        }

        return new RerankingRetriever($inner, self::buildReranker($config['reranker'] ?? null), $config);
    }

    /**
     * Build a HybridRetriever: fuse a semantic Retriever with a BM25 keyword
     * index via RRF. Config shape:
     * [
     *     'inner'      => Retriever | callable(string $query, array $options): array,  (required)
     *                     the vector/semantic stage
     *     'bm25'       => BM25Index,                    // prebuilt index, OR
     *     'documents'  => KnowledgeBase | list<array{id, text, metadata, score?}>,
     *                     // rows to build the BM25 index (a KnowledgeBase
     *                     // contributes its ingested chunks with matching ids)
     *     'top_k'      => 5,
     *     'over_fetch' => 4,
     *     'rrf_k'      => 60,
     *     'vector_weight' => 1.0,
     *     'bm25_weight'   => 1.0,
     *     'bm25_options'  => ['k1' => 1.5, 'b' => 0.75],
     *     'on_hybrid_error' => ?callable(\Throwable $e, string $stage),
     * ]
     *
     * Either 'bm25' or 'documents' must be supplied. Wrap in cachedRetriever()
     * to cache the fused result and skip both stages on a hit.
     *
     * @param array<string, mixed> $config
     */
    public static function hybridRetriever(array $config): HybridRetriever
    {
        if (isset($config['inner']) && $config['inner'] instanceof RetrieverContract) {
            $vector = $config['inner'];
        } elseif (isset($config['inner']) && is_callable($config['inner'])) {
            $vector = new ClosureRetriever($config['inner']);
        } else {
            throw new RelayException(
                'Relay config error: hybrid_retriever requires "inner" (a Retriever or a callable).'
            );
        }

        if (isset($config['bm25']) && $config['bm25'] instanceof BM25Index) {
            $bm25 = $config['bm25'];
        } else {
            $documents = $config['documents'] ?? null;
            if ($documents instanceof KnowledgeBase) {
                // Use the knowledge base's own (possibly restored) index so a
                // process restart does not silently degrade hybrid to vector-only.
                $bm25 = $documents->bm25Index();
            } elseif (is_array($documents)) {
                $bm25Options = isset($config['bm25_options']) && is_array($config['bm25_options'])
                    ? $config['bm25_options']
                    : [];
                $bm25 = new BM25Index(array_values($documents), $bm25Options);
            } else {
                throw new RelayException(
                    'Relay config error: hybrid_retriever requires "bm25" (a BM25Index) or "documents" (rows or a KnowledgeBase).'
                );
            }
        }

        return new HybridRetriever($vector, $bm25, $config);
    }

    /**
     * Build a ready-to-use RAG retrieval chain from a KnowledgeBase:
     *
     *   vector → hybrid (RRF) → [optional rerank] → [optional cache]
     *
     * The cache, when enabled, is placed OUTERMOST so a hit skips both the
     * embedding/vector call and any hosted reranker. Config shape:
     * [
     *     'hybrid'   => ['top_k' => 5, 'over_fetch' => 4, 'rrf_k' => 60,
     *                    'vector_weight' => 1.0, 'bm25_weight' => 1.0, ...],
     *                    // options forwarded to hybridRetriever()
     *     'reranker' => Reranker | config array | null,
     *                    // null/absent disables reranking (default)
     *     'rerank'   => ['top_k' => 5, 'over_fetch' => 4, ...],
     *                    // options forwarded to RerankingRetriever
     *     'cache'    => ['store' => ..., 'normalizer' => ..., 'ttl' => ...] | false,
     *                    // absent/false disables caching (default)
     * ]
     *
     * Returns a plain Retriever that can be passed to AI::withRetriever() or
     * AI::answerWithRetriever().
     *
     * @param array<string, mixed> $config
     */
    public static function ragRetriever(KnowledgeBase $knowledgeBase, array $config = []): RetrieverContract
    {
        $hybridConfig = isset($config['hybrid']) && is_array($config['hybrid'])
            ? $config['hybrid']
            : [];
        $hybridConfig['inner'] = $knowledgeBase->retriever(
            isset($hybridConfig['retrieval_options']) && is_array($hybridConfig['retrieval_options'])
                ? $hybridConfig['retrieval_options']
                : []
        );
        // Let an explicitly supplied bm25/documents win; otherwise use the
        // knowledge base's own (possibly restored) index.
        if (! isset($hybridConfig['bm25']) && ! isset($hybridConfig['documents'])) {
            $hybridConfig['documents'] = $knowledgeBase;
        }
        $retriever = self::hybridRetriever($hybridConfig);

        // Reranking is opt-in: a local keyword reranker overlaps with BM25 and
        // a hosted reranker adds latency, so the default stays vector/RRF only.
        if (array_key_exists('reranker', $config) && $config['reranker'] !== null) {
            $rerankConfig = isset($config['rerank']) && is_array($config['rerank'])
                ? $config['rerank']
                : [];
            $rerankConfig['inner'] = $retriever;
            $rerankConfig['reranker'] = $config['reranker'];
            $retriever = self::rerankingRetriever($rerankConfig);
        }

        if (isset($config['cache']) && $config['cache'] !== false) {
            $cacheConfig = is_array($config['cache']) ? $config['cache'] : [];
            $cacheConfig['inner'] = $retriever;
            $retriever = self::cachedRetriever($cacheConfig);
        }

        return $retriever;
    }

    /**
     * Build a QueryRewriter. Config shape:
     * [
     *     'ai'          => AI instance,             // uses AI::ask() as generator
     *     'generator'   => callable(query, history): string,  // or a custom callable
     *     'locale'      => 'zh' | 'en',
     *     'system'      => ?string,                  // overrides the default rewrite prompt
     *     'model'       => ?string,
     *     'max_history' => 6,
     * ]
     * Exactly one of 'ai' or 'generator' is required.
     *
     * @param array<string, mixed> $config
     */
    public static function queryRewriter(array $config): QueryRewriter
    {
        $ai = $config['ai'] ?? null;
        $generator = $config['generator'] ?? null;
        if ($ai instanceof AI) {
            return QueryRewriter::fromAI($ai, $config);
        }
        if (is_callable($generator)) {
            return new QueryRewriter($generator, isset($config['system']) ? (string) $config['system'] : null);
        }

        throw new RelayException('Relay config error: query_rewriter requires "ai" (an AI) or "generator" (a callable).');
    }

    /**
     * Wrap any Retriever with multi-turn query rewriting. Config shape:
     * [
     *     'inner'   => Retriever | callable(query, options): array,  (required)
     *     'ai'      => AI, 'generator' => callable, ...  // queryRewriter() options
     *     'rewriter'=> QueryRewriter,                     // or a prebuilt one
     *     'on_rewrite_error' => ?callable(\Throwable $e),
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function rewritingRetriever(array $config): RewritingRetriever
    {
        $inner = self::innerRetriever($config, 'rewriting_retriever');
        if (isset($config['rewriter']) && $config['rewriter'] instanceof QueryRewriter) {
            $rewriter = $config['rewriter'];
        } else {
            $rewriter = self::queryRewriter($config);
        }

        return new RewritingRetriever($inner, $rewriter, $config);
    }

    /**
     * Wrap any Retriever with metadata filtering. Config shape:
     * [
     *     'inner'      => Retriever | callable,  (required)
     *     'where'      => assoc | callable,      // default filter
     *     'top_k'      => 5,
     *     'over_fetch' => 4,
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function metadataFilterRetriever(array $config): MetadataFilterRetriever
    {
        $inner = self::innerRetriever($config, 'metadata_filter_retriever');

        return new MetadataFilterRetriever($inner, $config);
    }

    /**
     * Resolve the "inner" retriever shared by the decorator factories.
     *
     * @param array<string, mixed> $config
     */
    private static function innerRetriever(array $config, string $factory): RetrieverContract
    {
        if (isset($config['inner']) && $config['inner'] instanceof RetrieverContract) {
            return $config['inner'];
        }
        if (isset($config['inner']) && is_callable($config['inner'])) {
            return new ClosureRetriever($config['inner']);
        }

        throw new RelayException(sprintf('Relay config error: %s requires "inner" (a Retriever or a callable).', $factory));
    }

    /**
     * @param mixed $spec
     */
    private static function buildReranker($spec): RerankerContract
    {
        if ($spec instanceof RerankerContract) {
            return $spec;
        }

        if ($spec === null || (is_array($spec) && strtolower((string) ($spec['type'] ?? 'keyword')) === 'keyword')) {
            return new KeywordReranker();
        }

        if (is_array($spec)) {
            $type = isset($spec['type']) ? strtolower((string) $spec['type']) : 'keyword';
            if ($type === 'cohere') {
                foreach (['api_key', 'base_uri', 'model'] as $required) {
                    if (! isset($spec[$required]) || ! is_string($spec[$required]) || trim($spec[$required]) === '') {
                        throw new RelayException(
                            sprintf('Relay config error: cohere reranker requires a non-empty "%s".', $required)
                        );
                    }
                }

                $rerankHeaders = $spec['headers'] ?? [];
                if (! is_array($rerankHeaders)) {
                    throw new RelayException('Relay config error: cohere reranker "headers" must be an array.');
                }

                return new CohereReranker(
                    isset($spec['name']) ? (string) $spec['name'] : 'cohere',
                    $spec['api_key'],
                    $spec['base_uri'],
                    $spec['model'],
                    $spec['client'] ?? null,
                    isset($spec['timeout']) ? (float) $spec['timeout'] : 30.0,
                    $rerankHeaders
                );
            }

            throw new RelayException(sprintf(
                'Relay config error: unknown reranker type "%s" (expected "cohere" or "keyword").',
                $type
            ));
        }

        throw new RelayException(
            'Relay config error: reranker must be a Reranker, a config array, or null (keyword fallback).'
        );
    }

    /**
     * Build a KnowledgeBase: documents → chunks → vectors → search.
     * Config shape:
     * [
     *     'embedder'      => EmbeddingProvider | config array for embedder(),  (required)
     *     'vector_store'  => VectorStore | 'memory'
     *                        | ['type' => 'milvus', ...]
     *                        | ['type' => 'qdrant', 'base_uri' => ..., 'collection' => ..., ...]
     *                        | ['type' => 'pgvector', 'pdo' => PDO|'dsn' => ..., ...],
     *                        // defaults to in-memory
     *     'splitter'      => TextSplitter
     *                        | ['type' => 'character', 'chunk_size' => 800,
     *                           'chunk_overlap' => 100]
     *                        | ['type' => 'recursive', 'chunk_size' => 800,
     *                           'chunk_overlap' => 100, 'separators' => [...]],
     *     'index'         => 'default',   // namespace when sharing one store
     *     'top_k'         => 5,
     *     'min_score'     => 0.01,         // minimum cosine similarity
     *     'bm25_store'    => CacheStore | 'redis' | ['type' => 'redis', ...] | null,
     *                        // optional durable store for the keyword index;
     *                        // without it BM25 is rebuilt from ingested rows
     *     'bm25_key'      => 'relay:bm25:default',  // override cache key
     *     'bm25_options'  => ['k1' => 1.5, 'b' => 0.75, 'tokenizer' => ?callable],
     *     'ingest_store'  => CacheStore | 'redis' | ['type' => 'redis', ...] | null,
     *                        // v2.12.0: durable manifest store for incremental ingest;
     *                        // defaults to bm25_store when omitted
     *     'ingest_options'=> ['incremental' => ?bool,    // null = auto (on when a store exists)
     *                         'manifest_key' => 'relay:kb:ingest:<index>',
     *                         'manifest_ttl' => ?int],
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function knowledgeBase(array $config): KnowledgeBase
    {
        $embedderSpec = $config['embedder'] ?? null;
        if ($embedderSpec instanceof EmbeddingProvider) {
            $embedder = $embedderSpec;
        } elseif (is_array($embedderSpec)) {
            $embedder = self::embedder($embedderSpec);
        } else {
            throw new RelayException(
                'Relay config error: knowledge_base requires "embedder" (an EmbeddingProvider or a config array).'
            );
        }

        $bm25StoreSpec = $config['bm25_store'] ?? null;
        $bm25Store = $bm25StoreSpec === null
            ? null
            : CacheStoreFactory::create($bm25StoreSpec);

        $ingestStoreSpec = $config['ingest_store'] ?? null;
        $ingestStore = $ingestStoreSpec === null
            ? null
            : CacheStoreFactory::create($ingestStoreSpec);
        $ingestOptions = $config['ingest_options'] ?? [];
        if (! is_array($ingestOptions)) {
            throw new RelayException('Relay config error: knowledge_base "ingest_options" must be an array.');
        }

        return new KnowledgeBase(
            $embedder,
            self::buildVectorStore($config['vector_store'] ?? null),
            self::buildSplitter($config['splitter'] ?? null),
            isset($config['index']) ? (string) $config['index'] : 'default',
            isset($config['top_k']) ? (int) $config['top_k'] : 5,
            isset($config['min_score']) ? (float) $config['min_score'] : 0.01,
            $bm25Store,
            isset($config['bm25_key']) ? (string) $config['bm25_key'] : '',
            isset($config['bm25_options']) && is_array($config['bm25_options'])
                ? $config['bm25_options']
                : [],
            $ingestStore,
            $ingestOptions
        );
    }

    /**
     * Build a document loader from a plain array config. Loaders turn files
     * or directories into Documents for KnowledgeBase::ingest():
     *
     *   $kb->ingest(RelayFactory::documentLoader(['type' => 'markdown'])->load($path));
     *
     * Config shape:
     * [
     *     'type'       => 'text' | 'markdown' | 'html' | 'directory' | 'pdf' | 'docx' | 'json' | 'jsonl' | 'csv',  (default 'text')
     *     'metadata'   => ['category' => 'docs', ...],                  // merged into every document
     *     // pdf: driver (auto|smalot|pdftotext), split_pages (true), extractor (callable),
     *     //      pdftotext_bin ('pdftotext'), timeout (30.0)
     *     // docx: driver (auto|phpword), extractor (callable)
     *     // json/jsonl: format (auto|json|jsonl), text_field, id_field, metadata_fields
     *     // csv: delimiter, enclosure, escape, header (true), input_encoding ('UTF-8'),
     *     //      text_fields, id_field, metadata_fields, skip_empty (true)
     *     // directory only:
     *     'recursive'  => true,
     *     'extensions' => ['md' => 'markdown', 'txt' => 'text', ...],  // extension => type
     * ]
     *
     * @param array<string, mixed> $config
     */
    public static function documentLoader(array $config): DocumentLoaderContract
    {
        if (isset($config['loader']) && $config['loader'] instanceof DocumentLoaderContract) {
            return $config['loader'];
        }

        $type = isset($config['type']) ? strtolower((string) $config['type']) : 'text';
        $metadata = isset($config['metadata']) && is_array($config['metadata'])
            ? $config['metadata']
            : [];

        switch ($type) {
            case 'text':
            case 'txt':
                return new TextLoader($metadata);
            case 'markdown':
            case 'md':
                return new MarkdownLoader($metadata);
            case 'html':
                return new HtmlLoader($metadata);
            case 'pdf':
                return new PdfLoader(
                    $metadata,
                    array_intersect_key($config, array_flip([
                        'driver',
                        'split_pages',
                        'extractor',
                        'pdftotext_bin',
                        'timeout',
                    ]))
                );
            case 'docx':
            case 'word':
                return new DocxLoader(
                    $metadata,
                    array_intersect_key($config, array_flip(['driver', 'extractor']))
                );
            case 'json':
                return new JsonLoader(
                    $metadata,
                    array_intersect_key($config, array_flip([
                        'format',
                        'text_field',
                        'id_field',
                        'metadata_fields',
                    ]))
                );
            case 'jsonl':
            case 'ndjson':
                return new JsonLoader(
                    $metadata,
                    array_merge(
                        array_intersect_key($config, array_flip([
                            'text_field',
                            'id_field',
                            'metadata_fields',
                        ])),
                        ['format' => 'jsonl']
                    )
                );
            case 'csv':
                return new CsvLoader(
                    $metadata,
                    array_intersect_key($config, array_flip([
                        'delimiter',
                        'enclosure',
                        'escape',
                        'header',
                        'input_encoding',
                        'text_fields',
                        'id_field',
                        'metadata_fields',
                        'skip_empty',
                    ]))
                );
            case 'directory':
            case 'dir':
                return new DirectoryLoader(
                    isset($config['extensions']) && is_array($config['extensions'])
                        ? $config['extensions']
                        : null,
                    null,
                    ! isset($config['recursive']) || filter_var($config['recursive'], FILTER_VALIDATE_BOOLEAN),
                    $metadata
                );
            default:
                throw new RelayException(sprintf(
                    'Relay config error: unknown document loader type "%s" (expected text/markdown/html/pdf/docx/json/jsonl/csv/directory).',
                    $type
                ));
        }
    }

    /**
     * @param mixed $spec
     */
    private static function buildSplitter($spec): TextSplitter
    {
        if ($spec instanceof TextSplitter) {
            return $spec;
        }

        if ($spec === null) {
            return new CharacterTextSplitter();
        }

        if (is_array($spec)) {
            $type = isset($spec['type']) ? strtolower((string) $spec['type']) : 'character';
            if ($type === 'character' || $type === 'chars') {
                return new CharacterTextSplitter(
                    isset($spec['chunk_size']) ? (int) $spec['chunk_size'] : 800,
                    isset($spec['chunk_overlap']) ? (int) $spec['chunk_overlap'] : 100
                );
            }
            if ($type === 'recursive' || $type === 'recursive_character') {
                $separators = null;
                if (isset($spec['separators']) && is_array($spec['separators'])) {
                    $separators = $spec['separators'];
                }

                return new RecursiveTextSplitter(
                    isset($spec['chunk_size']) ? (int) $spec['chunk_size'] : 800,
                    isset($spec['chunk_overlap']) ? (int) $spec['chunk_overlap'] : 100,
                    $separators
                );
            }

            throw new RelayException(sprintf(
                'Relay config error: unknown splitter type "%s" (expected "character" or "recursive").',
                $type
            ));
        }

        throw new RelayException(
            'Relay config error: splitter must be a TextSplitter, null or a config array.'
        );
    }

    /**
     * @param mixed $spec
     */
    private static function buildVectorStore($spec): VectorStoreContract
    {
        if ($spec instanceof VectorStoreContract) {
            return $spec;
        }

        if ($spec === null || $spec === 'memory' || $spec === 'array') {
            return new InMemoryVectorStore();
        }

        if (is_array($spec)) {
            $type = isset($spec['type']) ? strtolower((string) $spec['type']) : 'milvus';
            if ($type === 'milvus') {
                return new MilvusVectorStore($spec);
            }
            if ($type === 'qdrant') {
                return new QdrantVectorStore($spec);
            }
            if ($type === 'pgvector' || $type === 'pgsql' || $type === 'postgres') {
                $options = $spec;
                unset($options['type']);
                $pdo = $options['pdo'] ?? null;
                unset($options['pdo']);

                if ($pdo instanceof \PDO) {
                    return new PgVectorStore($pdo, $options);
                }
                if (isset($options['dsn']) && is_string($options['dsn']) && $options['dsn'] !== '') {
                    $dsn = $options['dsn'];
                    $user = isset($options['username']) ? (string) $options['username'] : (isset($options['user']) ? (string) $options['user'] : null);
                    $password = isset($options['password']) ? (string) $options['password'] : null;
                    unset($options['dsn'], $options['username'], $options['user'], $options['password']);
                    try {
                        $pdo = new \PDO($dsn, $user, $password, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
                    } catch (\Throwable $e) {
                        throw new RelayException('Relay config error: failed to connect pgvector PDO: '.$e->getMessage(), 0, $e);
                    }

                    return new PgVectorStore($pdo, $options);
                }

                throw new RelayException(
                    'Relay config error: vector_store "pgvector" requires a "pdo" instance or a "dsn".'
                );
            }
            if ($type === 'memory' || $type === 'array') {
                return new InMemoryVectorStore();
            }

            throw new RelayException(sprintf(
                'Relay config error: unknown vector_store type "%s" (expected "milvus", "qdrant", "pgvector" or "memory").',
                $type
            ));
        }

        if (is_string($spec) && strtolower($spec) === 'milvus') {
            throw new RelayException(
                'Relay config error: vector_store "milvus" requires a config array with base_uri / token / collection / dimension.'
            );
        }

        throw new RelayException(
            'Relay config error: vector_store must be a VectorStore, "memory", or a config array.'
        );
    }

    /**
     * Build the retry strategy from config. Accepts:
     *  - a RetryStrategy instance (used as-is);
     *  - the strings "linear" (default) or "exponential";
     *  - an array like ['type' => 'exponential', 'base_delay_ms' => 300,
     *    'multiplier' => 2.0, 'max_delay_ms' => 30000, 'jitter_ratio' => 0.2].
     *
     * When omitted, a LinearRetryStrategy using retry_delay_ms is returned —
     * identical to the historical fixed-delay behaviour.
     *
     * @param array<string, mixed> $config
     */
    private static function buildRetryStrategy(array $config, int $retryDelayMs): RetryStrategy
    {
        $spec = $config['retry_strategy'] ?? null;

        if ($spec instanceof RetryStrategy) {
            return $spec;
        }

        $type = 'linear';
        $options = [];

        if (is_string($spec)) {
            $type = $spec;
        } elseif (is_array($spec)) {
            $type = isset($spec['type']) && is_string($spec['type']) ? $spec['type'] : 'linear';
            $options = $spec;
        }

        if ($type === 'exponential') {
            return new ExponentialRetryStrategy(
                isset($options['base_delay_ms']) ? (int) $options['base_delay_ms'] : $retryDelayMs,
                isset($options['multiplier']) ? (float) $options['multiplier'] : 2.0,
                isset($options['max_delay_ms']) ? (int) $options['max_delay_ms'] : 30000,
                isset($options['jitter_ratio']) ? (float) $options['jitter_ratio'] : 0.2
            );
        }

        if ($type === 'linear') {
            return new LinearRetryStrategy($retryDelayMs);
        }

        throw new RelayException(sprintf(
            'Relay config error: unknown retry_strategy "%s" (expected "linear", "exponential", a RetryStrategy instance or a config array).',
            $type
        ));
    }

    /**
     * @param mixed $item
     * @param array<string, mixed> $config
     */
    private static function buildProvider($item, int $index, array $config): ProviderContract
    {
        if (! is_array($item)) {
            throw new RelayException(sprintf('Relay config error: providers[%d] must be an array.', $index));
        }

        $type = isset($item['type']) && is_string($item['type']) ? strtolower($item['type']) : 'openai';

        if (! isset($item['name']) || ! is_string($item['name']) || trim($item['name']) === '') {
            throw new RelayException(
                sprintf('Relay config error: providers[%d] is missing a non-empty "name".', $index)
            );
        }

        $headers = $item['headers'] ?? [];
        if (! is_array($headers)) {
            throw new RelayException(
                sprintf('Relay config error: providers[%d] "headers" must be an array.', $index)
            );
        }

        $http = $item['client'] ?? null;
        $timeout = isset($config['timeout']) ? (float) $config['timeout'] : 30.0;

        if ($type === 'gemini' || $type === 'google') {
            $hasKey = isset($item['api_key']) && is_string($item['api_key']) && trim($item['api_key']) !== '';
            if (! $hasKey) {
                throw new RelayException(
                    sprintf('Relay config error: providers[%d] is missing a non-empty "api_key".', $index)
                );
            }
            $baseUri = isset($item['base_uri']) && is_string($item['base_uri']) && trim($item['base_uri']) !== ''
                ? $item['base_uri']
                : 'https://generativelanguage.googleapis.com';

            return new GeminiProvider($item['name'], $item['api_key'], $baseUri, $http, $timeout, $headers);
        }

        if ($type === 'azure') {
            $hasKey = isset($item['api_key']) && is_string($item['api_key']) && trim($item['api_key']) !== '';
            if (! $hasKey) {
                throw new RelayException(
                    sprintf('Relay config error: providers[%d] is missing a non-empty "api_key".', $index)
                );
            }
            $endpoint = isset($item['base_uri']) && is_string($item['base_uri']) && trim($item['base_uri']) !== ''
                ? rtrim($item['base_uri'], '/')
                : '';
            if ($endpoint === '') {
                $resource = isset($item['resource']) && is_string($item['resource']) && trim($item['resource']) !== ''
                    ? trim($item['resource'])
                    : '';
                if ($resource === '') {
                    throw new RelayException(sprintf(
                        'Relay config error: providers[%d] (azure) requires "base_uri" or "resource".',
                        $index
                    ));
                }
                $endpoint = 'https://'.rawurlencode($resource).'.openai.azure.com';
            }
            if (strpos($endpoint, '/openai/deployments/') === false) {
                $deployment = isset($item['deployment']) && is_string($item['deployment']) && trim($item['deployment']) !== ''
                    ? trim($item['deployment'])
                    : '';
                if ($deployment === '') {
                    throw new RelayException(sprintf(
                        'Relay config error: providers[%d] (azure) requires a non-empty "deployment".',
                        $index
                    ));
                }
                $endpoint .= '/openai/deployments/'.rawurlencode($deployment);
            }
            $apiVersion = isset($item['api_version']) && is_string($item['api_version']) && trim($item['api_version']) !== ''
                ? trim($item['api_version'])
                : '2024-10-21';
            $azureHeaders = array_merge(
                ['api-key' => $item['api_key'], 'Authorization' => null],
                $headers
            );

            return new OpenAICompatibleProvider(
                $item['name'],
                $item['api_key'],
                $endpoint,
                $http,
                $timeout,
                $azureHeaders,
                ['api-version' => $apiVersion]
            );
        }

        // Remaining provider types require base_uri; api_key is required for
        // hosted providers, while Ollama runs locally and needs no key.
        if (! isset($item['base_uri']) || ! is_string($item['base_uri']) || trim($item['base_uri']) === '') {
            throw new RelayException(
                sprintf('Relay config error: providers[%d] is missing a non-empty "base_uri".', $index)
            );
        }
        $hasKey = isset($item['api_key']) && is_string($item['api_key']) && trim($item['api_key']) !== '';
        if ($type !== 'ollama' && ! $hasKey) {
            throw new RelayException(
                sprintf('Relay config error: providers[%d] is missing a non-empty "api_key".', $index)
            );
        }
        // Local Ollama ignores Authorization; send a stable placeholder so the
        // OpenAI-compatible header shape stays identical.
        $apiKey = $hasKey ? $item['api_key'] : 'ollama';

        if ($type === 'anthropic') {
            $version = isset($item['anthropic_version']) && is_string($item['anthropic_version']) && trim($item['anthropic_version']) !== ''
                ? trim($item['anthropic_version'])
                : '2023-06-01';

            return new AnthropicProvider($item['name'], $apiKey, $item['base_uri'], $http, $version, $timeout, $headers);
        }
        if ($type === 'openai' || $type === 'ollama') {
            // Ollama speaks the OpenAI-compatible /v1 protocol, so the same
            // provider handles both; only the key requirement differs (handled
            // above).
            $query = $item['query'] ?? [];
            if (! is_array($query)) {
                throw new RelayException(
                    sprintf('Relay config error: providers[%d] "query" must be an array.', $index)
                );
            }

            return new OpenAICompatibleProvider(
                $item['name'],
                $apiKey,
                $item['base_uri'],
                $http,
                $timeout,
                $headers,
                $query
            );
        }

        throw new RelayException(sprintf(
            'Relay config error: providers[%d] has an unknown type "%s" (expected "openai", "anthropic", "ollama", "gemini" or "azure").',
            $index,
            $type
        ));
    }

    /**
     * Build a response cache from an instance, a bare CacheStore or a config array.
     *
     * Config array keys: store (CacheStoreFactory spec, default auto-detect),
     * ttl (int|null, default 3600), prefix (string), allow_any_temperature (bool),
     * chat_json (bool), stream (bool), stream_replay_chunk_size (int).
     *
     * Add a nested "semantic" array to wrap the exact cache in
     * SemanticResponseCache: ['embedder' => EmbeddingProvider|embedder config,
     * 'vector_store' => VectorStore|'memory'|vector store config, 'threshold',
     * 'top_k', 'ttl', 'namespace', 'max_query_chars', 'allow_tools', ...].
     *
     * @param mixed $spec
     */
    private static function buildResponseCache($spec): ResponseCacheInterface
    {
        if ($spec instanceof ResponseCacheInterface) {
            return $spec;
        }
        if ($spec instanceof CacheStore) {
            return new ResponseCache($spec);
        }
        if ($spec === true) {
            $spec = [];
        }
        if (! is_array($spec)) {
            throw new RelayException('Relay config error: "response_cache" must be a ResponseCacheInterface instance, a CacheStore or a config array.');
        }

        $semanticSpec = null;
        if (array_key_exists('semantic', $spec) && $spec['semantic'] !== null && $spec['semantic'] !== false) {
            if (! is_array($spec['semantic'])) {
                throw new RelayException('Relay config error: response_cache "semantic" must be a config array.');
            }
            $semanticSpec = $spec['semantic'];
            unset($spec['semantic']);
        }

        $storeSpec = array_key_exists('store', $spec) ? $spec['store'] : null;
        unset($spec['store']);

        $exact = new ResponseCache(CacheStoreFactory::create($storeSpec), $spec);
        if ($semanticSpec === null) {
            return $exact;
        }

        $embedderSpec = $semanticSpec['embedder'] ?? null;
        if ($embedderSpec instanceof EmbeddingProvider) {
            $embedder = $embedderSpec;
        } elseif (is_array($embedderSpec)) {
            $embedder = self::embedder($embedderSpec);
        } else {
            throw new RelayException(
                'Relay config error: response_cache "semantic" requires "embedder" (an EmbeddingProvider or a config array).'
            );
        }
        $vectorStore = self::buildVectorStore($semanticSpec['vector_store'] ?? null);
        unset($semanticSpec['embedder'], $semanticSpec['vector_store']);

        return new SemanticResponseCache($exact, $embedder, $vectorStore, $semanticSpec);
    }
}
