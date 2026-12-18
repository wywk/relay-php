<?php

declare(strict_types=1);

namespace Relay\Mcp\OAuth;

use Relay\Mcp\McpException;

/**
 * JSON-file TokenStore for sharing OAuth tokens across PHP processes.
 *
 * The file maps arbitrary string keys to token objects (access_token,
 * token_type, refresh_token, expires_at, scope). Writes go to a temporary
 * file created with 0600 permissions and are atomically renamed into place,
 * so concurrent readers never observe a half-written file. Corrupt or missing
 * files simply load as "no token" rather than throwing.
 *
 * File locking is intentionally not used to coordinate simultaneous refreshes:
 * two workers refreshing a rotating refresh_token at the exact same moment may
 * still race. Run one refresher or accept a re-authorization when that
 * happens.
 */
final class FileTokenStore implements TokenStore
{
    private string $path;

    public function __construct(string $path)
    {
        if (trim($path) === '') {
            throw new McpException('FileTokenStore requires a non-empty file path.');
        }
        $this->path = $path;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function load(string $key): ?OAuthToken
    {
        $all = $this->readAll();
        $entry = $all[$key] ?? null;
        if (! is_array($entry)) {
            return null;
        }
        try {
            return OAuthToken::fromArray($entry);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function save(string $key, OAuthToken $token): void
    {
        $all = $this->readAll();
        $all[$key] = $token->toArray();
        $this->writeAll($all);
    }

    public function clear(string $key): void
    {
        $all = $this->readAll();
        if (! array_key_exists($key, $all)) {
            return;
        }
        unset($all[$key]);
        $this->writeAll($all);
    }

    /**
     * @return array<string, mixed>
     */
    private function readAll(): array
    {
        if (! is_file($this->path)) {
            return [];
        }
        $raw = @file_get_contents($this->path);
        if ($raw === false || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param array<string, mixed> $all
     */
    private function writeAll(array $all): void
    {
        $dir = dirname($this->path);
        if (! is_dir($dir) && ! @mkdir($dir, 0700, true) && ! is_dir($dir)) {
            throw new McpException('FileTokenStore could not create directory: '.$dir);
        }

        $encoded = json_encode($all, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            throw new McpException('FileTokenStore could not encode tokens: '.json_last_error_msg());
        }

        $tmp = @tempnam($dir, '.relay-token-');
        if ($tmp === false) {
            throw new McpException('FileTokenStore could not create a temporary file in '.$dir);
        }
        @chmod($tmp, 0600);
        if (@file_put_contents($tmp, $encoded."\n") === false) {
            @unlink($tmp);
            throw new McpException('FileTokenStore could not write token file: '.$this->path);
        }
        if (! @rename($tmp, $this->path)) {
            @unlink($tmp);
            throw new McpException('FileTokenStore could not move token file into place: '.$this->path);
        }
        @chmod($this->path, 0600);
    }
}
