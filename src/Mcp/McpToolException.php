<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Exceptions\RelayException;

/**
 * Raised by the bridged tool handler when an MCP `tools/call` result carries
 * `isError: true`. The agent loop catches handler exceptions and feeds the
 * message back to the model, so a failing MCP tool never aborts the run.
 */
final class McpToolException extends RelayException
{
    private string $toolName;

    private McpToolResult $result;

    public function __construct(string $toolName, McpToolResult $result)
    {
        $text = $result->text();
        parent::__construct(sprintf(
            'MCP tool "%s" returned an error%s',
            $toolName,
            $text !== '' ? ': '.$text : '.'
        ));
        $this->toolName = $toolName;
        $this->result = $result;
    }

    public function toolName(): string
    {
        return $this->toolName;
    }

    public function result(): McpToolResult
    {
        return $this->result;
    }
}
