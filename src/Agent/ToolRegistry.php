<?php

declare(strict_types=1);

namespace Relay\Agent;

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
 */
final class ToolRegistry implements ToolExecutor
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

        if (is_string($value)) {
            return $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? self::error('Tool result is not JSON-encodable.') : $encoded;
    }

    /**
     * Convenience: dispatch a whole ToolCall (uses its decoded arguments).
     */
    public function executeCall(ToolCall $call): string
    {
        return $this->execute($call->name, $call->argumentsArray());
    }

    private static function error(string $message): string
    {
        $encoded = json_encode(['error' => $message], JSON_UNESCAPED_UNICODE);

        return $encoded === false ? '{"error":"tool error"}' : $encoded;
    }
}
