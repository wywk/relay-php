<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\Async\PromiseInterface;

/**
 * A tool executor that can run calls concurrently.
 *
 * Relay executes the tool calls of a single model turn in parallel when the
 * configured executor implements this contract AND the agent is configured
 * with parallel_tools enabled (the default). Each call must return a promise;
 * the framework settles them all and feeds results back in the original call
 * order regardless of completion order.
 *
 * IMPORTANT (PHP has no fibers): wrapping a blocking handler in a promise does
 * NOT make it parallel — the call still blocks until it returns. To get real
 * concurrency the handler itself must be non-blocking (e.g. a Guzzle async
 * HTTP client, or any I/O layer that returns a deferred promise). Handlers
 * that return a plain value are fine too; they simply run sequentially.
 *
 * This is a separate, optional contract. ToolExecutor remains the required
 * interface, so existing executors keep working unchanged (the agent falls
 * back to sequential execution for them).
 */
interface AsyncToolExecutor
{
    /**
     * @param  array<string, mixed>  $arguments  decoded ToolCall arguments
     * @return PromiseInterface|\GuzzleHttp\Promise\PromiseInterface resolves to the string fed back to the model
     */
    public function executeAsync(string $name, array $arguments);
}
