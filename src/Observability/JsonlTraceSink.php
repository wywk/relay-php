<?php

declare(strict_types=1);

namespace Relay\Observability;

use Relay\Contracts\TraceSink;

/**
 * Appends one JSON object per finished call to a daily-rotated .jsonl file.
 * Zero dependencies. Failures are swallowed (best-effort logging) so a full
 * disk or bad path never breaks the actual LLM request.
 *
 *   $relay->onTrace(new JsonlTraceSink('/var/log/relay'));
 *   // writes /var/log/relay/relay-2026-12-08.jsonl
 */
final class JsonlTraceSink implements TraceSink
{
    private string $directory;
    private string $prefix;
    private ?\Psr\Log\LoggerInterface $logger;

    public function __construct(
        string $directory,
        string $prefix = 'relay',
        ?\Psr\Log\LoggerInterface $logger = null
    ) {
        $this->directory = rtrim($directory, '/\\');
        $this->prefix = $prefix;
        $this->logger = $logger;
    }

    public function write(CallTrace $trace): void
    {
        try {
            if (! is_dir($this->directory) && ! @mkdir($this->directory, 0777, true) && ! is_dir($this->directory)) {
                return;
            }
            $path = $this->directory.DIRECTORY_SEPARATOR.$this->prefix.'-'.date('Y-m-d').'.jsonl';
            $line = json_encode($trace->toArray(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($line === false) {
                return;
            }
            @file_put_contents($path, $line.PHP_EOL, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            if ($this->logger !== null) {
                $this->logger->warning('relay.trace_sink.error', ['sink' => 'jsonl', 'error' => $e->getMessage()]);
            }
        }
    }
}
