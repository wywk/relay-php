<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;

/**
 * Contract shared by the exact-match response cache (Relay\Cache\ResponseCache)
 * and wrappers such as Relay\Cache\SemanticResponseCache.
 *
 * Relay only talks to this interface, so swapping in a semantic wrapper keeps
 * the same hit/miss/guard/trace behaviour for chat(), stream() replay and
 * chatJson().
 */
interface ResponseCacheInterface
{
    public function prefix(): string;

    public function chatJsonEnabled(): bool;

    public function streamEnabled(): bool;

    public function streamReplayChunkSize(): int;

    /**
     * Metadata about the most recent successful cache lookup on this instance
     * (used for trace/log fields): e.g. ['source' => 'exact'] or
     * ['source' => 'semantic', 'similarity' => 0.97]. Empty when unknown.
     *
     * @return array<string, mixed>
     */
    public function lastHitInfo(): array;

    public function isCacheable(ChatRequest $request): bool;

    /**
     * @param list<string> $chain
     */
    public function get(array $chain, ChatRequest $request): ?ChatResponse;

    /**
     * @param list<string> $chain
     */
    public function put(array $chain, ChatRequest $request, ChatResponse $response): void;

    /**
     * @param list<string> $chain
     * @return array{data: array<string, mixed>, response: ChatResponse}|null
     */
    public function getJson(array $chain, ChatRequest $request): ?array;

    /**
     * @param list<string> $chain
     * @param array<string, mixed> $data
     */
    public function putJson(array $chain, ChatRequest $request, array $data, ChatResponse $response): void;

    /**
     * @param list<string> $chain
     */
    public function forget(array $chain, ChatRequest $request): void;

    public function forgetAll(): int;

    public function forgetModel(string $model): int;

    /**
     * @param list<string> $chain
     */
    public function forgetChain(array $chain): int;
}
