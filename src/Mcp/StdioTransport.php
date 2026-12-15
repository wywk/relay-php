<?php

declare(strict_types=1);

namespace Relay\Mcp;

/**
 * MCP stdio transport: launches a local server process with proc_open() and
 * speaks newline-delimited JSON-RPC over its stdin / stdout pipes.
 *
 * Details that matter in practice:
 *  - stdout is read non-blocking with stream_select(), so every receive() is
 *    bounded by the caller's timeout instead of hanging on a dead server.
 *  - stderr is drained opportunistically and its tail (last 4 KB) is attached
 *    to failure messages. Draining also prevents a chatty server from blocking
 *    once its stderr pipe buffer fills.
 *  - Anything on stdout that is not a JSON object is a protocol violation and
 *    raises McpException. Well-behaved servers log to stderr only.
 *  - close() closes stdin first (a polite EOF for most servers), waits briefly
 *    for exit, then terminates (SIGTERM, then SIGKILL) so no orphan process
 *    survives. It is safe to call multiple times and from __destruct().
 *
 * The command is passed to proc_open() as an argument vector, never through a
 * shell, so spaces and metacharacters in arguments are not interpreted.
 * Requires proc_open (enabled by default in CLI PHP; may be disabled by
 * hosts that restrict dangerous functions).
 */
final class StdioTransport implements McpTransport
{
    /** @var list<string> */
    private array $command;

    private ?string $cwd;

    /** @var array<string, string>|null extra/override environment variables merged with the current env */
    private ?array $env;

    /** @var resource|null */
    private $process;

    /** @var resource|null */
    private $stdin;

    /** @var resource|null */
    private $stdout;

    /** @var resource|null */
    private $stderr;

    private string $buffer = '';

    private string $stderrTail = '';

    /**
     * @param list<string>               $command argument vector, e.g. ['npx', '-y', '@mcp/server']
     * @param string|null                $cwd     working directory of the server process
     * @param array<string, string>|null $env     variables merged on top of the current environment
     */
    public function __construct(array $command, ?string $cwd = null, ?array $env = null)
    {
        if ($command === []) {
            throw new McpException('StdioTransport requires a non-empty command.');
        }

        $normalized = [];
        foreach ($command as $part) {
            if (! is_string($part) && ! is_numeric($part)) {
                throw new McpException('StdioTransport command parts must be strings.');
            }
            $normalized[] = (string) $part;
        }
        if (trim($normalized[0]) === '') {
            throw new McpException('StdioTransport command executable must not be empty.');
        }

        $this->command = $normalized;
        $this->cwd = $cwd;
        $this->env = $env;
    }

    public function send(array $message): void
    {
        $this->start();

        $encoded = json_encode($message, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new McpException('MCP message could not be JSON-encoded: '.json_last_error_msg());
        }

        $line = $encoded."\n";
        $offset = 0;
        $length = strlen($line);
        while ($offset < $length) {
            if (! is_resource($this->stdin)) {
                throw new McpException('MCP server stdin is closed.');
            }
            $written = @fwrite($this->stdin, substr($line, $offset));
            if ($written === false || $written === 0) {
                $this->drainStderr();
                throw new McpException('Failed to write to the MCP server.'.$this->stderrHint());
            }
            $offset += $written;
        }
        @fflush($this->stdin);
    }

    public function receive(float $timeoutSeconds): ?array
    {
        $this->start();

        $deadline = microtime(true) + max(0.0, $timeoutSeconds);

        while (true) {
            $line = $this->shiftLine();
            if ($line !== null) {
                $line = trim($line);
                if ($line === '') {
                    continue;
                }
                $decoded = json_decode($line, true);
                if (! is_array($decoded)) {
                    throw new McpException('MCP server wrote a non-JSON line to stdout: '.self::excerpt($line));
                }

                return $decoded;
            }

            if (! is_resource($this->stdout) || feof($this->stdout)) {
                $this->drainStderr();
                throw new McpException('MCP server closed the connection.'.$this->stderrHint());
            }

            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                return null;
            }

            $read = [$this->stdout];
            if (is_resource($this->stderr)) {
                $read[] = $this->stderr;
            }
            $write = null;
            $except = null;
            $seconds = (int) floor($remaining);
            $micros = (int) round(($remaining - $seconds) * 1000000);

            $ready = @stream_select($read, $write, $except, $seconds, $micros);
            if ($ready === false) {
                $this->drainStderr();
                throw new McpException('stream_select() failed while waiting for the MCP server.'.$this->stderrHint());
            }
            if ($ready === 0) {
                return null;
            }

            foreach ($read as $stream) {
                if ($stream === $this->stderr) {
                    $this->drainStderr();
                    continue;
                }
                $chunk = @fread($this->stdout, 8192);
                if ($chunk !== false && $chunk !== '') {
                    $this->buffer .= $chunk;
                }
            }
        }
    }

    public function close(): void
    {
        if ($this->stdin !== null) {
            if (is_resource($this->stdin)) {
                @fclose($this->stdin);
            }
            $this->stdin = null;
        }

        $this->drainStderr();

        if (is_resource($this->process)) {
            if ($this->isRunning()) {
                @proc_terminate($this->process);
                $deadline = microtime(true) + 0.5;
                while (microtime(true) < $deadline && $this->isRunning()) {
                    usleep(10000);
                }
                if ($this->isRunning()) {
                    @proc_terminate($this->process, 9);
                }
            }
            @proc_close($this->process);
        }
        $this->process = null;

        foreach ([$this->stdout, $this->stderr] as $stream) {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }
        $this->stdout = null;
        $this->stderr = null;
        $this->buffer = '';
    }

    /**
     * Last bytes written by the server to stderr; useful for diagnostics.
     */
    public function stderrTail(): string
    {
        return trim($this->stderrTail);
    }

    public function __destruct()
    {
        $this->close();
    }

    private function start(): void
    {
        if ($this->process !== null) {
            return;
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];

        $environment = null;
        if ($this->env !== null) {
            $current = getenv();
            $environment = [];
            if (is_array($current)) {
                foreach ($current as $key => $value) {
                    $environment[(string) $key] = (string) $value;
                }
            }
            foreach ($this->env as $key => $value) {
                $environment[(string) $key] = (string) $value;
            }
        }

        $process = @proc_open($this->command, $descriptors, $pipes, $this->cwd, $environment);
        if (! is_resource($process)) {
            $error = error_get_last();
            throw new McpException(sprintf(
                'Failed to start MCP server [%s]%s',
                implode(' ', $this->command),
                $error !== null && isset($error['message']) ? ': '.$error['message'] : '.'
            ));
        }

        $this->process = $process;
        $this->stdin = $pipes[0];
        $this->stdout = $pipes[1];
        $this->stderr = $pipes[2];

        stream_set_blocking($this->stdout, false);
        stream_set_blocking($this->stderr, false);
    }

    private function shiftLine(): ?string
    {
        $pos = strpos($this->buffer, "\n");
        if ($pos === false) {
            return null;
        }
        $line = substr($this->buffer, 0, $pos);
        $this->buffer = substr($this->buffer, $pos + 1);

        return $line;
    }

    private function drainStderr(): void
    {
        if (! is_resource($this->stderr)) {
            return;
        }
        while (true) {
            $chunk = @fread($this->stderr, 8192);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $this->stderrTail .= $chunk;
            if (strlen($this->stderrTail) > 4096) {
                $this->stderrTail = substr($this->stderrTail, -4096);
            }
        }
    }

    private function isRunning(): bool
    {
        if (! is_resource($this->process)) {
            return false;
        }
        $status = @proc_get_status($this->process);

        return is_array($status) && ! empty($status['running']);
    }

    private function stderrHint(): string
    {
        $tail = trim($this->stderrTail);

        return $tail === '' ? '' : ' Server stderr: '.self::excerpt($tail);
    }

    private static function excerpt(string $text): string
    {
        $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
        if (strlen($text) > 300) {
            $text = substr($text, 0, 300).'...';
        }

        return $text;
    }
}
