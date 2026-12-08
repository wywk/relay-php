<?php

declare(strict_types=1);

namespace Relay\Observability;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Relay\Contracts\TraceSink;

/**
 * Emits each finished CallTrace to a PSR-3 logger as a structured "relay.trace"
 * record, with the trace snapshot in the context array. Locks onto whatever
 * logger the host app already uses (Monolog, Laravel, ThinkPHP adapter, ...).
 */
final class PsrLoggerTraceSink implements TraceSink
{
    private LoggerInterface $logger;
    private string $level;
    private string $message;

    public function __construct(
        LoggerInterface $logger,
        string $level = LogLevel::INFO,
        string $message = 'relay.trace'
    ) {
        $this->logger = $logger;
        $this->level = $level;
        $this->message = $message;
    }

    public function write(CallTrace $trace): void
    {
        try {
            $this->logger->log($this->level, $this->message, $trace->toArray());
        } catch (\Throwable $e) {
            // Never let observability break the request path.
        }
    }
}
