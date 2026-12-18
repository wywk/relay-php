<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * Server-side message transport for McpServer::serve().
 *
 * Mirrors the client seam: transports only move decoded JSON-RPC messages,
 * protocol handling lives in McpServer. StdioServerTransport ships with
 * Relay; embedders can implement this over sockets, queues or test pipes.
 */
interface McpServerTransport
{
    /**
     * Wait up to $timeoutSeconds for the next decoded JSON-RPC message.
     *
     * Returns null on timeout or end of input (check eof()). Throws
     * McpException when a frame cannot be decoded.
     *
     * @return array<string, mixed>|null
     */
    public function receive(float $timeoutSeconds): ?array;

    /**
     * Write one JSON-RPC message (or a batch response list).
     *
     * @param array<int|string, mixed> $message
     */
    public function send(array $message): void;

    /**
     * True once the input side reached EOF and no buffered messages remain.
     */
    public function eof(): bool;

    /**
     * Release the transport. Must be idempotent.
     */
    public function close(): void;
}
