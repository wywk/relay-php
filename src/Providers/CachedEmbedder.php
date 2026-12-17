<?php

declare(strict_types=1);

namespace Relay\Providers;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\RelayException;

/**
 * Caches text -> vector lookups in any CacheStore so repeated texts never hit
 * the (usually metered) embedding endpoint again. Pair with incremental
 * KnowledgeBase ingestion: unchanged chunks skip the embedder entirely, and
 * chunks whose metadata changed still reuse their text vector.
 *
 * Cache key: prefix . namespace . ':' . sha1(text)
 * Value:     ['vector' => list<float>, 'model' => string, 'ts' => int]
 *
 * The namespace must identify the vector space (provider + model +
 * dimensions). Built-in embedders expose cacheNamespace(); custom embedders
 * may implement it too, otherwise name() is used — pass an explicit
 * 'namespace' option when swapping models behind the same provider name.
 *
 * IMPORTANT: wrap each concrete embedder BEFORE a fallback wrapper such as
 * ReliableEmbedder — never around it. Primary and backup models produce
 * incompatible vector spaces; a single shared namespace would mix them.
 * RelayFactory::embedder() applies the 'cache' option per leaf provider for
 * exactly this reason.
 *
 * Cache failures are fail-open: a read error is a cache miss, a write error is
 * ignored (logged at warning when a logger is supplied).
 */
final class CachedEmbedder implements EmbeddingProvider
{
    /** @var EmbeddingProvider */
    private EmbeddingProvider $inner;

    /** @var CacheStore */
    private CacheStore $store;

    /** @var string */
    private string $prefix;

    /** @var int|null */
    private ?int $ttl;

    /** @var string */
    private string $namespace;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /**
     * @param array<string, mixed> $options prefix (default 'relay:embedding:'),
     *        ttl (seconds, null = no expiry), namespace (default from the inner
     *        embedder), logger (PSR-3)
     */
    public function __construct(EmbeddingProvider $inner, CacheStore $store, array $options = [])
    {
        $prefix = 'relay:embedding:';
        if (isset($options['prefix']) && is_string($options['prefix']) && $options['prefix'] !== '') {
            $prefix = $options['prefix'];
        }

        $ttl = null;
        if (array_key_exists('ttl', $options) && $options['ttl'] !== null) {
            if (is_int($options['ttl'])) {
                $ttl = $options['ttl'];
            } elseif (is_numeric($options['ttl']) && (int) $options['ttl'] == $options['ttl']) {
                $ttl = (int) $options['ttl'];
            } else {
                throw new RelayException('CachedEmbedder: "ttl" must be a non-negative integer or null.');
            }
            if ($ttl < 0) {
                throw new RelayException('CachedEmbedder: "ttl" must be a non-negative integer or null.');
            }
        }

        $namespace = null;
        if (isset($options['namespace']) && is_string($options['namespace']) && trim($options['namespace']) !== '') {
            $namespace = trim($options['namespace']);
        }

        $logger = isset($options['logger']) && $options['logger'] instanceof LoggerInterface
            ? $options['logger']
            : new NullLogger();

        $this->inner = $inner;
        $this->store = $store;
        $this->prefix = $prefix;
        $this->ttl = $ttl;
        $this->namespace = $namespace ?? self::defaultNamespace($inner);
        $this->logger = $logger;
    }

    public function name(): string
    {
        return 'cached:'.$this->inner->name();
    }

    /**
     * The vector-space namespace used in cache keys.
     */
    public function cacheNamespace(): string
    {
        return $this->namespace;
    }

    public function ttl(): ?int
    {
        return $this->ttl;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    /**
     * Cache key for one text (exposed for diagnostics / invalidation tools).
     */
    public function key(string $text): string
    {
        return $this->prefix.$this->namespace.':'.sha1($text);
    }

    /**
     * Embed a batch, serving cached vectors and sending only cache misses to
     * the inner embedder. Order and duplicates match the input exactly.
     */
    public function embed(array $texts): EmbeddingResponse
    {
        foreach ($texts as $text) {
            if (! is_string($text)) {
                throw new RelayException(sprintf('[%s] embed() expects an array of strings.', $this->name()));
            }
        }

        if ($texts === []) {
            return $this->inner->embed([]);
        }

        // 1. Collapse duplicates: each unique text is looked up / embedded once.
        /** @var list<array{hash: string, text: string}> $unique */
        $unique = [];
        /** @var array<string, int> $slotOf hash => unique index */
        $slotOf = [];
        foreach ($texts as $text) {
            $hash = sha1($text);
            if (! isset($slotOf[$hash])) {
                $slotOf[$hash] = count($unique);
                $unique[] = ['hash' => $hash, 'text' => $text];
            }
        }

        // 2. Cache lookups.
        /** @var array<int, list<float>> $vectors */
        $vectors = [];
        /** @var list<string> $missingTexts */
        $missingTexts = [];
        /** @var list<int> $missingSlots */
        $missingSlots = [];
        $cachedModel = null;

        foreach ($unique as $slot => $entry) {
            $cached = null;
            try {
                $cached = $this->store->get($this->key($entry['text']));
            } catch (\Throwable $e) {
                $this->warn('get', $e);
            }
            $vector = self::validVector($cached);
            if ($vector !== null) {
                $vectors[$slot] = $vector;
                if ($cachedModel === null
                    && is_array($cached)
                    && isset($cached['model'])
                    && is_string($cached['model'])
                    && $cached['model'] !== ''
                ) {
                    $cachedModel = $cached['model'];
                }
                continue;
            }
            $missingTexts[] = $entry['text'];
            $missingSlots[] = $slot;
        }

        // 3. Embed misses in one batched call and cache the results.
        $usage = null;
        $provider = $this->inner->name();
        $model = $cachedModel ?? '';

        if ($missingTexts !== []) {
            $response = $this->inner->embed($missingTexts);
            $fresh = $response->vectors;
            if (count($fresh) !== count($missingTexts)) {
                throw new RelayException(sprintf(
                    'CachedEmbedder: inner embedder returned %d vectors for %d texts.',
                    count($fresh),
                    count($missingTexts)
                ));
            }
            foreach ($missingSlots as $k => $slot) {
                $vector = self::requireVector($fresh[$k]);
                $vectors[$slot] = $vector;
                try {
                    $this->store->set(
                        $this->key($unique[$slot]['text']),
                        ['vector' => $vector, 'model' => $response->model, 'ts' => time()],
                        $this->ttl
                    );
                } catch (\Throwable $e) {
                    $this->warn('set', $e);
                }
            }
            $model = $response->model;
            $usage = $response->usage;
            $provider = $response->provider ?? $this->inner->name();
        }

        // 4. Expand back to the original input order, duplicates included.
        $ordered = [];
        foreach ($texts as $text) {
            $ordered[] = $vectors[$slotOf[sha1($text)]];
        }

        return new EmbeddingResponse($ordered, $model, $provider, $usage);
    }

    private static function defaultNamespace(EmbeddingProvider $inner): string
    {
        if (method_exists($inner, 'cacheNamespace')) {
            $namespace = $inner->cacheNamespace();
            if (is_string($namespace) && trim($namespace) !== '') {
                return trim($namespace);
            }
        }

        return $inner->name();
    }

    /**
     * @param mixed $entry
     * @return list<float>|null
     */
    private static function validVector($entry): ?array
    {
        if (! is_array($entry) || ! isset($entry['vector']) || ! is_array($entry['vector'])) {
            return null;
        }
        if ($entry['vector'] === []) {
            return null;
        }
        $vector = [];
        foreach ($entry['vector'] as $value) {
            if (! is_int($value) && ! is_float($value)) {
                return null;
            }
            $vector[] = (float) $value;
        }
        if (array_keys($entry['vector']) !== array_keys($vector)) {
            return null;
        }

        return $vector;
    }

    /**
     * @param mixed $raw
     * @return list<float>
     */
    private static function requireVector($raw): array
    {
        if (! is_array($raw) || $raw === []) {
            throw new RelayException('CachedEmbedder: inner embedder returned an invalid (empty or non-array) vector.');
        }
        $vector = [];
        foreach ($raw as $value) {
            if (! is_numeric($value)) {
                throw new RelayException('CachedEmbedder: inner embedder returned a non-numeric vector component.');
            }
            $vector[] = (float) $value;
        }

        return $vector;
    }

    private function warn(string $op, \Throwable $e): void
    {
        $this->logger->warning('relay.embedding_cache.error', [
            'op' => $op,
            'error' => $e->getMessage(),
        ]);
    }
}
