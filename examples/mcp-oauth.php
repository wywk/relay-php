<?php

declare(strict_types=1);

/**
 * MCP OAuth + concurrent tool calls — fully offline, no network required.
 *
 * A scripted Relay\Http\Transport plays the OAuth authorization server and an
 * MCP Streamable HTTP endpoint. The example walks through:
 *   1. metadata discovery (RFC 9728 protected resource -> RFC 8414 auth server)
 *   2. authorization code + PKCE (beginAuthorization / exchangeCode)
 *   3. HTTP 401 from the MCP endpoint -> token refresh -> automatic retry
 *   4. concurrent tools/call via callTools() (curl_multi in production)
 *
 * Run with: php examples/mcp-oauth.php
 *
 * Production: drop the scripted transport and point at real URLs —
 *
 *     $oauth = new OAuthClient([
 *         'resource'      => 'https://mcp.example.com/mcp',
 *         'client_id'     => '...',
 *         'client_secret' => '...',
 *         'grant_type'    => 'client_credentials',   // or authorization_code + PKCE
 *         'store'         => new FileTokenStore('/var/lib/app/mcp-oauth.json'),
 *     ]);
 *     $client = McpClient::http('https://mcp.example.com/mcp', ['oauth' => $oauth]);
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\McpClient;
use Relay\Mcp\OAuth\ArrayTokenStore;
use Relay\Mcp\OAuth\OAuthClient;

/**
 * Scripted OAuth + MCP server. The MCP endpoint only accepts Bearer at-2, so
 * the first MCP request made with at-1 receives HTTP 401 and exercises the
 * refresh-and-retry path.
 */
final class ExampleOAuthTransport implements Transport
{
    public int $tokenRequests = 0;

    public int $refreshRequests = 0;

    public function send(HttpRequest $request): HttpResponse
    {
        $uri = $request->uri();

        if (strpos($uri, '/.well-known/oauth-protected-resource') !== false) {
            return $this->json(200, [
                'resource' => 'https://mcp.example.test/mcp',
                'authorization_servers' => ['https://auth.example.test'],
            ]);
        }
        if (strpos($uri, '/.well-known/oauth-authorization-server') !== false) {
            return $this->json(200, [
                'issuer' => 'https://auth.example.test',
                'authorization_endpoint' => 'https://auth.example.test/authorize',
                'token_endpoint' => 'https://auth.example.test/token',
                'registration_endpoint' => 'https://auth.example.test/register',
                'token_endpoint_auth_methods_supported' => ['client_secret_post', 'none'],
            ]);
        }
        if ($uri === 'https://auth.example.test/token') {
            $this->tokenRequests++;
            parse_str((string) $request->body(), $form);
            $grant = $form['grant_type'] ?? '';
            if ($grant === 'authorization_code') {
                if (($form['code_verifier'] ?? '') === '') {
                    return $this->json(400, ['error' => 'invalid_request', 'error_description' => 'PKCE verifier missing']);
                }

                return $this->json(200, [
                    'access_token' => 'at-1',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'refresh_token' => 'rt-1',
                    'scope' => $form['scope'] ?? 'mcp:tools',
                ]);
            }
            if ($grant === 'refresh_token') {
                $this->refreshRequests++;

                return $this->json(200, [
                    'access_token' => 'at-2',
                    'token_type' => 'Bearer',
                    'expires_in' => 3600,
                    'refresh_token' => 'rt-2',
                ]);
            }

            return $this->json(400, ['error' => 'unsupported_grant_type']);
        }

        // MCP notifications (notifications/initialized) and session DELETE.
        return new HttpResponse(202, [], '');
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $payload = json_decode((string) $request->body(), true);
        $payload = is_array($payload) ? $payload : [];

        if ($request->header('Authorization') !== 'Bearer at-2') {
            return $this->streamResponse(new HttpResponse(
                401,
                ['Content-Type' => 'application/json'],
                '{"error":"invalid_token"}'
            ));
        }

        $method = $payload['method'] ?? '';
        $id = $payload['id'] ?? null;
        if ($method === 'initialize') {
            $result = [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => new stdClass()],
                'serverInfo' => ['name' => 'demo-mcp', 'version' => '1.0'],
            ];
        } elseif ($method === 'tools/list') {
            $result = ['tools' => [
                ['name' => 'echo', 'description' => 'Echo text', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]],
                ['name' => 'upper', 'description' => 'Uppercase text', 'inputSchema' => ['type' => 'object', 'properties' => ['text' => ['type' => 'string']]]],
            ]];
        } else {
            $result = $this->toolResult($payload);
        }

        return $this->streamResponse($this->json(200, ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result]));
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        if ($request->header('Authorization') !== 'Bearer at-2') {
            return Promise::error(TransportException::fromStatus(401, [], '{"error":"invalid_token"}'));
        }
        $payload = json_decode((string) $request->body(), true);
        $payload = is_array($payload) ? $payload : [];

        return Promise::value($this->json(200, [
            'jsonrpc' => '2.0',
            'id' => $payload['id'] ?? null,
            'result' => $this->toolResult($payload),
        ]));
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function toolResult(array $payload): array
    {
        $name = $payload['params']['name'] ?? '';
        $text = (string) ($payload['params']['arguments']['text'] ?? '');
        $output = $name === 'upper' ? strtoupper($text) : $text;

        return ['content' => [['type' => 'text', 'text' => $output]]];
    }

    /**
     * @param array<string, mixed> $data
     */
    private function json(int $status, array $data): HttpResponse
    {
        return new HttpResponse($status, ['Content-Type' => 'application/json'], (string) json_encode($data));
    }

    private function streamResponse(HttpResponse $response): StreamingResponse
    {
        $state = new stdClass();
        $state->status = $response->status();
        $state->headers = $response->headers();
        $body = $response->body();
        $factory = static function () use ($body): \Generator {
            if ($body !== '') {
                yield $body;
            }
        };

        return new StreamingResponse($factory, $state);
    }
}

$transport = new ExampleOAuthTransport();
$store = new ArrayTokenStore();
$oauth = new OAuthClient([
    'resource' => 'https://mcp.example.test/mcp',
    'client_id' => 'demo-client',
    'client_secret' => 'demo-secret',
    'redirect_uri' => 'http://localhost:8765/callback',
    'scope' => 'mcp:tools',
    'store' => $store,
    'transport' => $transport,
]);

// 1. Discovery.
$metadata = $oauth->discover();
echo "--- OAuth discovery ---\n";
echo 'token_endpoint: '.$metadata['token_endpoint']."\n";
echo 'authorization_endpoint: '.$metadata['authorization_endpoint']."\n";

// 2. PKCE authorization URL + code exchange.
$pending = $oauth->beginAuthorization();
echo "\n--- PKCE authorization ---\n";
echo 'url: '.$pending['url']."\n";
$token = $oauth->exchangeCode('demo-code', $pending['state']);
echo 'exchanged token: '.$token->accessToken().' (refresh: '.$token->refreshToken().")\n";

// 3. McpClient with OAuth: the MCP endpoint accepts only at-2, so initialize
//    gets 401 -> OAuthClient refreshes with rt-1 -> request is replayed with at-2.
$client = McpClient::http('https://mcp.example.test/mcp', [
    'oauth' => $oauth,
    'transport' => $transport,
    'timeout' => 5.0,
]);

echo "\n--- 401 refresh + retry ---\n";
$tools = $client->listTools();
echo 'tools: '.implode(', ', array_map(static function ($tool): string {
    return $tool->name;
}, $tools))."\n";
$current = $store->load('https://mcp.example.test/mcp');
echo 'stored token after retry: '.$current->accessToken().' (refresh: '.$current->refreshToken().")\n";
echo 'refresh requests: '.$transport->refreshRequests."\n";

// 4. Concurrent tool calls (curl_multi in production HttpTransport).
echo "\n--- concurrent callTools ---\n";
$results = $client->callTools([
    ['name' => 'echo', 'arguments' => ['text' => 'hello']],
    ['name' => 'upper', 'arguments' => ['text' => 'relay']],
    ['name' => 'echo', 'arguments' => ['text' => 'oauth']],
]);
foreach ($results as $index => $result) {
    echo '#'.$index.': '.$result->text()."\n";
}

$client->close();
