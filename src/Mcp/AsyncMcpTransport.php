<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Async\PromiseInterface;

/**
 * Optional capability for McpTransport implementations that can issue one
 * JSON-RPC request without blocking.
 *
 * McpClient detects it via instanceof and then runs callTools() /
 * callToolAsync() / McpToolBridge handlers concurrently: every call returns a
 * pending promise, and waiting on the combined promise drives all requests
 * (curl_multi in HttpTransport) at once. Transports without this interface
 * keep the synchronous one-request-at-a-time path.
 */
interface AsyncMcpTransport
{
    /**
     * Start one JSON-RPC request asynchronously.
     *
     * The returned promise resolves to the list of decoded JSON-RPC messages
     * found in the response (the response itself plus any interleaved
     * notifications), and rejects with McpException on failure (including
     * HTTP 401 after one OAuth refresh-and-retry attempt).
     *
     * @param array<string, mixed> $message JSON-RPC request (with id + method)
     * @param float|null           $timeout per-request timeout in seconds; null uses the transport default
     */
    public function sendRequestAsync(array $message, ?float $timeout = null): PromiseInterface;
}
