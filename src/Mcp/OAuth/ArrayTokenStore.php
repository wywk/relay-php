<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

/**
 * In-memory TokenStore. Tokens live for the lifetime of the PHP process; good
 * for long-running workers, tests, and single-request CLI flows where the
 * token is exchanged and immediately used.
 */
final class ArrayTokenStore implements TokenStore
{
    /** @var array<string, OAuthToken> */
    private array $tokens = [];

    public function load(string $key): ?OAuthToken
    {
        return $this->tokens[$key] ?? null;
    }

    public function save(string $key, OAuthToken $token): void
    {
        $this->tokens[$key] = $token;
    }

    public function clear(string $key): void
    {
        unset($this->tokens[$key]);
    }
}
