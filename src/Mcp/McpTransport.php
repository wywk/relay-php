<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Minimal message transport for the MCP client.
 *
 * One "message" is one decoded JSON-RPC object. Transports only move frames;
 * JSON-RPC semantics (ids, errors, initialize handshake) live in McpClient.
 * StdioTransport is the built-in implementation; tests and custom setups can
 * plug any other transport (e.g. an in-memory queue).
 */
interface McpTransport
{
    /**
     * Send one JSON-RPC message. Notifications carry no `id`; requests do.
     *
     * @param array<string, mixed> $message
     */
    public function send(array $message): void;

    /**
     * Wait up to $timeoutSeconds for the next decoded JSON-RPC message.
     *
     * Returns null when the timeout elapses without a complete message.
     * Throws McpException when the peer disappears or sends a frame that is
     * not a JSON object.
     *
     * @return array<string, mixed>|null
     */
    public function receive(float $timeoutSeconds): ?array;

    /**
     * Release the transport. Must be idempotent.
     */
    public function close(): void;
}
