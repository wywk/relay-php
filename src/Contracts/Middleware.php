<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\ChatRequest;

/**
 * A request-level middleware. Middlewares form an onion around the request:
 * each one may transform the ChatRequest before passing it to $next, and may
 * wrap or replace what $next returns.
 *
 * Because the contract only transforms ChatRequest -> ChatRequest, it works
 * identically for synchronous chat() and asynchronous batch() calls. Use it
 * for redaction, header injection, message rewriting, etc. — never for
 * business logic or tool execution.
 */
interface Middleware
{
    /**
     * @param  callable(ChatRequest): ChatRequest  $next
     */
    public function handle(ChatRequest $request, callable $next): ChatRequest;
}
