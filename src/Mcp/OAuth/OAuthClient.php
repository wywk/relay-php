<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

use Relay\Http\CurlTransport;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Mcp\McpException;

/**
 * Dependency-free OAuth 2.x client for MCP servers (authorization code + PKCE,
 * refresh token rotation, client credentials, dynamic client registration).
 *
 * Quick start (machine-to-machine, client credentials):
 *
 *     $oauth = new OAuthClient([
 *         'resource'      => 'https://mcp.example.com/mcp',
 *         'client_id'     => '...',
 *         'client_secret' => '...',
 *         'grant_type'    => 'client_credentials',
 *         'store'         => new FileTokenStore('/var/lib/app/mcp-oauth.json'),
 *     ]);
 *     $client = McpClient::http('https://mcp.example.com/mcp', ['oauth' => $oauth]);
 *
 * Interactive authorization code + PKCE:
 *
 *     $oauth = new OAuthClient([
 *         'resource'     => 'https://mcp.example.com/mcp',
 *         'client_id'    => '...',
 *         'redirect_uri' => 'http://localhost:8765/callback',
 *         'store'        => new FileTokenStore('/var/lib/app/mcp-oauth.json'),
 *     ]);
 *     $pending = $oauth->beginAuthorization();   // ['url' => ..., 'state' => ..., 'code_verifier' => ...]
 *     // redirect the user to $pending['url']; on the callback:
 *     $oauth->exchangeCode($_GET['code'], $_GET['state']);
 *     $client = McpClient::http('https://mcp.example.com/mcp', ['oauth' => $oauth]);
 *
 * Discovery: when endpoints are not configured explicitly, the client reads
 * RFC 9728 protected-resource metadata from
 * `<origin>/.well-known/oauth-protected-resource<path>`, follows
 * `authorization_servers[0]`, then reads RFC 8414 authorization-server
 * metadata (`/.well-known/oauth-authorization-server...`) or OpenID Connect
 * discovery (`/.well-known/openid-configuration...`). Results are cached in
 * memory for the lifetime of the instance; explicit endpoint options skip
 * discovery for that endpoint.
 *
 * Implements Relay\Mcp\OAuth\TokenProvider: HttpTransport asks for a bearer
 * token before each request, and on HTTP 401 calls
 * refreshAfterUnauthorized(), which refreshes (honouring refresh token
 * rotation and tokens already renewed by another process) and retries once.
 */
final class OAuthClient implements TokenProvider
{
    private string $resource;

    private ?string $clientId;

    private ?string $clientSecret;

    private ?string $redirectUri;

    private ?string $scope;

    private TokenStore $store;

    private string $storeKey;

    private Transport $transport;

    private float $timeout;

    private int $refreshSkew;

    private string $grantType;

    private ?string $tokenEndpoint;

    private ?string $authorizationEndpoint;

    private ?string $registrationEndpoint;

    private ?string $issuer;

    private ?string $resourceMetadataUrl;

    private ?string $authMethod;

    /** @var array<string, string> */
    private array $headers;

    private bool $autoDiscover;

    /** @var array<string, mixed> */
    private array $metadata = [];

    private bool $metadataLoaded = false;

    /** @var array<string, array{code_verifier: string, redirect_uri: ?string, resource: string}> */
    private array $pending = [];

    /**
     * @param array<string, mixed> $options resource (MCP endpoint URL, also
     *        used as the RFC 8707 `resource` indicator), client_id,
     *        client_secret, redirect_uri, scope (string|list<string>),
     *        grant_type (authorization_code | client_credentials),
     *        token_endpoint, authorization_endpoint, registration_endpoint,
     *        issuer, resource_metadata_url, token_endpoint_auth_method
     *        (client_secret_basic | client_secret_post | none),
     *        store (TokenStore, default ArrayTokenStore), store_key,
     *        transport (?Relay\Http\Transport, default CurlTransport),
     *        timeout (float, default 30), refresh_skew (int seconds, default
     *        60: refresh proactively when a token expires within this window),
     *        headers (extra request headers for OAuth endpoints),
     *        auto_discover (bool, default true)
     */
    public function __construct(array $options = [])
    {
        $this->resource = isset($options['resource']) && is_string($options['resource']) ? trim($options['resource']) : '';
        $this->clientId = isset($options['client_id']) && is_string($options['client_id']) && $options['client_id'] !== ''
            ? $options['client_id']
            : null;
        $this->clientSecret = isset($options['client_secret']) && is_string($options['client_secret']) && $options['client_secret'] !== ''
            ? $options['client_secret']
            : null;
        $this->redirectUri = isset($options['redirect_uri']) && is_string($options['redirect_uri']) && $options['redirect_uri'] !== ''
            ? $options['redirect_uri']
            : null;

        $this->scope = null;
        if (isset($options['scope'])) {
            if (is_string($options['scope']) && $options['scope'] !== '') {
                $this->scope = $options['scope'];
            } elseif (is_array($options['scope'])) {
                $parts = [];
                foreach ($options['scope'] as $item) {
                    if (is_string($item) && $item !== '') {
                        $parts[] = $item;
                    }
                }
                $this->scope = $parts === [] ? null : implode(' ', $parts);
            }
        }

        $this->grantType = isset($options['grant_type']) && is_string($options['grant_type'])
            ? $options['grant_type']
            : 'authorization_code';
        if ($this->grantType !== 'authorization_code' && $this->grantType !== 'client_credentials') {
            throw new McpException('OAuthClient option "grant_type" must be "authorization_code" or "client_credentials".');
        }

        $store = $options['store'] ?? null;
        if ($store !== null && ! $store instanceof TokenStore) {
            throw new McpException('OAuthClient option "store" must implement Relay\\Mcp\\OAuth\\TokenStore.');
        }
        $this->store = $store ?? new ArrayTokenStore();

        if (isset($options['store_key']) && is_string($options['store_key']) && $options['store_key'] !== '') {
            $this->storeKey = $options['store_key'];
        } elseif ($this->resource !== '') {
            $this->storeKey = $this->resource;
        } elseif ($this->clientId !== null) {
            $this->storeKey = $this->clientId;
        } else {
            $this->storeKey = 'default';
        }

        $transport = $options['transport'] ?? null;
        if ($transport !== null && ! $transport instanceof Transport) {
            throw new McpException('OAuthClient option "transport" must implement Relay\\Http\\Transport.');
        }
        $this->timeout = isset($options['timeout']) && is_numeric($options['timeout'])
            ? max(0.01, (float) $options['timeout'])
            : 30.0;
        $this->transport = $transport ?? new CurlTransport($this->timeout);

        $this->refreshSkew = isset($options['refresh_skew']) && is_numeric($options['refresh_skew'])
            ? max(0, (int) $options['refresh_skew'])
            : 60;

        $this->tokenEndpoint = self::optionalString($options, 'token_endpoint');
        $this->authorizationEndpoint = self::optionalString($options, 'authorization_endpoint');
        $this->registrationEndpoint = self::optionalString($options, 'registration_endpoint');
        $this->issuer = self::optionalString($options, 'issuer');
        $this->resourceMetadataUrl = self::optionalString($options, 'resource_metadata_url');

        $this->authMethod = self::optionalString($options, 'token_endpoint_auth_method');
        if ($this->authMethod !== null && ! in_array($this->authMethod, ['client_secret_basic', 'client_secret_post', 'none'], true)) {
            throw new McpException('OAuthClient option "token_endpoint_auth_method" must be client_secret_basic, client_secret_post or none.');
        }

        $this->headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_scalar($value)) {
                    $this->headers[(string) $name] = (string) $value;
                }
            }
        }

        $this->autoDiscover = ! array_key_exists('auto_discover', $options) || (bool) $options['auto_discover'];

        if ($this->resource === '' && $this->issuer === null
            && $this->tokenEndpoint === null && $this->authorizationEndpoint === null
            && $this->registrationEndpoint === null) {
            throw new McpException('OAuthClient requires a "resource" URL, an "issuer", or explicit endpoint URLs.');
        }
    }

    /**
     * Discover and cache OAuth metadata for the configured resource.
     *
     * Protected-resource metadata (RFC 9728) supplies the authorization
     * server; authorization-server metadata (RFC 8414 / OpenID Connect) then
     * supplies token / authorization / registration endpoints. Explicit
     * endpoint options always win over discovered values.
     *
     * @return array<string, mixed> discovered metadata (resource + auth server)
     */
    public function discover(?string $resource = null, bool $force = false): array
    {
        if ($this->metadataLoaded && ! $force) {
            return $this->metadata;
        }

        $resource = $resource ?? $this->resource;
        $errors = [];
        $resourceMeta = [];
        $issuer = $this->issuer;

        if ($resource !== '') {
            $candidates = $this->resourceMetadataUrl !== null
                ? [$this->resourceMetadataUrl]
                : self::resourceMetadataCandidates($resource);
            foreach ($candidates as $url) {
                $data = $this->tryFetchJson($url, $errors);
                if ($data !== null) {
                    $resourceMeta = $data;
                    break;
                }
            }
            if ($issuer === null && isset($resourceMeta['authorization_servers'])
                && is_array($resourceMeta['authorization_servers'])
                && isset($resourceMeta['authorization_servers'][0])
                && is_string($resourceMeta['authorization_servers'][0])
                && $resourceMeta['authorization_servers'][0] !== '') {
                $issuer = $resourceMeta['authorization_servers'][0];
            }
            if ($issuer === null || $issuer === '') {
                $issuer = self::origin($resource);
            }
        }

        if ($issuer === null || $issuer === '') {
            throw new McpException('MCP OAuth discovery requires a "resource" URL or an "issuer".');
        }

        $authMeta = [];
        foreach (self::authorizationServerCandidates($issuer) as $url) {
            $data = $this->tryFetchJson($url, $errors);
            if ($data !== null) {
                $authMeta = $data;
                break;
            }
        }

        $metadata = array_merge($resourceMeta, $authMeta);
        if (! isset($metadata['resource'])) {
            $metadata['resource'] = $resourceMeta['resource'] ?? $resource;
        }
        if (! isset($metadata['issuer'])) {
            $metadata['issuer'] = $issuer;
        }
        $this->metadata = $metadata;

        if ($this->tokenEndpoint === null && isset($metadata['token_endpoint']) && is_string($metadata['token_endpoint']) && $metadata['token_endpoint'] !== '') {
            $this->tokenEndpoint = $metadata['token_endpoint'];
        }
        if ($this->authorizationEndpoint === null && isset($metadata['authorization_endpoint']) && is_string($metadata['authorization_endpoint']) && $metadata['authorization_endpoint'] !== '') {
            $this->authorizationEndpoint = $metadata['authorization_endpoint'];
        }
        if ($this->registrationEndpoint === null && isset($metadata['registration_endpoint']) && is_string($metadata['registration_endpoint']) && $metadata['registration_endpoint'] !== '') {
            $this->registrationEndpoint = $metadata['registration_endpoint'];
        }

        if ($this->tokenEndpoint === null && $this->authorizationEndpoint === null) {
            $hint = $errors !== [] ? ' (last error: '.end($errors).')' : '';
            throw new McpException('MCP OAuth discovery failed: no authorization server metadata found'.$hint.'.');
        }

        $this->metadataLoaded = true;

        return $this->metadata;
    }

    /**
     * Metadata discovered so far (empty until discover() or a lazy operation
     * such as beginAuthorization() / accessToken() runs discovery).
     *
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return $this->metadata;
    }

    /**
     * Dynamic Client Registration (RFC 7591). Registers a client at the
     * discovered registration_endpoint and remembers the issued client_id /
     * client_secret on this instance.
     *
     * @param array<string, mixed> $options client_name, redirect_uris,
     *        grant_types, response_types, token_endpoint_auth_method, scope,
     *        extra (array merged into the registration payload)
     * @return array<string, mixed> the registration response
     */
    public function registerClient(array $options = []): array
    {
        $endpoint = $this->registrationEndpoint;
        if ($endpoint === null) {
            if (! $this->autoDiscover) {
                throw new McpException('OAuth registration_endpoint is not configured and auto discovery is disabled.');
            }
            $this->discover();
            $endpoint = $this->registrationEndpoint;
        }
        if ($endpoint === null) {
            throw new McpException('MCP OAuth server does not advertise a registration_endpoint.');
        }

        $redirects = [];
        if (isset($options['redirect_uris']) && is_array($options['redirect_uris'])) {
            foreach ($options['redirect_uris'] as $uri) {
                if (is_string($uri) && $uri !== '') {
                    $redirects[] = $uri;
                }
            }
        } elseif ($this->redirectUri !== null) {
            $redirects[] = $this->redirectUri;
        }

        $payload = [
            'client_name' => isset($options['client_name']) && is_string($options['client_name']) && $options['client_name'] !== ''
                ? $options['client_name']
                : 'relay-mcp',
            'redirect_uris' => $redirects,
            'grant_types' => $options['grant_types'] ?? ($this->grantType === 'client_credentials'
                ? ['client_credentials']
                : ['authorization_code', 'refresh_token']),
            'response_types' => $options['response_types'] ?? ['code'],
            'token_endpoint_auth_method' => $options['token_endpoint_auth_method'] ?? ($this->clientSecret === null ? 'none' : 'client_secret_basic'),
        ];
        if (isset($options['scope'])) {
            $payload['scope'] = $options['scope'];
        } elseif ($this->scope !== null) {
            $payload['scope'] = $this->scope;
        }
        if (isset($options['extra']) && is_array($options['extra'])) {
            $payload = array_replace($payload, $options['extra']);
        }

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new McpException('OAuth registration payload could not be JSON-encoded.');
        }
        $headers = $this->withCustomHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ]);
        $response = $this->sendHttp('POST', $endpoint, $headers, $encoded);
        $data = $this->decodeBody($response);

        if ($response->status() < 200 || $response->status() >= 300 || isset($data['error'])) {
            throw new McpException(
                sprintf('OAuth client registration failed (HTTP %d)%s', $response->status(), self::errorDetail($data, $response)),
                $response->status()
            );
        }
        if (! isset($data['client_id']) || ! is_string($data['client_id']) || $data['client_id'] === '') {
            throw new McpException('OAuth client registration response is missing client_id.');
        }

        $this->clientId = $data['client_id'];
        if (isset($data['client_secret']) && is_string($data['client_secret']) && $data['client_secret'] !== '') {
            $this->clientSecret = $data['client_secret'];
        }
        $this->metadata['client_registration'] = $data;

        return $data;
    }

    /**
     * Build the authorization URL and PKCE verifier for the authorization code
     * flow. The returned state + verifier are remembered in memory (bounded to
     * the 20 most recent) so exchangeCode() can look them up when called in
     * the same process; stateless callers should persist them and pass them
     * back explicitly.
     *
     * @param array<string, mixed> $options state, code_verifier, scope,
     *        redirect_uri, resource, extra_params (array merged into the query)
     * @return array{url: string, state: string, code_verifier: string}
     */
    public function beginAuthorization(array $options = []): array
    {
        $endpoint = $this->authorizationEndpoint;
        if ($endpoint === null) {
            if (! $this->autoDiscover) {
                throw new McpException('OAuth authorization endpoint is not configured and auto discovery is disabled.');
            }
            $this->discover();
            $endpoint = $this->authorizationEndpoint;
        }
        if ($endpoint === null) {
            throw new McpException('MCP OAuth server does not advertise an authorization_endpoint.');
        }
        if ($this->clientId === null) {
            throw new McpException('OAuthClient requires client_id before beginning authorization (or call registerClient() first).');
        }
        if ($this->redirectUri === null && (! isset($options['redirect_uri']) || ! is_string($options['redirect_uri']) || $options['redirect_uri'] === '')) {
            throw new McpException('OAuthClient requires redirect_uri for the authorization code flow.');
        }

        $state = isset($options['state']) && is_string($options['state']) && $options['state'] !== ''
            ? $options['state']
            : bin2hex(random_bytes(16));
        $verifier = isset($options['code_verifier']) && is_string($options['code_verifier']) && $options['code_verifier'] !== ''
            ? $options['code_verifier']
            : self::createPkce()['code_verifier'];
        $challenge = self::codeChallenge($verifier);
        $redirect = isset($options['redirect_uri']) && is_string($options['redirect_uri']) && $options['redirect_uri'] !== ''
            ? $options['redirect_uri']
            : (string) $this->redirectUri;
        $resource = isset($options['resource']) && is_string($options['resource'])
            ? $options['resource']
            : $this->resource;

        $params = [
            'response_type' => 'code',
            'client_id' => $this->clientId,
            'redirect_uri' => $redirect,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
        ];
        $scope = isset($options['scope']) && is_string($options['scope']) && $options['scope'] !== ''
            ? $options['scope']
            : $this->scope;
        if ($scope !== null && $scope !== '') {
            $params['scope'] = $scope;
        }
        if ($resource !== '') {
            $params['resource'] = $resource;
        }
        if (isset($options['extra_params']) && is_array($options['extra_params'])) {
            $params = array_replace($params, $options['extra_params']);
        }

        $this->pending[$state] = [
            'code_verifier' => $verifier,
            'redirect_uri' => $redirect,
            'resource' => $resource,
        ];
        while (count($this->pending) > 20) {
            $oldest = array_key_first($this->pending);
            if ($oldest === null) {
                break;
            }
            unset($this->pending[$oldest]);
        }

        $url = $endpoint.(strpos($endpoint, '?') === false ? '?' : '&')
            .http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return ['url' => $url, 'state' => $state, 'code_verifier' => $verifier];
    }

    /**
     * Exchange an authorization code (with its PKCE verifier) for tokens and
     * persist them in the token store.
     */
    public function exchangeCode(
        string $code,
        ?string $state = null,
        ?string $codeVerifier = null,
        ?string $redirectUri = null
    ): OAuthToken {
        if (trim($code) === '') {
            throw new McpException('OAuth authorization code must not be empty.');
        }

        $pending = null;
        if ($state !== null) {
            if (isset($this->pending[$state])) {
                $pending = $this->pending[$state];
                unset($this->pending[$state]);
            }
        } elseif ($codeVerifier === null && count($this->pending) === 1) {
            $key = array_key_first($this->pending);
            if ($key !== null) {
                $pending = $this->pending[$key];
                unset($this->pending[$key]);
            }
        }

        $verifier = $codeVerifier;
        if (($verifier === null || $verifier === '') && $pending !== null) {
            $verifier = $pending['code_verifier'];
        }
        if ($verifier === null || $verifier === '') {
            throw new McpException('OAuth PKCE code_verifier is missing; pass it explicitly or keep beginAuthorization() and exchangeCode() in the same process.');
        }

        $redirect = $redirectUri;
        if (($redirect === null || $redirect === '') && $pending !== null) {
            $redirect = $pending['redirect_uri'];
        }
        if (($redirect === null || $redirect === '') && $this->redirectUri !== null) {
            $redirect = $this->redirectUri;
        }
        if ($redirect === null || $redirect === '') {
            throw new McpException('OAuth token exchange requires redirect_uri.');
        }

        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirect,
            'code_verifier' => $verifier,
        ];
        $resource = $pending !== null && $pending['resource'] !== '' ? $pending['resource'] : $this->resource;
        if ($resource !== '') {
            $params['resource'] = $resource;
        }

        $token = $this->requestToken($params);
        $this->store->save($this->storeKey, $token);

        return $token;
    }

    /**
     * Refresh the stored token (or the supplied one) using its refresh_token.
     * Persists the result; if the server rotates the refresh token the new one
     * is kept, otherwise the previous refresh_token is carried over.
     */
    public function refresh(?OAuthToken $token = null): OAuthToken
    {
        $old = $token ?? $this->store->load($this->storeKey);
        if ($old === null) {
            throw new McpException('No OAuth token is stored to refresh.');
        }
        $refreshToken = $old->refreshToken();
        if ($refreshToken === null) {
            throw new McpException('OAuth token has no refresh_token; re-run the authorization flow.');
        }

        $params = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
        ];
        if ($this->resource !== '') {
            $params['resource'] = $this->resource;
        }

        $fresh = $this->requestToken($params);
        if ($fresh->refreshToken() === null) {
            $fresh = new OAuthToken(
                $fresh->accessToken(),
                $fresh->tokenType(),
                $refreshToken,
                $fresh->expiresAt(),
                $fresh->scope() ?? $old->scope(),
                $fresh->raw()
            );
        }
        $this->store->save($this->storeKey, $fresh);

        return $fresh;
    }

    /**
     * Obtain a token with the client_credentials grant (machine-to-machine).
     *
     * @param list<string> $scopes optional scope list (defaults to configured scope)
     */
    public function clientCredentials(array $scopes = []): OAuthToken
    {
        if ($this->clientId === null) {
            throw new McpException('OAuthClient requires client_id for the client_credentials grant.');
        }
        $params = ['grant_type' => 'client_credentials'];
        $scope = $scopes !== [] ? implode(' ', $scopes) : $this->scope;
        if ($scope !== null && $scope !== '') {
            $params['scope'] = $scope;
        }
        if ($this->resource !== '') {
            $params['resource'] = $this->resource;
        }

        $token = $this->requestToken($params);
        $this->store->save($this->storeKey, $token);

        return $token;
    }

    /**
     * The currently stored token without triggering a refresh (null when none).
     */
    public function token(): ?OAuthToken
    {
        return $this->store->load($this->storeKey);
    }

    /**
     * Return a valid access token, refreshing (or fetching client-credentials)
     * when the stored token is expired or within the refresh_skew window.
     */
    public function accessToken(): string
    {
        return $this->currentToken()->accessToken();
    }

    /**
     * Authorization header value for the current access token ("Bearer ...").
     */
    public function authorizationHeader(): string
    {
        return $this->currentToken()->authorizationHeader();
    }

    /**
     * TokenProvider hook used by HttpTransport after HTTP 401.
     *
     * If the stored token already differs from $failedToken (another process
     * refreshed in the meantime) and is not expired, it is returned as-is;
     * otherwise the token is refreshed (or re-fetched with client_credentials).
     */
    public function refreshAfterUnauthorized(?string $failedToken = null): string
    {
        $current = $this->store->load($this->storeKey);
        if ($current !== null
            && $failedToken !== null
            && $current->accessToken() !== $failedToken
            && ! $current->isExpired(0)) {
            return $current->accessToken();
        }

        if ($current !== null && $current->canRefresh()) {
            return $this->refresh($current)->accessToken();
        }

        if ($this->grantType === 'client_credentials' && $this->clientId !== null) {
            return $this->clientCredentials()->accessToken();
        }

        throw new McpException('MCP endpoint rejected the access token (HTTP 401) and no refresh_token is available; re-run the OAuth authorization flow.');
    }

    /**
     * Remove the stored token (optionally only when it still matches
     * $accessToken, which avoids clearing a token another process refreshed).
     */
    public function invalidate(?string $accessToken = null): void
    {
        if ($accessToken === null) {
            $this->store->clear($this->storeKey);

            return;
        }
        $current = $this->store->load($this->storeKey);
        if ($current !== null && $current->accessToken() === $accessToken) {
            $this->store->clear($this->storeKey);
        }
    }

    /**
     * Generate a PKCE verifier / S256 challenge pair.
     *
     * @return array{code_verifier: string, code_challenge: string}
     */
    public static function createPkce(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');

        return ['code_verifier' => $verifier, 'code_challenge' => self::codeChallenge($verifier)];
    }

    /**
     * S256 challenge for a PKCE verifier: BASE64URL(SHA256(verifier)).
     */
    public static function codeChallenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    public function resource(): string
    {
        return $this->resource;
    }

    public function clientId(): ?string
    {
        return $this->clientId;
    }

    public function tokenEndpoint(): ?string
    {
        return $this->tokenEndpoint;
    }

    public function authorizationEndpoint(): ?string
    {
        return $this->authorizationEndpoint;
    }

    public function registrationEndpoint(): ?string
    {
        return $this->registrationEndpoint;
    }

    public function store(): TokenStore
    {
        return $this->store;
    }

    public function storeKey(): string
    {
        return $this->storeKey;
    }

    private function currentToken(): OAuthToken
    {
        $token = $this->store->load($this->storeKey);

        if ($token === null) {
            if ($this->grantType === 'client_credentials') {
                if ($this->clientId === null) {
                    throw new McpException('No OAuth token is stored and client_credentials requires client_id.');
                }

                return $this->clientCredentials();
            }
            throw new McpException('No MCP OAuth token is stored; run beginAuthorization()/exchangeCode() first, or use the client_credentials grant_type.');
        }

        if ($token->isExpired($this->refreshSkew)) {
            if ($token->canRefresh()) {
                return $this->refresh($token);
            }
            if ($this->grantType === 'client_credentials' && $this->clientId !== null) {
                return $this->clientCredentials();
            }
            throw new McpException('MCP OAuth access token has expired and no refresh_token is available; re-run the authorization flow.');
        }

        return $token;
    }

    /**
     * @param array<string, mixed> $params form fields
     */
    private function requestToken(array $params): OAuthToken
    {
        $endpoint = $this->tokenEndpoint;
        if ($endpoint === null) {
            if (! $this->autoDiscover) {
                throw new McpException('OAuth token endpoint is not configured and auto discovery is disabled.');
            }
            $this->discover();
            $endpoint = $this->tokenEndpoint;
        }
        if ($endpoint === null) {
            throw new McpException('MCP OAuth server does not advertise a token_endpoint.');
        }

        $headers = $this->withCustomHeaders([
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
        ]);

        $method = $this->resolveAuthMethod();
        if ($method === 'client_secret_basic') {
            if ($this->clientId === null || $this->clientSecret === null) {
                throw new McpException('OAuth client_secret_basic requires client_id and client_secret.');
            }
            $headers['Authorization'] = 'Basic '.base64_encode($this->clientId.':'.$this->clientSecret);
        } elseif ($method === 'client_secret_post') {
            if ($this->clientId === null || $this->clientSecret === null) {
                throw new McpException('OAuth client_secret_post requires client_id and client_secret.');
            }
            $params['client_id'] = $this->clientId;
            $params['client_secret'] = $this->clientSecret;
        } else {
            if ($this->clientId !== null) {
                $params['client_id'] = $this->clientId;
            }
        }

        $body = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $response = $this->sendHttp('POST', $endpoint, $headers, $body);
        $data = $this->decodeBody($response);

        if ($response->status() < 200 || $response->status() >= 300 || isset($data['error'])) {
            throw new McpException(
                sprintf('OAuth token request failed (HTTP %d)%s', $response->status(), self::errorDetail($data, $response)),
                $response->status()
            );
        }

        return OAuthToken::fromArray($data, time());
    }

    private function resolveAuthMethod(): string
    {
        if ($this->authMethod !== null) {
            return $this->authMethod;
        }
        if ($this->clientSecret === null) {
            return 'none';
        }
        $supported = $this->metadata['token_endpoint_auth_methods_supported'] ?? null;
        if (is_array($supported) && $supported !== []) {
            foreach (['client_secret_basic', 'client_secret_post'] as $candidate) {
                if (in_array($candidate, $supported, true)) {
                    return $candidate;
                }
            }
            if (in_array('none', $supported, true)) {
                return 'none';
            }
        }

        return 'client_secret_basic';
    }

    /**
     * @param array<string, string> $defaults
     * @return array<string, string>
     */
    private function withCustomHeaders(array $defaults): array
    {
        foreach ($this->headers as $name => $value) {
            $exists = false;
            foreach (array_keys($defaults) as $existing) {
                if (strcasecmp($existing, $name) === 0) {
                    $exists = true;
                    break;
                }
            }
            if (! $exists) {
                $defaults[$name] = $value;
            }
        }

        return $defaults;
    }

    /**
     * @param array<string, string> $headers
     */
    private function sendHttp(string $method, string $url, array $headers, ?string $body): HttpResponse
    {
        try {
            return $this->transport->send(new HttpRequest($method, $url, $headers, $body, $this->timeout));
        } catch (TransportException $e) {
            throw new McpException(
                sprintf('MCP OAuth %s %s failed: %s', $method, $url, $e->getMessage()),
                $e->status(),
                null,
                $e
            );
        }
    }

    /**
     * GET a JSON document during discovery; returns null and records the
     * failure so alternative well-known URLs can be tried.
     *
     * @param list<string> $errors
     * @return array<string, mixed>|null
     */
    private function tryFetchJson(string $url, array &$errors): ?array
    {
        try {
            $response = $this->sendHttp('GET', $url, ['Accept' => 'application/json'], null);
        } catch (McpException $e) {
            $errors[] = $url.': '.$e->getMessage();

            return null;
        }
        if ($response->status() < 200 || $response->status() >= 300) {
            $errors[] = sprintf('%s: HTTP %d', $url, $response->status());

            return null;
        }
        $decoded = json_decode(trim($response->body()), true);
        if (! is_array($decoded)) {
            $errors[] = $url.': response is not a JSON object';

            return null;
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeBody(HttpResponse $response): array
    {
        $body = trim($response->body());
        if ($body === '') {
            return [];
        }
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if (stripos((string) $response->header('content-type'), 'application/x-www-form-urlencoded') !== false) {
            $parsed = [];
            parse_str($body, $parsed);

            return $parsed;
        }
        if ($response->status() >= 200 && $response->status() < 300) {
            throw new McpException(
                sprintf('MCP OAuth endpoint returned a non-JSON body (HTTP %d): %s', $response->status(), $response->excerpt()),
                $response->status()
            );
        }

        return [];
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function errorDetail(array $data, HttpResponse $response): string
    {
        $error = isset($data['error']) && is_string($data['error']) ? $data['error'] : null;
        $description = isset($data['error_description']) && is_string($data['error_description'])
            ? $data['error_description']
            : null;
        if ($error !== null) {
            return ': '.$error.($description !== null && $description !== '' ? ' ('.$description.')' : '');
        }
        $excerpt = $response->excerpt();
        if ($excerpt !== '') {
            return ': '.$excerpt;
        }

        return '';
    }

    /**
     * RFC 9728 protected-resource metadata candidates for a resource URL.
     *
     * @return list<string>
     */
    private static function resourceMetadataCandidates(string $resource): array
    {
        $parts = parse_url($resource);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';

        $candidates = [$origin.'/.well-known/oauth-protected-resource'.$path];
        if ($path !== '') {
            $candidates[] = $origin.'/.well-known/oauth-protected-resource';
        }

        return array_values(array_unique($candidates));
    }

    /**
     * RFC 8414 / OpenID Connect discovery candidates for an issuer URL.
     *
     * @return list<string>
     */
    private static function authorizationServerCandidates(string $issuer): array
    {
        $parts = parse_url($issuer);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return [];
        }
        $origin = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        $path = isset($parts['path']) ? rtrim($parts['path'], '/') : '';
        $base = $origin.$path;

        $candidates = [
            $origin.'/.well-known/oauth-authorization-server'.$path,
            $base.'/.well-known/oauth-authorization-server',
            $origin.'/.well-known/openid-configuration'.$path,
            $origin.'/.well-known/openid-configuration',
            $base.'/.well-known/openid-configuration',
        ];

        return array_values(array_unique($candidates));
    }

    private static function origin(string $url): ?string
    {
        $parts = parse_url($url);
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    /**
     * @param array<string, mixed> $options
     */
    private static function optionalString(array $options, string $key): ?string
    {
        return isset($options[$key]) && is_string($options[$key]) && $options[$key] !== ''
            ? $options[$key]
            : null;
    }
}
