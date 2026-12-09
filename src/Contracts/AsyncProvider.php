<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\Async\PromiseInterface;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;

/**
 * Optional capability for providers that can issue a chat completion
 * asynchronously. Relay::batch() uses it for real concurrent fan-out.
 *
 * Providers that only implement {@see Provider} still work with batch():
 * Relay wraps their synchronous chat() call in a fulfilled promise, so they
 * simply run sequentially instead of concurrently. Implementing this
 * interface is therefore backward compatible and entirely optional.
 *
 * The promise type is Relay's own, so implementing this contract does not pull
 * in a third-party promise library.
 */
interface AsyncProvider extends Provider
{
    /**
     * Resolve with a ChatResponse, or reject with a typed ProviderException.
     *
     * The return type is deliberately left untyped. Relay accepts its own
     * promise or any thenable (Guzzle promises included) and normalises it
     * internally, so a provider written against v1 keeps compiling and running
     * without a single edit.
     *
     * @return PromiseInterface|\GuzzleHttp\Promise\PromiseInterface
     */
    public function chatAsync(ChatRequest $request);
}
