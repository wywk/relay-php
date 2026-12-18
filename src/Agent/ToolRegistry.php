<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Contracts\AsyncToolExecutor;
use Relay\Contracts\ToolExecutor;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;

/**
 * Default ToolExecutor: associates each Tool definition with a PHP callable
 * and dispatches model requests by name.
 *
 * The handler receives the decoded arguments array and returns a string (or
 * anything JSON-encodable) that is fed back to the model. Exceptions thrown
 * by a handler are caught here and returned as a JSON error payload so the
 * loop can continue — the model can then correct its call or give up.
 *
 * Also implements AsyncToolExecutor: a handler may return a PromiseInterface
 * to take part in parallel execution. A plain return value is wrapped in an
 * already-resolved promise, so the same registry works in both modes.
 */
final class ToolRegistry implements ToolExecutor, AsyncToolExecutor
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var array<string, callable> */
    private array $handlers = [];

    /**
     * Register a tool definition together with its implementation.
     * Re-registering the same name overwrites both entries.
     */
    public function register(Tool $tool, callable $handler): self
    {
        $this->tools[$tool->name] = $tool;
        $this->handlers[$tool->name] = $handler;

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->handlers[$name]);
    }

    public function remove(string $name): self
    {
        unset($this->tools[$name], $this->handlers[$name]);

        return $this;
    }

    /**
     * @return list<Tool> definitions to attach to ChatRequest::$tools
     */
    public function definitions(): array
    {
        return array_values($this->tools);
    }

    public function count(): int
    {
        return count($this->tools);
    }

    /**
     * Raw handlers keyed by tool name (aligned with definitions()). Used by
     * adapters such as McpServer::addToolsFrom() that need to expose registry
     * tools elsewhere without going through execute()'s JSON error wrapping.
     *
     * @return array<string, callable>
     */
    public function handlers(): array
    {
        return $this->handlers;
    }

    /**
     * Dispatch a call. Unknown tools and handler exceptions become JSON error
     * strings rather than thrown exceptions, so the agent loop can continue.
     *
     * @param array<string, mixed> $arguments
     */
    public function execute(string $name, array $arguments): string
    {
        if (! isset($this->handlers[$name])) {
            return self::error(sprintf('Unknown tool "%s". Available: %s', $name, implode(', ', array_keys($this->handlers)) ?: '(none)'));
        }

        try {
            $value = ($this->handlers[$name])($arguments);
        } catch (\Throwable $e) {
            return self::error(sprintf('Tool "%s" failed: %s', $name, $e->getMessage()));
        }

        if ($value instanceof PromiseInterface || (is_object($value) && method_exists($value, 'wait'))) {
            // Synchronous path with an async handler: block and normalise.
            try {
                $value = $value->wait();
            } catch (\Throwable $e) {
                return self::error(sprintf('Tool "%s" failed: %s', $name, $e->getMessage()));
            }
        }

        return self::stringify($value);
    }

    /**
     * Async dispatch for parallel execution. A handler returning a promise is
     * used as-is (its resolved value normalised, rejection turned into an
     * error string); a plain return value becomes an already-resolved promise.
     * Unknown tools and thrown exceptions never reject — they resolve to an
     * error payload, so one bad tool cannot abort the whole batch.
     */
    public function executeAsync(string $name, array $arguments): PromiseInterface
    {
        if (! isset($this->handlers[$name])) {
            return Promise::value(self::error(sprintf(
                'Unknown tool "%s". Available: %s',
                $name,
                implode(', ', array_keys($this->handlers)) ?: '(none)'
            )));
        }

        try {
            $value = ($this->handlers[$name])($arguments);
        } catch (\Throwable $e) {
            return Promise::value(self::error(sprintf('Tool "%s" failed: %s', $name, $e->getMessage())));
        }

        // Any thenable (Relay's promise, a Guzzle promise from a handler
        // written against v1) is adapted; a plain value is wrapped. Either way
        // the chain resolves to a string.
        return Promise::adapt($value)->then(
            static function ($resolved) {
                return self::stringify($resolved);
            },
            static function (\Throwable $e) use ($name) {
                return self::error(sprintf('Tool "%s" failed: %s', $name, $e->getMessage()));
            }
        );
    }

    /**
     * Convenience: dispatch a whole ToolCall (uses its decoded arguments).
     */
    public function executeCall(ToolCall $call): string
    {
        return $this->execute($call->name, $call->argumentsArray());
    }

    /**
     * @param mixed $value
     */
    private static function stringify($value): string
    {
        if (is_string($value)) {
            return $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? self::error('Tool result is not JSON-encodable.') : $encoded;
    }

    public static function error(string $message): string
    {
        $encoded = json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '{"error":"tool error"}' : $encoded;
    }
}
