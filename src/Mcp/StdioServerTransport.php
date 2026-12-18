<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * MCP stdio server transport: newline-delimited JSON-RPC on STDIN / STDOUT.
 *
 * Reads STDIN non-blocking with stream_select (so receive() honours its
 * timeout and a slow client never blocks forever) and writes one compact JSON
 * message per line to STDOUT. Diagnostics must go to STDERR by convention —
 * STDOUT is reserved for protocol frames, which is exactly what this class
 * guarantees for everything sent through send().
 *
 * Streams default to STDIN / STDOUT and can be injected (useful for wrapping a
 * socket or an in-memory pipe in tests).
 */
final class StdioServerTransport implements McpServerTransport
{
    /** @var resource */
    private $input;

    /** @var resource */
    private $output;

    private string $buffer = '';

    /** @var list<array<string, mixed>> */
    private array $queue = [];

    private bool $eof = false;

    private bool $closed = false;

    /**
     * @param resource|null $input  readable stream (default STDIN)
     * @param resource|null $output writable stream (default STDOUT)
     */
    public function __construct($input = null, $output = null)
    {
        if ($input === null) {
            $input = @fopen('php://stdin', 'rb');
        }
        if ($output === null) {
            $output = @fopen('php://stdout', 'wb');
        }
        if (! is_resource($input) || ! is_resource($output)) {
            throw new McpException('StdioServerTransport requires readable input and writable output streams.');
        }
        $this->input = $input;
        $this->output = $output;
        @stream_set_blocking($this->input, false);
    }

    public function receive(float $timeoutSeconds): ?array
    {
        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (true) {
            if ($this->queue !== []) {
                return array_shift($this->queue);
            }
            if ($this->eof || $this->closed) {
                return null;
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }

            $read = [$this->input];
            $write = null;
            $except = null;
            $sec = (int) floor($remaining);
            $usec = (int) round(($remaining - $sec) * 1000000);
            $ready = @stream_select($read, $write, $except, $sec, $usec);
            if ($ready === false) {
                $this->eof = true;

                return null;
            }
            if ($ready === 0) {
                return null;
            }

            $chunk = @fread($this->input, 8192);
            if ($chunk === '' || $chunk === false) {
                if (feof($this->input)) {
                    $this->eof = true;
                    $this->parseBuffered(true);
                    continue;
                }
                continue;
            }

            $this->buffer .= $chunk;
            $this->parseBuffered(false);
        }
    }

    /**
     * @param array<int|string, mixed> $message
     */
    public function send(array $message): void
    {
        if ($this->closed) {
            throw new McpException('MCP stdio server transport is closed.');
        }
        $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new McpException('MCP message could not be JSON-encoded: '.json_last_error_msg());
        }
        $written = @fwrite($this->output, $encoded."\n");
        if ($written === false || $written === 0) {
            throw new McpException('MCP stdio server could not write to its output stream.');
        }
        @fflush($this->output);
    }

    public function eof(): bool
    {
        return $this->eof && $this->queue === [];
    }

    public function close(): void
    {
        if ($this->closed) {
            return;
        }
        $this->closed = true;
        $this->queue = [];
        @fflush($this->output);
    }

    private function parseBuffered(bool $flush): void
    {
        while (($pos = strpos($this->buffer, "\n")) !== false) {
            $line = substr($this->buffer, 0, $pos);
            $this->buffer = substr($this->buffer, $pos + 1);
            $this->decodeLine($line);
        }

        if ($flush && trim($this->buffer) !== '') {
            $line = $this->buffer;
            $this->buffer = '';
            $this->decodeLine($line);
        }
    }

    private function decodeLine(string $line): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }
        $decoded = json_decode($line, true);
        if (! is_array($decoded)) {
            throw new McpException('MCP stdio server received a non-JSON line: '.self::excerpt($line));
        }
        $this->queue[] = $decoded;
    }

    private static function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);

        return strlen($text) > 200 ? substr($text, 0, 200).'...' : $text;
    }
}
