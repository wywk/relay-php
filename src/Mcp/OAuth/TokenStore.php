<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

/**
 * Persistence seam for OAuth tokens (one entry per $key).
 *
 * OAuthClient loads the current token before requests and saves refreshed
 * tokens; keys let a single store hold tokens for several MCP servers, e.g.
 * one file in a CLI worker or one shared cache across web processes.
 */
interface TokenStore
{
    public function load(string $key): ?OAuthToken;

    public function save(string $key, OAuthToken $token): void;

    public function clear(string $key): void;
}
