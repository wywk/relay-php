<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

use Relay\Mcp\McpException;

/**
 * An OAuth 2.0 access token (with optional refresh token and expiry).
 *
 * Immutable value object used by OAuthClient and persisted through a
 * TokenStore. `expiresAt` is an absolute Unix timestamp so stored tokens stay
 * valid across processes; `fromArray()` converts a token-endpoint response
 * (`expires_in` seconds) into that absolute form.
 */
final class OAuthToken
{
    private string $accessToken;

    private string $tokenType;

    private ?string $refreshToken;

    private ?int $expiresAt;

    private ?string $scope;

    /** @var array<string, mixed> */
    private array $raw;

    /**
     * @param array<string, mixed> $raw original token-endpoint payload
     */
    public function __construct(
        string $accessToken,
        string $tokenType = 'Bearer',
        ?string $refreshToken = null,
        ?int $expiresAt = null,
        ?string $scope = null,
        array $raw = []
    ) {
        if (trim($accessToken) === '') {
            throw new McpException('OAuth access token must not be empty.');
        }
        $this->accessToken = $accessToken;
        $this->tokenType = $tokenType !== '' ? $tokenType : 'Bearer';
        $this->refreshToken = $refreshToken !== null && $refreshToken !== '' ? $refreshToken : null;
        $this->expiresAt = $expiresAt;
        $this->scope = $scope !== null && $scope !== '' ? $scope : null;
        $this->raw = $raw;
    }

    /**
     * Build a token from a token-endpoint response (or a persisted token body).
     *
     * Accepts either `expires_in` (seconds from $now, as sent by token
     * endpoints) or `expires_at` (absolute timestamp, as written by
     * OAuthToken::toArray()).
     *
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, ?int $now = null): self
    {
        $access = $data['access_token'] ?? null;
        if (! is_string($access) || trim($access) === '') {
            $error = isset($data['error']) && is_string($data['error']) ? $data['error'] : 'missing access_token';
            throw new McpException('OAuth token response is invalid: '.$error.'.');
        }

        $type = isset($data['token_type']) && is_string($data['token_type']) && $data['token_type'] !== ''
            ? $data['token_type']
            : 'Bearer';

        $refresh = isset($data['refresh_token']) && is_string($data['refresh_token']) && $data['refresh_token'] !== ''
            ? $data['refresh_token']
            : null;

        $expiresAt = null;
        if (isset($data['expires_in']) && is_numeric($data['expires_in'])) {
            $expiresAt = ($now ?? time()) + (int) $data['expires_in'];
        } elseif (isset($data['expires_at']) && is_numeric($data['expires_at'])) {
            $expiresAt = (int) $data['expires_at'];
        }

        $scope = null;
        if (isset($data['scope'])) {
            if (is_string($data['scope'])) {
                $scope = $data['scope'];
            } elseif (is_array($data['scope'])) {
                $parts = [];
                foreach ($data['scope'] as $item) {
                    if (is_string($item) && $item !== '') {
                        $parts[] = $item;
                    }
                }
                $scope = $parts === [] ? null : implode(' ', $parts);
            }
        }

        return new self($access, $type, $refresh, $expiresAt, $scope, $data);
    }

    /**
     * Persistable representation (absolute expires_at instead of expires_in).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'access_token' => $this->accessToken,
            'token_type' => $this->tokenType,
        ];
        if ($this->refreshToken !== null) {
            $out['refresh_token'] = $this->refreshToken;
        }
        if ($this->expiresAt !== null) {
            $out['expires_at'] = $this->expiresAt;
        }
        if ($this->scope !== null) {
            $out['scope'] = $this->scope;
        }

        return $out;
    }

    public function accessToken(): string
    {
        return $this->accessToken;
    }

    public function tokenType(): string
    {
        return $this->tokenType;
    }

    public function refreshToken(): ?string
    {
        return $this->refreshToken;
    }

    public function expiresAt(): ?int
    {
        return $this->expiresAt;
    }

    public function scope(): ?string
    {
        return $this->scope;
    }

    /**
     * @return array<string, mixed>
     */
    public function raw(): array
    {
        return $this->raw;
    }

    /**
     * True when the token is expired (or will expire within $skewSeconds).
     * Tokens without an expiry never count as expired.
     */
    public function isExpired(int $skewSeconds = 0, ?int $now = null): bool
    {
        if ($this->expiresAt === null) {
            return false;
        }

        return ($now ?? time()) + max(0, $skewSeconds) >= $this->expiresAt;
    }

    public function canRefresh(): bool
    {
        return $this->refreshToken !== null;
    }

    /**
     * Value for the `Authorization` request header. `token_type` is normalized
     * so "bearer" and "Bearer" both produce the conventional "Bearer <token>".
     */
    public function authorizationHeader(): string
    {
        $type = strcasecmp($this->tokenType, 'bearer') === 0
            ? 'Bearer'
            : $this->tokenType;

        return $type.' '.$this->accessToken;
    }
}
