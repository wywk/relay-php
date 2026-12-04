<?php

declare(strict_types=1);

namespace Relay\Contracts;

/**
 * Executes a tool call requested by the model.
 *
 * Relay transports tool-call intents but never executes them itself — the
 * implementation lives in application code. ToolRegistry is the batteries-
 * included implementation; implement this contract for a custom dispatcher.
 */
interface ToolExecutor
{
    /**
     * @param array<string, mixed> $arguments decoded ToolCall arguments
     * @return string result fed back to the model (plain text or JSON)
     */
    public function execute(string $name, array $arguments): string;
}
