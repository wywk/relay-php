<?php

declare(strict_types=1);

namespace Relay;

use Relay\Contracts\Middleware;
use Relay\DTO\ChatRequest;

/**
 * Executes an ordered list of middlewares as an onion around a destination.
 *
 * Middlewares are applied in registration order: the first registered is the
 * outermost. Each receives ($request, $next) and returns the ChatRequest that
 * flows inward. The destination is the innermost callable (normally the
 * provider dispatch), receiving the fully transformed request.
 */
final class Pipeline
{
    /** @var list<Middleware> */
    private array $middlewares;

    /**
     * @param list<Middleware> $middlewares
     */
    public function __construct(array $middlewares = [])
    {
        $this->middlewares = array_values($middlewares);
    }

    public function add(Middleware $middleware): self
    {
        $this->middlewares[] = $middleware;

        return $this;
    }

    /**
     * Run the request through every middleware, then hand it to $destination.
     *
     * @param  callable(ChatRequest): ChatRequest  $destination
     */
    public function send(ChatRequest $request, callable $destination): ChatRequest
    {
        $next = $destination;
        for ($i = count($this->middlewares) - 1; $i >= 0; $i--) {
            $middleware = $this->middlewares[$i];
            $next = static function (ChatRequest $req) use ($middleware, $next): ChatRequest {
                return $middleware->handle($req, $next);
            };
        }

        return $next($request);
    }

    /**
     * Run the request through the middlewares alone and return the transformed
     * request. Useful for inspecting what the pipeline produces without
     * performing a network call.
     */
    public function transform(ChatRequest $request): ChatRequest
    {
        return $this->send($request, static function (ChatRequest $req): ChatRequest {
            return $req;
        });
    }
}
