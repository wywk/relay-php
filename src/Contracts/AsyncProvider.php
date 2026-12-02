<?php

declare(strict_types=1);

namespace Relay\Contracts;

use GuzzleHttp\Promise\PromiseInterface;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;

/**
 * Optional capability for providers that can issue a chat completion
 * asynchronously via Guzzle promises. Relay::batch() uses it for real
 * concurrent fan-out.
 *
 * Providers that only implement {@see Provider} still work with batch():
 * Relay wraps their synchronous chat() call in a fulfilled promise, so they
 * simply run sequentially instead of concurrently. Implementing this
 * interface is therefore backward compatible and entirely optional.
 */
interface AsyncProvider extends Provider
{
    /**
     * Resolve with a ChatResponse, or reject with a typed ProviderException.
     */
    public function chatAsync(ChatRequest $request): PromiseInterface;
}
