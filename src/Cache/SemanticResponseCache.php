<?php

declare(strict_types=1);

namespace Relay\Cache;

use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\ResponseCacheInterface;
use Relay\Contracts\VectorStore;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;

/**
 * Semantic layer on top of an exact-match ResponseCache.
 *
 * Flow for chat()/stream():
 *  1. exact lookup through the wrapped cache (identical request -> source exact);
 *  2. on an exact miss, embed the last user message and search the VectorStore;
 *     a hit is accepted only when similarity >= threshold AND the stored
 *     isolation fingerprint matches (namespace, provider chain, model, all
 *     request parameters, system prompt, prior history and embedder name);
 *  3. put() writes both the exact entry and a semantic vector entry.
 *
 * Safety:
 *  - temperature policy is inherited from the exact cache (explicit <= 0
 *    unless allow_any_temperature is true);
 *  - by default requests carrying tools and responses carrying tool_calls are
 *    excluded from the semantic layer (only the exact cache stores them), so a
 *    similar-looking question can never replay a tool call with wrong args;
 *  - only plain-text last-user-message requests are eligible; multimodal /
 *    empty / non-user endings skip the semantic layer;
 *  - embedding or vector-store failures are fail-open (reported through
 *    on_semantic_error and stats()['errors']) and never break the request;
 *  - vector entries expire lazily via payload expires_at on lookup.
 *
 * chatJson() is delegated to the exact cache only (no semantic matching).
 */
final class SemanticResponseCache implements ResponseCacheInterface
{
    private ResponseCacheInterface $exact;

    private EmbeddingProvider $embedder;

    private VectorStore $vectorStore;

    private float $threshold;

    private int $topK;

    /** @var int|null seconds; null = never expires */
    private ?int $ttlSeconds;

    private string $namespace;

    private int $maxQueryChars;

    private bool $allowTools;

    private bool $clearSemanticOnForgetAll;

    /** @var callable|null fn(array{id:string,score:float,query:string,response:ChatResponse,namespace:string}): void */
    private $onSemanticHit;

    /** @var callable|null fn(array{query:string,namespace:string,threshold:float,candidates:int}): void */
    private $onSemanticMiss;

    /** @var callable|null fn(\Throwable $e, string $operation): void */
    private $onSemanticError;

    /** @var callable|null fn(): int */
    private $clock;

    /** @var array<string, mixed>|null */
    private ?array $lastHit = null;

    /** @var array{hits: int, exact_hits: int, misses: int, writes: int, errors: int} */
    private array $stats = [
        'hits' => 0,
        'exact_hits' => 0,
        'misses' => 0,
        'writes' => 0,
        'errors' => 0,
    ];

    /**
     * @param array<string, mixed> $options
     *        threshold (float 0..1, default 0.93)
     *        top_k (int, default 3) — candidates checked per search
     *        ttl (int|null seconds, default 3600; null = no expiry)
     *        namespace (string, default: exact cache prefix)
     *        max_query_chars (int, default 4000)
     *        allow_tools (bool, default false) — allow requests with tools in
     *            the semantic layer (responses with tool_calls are still never
     *            stored semantically)
     *        clear_semantic_on_forget_all (bool, default false) — also call
     *            VectorStore::clear() from forgetAll(); only enable when the
     *            vector store is dedicated to this cache
     *        on_semantic_hit / on_semantic_miss / on_semantic_error callables
     *        clock (callable(): int, optional — injectable time for tests)
     */
    public function __construct(
        ResponseCacheInterface $exact,
        EmbeddingProvider $embedder,
        VectorStore $vectorStore,
        array $options = []
    ) {
        $this->exact = $exact;
        $this->embedder = $embedder;
        $this->vectorStore = $vectorStore;
        $this->threshold = isset($options['threshold'])
            ? max(0.0, min(1.0, (float) $options['threshold']))
            : 0.93;
        $this->topK = isset($options['top_k']) ? max(1, (int) $options['top_k']) : 3;
        if (array_key_exists('ttl', $options)) {
            $this->ttlSeconds = $options['ttl'] === null ? null : max(1, (int) $options['ttl']);
        } else {
            $this->ttlSeconds = 3600;
        }
        $this->namespace = isset($options['namespace']) && is_string($options['namespace']) && $options['namespace'] !== ''
            ? $options['namespace']
            : $exact->prefix();
        $this->maxQueryChars = isset($options['max_query_chars'])
            ? max(1, (int) $options['max_query_chars'])
            : 4000;
        $this->allowTools = (bool) ($options['allow_tools'] ?? false);
        $this->clearSemanticOnForgetAll = (bool) ($options['clear_semantic_on_forget_all'] ?? false);

        $this->onSemanticHit = isset($options['on_semantic_hit']) && is_callable($options['on_semantic_hit'])
            ? $options['on_semantic_hit']
            : null;
        $this->onSemanticMiss = isset($options['on_semantic_miss']) && is_callable($options['on_semantic_miss'])
            ? $options['on_semantic_miss']
            : null;
        $this->onSemanticError = isset($options['on_semantic_error']) && is_callable($options['on_semantic_error'])
            ? $options['on_semantic_error']
            : null;
        $this->clock = isset($options['clock']) && is_callable($options['clock'])
            ? $options['clock']
            : null;
    }

    public function prefix(): string
    {
        return $this->exact->prefix();
    }

    public function chatJsonEnabled(): bool
    {
        return $this->exact->chatJsonEnabled();
    }

    public function streamEnabled(): bool
    {
        return $this->exact->streamEnabled();
    }

    public function streamReplayChunkSize(): int
    {
        return $this->exact->streamReplayChunkSize();
    }

    public function isCacheable(ChatRequest $request): bool
    {
        return $this->exact->isCacheable($request);
    }

    public function lastHitInfo(): array
    {
        return $this->lastHit ?? [];
    }

    /**
     * Current isolation namespace (used in vector payloads and scope hashing).
     */
    public function namespace(): string
    {
        return $this->namespace;
    }

    public function threshold(): float
    {
        return $this->threshold;
    }

    /**
     * @return array{hits: int, exact_hits: int, misses: int, writes: int, errors: int}
     */
    public function stats(): array
    {
        return $this->stats;
    }

    public function resetStats(): void
    {
        $this->stats = [
            'hits' => 0,
            'exact_hits' => 0,
            'misses' => 0,
            'writes' => 0,
            'errors' => 0,
        ];
    }

    /**
     * Clear the underlying VectorStore. Only safe when the store is dedicated
     * to this cache (never call it on a store shared with RAG documents).
     */
    public function clearSemantic(): void
    {
        try {
            $this->vectorStore->clear();
        } catch (\Throwable $e) {
            $this->stats['errors']++;
            $this->notifyError($e, 'clear');
        }
    }

    public function get(array $chain, ChatRequest $request): ?ChatResponse
    {
        $this->lastHit = null;

        $cached = $this->exact->get($chain, $request);
        if ($cached !== null) {
            $this->stats['exact_hits']++;
            $this->lastHit = ['source' => 'exact'];

            return $cached;
        }

        if (! $this->isCacheable($request)) {
            return null;
        }
        if (! $this->allowTools && $this->hasTools($request)) {
            return null;
        }
        $query = $this->queryFor($request);
        if ($query === null) {
            return null;
        }
        $scope = $this->scopeFingerprint($chain, $request);

        try {
            $vector = $this->embedQuery($query);
            $matches = $this->vectorStore->search($vector, $this->topK, $this->threshold);
            $now = $this->now();

            foreach ($matches as $match) {
                if (! is_array($match)) {
                    continue;
                }
                $payload = isset($match['payload']) && is_array($match['payload']) ? $match['payload'] : [];
                $id = isset($match['id']) && is_string($match['id']) ? $match['id'] : '';

                if (($payload['namespace'] ?? null) !== $this->namespace
                    || ($payload['scope_fp'] ?? null) !== $scope
                ) {
                    continue;
                }
                if ($this->isExpired($payload, $now)) {
                    $this->safeDelete($id);
                    continue;
                }
                if (! isset($payload['response']) || ! is_array($payload['response'])) {
                    continue;
                }

                $response = ResponsePayload::decode($payload['response']);
                $score = isset($match['score']) && is_numeric($match['score']) ? (float) $match['score'] : 0.0;

                $this->stats['hits']++;
                $this->lastHit = ['source' => 'semantic', 'similarity' => round($score, 4)];
                if ($this->onSemanticHit !== null) {
                    try {
                        ($this->onSemanticHit)([
                            'id' => $id,
                            'score' => $score,
                            'query' => $query,
                            'response' => $response,
                            'namespace' => $this->namespace,
                        ]);
                    } catch (\Throwable $ignored) {
                        // observer failures never break the hit path
                    }
                }

                return $response;
            }

            $this->stats['misses']++;
            if ($this->onSemanticMiss !== null) {
                try {
                    ($this->onSemanticMiss)([
                        'query' => $query,
                        'namespace' => $this->namespace,
                        'threshold' => $this->threshold,
                        'candidates' => count($matches),
                    ]);
                } catch (\Throwable $ignored) {
                    // observer failures never break the miss path
                }
            }

            return null;
        } catch (\Throwable $e) {
            $this->stats['errors']++;
            $this->lastHit = null;
            $this->notifyError($e, 'get');

            return null;
        }
    }

    public function put(array $chain, ChatRequest $request, ChatResponse $response): void
    {
        $this->exact->put($chain, $request, $response);

        if (! $this->isCacheable($request)) {
            return;
        }
        $query = $this->queryFor($request);
        if ($query === null) {
            return;
        }
        if (! $this->allowTools && $this->hasTools($request)) {
            return;
        }
        // Never semantically replay tool calls: similar wording can ask for a
        // different tool argument (e.g. another order id).
        if ($response->toolCalls !== []) {
            return;
        }

        $scope = $this->scopeFingerprint($chain, $request);

        try {
            $vector = $this->embedQuery($query);
            $now = $this->now();
            $id = $this->entryId($scope, $query);
            $this->vectorStore->upsert($id, $vector, [
                'v' => 1,
                'namespace' => $this->namespace,
                'scope_fp' => $scope,
                'query' => $query,
                'embedder' => $this->embedder->name(),
                'response' => ResponsePayload::encode($response),
                'created_at' => $now,
                'expires_at' => $this->ttlSeconds !== null ? $now + $this->ttlSeconds : null,
            ]);
            $this->stats['writes']++;
        } catch (\Throwable $e) {
            $this->stats['errors']++;
            $this->notifyError($e, 'put');
        }
    }

    public function getJson(array $chain, ChatRequest $request): ?array
    {
        $this->lastHit = null;
        $data = $this->exact->getJson($chain, $request);
        if ($data !== null) {
            $this->stats['exact_hits']++;
            $this->lastHit = ['source' => 'exact'];
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function putJson(array $chain, ChatRequest $request, array $data, ChatResponse $response): void
    {
        $this->exact->putJson($chain, $request, $data, $response);
    }

    public function forget(array $chain, ChatRequest $request): void
    {
        $this->exact->forget($chain, $request);
        $query = $this->queryFor($request);
        if ($query === null) {
            return;
        }
        $this->safeDelete($this->entryId($this->scopeFingerprint($chain, $request), $query));
    }

    public function forgetAll(): int
    {
        $count = $this->exact->forgetAll();
        if ($this->clearSemanticOnForgetAll) {
            $this->clearSemantic();
        }

        return $count;
    }

    public function forgetModel(string $model): int
    {
        // VectorStore has no scan/filter delete; semantic entries are cleaned
        // lazily on expiry or via forget() / clearSemantic().
        return $this->exact->forgetModel($model);
    }

    public function forgetChain(array $chain): int
    {
        // Same limitation as forgetModel(): semantic entries expire by TTL.
        return $this->exact->forgetChain($chain);
    }

    /**
     * Extract the semantic query: the last message when it is a plain-text
     * user message (non-empty, no multimodal parts). Returns null otherwise.
     */
    private function queryFor(ChatRequest $request): ?string
    {
        $messages = $request->messages;
        if ($messages === []) {
            return null;
        }
        $last = $messages[count($messages) - 1];
        if (! $last instanceof Message) {
            return null;
        }
        if ($last->role !== 'user') {
            return null;
        }
        if ($last->parts !== null && $last->parts !== []) {
            return null;
        }
        $text = trim($last->content);
        if ($text === '') {
            return null;
        }
        if (function_exists('mb_substr')) {
            $text = mb_substr($text, 0, $this->maxQueryChars);
        } else {
            $text = substr($text, 0, $this->maxQueryChars);
        }

        return $text;
    }

    private function hasTools(ChatRequest $request): bool
    {
        return $request->tools !== null && $request->tools !== [];
    }

    /**
     * Isolation fingerprint: everything except the last user message that can
     * change the answer — chain order, model, request parameters, tools,
     * system prompt, prior history, namespace and embedder identity.
     *
     * @param list<string> $chain
     */
    private function scopeFingerprint(array $chain, ChatRequest $request): string
    {
        $payload = $request->toArray();
        if (isset($payload['messages']) && is_array($payload['messages']) && $payload['messages'] !== []) {
            array_pop($payload['messages']);
        }
        $payload['_cache'] = [
            'kind' => 'chat',
            'namespace' => $this->namespace,
            'chain' => array_values($chain),
            'embedder' => $this->embedder->name(),
        ];

        $encoded = json_encode(
            ResponsePayload::canonicalize($payload),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($encoded === false) {
            $encoded = serialize($payload);
        }

        return hash('sha256', $encoded);
    }

    private function entryId(string $scope, string $query): string
    {
        return sha1($this->namespace.'|'.$scope.'|'.$query);
    }

    /**
     * @return list<float>
     */
    private function embedQuery(string $query): array
    {
        $vector = $this->embedder->embed([$query])->first();
        if ($vector === null) {
            throw new RelayException('SemanticResponseCache: embedding provider returned no vector.');
        }

        return array_values($vector);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function isExpired(array $payload, int $now): bool
    {
        $expires = $payload['expires_at'] ?? null;

        return is_int($expires) && $expires > 0 && $expires <= $now;
    }

    private function safeDelete(string $id): void
    {
        if ($id === '') {
            return;
        }
        try {
            $this->vectorStore->delete($id);
        } catch (\Throwable $ignored) {
            // best-effort cleanup
        }
    }

    private function notifyError(\Throwable $e, string $operation): void
    {
        if ($this->onSemanticError === null) {
            return;
        }
        try {
            ($this->onSemanticError)($e, $operation);
        } catch (\Throwable $ignored) {
            // observer failures never break the request
        }
    }

    private function now(): int
    {
        if ($this->clock !== null) {
            return (int) ($this->clock)();
        }

        return time();
    }
}
