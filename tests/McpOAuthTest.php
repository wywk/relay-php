<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Relay\Http\CurlTransport;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\StreamingResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\HttpTransport;
use Relay\Mcp\McpClient;
use Relay\Mcp\McpException;
use Relay\Mcp\OAuth\ArrayTokenStore;
use Relay\Mcp\OAuth\FileTokenStore;
use Relay\Mcp\OAuth\OAuthClient;
use Relay\Mcp\OAuth\OAuthToken;
use Relay\Mcp\OAuth\TokenProvider;

/**
 * MCP OAuth: token value object, stores, PKCE authorization code flow,
 * refresh rotation, client credentials, discovery, dynamic registration, and
 * HttpTransport's bearer injection + 401 refresh/retry (sync, poll, async)
 * including an end-to-end run against a real local HTTP server.
 */
final class McpOAuthTest extends TestCase
{
    /** @var resource|null */
    private static $server;

    /** @var string */
    private static string $base = '';

    /** @var string */
    private static string $unavailable = '';

    public static function setUpBeforeClass(): void
    {
        if (! function_exists('curl_init')) {
            self::$unavailable = 'the curl extension is not loaded';

            return;
        }
        $port = self::freePort();
        if ($port === 0) {
            self::$unavailable = 'could not reserve a local port';

            return;
        }
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'w'],
            2 => ['file', sys_get_temp_dir().'/relay-mcp-oauth-server.log', 'a'],
        ];
        $process = @proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, __DIR__.'/fixtures/http-router.php'],
            $descriptors,
            $pipes
        );
        if (! is_resource($process)) {
            self::$unavailable = 'the PHP built-in server could not be started';

            return;
        }
        self::$server = $process;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (is_resource($probe)) {
                fclose($probe);
                self::$base = 'http://127.0.0.1:'.$port;

                return;
            }
            usleep(50000);
        }
        self::$unavailable = 'the PHP built-in server did not accept connections';
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    private static function freePort(): int
    {
        $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($socket === false) {
            return 0;
        }
        $name = stream_socket_get_name($socket, false);
        fclose($socket);
        if (! is_string($name) || strrpos($name, ':') === false) {
            return 0;
        }

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers
     */
    private static function jsonResponse(int $status, array $data, array $headers = []): HttpResponse
    {
        return new HttpResponse(
            $status,
            array_merge(['Content-Type' => 'application/json'], $headers),
            (string) json_encode($data)
        );
    }

    /**
     * @param array<string, string> $headers
     * @param list<string>          $lines
     */
    private static function streamResponse(int $status, array $headers, array $lines): StreamingResponse
    {
        $state = new \stdClass();
        $state->status = $status;
        $state->headers = [];
        foreach ($headers as $name => $value) {
            $state->headers[strtolower((string) $name)] = (string) $value;
        }
        $factory = static function () use ($lines): \Generator {
            foreach ($lines as $line) {
                yield $line;
            }
        };

        return new StreamingResponse($factory, $state);
    }

    public function testTokenParsingExpiryPersistenceAndStores(): void
    {
        $token = OAuthToken::fromArray([
            'access_token' => 'abc',
            'token_type' => 'bearer',
            'expires_in' => 3600,
            'refresh_token' => 'r1',
            'scope' => 'tools read',
        ], 1000);
        self::assertSame('abc', $token->accessToken());
        self::assertSame('bearer', $token->tokenType());
        self::assertSame('Bearer abc', $token->authorizationHeader());
        self::assertSame('r1', $token->refreshToken());
        self::assertSame(4600, $token->expiresAt());
        self::assertSame('tools read', $token->scope());
        self::assertTrue($token->canRefresh());
        self::assertFalse($token->isExpired(0, 1000));
        self::assertTrue($token->isExpired(60, 4550), 'within the 60s skew window');
        self::assertFalse($token->isExpired(0, 4599));

        $roundTrip = OAuthToken::fromArray($token->toArray(), 99999);
        self::assertSame(4600, $roundTrip->expiresAt());
        self::assertSame('r1', $roundTrip->refreshToken());
        self::assertSame('tools read', $roundTrip->scope());

        $forever = new OAuthToken('plain');
        self::assertNull($forever->expiresAt());
        self::assertFalse($forever->isExpired(999999999));
        self::assertFalse($forever->canRefresh());
        self::assertSame('Bearer plain', $forever->authorizationHeader());

        try {
            OAuthToken::fromArray(['token_type' => 'Bearer']);
            self::fail('missing access_token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('access_token', $e->getMessage());
        }
        try {
            new OAuthToken('   ');
            self::fail('blank access token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('must not be empty', $e->getMessage());
        }

        $memory = new ArrayTokenStore();
        self::assertNull($memory->load('a'));
        $memory->save('a', $token);
        self::assertSame('abc', $memory->load('a')->accessToken());
        $memory->clear('a');
        self::assertNull($memory->load('a'));

        $path = sys_get_temp_dir().'/relay-oauth-tokens-'.bin2hex(random_bytes(5)).'/tokens.json';
        $file = new FileTokenStore($path);
        self::assertNull($file->load('missing'));
        $file->save('one', $token);
        $file->save('two', new OAuthToken('second', 'Bearer', null, time() + 100));
        self::assertStringEndsWith('600', sprintf('%o', fileperms($path)));

        $reloaded = new FileTokenStore($path);
        self::assertSame('abc', $reloaded->load('one')->accessToken());
        self::assertSame('second', $reloaded->load('two')->accessToken());
        $reloaded->clear('one');
        self::assertNull($reloaded->load('one'));
        self::assertSame('second', $reloaded->load('two')->accessToken());

        file_put_contents($path, '{not json');
        self::assertNull($reloaded->load('two'), 'corrupt file reads as no token');
        @unlink($path);
        @rmdir(dirname($path));

        try {
            new FileTokenStore('  ');
            self::fail('blank path must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('non-empty', $e->getMessage());
        }
    }

    public function testPkceAuthorizationUrlAndCodeExchange(): void
    {
        $pkce = OAuthClient::createPkce();
        self::assertGreaterThanOrEqual(43, strlen($pkce['code_verifier']));
        self::assertLessThanOrEqual(128, strlen($pkce['code_verifier']));
        self::assertSame(
            rtrim(strtr(base64_encode(hash('sha256', $pkce['code_verifier'], true)), '+/', '-_'), '='),
            $pkce['code_challenge']
        );
        self::assertStringNotContainsString('=', $pkce['code_challenge']);
        self::assertStringNotContainsString('+', $pkce['code_challenge']);

        $fake = new McpOAuthFakeHttpTransport();
        $store = new ArrayTokenStore();
        $client = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'client-1',
            'redirect_uri' => 'http://localhost:8765/callback',
            'scope' => ['tools:read', 'tools:write'],
            'authorization_endpoint' => 'https://auth.example.test/authorize',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $store,
            'transport' => $fake,
        ]);

        $pending = $client->beginAuthorization();
        $parts = parse_url($pending['url']);
        self::assertSame('https', $parts['scheme']);
        self::assertSame('/authorize', $parts['path']);
        parse_str($parts['query'] ?? '', $query);
        self::assertSame('code', $query['response_type']);
        self::assertSame('client-1', $query['client_id']);
        self::assertSame('http://localhost:8765/callback', $query['redirect_uri']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertSame(OAuthClient::codeChallenge($pending['code_verifier']), $query['code_challenge']);
        self::assertSame($pending['state'], $query['state']);
        self::assertSame(32, strlen($pending['state']));
        self::assertSame('tools:read tools:write', $query['scope']);
        self::assertSame('https://mcp.example.test/mcp', $query['resource']);
        self::assertSame([], $fake->requests, 'explicit endpoints must not trigger discovery');

        $fake->queueSend(self::jsonResponse(200, [
            'access_token' => 'at-1',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-1',
            'scope' => 'tools:read tools:write',
        ]));
        $token = $client->exchangeCode('the-code', $pending['state']);
        self::assertSame('at-1', $token->accessToken());
        self::assertSame('rt-1', $token->refreshToken());

        self::assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        self::assertSame('POST', $request->method());
        self::assertSame('https://auth.example.test/token', $request->uri());
        self::assertStringContainsString('application/x-www-form-urlencoded', (string) $request->header('Content-Type'));
        self::assertNull($request->header('Authorization'), 'public client uses token_endpoint_auth_method none');
        parse_str((string) $request->body(), $form);
        self::assertSame('authorization_code', $form['grant_type']);
        self::assertSame('the-code', $form['code']);
        self::assertSame('http://localhost:8765/callback', $form['redirect_uri']);
        self::assertSame($pending['code_verifier'], $form['code_verifier']);
        self::assertSame('client-1', $form['client_id']);
        self::assertSame('https://mcp.example.test/mcp', $form['resource']);

        self::assertSame('at-1', $client->accessToken());
        self::assertSame('Bearer at-1', $client->authorizationHeader());
        self::assertCount(1, $fake->requests, 'valid stored token must not hit the network');

        try {
            $client->exchangeCode('another-code');
            self::fail('missing PKCE verifier must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('code_verifier', $e->getMessage());
        }

        $stateless = new OAuthClient([
            'client_id' => 'client-1',
            'redirect_uri' => 'http://localhost:8765/callback',
            'authorization_endpoint' => 'https://auth.example.test/authorize',
            'token_endpoint' => 'https://auth.example.test/token',
            'transport' => $fake,
            'store' => new ArrayTokenStore(),
        ]);
        $fake->queueSend(self::jsonResponse(200, ['access_token' => 'at-2', 'expires_in' => 60]));
        $stateless->exchangeCode('code-2', null, 'explicit-verifier', 'http://localhost:8765/callback');
        parse_str((string) end($fake->requests)->body(), $form2);
        self::assertSame('explicit-verifier', $form2['code_verifier']);

        $custom = $stateless->beginAuthorization(['state' => 'fixed-state', 'code_verifier' => 'fixed-verifier', 'extra_params' => ['prompt' => 'consent']]);
        self::assertStringContainsString('state=fixed-state', $custom['url']);
        self::assertStringContainsString('prompt=consent', $custom['url']);
        self::assertStringContainsString('code_challenge='.OAuthClient::codeChallenge('fixed-verifier'), $custom['url']);
    }

    public function testRefreshRotationProactiveRefreshAndErrors(): void
    {
        $fake = new McpOAuthFakeHttpTransport();
        $store = new ArrayTokenStore();
        $oauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'client_secret' => 'secret',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $store,
            'store_key' => 'k',
            'transport' => $fake,
            'refresh_skew' => 60,
        ]);

        // Expired token -> proactive refresh with rotation.
        $store->save('k', new OAuthToken('old', 'Bearer', 'rt-old', time() - 10));
        $fake->queueSend(self::jsonResponse(200, [
            'access_token' => 'new',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-new',
        ]));
        self::assertSame('new', $oauth->accessToken());
        self::assertCount(1, $fake->requests);
        $body = (string) $fake->requests[0]->body();
        parse_str($body, $form);
        self::assertSame('refresh_token', $form['grant_type']);
        self::assertSame('rt-old', $form['refresh_token']);
        self::assertSame('https://mcp.example.test/mcp', $form['resource']);
        self::assertSame('Basic '.base64_encode('cid:secret'), $fake->requests[0]->header('Authorization'));
        $stored = $store->load('k');
        self::assertSame('new', $stored->accessToken());
        self::assertSame('rt-new', $stored->refreshToken());

        // Still valid -> no network.
        self::assertSame('new', $oauth->accessToken());
        self::assertCount(1, $fake->requests);

        // Response without refresh_token keeps the previous one.
        $store->save('k', new OAuthToken('old2', 'Bearer', 'rt-keep', time() - 5));
        $fake->queueSend(self::jsonResponse(200, ['access_token' => 'new2', 'expires_in' => 3600]));
        $refreshed = $oauth->refresh();
        self::assertSame('rt-keep', $refreshed->refreshToken());
        self::assertSame('new2', $store->load('k')->accessToken());

        // Within refresh_skew even though not strictly expired.
        $store->save('k', new OAuthToken('almost', 'Bearer', 'rt-skew', time() + 30));
        $fake->queueSend(self::jsonResponse(200, ['access_token' => 'skewed', 'expires_in' => 3600, 'refresh_token' => 'rt-skew-2']));
        self::assertSame('skewed', $oauth->accessToken());

        // Expired without refresh token.
        $store->save('k', new OAuthToken('dead', 'Bearer', null, time() - 1));
        try {
            $oauth->accessToken();
            self::fail('expired token without refresh_token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('expired', $e->getMessage());
            self::assertStringContainsString('refresh_token', $e->getMessage());
        }
        try {
            $oauth->refresh();
            self::fail('refresh without refresh_token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('no refresh_token', $e->getMessage());
        }

        // Token endpoint error is surfaced with error + description.
        $store->save('k', new OAuthToken('old3', 'Bearer', 'rt-bad', time() - 1));
        $fake->queueSend(self::jsonResponse(400, ['error' => 'invalid_grant', 'error_description' => 'refresh expired']));
        try {
            $oauth->accessToken();
            self::fail('failed refresh must throw');
        } catch (McpException $e) {
            self::assertSame(400, $e->rpcCode());
            self::assertStringContainsString('HTTP 400', $e->getMessage());
            self::assertStringContainsString('invalid_grant', $e->getMessage());
            self::assertStringContainsString('refresh expired', $e->getMessage());
        }

        // No stored token at all.
        $empty = new OAuthClient([
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'transport' => $fake,
            'store' => new ArrayTokenStore(),
        ]);
        try {
            $empty->accessToken();
            self::fail('missing token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('No MCP OAuth token', $e->getMessage());
        }
    }

    public function testClientCredentialsAuthMethodsAnd401Recovery(): void
    {
        $fake = new McpOAuthFakeHttpTransport();
        $store = new ArrayTokenStore();
        $oauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'svc',
            'client_secret' => 's3cret',
            'grant_type' => 'client_credentials',
            'scope' => 'mcp:tools',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $store,
            'transport' => $fake,
        ]);
        self::assertInstanceOf(TokenProvider::class, $oauth);

        $fake->queueSend(self::jsonResponse(200, ['access_token' => 'cc-1', 'expires_in' => 3600]));
        self::assertSame('cc-1', $oauth->accessToken());
        self::assertCount(1, $fake->requests);
        parse_str((string) $fake->requests[0]->body(), $form);
        self::assertSame('client_credentials', $form['grant_type']);
        self::assertSame('mcp:tools', $form['scope']);
        self::assertSame('https://mcp.example.test/mcp', $form['resource']);
        self::assertArrayNotHasKey('client_secret', $form);
        self::assertSame('Basic '.base64_encode('svc:s3cret'), $fake->requests[0]->header('Authorization'));

        // refreshAfterUnauthorized with a different failed token reuses the fresh one.
        self::assertSame('cc-1', $oauth->refreshAfterUnauthorized('stale-token'));
        self::assertCount(1, $fake->requests);

        // When the failed token is the stored one, client_credentials fetches a new token.
        $fake->queueSend(self::jsonResponse(200, ['access_token' => 'cc-2', 'expires_in' => 3600]));
        self::assertSame('cc-2', $oauth->refreshAfterUnauthorized('cc-1'));
        self::assertSame('cc-2', $store->load('https://mcp.example.test/mcp')->accessToken());

        // client_secret_post puts credentials in the body.
        $postFake = new McpOAuthFakeHttpTransport();
        $post = new OAuthClient([
            'client_id' => 'svc',
            'client_secret' => 's3cret',
            'grant_type' => 'client_credentials',
            'token_endpoint' => 'https://auth.example.test/token',
            'token_endpoint_auth_method' => 'client_secret_post',
            'transport' => $postFake,
        ]);
        $postFake->queueSend(self::jsonResponse(200, ['access_token' => 'cc-post', 'expires_in' => 3600]));
        self::assertSame('cc-post', $post->accessToken());
        parse_str((string) $postFake->requests[0]->body(), $postForm);
        self::assertSame('svc', $postForm['client_id']);
        self::assertSame('s3cret', $postForm['client_secret']);
        self::assertNull($postFake->requests[0]->header('Authorization'));
        self::assertStringContainsString('grant_type=client_credentials', (string) $postFake->requests[0]->body());

        // Authorization-code provider that cannot refresh tells the caller to re-authorize.
        $stuckStoreProbe = new ArrayTokenStore();
        $stuck = new OAuthClient([
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'transport' => $fake,
            'store' => $stuckStoreProbe,
        ]);
        $stuckStoreProbe->save('cid', new OAuthToken('only', 'Bearer', null, time() + 3600));
        try {
            $stuck->refreshAfterUnauthorized('only');
            self::fail('401 without refresh capability must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('401', $e->getMessage());
            self::assertStringContainsString('refresh_token', $e->getMessage());
        }

        $stuck->invalidate('other');
        self::assertNotNull($stuckStoreProbe->load('cid'), 'invalidate with a non-matching token keeps it');
        $stuck->invalidate('only');
        self::assertNull($stuckStoreProbe->load('cid'));
    }

    public function testDiscoveryFollowsProtectedResourceAndAuthServerMetadata(): void
    {
        $fake = new McpOAuthFakeHttpTransport();
        $oauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'transport' => $fake,
            'store' => new ArrayTokenStore(),
        ]);

        $fake->queueSend(self::jsonResponse(404, ['error' => 'not_found']));
        $fake->queueSend(self::jsonResponse(200, [
            'resource' => 'https://mcp.example.test/mcp',
            'authorization_servers' => ['https://auth.example.test/tenant'],
        ]));
        $fake->queueSend(self::jsonResponse(404, []));
        $fake->queueSend(self::jsonResponse(404, []));
        $fake->queueSend(self::jsonResponse(404, []));
        $fake->queueSend(self::jsonResponse(200, [
            'issuer' => 'https://auth.example.test/tenant',
            'authorization_endpoint' => 'https://auth.example.test/tenant/authorize',
            'token_endpoint' => 'https://auth.example.test/tenant/token',
            'registration_endpoint' => 'https://auth.example.test/tenant/register',
            'token_endpoint_auth_methods_supported' => ['client_secret_post'],
        ]));

        $metadata = $oauth->discover();
        self::assertSame('https://auth.example.test/tenant/token', $metadata['token_endpoint']);
        self::assertSame('https://auth.example.test/tenant', $metadata['issuer']);
        self::assertSame('https://auth.example.test/tenant/register', $oauth->registrationEndpoint());
        self::assertSame('https://auth.example.test/tenant/authorize', $oauth->authorizationEndpoint());
        self::assertSame('https://auth.example.test/tenant/token', $oauth->tokenEndpoint());

        $urls = array_map(static function (HttpRequest $request): string {
            return $request->uri();
        }, $fake->requests);
        self::assertSame([
            'https://mcp.example.test/.well-known/oauth-protected-resource/mcp',
            'https://mcp.example.test/.well-known/oauth-protected-resource',
            'https://auth.example.test/.well-known/oauth-authorization-server/tenant',
            'https://auth.example.test/tenant/.well-known/oauth-authorization-server',
            'https://auth.example.test/.well-known/openid-configuration/tenant',
            'https://auth.example.test/.well-known/openid-configuration',
        ], $urls);
        self::assertSame('GET', $fake->requests[0]->method());
        self::assertSame('application/json', $fake->requests[0]->header('Accept'));

        $oauth->discover();
        self::assertCount(6, $fake->requests, 'discovery metadata is cached in memory');

        // Explicit resource_metadata_url short-circuits the well-known guesses.
        $customFake = new McpOAuthFakeHttpTransport();
        $custom = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'resource_metadata_url' => 'https://meta.example.test/prm.json',
            'transport' => $customFake,
        ]);
        $customFake->queueSend(self::jsonResponse(200, [
            'resource' => 'https://mcp.example.test/mcp',
            'authorization_servers' => ['https://auth.example.test'],
        ]));
        $customFake->queueSend(self::jsonResponse(200, [
            'issuer' => 'https://auth.example.test',
            'token_endpoint' => 'https://auth.example.test/token',
        ]));
        $custom->discover();
        self::assertSame('https://meta.example.test/prm.json', $customFake->requests[0]->uri());
        self::assertSame('https://auth.example.test/.well-known/oauth-authorization-server', $customFake->requests[1]->uri());

        // Everything 404 -> discovery throws with the last error.
        $brokenFake = new McpOAuthFakeHttpTransport();
        $broken = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'transport' => $brokenFake,
        ]);
        for ($i = 0; $i < 8; $i++) {
            $brokenFake->queueSend(self::jsonResponse(404, []));
        }
        try {
            $broken->discover();
            self::fail('discovery with no metadata must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('discovery failed', $e->getMessage());
            self::assertStringContainsString('HTTP 404', $e->getMessage());
        }

        // Explicit endpoints with auto_discover disabled never hit the network for discovery.
        $noDiscoverFake = new McpOAuthFakeHttpTransport();
        $noDiscover = new OAuthClient([
            'client_id' => 'cid',
            'grant_type' => 'client_credentials',
            'token_endpoint' => 'https://auth.example.test/token',
            'auto_discover' => false,
            'transport' => $noDiscoverFake,
        ]);
        $noDiscoverFake->queueSend(self::jsonResponse(200, ['access_token' => 'cc', 'expires_in' => 3600]));
        $noDiscover->refreshAfterUnauthorized();
        self::assertCount(1, $noDiscoverFake->requests);
        self::assertSame('https://auth.example.test/token', $noDiscoverFake->requests[0]->uri());
    }

    public function testDynamicClientRegistration(): void
    {
        $fake = new McpOAuthFakeHttpTransport();
        $oauth = new OAuthClient([
            'redirect_uri' => 'http://localhost:8765/callback',
            'registration_endpoint' => 'https://auth.example.test/register',
            'transport' => $fake,
        ]);
        $fake->queueSend(self::jsonResponse(201, [
            'client_id' => 'dyn-client',
            'client_secret' => 'dyn-secret',
            'client_name' => 'My MCP App',
        ]));

        $registration = $oauth->registerClient(['client_name' => 'My MCP App']);
        self::assertSame('dyn-client', $registration['client_id']);
        self::assertSame('dyn-client', $oauth->clientId());

        self::assertCount(1, $fake->requests);
        $request = $fake->requests[0];
        self::assertSame('POST', $request->method());
        self::assertSame('https://auth.example.test/register', $request->uri());
        $payload = json_decode((string) $request->body(), true);
        self::assertSame('My MCP App', $payload['client_name']);
        self::assertSame(['http://localhost:8765/callback'], $payload['redirect_uris']);
        self::assertSame(['authorization_code', 'refresh_token'], $payload['grant_types']);
        self::assertSame(['code'], $payload['response_types']);
        self::assertSame('none', $payload['token_endpoint_auth_method']);

        // Registration errors surface error codes.
        $fake->queueSend(self::jsonResponse(400, ['error' => 'invalid_client_metadata']));
        try {
            $oauth->registerClient();
            self::fail('failed registration must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('HTTP 400', $e->getMessage());
            self::assertStringContainsString('invalid_client_metadata', $e->getMessage());
        }

        $noRegistration = new OAuthClient([
            'token_endpoint' => 'https://auth.example.test/token',
            'auto_discover' => false,
            'transport' => $fake,
        ]);
        try {
            $noRegistration->registerClient();
            self::fail('missing registration_endpoint must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('registration_endpoint', $e->getMessage());
        }
    }

    public function testHttpTransportInjectsTokenAndRetriesOnceOn401(): void
    {
        $fake = new McpOAuthFakeHttpTransport();
        $store = new ArrayTokenStore();
        $oauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $store,
            'transport' => $fake,
        ]);
        $store->save('https://mcp.example.test/mcp', new OAuthToken('stale-token', 'Bearer', 'rt-1'));

        $fake->queueStream(self::streamResponse(401, ['Content-Type' => 'application/json'], ['{"error":"invalid_token"}']));
        $fake->queueSend(self::jsonResponse(200, [
            'access_token' => 'fresh-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-2',
        ]));
        $fake->queueStream(self::streamResponse(200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 'sess-1'], [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => [
                'protocolVersion' => '2025-06-18',
                'capabilities' => ['tools' => new \stdClass()],
                'serverInfo' => ['name' => 'fake', 'version' => '1.0'],
            ]]),
        ]));
        $fake->queueSend(new HttpResponse(202, [], ''));
        $fake->queueStream(self::streamResponse(200, ['Content-Type' => 'application/json'], [
            json_encode(['jsonrpc' => '2.0', 'id' => 2, 'result' => ['tools' => [['name' => 'echo']]]]),
        ]));

        $client = McpClient::http('https://mcp.example.test/mcp', [
            'oauth' => $oauth,
            'transport' => $fake,
            'headers' => ['Authorization' => 'Bearer static-should-be-overridden'],
        ]);
        $tools = $client->listTools();
        self::assertCount(1, $tools);
        self::assertSame('echo', $tools[0]->name);

        $mcpRequests = array_values(array_filter($fake->requests, static function (HttpRequest $request): bool {
            return strpos($request->uri(), 'https://mcp.example.test/mcp') === 0;
        }));
        self::assertCount(4, $mcpRequests, 'initialize x2 (401 + retry), initialized notification, tools/list');
        self::assertSame('Bearer stale-token', $mcpRequests[0]->header('Authorization'));
        self::assertSame('Bearer fresh-token', $mcpRequests[1]->header('Authorization'));
        self::assertSame('Bearer fresh-token', $mcpRequests[2]->header('Authorization'));
        self::assertSame('Bearer fresh-token', $mcpRequests[3]->header('Authorization'));

        $tokenRequests = array_values(array_filter($fake->requests, static function (HttpRequest $request): bool {
            return $request->uri() === 'https://auth.example.test/token';
        }));
        self::assertCount(1, $tokenRequests);
        parse_str((string) $tokenRequests[0]->body(), $form);
        self::assertSame('refresh_token', $form['grant_type']);
        self::assertSame('rt-1', $form['refresh_token']);
        self::assertSame('cid', $form['client_id']);

        $stored = $store->load('https://mcp.example.test/mcp');
        self::assertSame('fresh-token', $stored->accessToken());
        self::assertSame('rt-2', $stored->refreshToken());

        // A 401 with no way to refresh surfaces the failure without looping.
        $noRefreshFake = new McpOAuthFakeHttpTransport();
        $noRefreshStore = new ArrayTokenStore();
        $noRefresh = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $noRefreshStore,
            'transport' => $noRefreshFake,
        ]);
        $noRefreshStore->save('https://mcp.example.test/mcp', new OAuthToken('stuck', 'Bearer', null));
        $noRefreshFake->queueStream(self::streamResponse(401, ['Content-Type' => 'application/json'], ['{}']));
        $transport = new HttpTransport('https://mcp.example.test/mcp', ['oauth' => $noRefresh, 'transport' => $noRefreshFake]);
        try {
            $transport->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
            self::fail('401 without refresh token must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('refresh_token', $e->getMessage());
        }
        $mcpCount = count(array_filter($noRefreshFake->requests, static function (HttpRequest $request): bool {
            return $request->uri() === 'https://mcp.example.test/mcp';
        }));
        self::assertSame(1, $mcpCount, 'must not retry when no new token is available');

        // A plain callable provider is re-invoked once after 401.
        $callableFake = new McpOAuthFakeHttpTransport();
        $calls = 0;
        $provider = static function () use (&$calls): string {
            $calls++;

            return $calls === 1 ? 'first-token' : 'second-token';
        };
        $callableFake->queueStream(self::streamResponse(401, ['Content-Type' => 'application/json'], ['{}']));
        $callableFake->queueStream(self::streamResponse(200, ['Content-Type' => 'application/json'], [
            json_encode(['jsonrpc' => '2.0', 'id' => 3, 'result' => ['tools' => []]]),
        ]));
        $callableTransport = new HttpTransport('https://mcp.example.test/mcp', ['token_provider' => $provider, 'transport' => $callableFake]);
        $callableTransport->send(['jsonrpc' => '2.0', 'id' => 3, 'method' => 'tools/list']);
        self::assertSame('Bearer first-token', $callableFake->requests[0]->header('Authorization'));
        self::assertSame('Bearer second-token', $callableFake->requests[1]->header('Authorization'));

        try {
            new HttpTransport('https://mcp.example.test/mcp', ['token_provider' => 'not-callable-or-provider']);
            self::fail('invalid token_provider must throw');
        } catch (McpException $e) {
            self::assertStringContainsString('token_provider', $e->getMessage());
        }
    }

    public function testPollAndAsyncPathsRefreshOn401(): void
    {
        // Poll path: GET SSE 401 -> refresh -> retry with new bearer.
        $fake = new McpOAuthFakeHttpTransport();
        $store = new ArrayTokenStore();
        $oauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $store,
            'transport' => $fake,
        ]);
        $store->save('https://mcp.example.test/mcp', new OAuthToken('stale', 'Bearer', 'rt-1'));

        $fake->queueStream(self::streamResponse(200, ['Content-Type' => 'application/json', 'Mcp-Session-Id' => 's1'], [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => '2025-06-18']]),
        ]));
        $fake->queueSend(new HttpResponse(202, [], ''));
        $pollTransport = new HttpTransport('https://mcp.example.test/mcp', ['oauth' => $oauth, 'transport' => $fake]);
        $client = new McpClient($pollTransport);
        $client->initialize();

        $fake->queueStream(self::streamResponse(401, ['Content-Type' => 'application/json'], ['{}']));
        $fake->queueSend(self::jsonResponse(200, [
            'access_token' => 'poll-fresh',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-2',
        ]));
        $fake->queueStream(self::streamResponse(200, ['Content-Type' => 'text/event-stream'], [
            'data: '.json_encode(['jsonrpc' => '2.0', 'method' => 'notifications/tools/list_changed']),
            '',
        ]));
        $notification = $pollTransport->poll(0.5);
        self::assertIsArray($notification);
        self::assertSame('notifications/tools/list_changed', $notification['method']);
        self::assertSame('poll-fresh', $store->load('https://mcp.example.test/mcp')->accessToken());

        $getRequests = array_values(array_filter($fake->requests, static function (HttpRequest $request): bool {
            return $request->method() === 'GET';
        }));
        self::assertCount(2, $getRequests);
        self::assertSame('Bearer stale', $getRequests[0]->header('Authorization'));
        self::assertSame('Bearer poll-fresh', $getRequests[1]->header('Authorization'));

        // Async path: sendAsync 401 -> refresh -> retry with new bearer.
        $asyncFake = new McpOAuthFakeHttpTransport();
        $asyncStore = new ArrayTokenStore();
        $asyncOauth = new OAuthClient([
            'resource' => 'https://mcp.example.test/mcp',
            'client_id' => 'cid',
            'token_endpoint' => 'https://auth.example.test/token',
            'store' => $asyncStore,
            'transport' => $asyncFake,
        ]);
        $asyncStore->save('https://mcp.example.test/mcp', new OAuthToken('stale-async', 'Bearer', 'rt-a1'));
        $asyncFake->queueStream(self::streamResponse(200, ['Content-Type' => 'application/json'], [
            json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['protocolVersion' => '2025-06-18']]),
        ]));
        $asyncFake->queueSend(new HttpResponse(202, [], ''));
        $asyncClient = new McpClient(new HttpTransport('https://mcp.example.test/mcp', ['oauth' => $asyncOauth, 'transport' => $asyncFake]));
        $asyncClient->initialize();

        $asyncFake->queueAsync(static function (): \Throwable {
            return TransportException::fromStatus(401, [], '{"error":"invalid_token"}');
        });
        $asyncFake->queueSend(self::jsonResponse(200, [
            'access_token' => 'async-fresh',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
            'refresh_token' => 'rt-a2',
        ]));
        $asyncFake->queueAsync(static function (HttpRequest $request): HttpResponse {
            $payload = json_decode((string) $request->body(), true);

            return self::jsonResponse(200, [
                'jsonrpc' => '2.0',
                'id' => $payload['id'],
                'result' => ['content' => [['type' => 'text', 'text' => 'ok-async']]],
            ]);
        });

        $result = $asyncClient->callToolAsync('echo', ['text' => 'hi'])->wait();
        self::assertSame('ok-async', $result->text());
        self::assertSame('async-fresh', $asyncStore->load('https://mcp.example.test/mcp')->accessToken());

        $postRequests = array_values(array_filter($asyncFake->requests, static function (HttpRequest $request): bool {
            return $request->uri() === 'https://mcp.example.test/mcp' && strpos((string) $request->body(), 'tools/call') !== false;
        }));
        self::assertCount(2, $postRequests);
        self::assertSame('Bearer stale-async', $postRequests[0]->header('Authorization'));
        self::assertSame('Bearer async-fresh', $postRequests[1]->header('Authorization'));
    }

    public function testOAuthFlowEndToEndAgainstLocalServer(): void
    {
        if (self::$unavailable !== '') {
            $this->markTestSkipped(self::$unavailable);
        }

        $base = self::$base;
        $store = new ArrayTokenStore();
        $oauth = new OAuthClient([
            'resource' => $base.'/mcp-auth',
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'redirect_uri' => 'http://localhost/cb',
            'store' => $store,
            'timeout' => 5.0,
        ]);
        $store->save($base.'/mcp-auth', new OAuthToken('stale', 'Bearer', 'rt-1'));

        $client = McpClient::http($base.'/mcp-auth', ['oauth' => $oauth, 'timeout' => 5.0]);
        try {
            $tools = $client->listTools();
            self::assertCount(1, $tools);
            self::assertSame('echo', $tools[0]->name);

            $result = $client->callTool('echo', ['text' => 'hello oauth']);
            self::assertSame('hello oauth', $result->text());

            $stored = $store->load($base.'/mcp-auth');
            self::assertNotNull($stored);
            self::assertSame('at-2', $stored->accessToken());
            self::assertSame('rt-2', $stored->refreshToken());

            $metadata = $oauth->metadata();
            self::assertSame($base.'/auth/token', $metadata['token_endpoint']);
            self::assertSame($base.'/auth/authorize', $metadata['authorization_endpoint']);
            self::assertSame($base.'/auth/register', $metadata['registration_endpoint']);
        } finally {
            $client->close();
        }
    }
}

/**
 * Scripted Relay\Http\Transport covering send(), stream() and sendAsync().
 * Queue items may be values, Throwables, or callables receiving the request.
 */
final class McpOAuthFakeHttpTransport implements Transport
{
    /** @var list<HttpRequest> */
    public array $requests = [];

    /** @var list<mixed> */
    private array $sendQueue = [];

    /** @var list<mixed> */
    private array $streamQueue = [];

    /** @var list<mixed> */
    private array $asyncQueue = [];

    /**
     * @param mixed $item
     */
    public function queueSend($item): void
    {
        $this->sendQueue[] = $item;
    }

    /**
     * @param mixed $item
     */
    public function queueStream($item): void
    {
        $this->streamQueue[] = $item;
    }

    /**
     * @param mixed $item
     */
    public function queueAsync($item): void
    {
        $this->asyncQueue[] = $item;
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->requests[] = $request;
        $next = array_shift($this->sendQueue);
        if ($next === null) {
            return new HttpResponse(202, [], '');
        }
        if (is_callable($next) && ! $next instanceof \Throwable) {
            $next = $next($request);
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if (! $next instanceof HttpResponse) {
            throw new \RuntimeException('McpOAuthFakeHttpTransport: unexpected send item');
        }

        return $next;
    }

    public function stream(HttpRequest $request): StreamingResponse
    {
        $this->requests[] = $request;
        $next = array_shift($this->streamQueue);
        if (is_callable($next) && ! $next instanceof \Throwable) {
            $next = $next($request);
        }
        if ($next instanceof \Throwable) {
            throw $next;
        }
        if (! $next instanceof StreamingResponse) {
            throw new \RuntimeException('McpOAuthFakeHttpTransport: no stream response queued');
        }

        return $next;
    }

    public function sendAsync(HttpRequest $request): PromiseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->asyncQueue);
        if (is_callable($next) && ! $next instanceof \Throwable) {
            $next = $next($request);
        }
        if ($next instanceof \Throwable) {
            return Promise::error($next);
        }
        if ($next instanceof HttpResponse) {
            return Promise::value($next);
        }

        return Promise::error(new \RuntimeException('McpOAuthFakeHttpTransport: no async response queued'));
    }
}
