<?php

declare(strict_types=1);

namespace Relay\Cache;

use Relay\Contracts\CacheStore;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;

/**
 * Exact-match response cache for Relay::chat().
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
 * Scope: wired into Relay::chat() only. stream() / chatJson() / batch() are
 * intentionally not cached in this version (streaming needs chunk replay and
 * chatJson carries repair/validation state).
 *
 * The store is whatever CacheStore the app already uses (Redis / Laravel
 * cache / ArrayCache ...), so a cached answer is shared across processes when
 * the store is shared — see docs/response-cache.md.
 */
final class ResponseCache
{
    private const DEFAULT_PREFIX = 'relay.response.';

    private const DEFAULT_TTL_SECONDS = 3600;

    private CacheStore $store;

    private ?int $ttlSeconds;

    private string $prefix;

    private bool $allowAnyTemperature;

    /**
     * @param array<string, mixed> $options
     *        ttl (int|null, default 3600; null = no expiry)
     *        prefix (string, default 'relay.response.')
     *        allow_any_temperature (bool, default false)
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
        $payload = [
            'v' => 1,
            'chain' => array_values($chain),
            'request' => $request->toArray(),
        ];
        $encoded = json_encode(self::canonicalize($payload), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = serialize($payload);
        }

        return $this->prefix.hash('sha256', $encoded);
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

        $this->store->set($this->key($chain, $request), self::encode($response), $this->ttlSeconds);
    }

    /**
     * Remove one entry (e.g. after a prompt/tool change the caller knows about).
     *
     * @param list<string> $chain
     */
    public function forget(array $chain, ChatRequest $request): void
    {
        $this->store->delete($this->key($chain, $request));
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
