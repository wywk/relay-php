<?php

declare(strict_types=1);

namespace Relay\Mcp;

use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;

/**
 * Stateless MCP Streamable HTTP endpoint helper (v2.15.0).
 *
 * Wraps an McpServer for frameworks that hand you a request/response cycle:
 *
 *     $http = new McpServerHttp($server);
 *     $response = $http->handle(new HttpRequest(
 *         $_SERVER['REQUEST_METHOD'],
 *         '/mcp',
 *         ['Content-Type' => $_SERVER['CONTENT_TYPE'] ?? ''],
 *         file_get_contents('php://input')
 *     ));
 *     http_response_code($response->status());
 *     foreach ($response->headers() as $name => $value) {
 *         header($name.': '.$value);
 *     }
 *     echo $response->body();
 *
 * Semantics (MCP Streamable HTTP, JSON responses — no SSE stream):
 *  - POST with one JSON-RPC request  -> 200 application/json response;
 *  - POST with a notification (no id) -> 202 with an empty body;
 *  - POST with a JSON-RPC batch       -> 200 array of responses (202 when every
 *    message was a notification);
 *  - malformed / empty JSON body      -> 400 with JSON-RPC error -32700;
 *  - other HTTP methods               -> 405 with `Allow: POST`;
 *    (`GET` server-push SSE is not implemented; clients fall back to POST.)
 *
 * Sessions are not issued (no Mcp-Session-Id), so the endpoint works behind
 * PHP-FPM and horizontal load balancers without shared state.
 */
final class McpServerHttp
{
    private McpServer $server;

    public function __construct(McpServer $server)
    {
        $this->server = $server;
    }

    public function handle(HttpRequest $request): HttpResponse
    {
        if (strtoupper($request->method()) !== 'POST') {
            return $this->json(
                405,
                $this->error(null, McpServer::INVALID_REQUEST, 'Method Not Allowed: use POST for MCP Streamable HTTP.'),
                ['Allow' => 'POST']
            );
        }

        $raw = trim((string) $request->body());
        if ($raw === '') {
            return $this->json(400, $this->error(null, McpServer::PARSE_ERROR, 'Parse error: empty request body'));
        }
        $decoded = json_decode($raw, true);
        if (! is_array($decoded)) {
            return $this->json(400, $this->error(null, McpServer::PARSE_ERROR, 'Parse error: invalid JSON'));
        }

        if ($decoded === []) {
            return $this->json(400, $this->error(null, McpServer::INVALID_REQUEST, 'Invalid Request'));
        }

        if (McpServer::isBatchMessage($decoded)) {
            $responses = $this->server->handleBatch(array_values($decoded));
            if ($responses === []) {
                return new HttpResponse(202, [], '');
            }

            return $this->json(200, $responses);
        }

        $response = $this->server->handle($decoded);
        if ($response === null) {
            // Valid JSON-RPC notification (no id): accepted with no body.
            return new HttpResponse(202, [], '');
        }

        return $this->json(200, $response);
    }

    /**
     * Convenience for callers without an HttpRequest object (e.g. raw
     * framework globals): pass method, raw body and optional headers.
     *
     * @param array<string, string> $headers
     */
    public function handleRaw(string $method, string $body, array $headers = []): HttpResponse
    {
        return $this->handle(new HttpRequest($method, '/mcp', $headers, $body));
    }

    /**
     * @param mixed $payload
     * @param array<string, string> $headers
     */
    private function json(int $status, $payload, array $headers = []): HttpResponse
    {
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            $encoded = '{"jsonrpc":"2.0","id":null,"error":{"code":-32603,"message":"Internal error: response encoding failed"}}';
            $status = 500;
        }

        return new HttpResponse($status, array_merge(['Content-Type' => 'application/json'], $headers), $encoded);
    }

    /**
     * @param mixed $id
     * @return array<string, mixed>
     */
    private function error($id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => ['code' => $code, 'message' => $message],
        ];
    }
}
