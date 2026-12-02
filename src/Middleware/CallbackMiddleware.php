<?php

declare(strict_types=1);

namespace Relay\Middleware;

use Relay\Contracts\Middleware;
use Relay\DTO\ChatRequest;

/**
 * Wraps a plain callable as a middleware, so users can inject request-level
 * logic without declaring a class.
 *
 * Signature: fn(ChatRequest $request, callable $next): ChatRequest
 */
final class CallbackMiddleware implements Middleware
{
    /** @var callable */
    private $callback;

    public function __construct(callable $callback)
    {
        $this->callback = $callback;
    }

    public function handle(ChatRequest $request, callable $next): ChatRequest
    {
        $callback = $this->callback;

        return $callback($request, $next);
    }
}
