<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Exceptions\RelayException;

/**
 * Cooperative cancellation shared across agents, sub-agents and pipeline
 * stages.
 *
 * Cancellation is cooperative: AgentRunner checks the token before each model
 * turn, before each tool callback dispatch, and when resuming pending tool
 * calls. A blocking provider HTTP call or an in-flight tool handler cannot be
 * interrupted mid-call, but it can call throwIfCancelled() (or check
 * isCancelled()) itself to abort early.
 */
final class CancellationToken
{
    private bool $cancelled = false;

    private ?string $reason = null;

    /**
     * Request cancellation. Idempotent: the first reason wins.
     */
    public function cancel(string $reason = ''): void
    {
        if ($this->cancelled) {
            return;
        }
        $this->cancelled = true;
        $this->reason = $reason !== '' ? $reason : null;
    }

    public function isCancelled(): bool
    {
        return $this->cancelled;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    /**
     * Throw a RelayException when cancelled — convenient inside tool handlers
     * (the tool registry turns it into an error tool result).
     */
    public function throwIfCancelled(): void
    {
        if (! $this->cancelled) {
            return;
        }
        throw new RelayException(
            'Run cancelled'.($this->reason !== null ? ': '.$this->reason : '.')
        );
    }
}
