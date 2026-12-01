<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Generator;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;

interface Provider
{
    public function name(): string;

    public function chat(ChatRequest $request): ChatResponse;

    /**
     * Stream chat completion deltas as they arrive (SSE).
     *
     * Yields {@see StreamDelta} instances; throws before yielding anything
     * if the request fails, so callers may retry or fall back safely.
     */
    public function stream(ChatRequest $request): \Generator;
}
