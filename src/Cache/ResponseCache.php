<?php

declare(strict_types=1);

namespace Relay\Cache;

use Relay\Contracts\CacheStore;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;

/**
 * Exact-match response cache for Relay::chat() (plus opt-in chatJson() and
 * stream() replay since v2.8.0).
 *
 * The key is a SHA-256 over a canonical (recursively key-sorted) JSON view of
 * the provider chain plus the middleware-processed request — model, messages,
 * temperature, max tokens, response_format, tools, tool_choice and extra
 * parameters. Two requests share an entry only when they would send the same
 * payload to the same chain in the same order.
 *
 * Safety defaults:
 *  - Only requests with an explicit temperature <= 0 are cached unless
 *    'allow_any_temperature' => true. Omitting temperature means "provider
 *    default", which is often not deterministic, so null-temperature requests
 *    bypass the cache instead of silently freezing a random sample.
 *  - Anything read from the store is treated as untrusted: malformed or
 *    tampered entries decode to null and are ignored (a miss, never a fatal).
 *
 * Scope: Relay::chat() by default. chatJson() ('chat_json' => true) and
 * stream() replay ('stream' => true) are opt-in and off by default; both keep
 * the same temperature policy. stream() shares the chat() key so a response
 * cached by one can be replayed by the other.
 *
 * Batch invalidation uses a small index stored under "<prefix>__index" (the
 * CacheStore contract has no scan): forgetAll() / forgetModel() / forgetChain()
 * read it and delete the tracked keys. Index updates are not atomic; a lost
 * entry simply expires with its TTL.
 *
 * The store is whatever CacheStore the app already uses (Redis / Laravel
 * cache / ArrayCache ...), so a cached answer is shared across processes when
 * the store is shared — see docs/response-cache.md.
 */
final class ResponseCache
{
    private const DEFAULT_PREFIX = 'relay.response.';

    private const DEFAULT_TTL_SECONDS = 3600;

    private const DEFAULT_REPLAY_CHUNK_SIZE = 200;

    private CacheStore $store;

    private ?int $ttlSeconds;

    private string $prefix;

    private bool $allowAnyTemperature;

    /** @var bool cache chatJson() results (opt-in, default false) */
    private bool $cacheChatJson;

    /** @var bool replay/write cache for stream() (opt-in, default false) */
    private bool $cacheStream;

    /** @var int character count of each replayed stream chunk */
    private int $streamReplayChunkSize;

    /**
     * @param array<string, mixed> $options
     *        ttl (int|null, default 3600; null = no expiry)
     *        prefix (string, default 'relay.response.')
     *        allow_any_temperature (bool, default false)
     *        chat_json (bool, default false) — cache chatJson() data
     *        stream (bool, default false) — cache/replay stream() results
     *        stream_replay_chunk_size (int, default 200)
     */
    public function __construct(CacheStore $store, array $options = [])
    {
        $this->store = $store;

        if (array_key_exists('ttl', $options)) {
            $this->ttlSeconds = $options['ttl'] === null ? null : max(1, (int) $options['ttl']);
        } else {
            $this->ttlSeconds = self::DEFAULT_TTL_SECONDS;
        }

        $this->prefix = isset($options['prefix']) && is_string($options['prefix']) && $options['prefix'] !== ''
            ? $options['prefix']
            : self::DEFAULT_PREFIX;
        $this->allowAnyTemperature = (bool) ($options['allow_any_temperature'] ?? false);
        $this->cacheChatJson = (bool) ($options['chat_json'] ?? false);
        $this->cacheStream = (bool) ($options['stream'] ?? false);
        $this->streamReplayChunkSize = isset($options['stream_replay_chunk_size']) && is_numeric($options['stream_replay_chunk_size'])
            ? max(1, (int) $options['stream_replay_chunk_size'])
            : self::DEFAULT_REPLAY_CHUNK_SIZE;
    }

    public function prefix(): string
    {
        return $this->prefix;
    }

    public function chatJsonEnabled(): bool
    {
        return $this->cacheChatJson;
    }

    public function streamEnabled(): bool
    {
        return $this->cacheStream;
    }

    public function streamReplayChunkSize(): int
    {
        return $this->streamReplayChunkSize;
    }

    /**
     * Whether this request is eligible for caching under the current policy.
     */
    public function isCacheable(ChatRequest $request): bool
    {
        if ($this->allowAnyTemperature) {
            return true;
        }

        return $request->temperature !== null && $request->temperature <= 0.0;
    }

    /**
     * Cache key for a request on a chain (also useful for targeted deletes).
     *
     * @param list<string> $chain
     */
    public function key(array $chain, ChatRequest $request): string
    {
        return $this->keyFromPayload([
            'v' => 1,
            'chain' => array_values($chain),
            'request' => $request->toArray(),
        ]);
    }

    /**
     * Cache key for a chatJson() request (isolated from the chat() keys).
     *
     * @param list<string> $chain
     */
    public function chatJsonKey(array $chain, ChatRequest $request): string
    {
        return $this->keyFromPayload([
            'v' => 1,
            'kind' => 'chat_json',
            'chain' => array_values($chain),
            'request' => $request->toArray(),
        ]);
    }

    /**
     * Look up a cached response. Returns null on miss, on policy bypass, or
     * when the stored payload is corrupt.
     *
     * @param list<string> $chain
     */
    public function get(array $chain, ChatRequest $request): ?ChatResponse
    {
        if (! $this->isCacheable($request)) {
            return null;
        }

        $raw = $this->store->get($this->key($chain, $request));
        if (! is_array($raw)) {
            return null;
        }

        try {
            return self::decode($raw);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Store a successful response (no-op when the request is not cacheable).
     *
     * @param list<string> $chain
     */
    public function put(array $chain, ChatRequest $request, ChatResponse $response): void
    {
        if (! $this->isCacheable($request)) {
            return;
        }

        $key = $this->key($chain, $request);
        $this->store->set($key, self::encode($response), $this->ttlSeconds);
        $this->recordIndex($key, 'chat', $response->model !== '' ? $response->model : $request->model, $chain);
    }

    /**
     * Look up a cached chatJson() result.
     *
     * @param list<string> $chain
     * @return array{data: array<string, mixed>, response: ChatResponse}|null
     */
    public function getJson(array $chain, ChatRequest $request): ?array
    {
        if (! $this->isCacheable($request)) {
            return null;
        }

        $raw = $this->store->get($this->chatJsonKey($chain, $request));
        if (! is_array($raw) || ! isset($raw['data']) || ! is_array($raw['data'])) {
            return null;
        }
        if (! isset($raw['response']) || ! is_array($raw['response'])) {
            return null;
        }

        try {
            return [
                'data' => $raw['data'],
                'response' => self::decode($raw['response']),
            ];
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Store a successful chatJson() result along with its final ChatResponse
     * metadata (usage from repair rounds included).
     *
     * @param list<string> $chain
     * @param array<string, mixed> $data
     */
    public function putJson(array $chain, ChatRequest $request, array $data, ChatResponse $response): void
    {
        if (! $this->isCacheable($request)) {
            return;
        }

        $key = $this->chatJsonKey($chain, $request);
        $this->store->set($key, [
            'data' => $data,
            'response' => self::encode($response),
        ], $this->ttlSeconds);
        $this->recordIndex($key, 'chat_json', $response->model !== '' ? $response->model : $request->model, $chain);
    }

    /**
     * Remove one entry — the chat() and chatJson() keys for this
     * (chain, request) pair — and drop them from the index.
     *
     * @param list<string> $chain
     */
    public function forget(array $chain, ChatRequest $request): void
    {
        $chatKey = $this->key($chain, $request);
        $jsonKey = $this->chatJsonKey($chain, $request);
        $this->store->delete($chatKey);
        $this->store->delete($jsonKey);
        $this->removeIndexKeys([$chatKey, $jsonKey]);
    }

    /**
     * Remove every indexed entry under this prefix. Returns the number of
     * index entries removed.
     */
    public function forgetAll(): int
    {
        $index = $this->loadIndex();
        $count = 0;
        foreach ($index as $key => $ignored) {
            if (is_string($key) && $key !== '') {
                $this->store->delete($key);
                $count++;
            }
        }
        $this->store->delete($this->indexKey());

        return $count;
    }

    /**
     * Remove every indexed entry produced by the given model.
     */
    public function forgetModel(string $model): int
    {
        return $this->forgetMatching(static function (array $meta) use ($model): bool {
            return isset($meta['model']) && (string) $meta['model'] === $model;
        });
    }

    /**
     * Remove every indexed entry produced by the given provider chain (order
     * sensitive, matching the key derivation).
     *
     * @param list<string> $chain
     */
    public function forgetChain(array $chain): int
    {
        $wanted = array_values($chain);

        return $this->forgetMatching(static function (array $meta) use ($wanted): bool {
            if (! isset($meta['chain']) || ! is_array($meta['chain'])) {
                return false;
            }

            return array_values($meta['chain']) === $wanted;
        });
    }

    /**
     * @param callable(array<string, mixed>): bool $predicate
     */
    private function forgetMatching(callable $predicate): int
    {
        $index = $this->loadIndex();
        $count = 0;
        $kept = [];

        foreach ($index as $key => $meta) {
            if (! is_string($key) || ! is_array($meta)) {
                continue;
            }
            if ($predicate($meta)) {
                $this->store->delete($key);
                $count++;
                continue;
            }
            $kept[$key] = $meta;
        }

        if ($count > 0) {
            if ($kept === []) {
                $this->store->delete($this->indexKey());
            } else {
                $this->store->set($this->indexKey(), $kept, $this->ttlSeconds);
            }
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function keyFromPayload(array $payload): string
    {
        $encoded = json_encode(self::canonicalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = serialize($payload);
        }

        return $this->prefix.hash('sha256', $encoded);
    }

    private function indexKey(): string
    {
        return $this->prefix.'__index';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function loadIndex(): array
    {
        try {
            $raw = $this->store->get($this->indexKey());
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param list<string> $chain
     */
    private function recordIndex(string $key, string $kind, string $model, array $chain): void
    {
        try {
            $index = $this->loadIndex();
            $index[$key] = [
                'kind' => $kind,
                'model' => $model,
                'chain' => array_values($chain),
            ];
            $this->store->set($this->indexKey(), $index, $this->ttlSeconds);
        } catch (\Throwable $e) {
            // best-effort: the main entry is already written; a missing index
            // entry only means batch invalidation may not see it.
        }
    }

    /**
     * @param list<string> $keys
     */
    private function removeIndexKeys(array $keys): void
    {
        try {
            $index = $this->loadIndex();
            if ($index === []) {
                return;
            }
            $changed = false;
            foreach ($keys as $key) {
                if (array_key_exists($key, $index)) {
                    unset($index[$key]);
                    $changed = true;
                }
            }
            if (! $changed) {
                return;
            }
            if ($index === []) {
                $this->store->delete($this->indexKey());
            } else {
                $this->store->set($this->indexKey(), $index, $this->ttlSeconds);
            }
        } catch (\Throwable $e) {
            // best-effort
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function encode(ChatResponse $response): array
    {
        $toolCalls = [];
        foreach ($response->toolCalls as $call) {
            $toolCalls[] = [
                'id' => $call->id,
                'name' => $call->name,
                'arguments' => $call->arguments,
            ];
        }

        $usage = null;
        if ($response->usage !== null) {
            $u = $response->usage;
            $usage = [
                'prompt_tokens' => $u->promptTokens,
                'completion_tokens' => $u->completionTokens,
                'total_tokens' => $u->totalTokens,
                'prompt_tokens_details' => ['cached_tokens' => $u->cachedTokens],
                'cache_creation_input_tokens' => $u->cacheWriteTokens,
                'completion_tokens_details' => ['reasoning_tokens' => $u->reasoningTokens],
            ];
        }

        return [
            'content' => $response->content,
            'model' => $response->model,
            'provider' => $response->provider,
            'usage' => $usage,
            'request_id' => $response->requestId,
            'tool_calls' => $toolCalls,
            'finish_reason' => $response->finishReason,
            'reasoning' => $response->reasoning,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function decode(array $data): ChatResponse
    {
        if (! isset($data['content'], $data['model']) || ! is_string($data['content']) || ! is_string($data['model'])) {
            throw new \RuntimeException('Malformed cached response.');
        }

        $usage = isset($data['usage']) && is_array($data['usage'])
            ? Usage::fromArray($data['usage'])
            : null;

        $toolCalls = [];
        if (isset($data['tool_calls']) && is_array($data['tool_calls'])) {
            foreach ($data['tool_calls'] as $call) {
                if (is_array($call)) {
                    $toolCalls[] = new ToolCall(
                        (string) ($call['id'] ?? ''),
                        (string) ($call['name'] ?? ''),
                        (string) ($call['arguments'] ?? '')
                    );
                }
            }
        }

        return new ChatResponse(
            $data['content'],
            $data['model'],
            isset($data['provider']) && is_string($data['provider']) ? $data['provider'] : null,
            $usage,
            isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : null,
            $toolCalls,
            isset($data['finish_reason']) && is_string($data['finish_reason']) ? $data['finish_reason'] : null,
            isset($data['reasoning']) && is_string($data['reasoning']) ? $data['reasoning'] : null
        );
    }

    /**
     * Recursively sort associative arrays while preserving list order, so
     * ['a' => 1, 'b' => 2] and ['b' => 2, 'a' => 1] hash to the same key.
     *
     * @param mixed $value
     * @return mixed
     */
    private static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = true;
        $expected = 0;
        foreach ($value as $key => $ignored) {
            if ($key !== $expected) {
                $isList = false;
                break;
            }
            $expected++;
        }

        if ($isList) {
            $list = [];
            foreach ($value as $item) {
                $list[] = self::canonicalize($item);
            }

            return $list;
        }

        ksort($value);
        $map = [];
        foreach ($value as $key => $item) {
            $map[$key] = self::canonicalize($item);
        }

        return $map;
    }
}
