<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

/**
 * Supplies bearer tokens to MCP HTTP transports.
 *
 * OAuthClient implements this contract. HttpTransport calls accessToken()
 * before every request and, when the MCP server answers HTTP 401, calls
 * refreshAfterUnauthorized() once and replays the request with the new token.
 *
 * Implement this for custom credential sources (vaults, DPoP, short-lived
 * tokens with out-of-band refresh); throwing McpException aborts the call.
 */
interface TokenProvider
{
    /**
     * Return a currently valid access token (refreshing or fetching one when
     * needed). Throws Relay\Mcp\McpException when no token can be obtained.
     */
    public function accessToken(): string;

    /**
     * Called after the resource server rejected $failedToken with HTTP 401.
     * Returns a fresh access token to retry with, or throws McpException when
     * the token cannot be renewed.
     *
     * Implementations should tolerate a token that was already renewed
     * elsewhere: when the stored token differs from $failedToken, return it
     * instead of refreshing again.
     */
    public function refreshAfterUnauthorized(?string $failedToken = null): string;
}
