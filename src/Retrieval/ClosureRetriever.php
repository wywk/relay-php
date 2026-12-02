<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Retriever;

/**
 * Adapts any callable (string $query, array $options): array into a
 * Retriever — the quickest way to plug an existing search function into
 * CachedRetriever.
 */
final class ClosureRetriever implements Retriever
{
    /** @var callable(string, array<string, mixed>): array */
    private $fn;

    /**
     * @param callable(string, array<string, mixed>): array $fn
     */
    public function __construct(callable $fn)
    {
        $this->fn = $fn;
    }

    public function retrieve(string $query, array $options = []): array
    {
        return ($this->fn)($query, $options);
    }
}
