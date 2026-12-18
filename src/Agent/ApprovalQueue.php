<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\DTO\AgentResult;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;

/**
 * Asynchronous approval queue on top of CheckpointStore + AgentRunner
 * deferred approvals.
 *
 * A run started with `runResumable()` and `'defer_approvals' => true` pauses
 * with `stopReason = awaiting_approval` and a checkpoint in `awaiting_approval`
 * state. This queue lets a separate process/UI:
 *
 *   - list pending runs with their calls, decision deadline and expiry state
 *   - record approve/reject decisions per tool call (persisted in the store,
 *     separate from the checkpoint so UI writes never race the runner)
 *   - resume a run with the stored decisions (extra overrides win)
 *   - drain all pending runs, isolating per-run failures
 *   - expire overdue runs: approvals that arrive after the deadline are ignored
 *     and every pending call is rejected (fail closed)
 *
 * The runner also enforces the deadline itself on resumeRun(); the queue just
 * exposes it and lets a worker sweep expired runs in the background.
 */
final class ApprovalQueue
{
    private CheckpointStore $checkpoints;

    /** @var callable(): float returns current Unix timestamp in seconds */
    private $clock;

    /**
     * @param array<string, mixed> $options clock (?callable(): float, injectable for tests)
     */
    public function __construct(CheckpointStore $checkpoints, array $options = [])
    {
        $this->checkpoints = $checkpoints;
        $clock = $options['clock'] ?? null;
        if ($clock !== null && ! is_callable($clock)) {
            throw new RelayException('ApprovalQueue option "clock" must be callable.');
        }
        $this->clock = $clock ?? static function (): float {
            return microtime(true);
        };
    }

    /**
     * Pending runs, oldest first, with deadline/expiry and submitted decisions.
     *
     * @return list<array{
     *     run_id: string,
     *     since: int,
     *     deadline: float|null,
     *     expired: bool,
     *     completed_turns: int,
     *     pending_calls: list<ToolCall>,
     *     decisions: array<string, mixed>
     * }>
     */
    public function pending(): array
    {
        $now = $this->now();
        $decisionsCache = [];
        $out = [];

        foreach ($this->checkpoints->pending() as $entry) {
            $runId = $entry['run_id'];
            $deadline = null;
            $expired = false;
            try {
                $checkpoint = $this->checkpoints->load($runId);
            } catch (RelayException $e) {
                continue;
            }
            if ($checkpoint !== null) {
                $deadline = $checkpoint->pendingDeadline;
                $expired = $checkpoint->isApprovalExpired($now);
            }

            if (! isset($decisionsCache[$runId])) {
                $decisionsCache[$runId] = $this->decisions($runId);
            }

            // Selective deferred approvals: calls already executed in the same
            // turn (auto-approved by the approval_required filter) have an
            // output slot filled and must not be shown as pending approvals.
            $pendingCalls = $entry['pending_calls'];
            if ($checkpoint !== null && $checkpoint->pendingOutputs !== []) {
                $pendingCalls = [];
                foreach ($checkpoint->pendingCalls as $index => $call) {
                    if (($checkpoint->pendingOutputs[$index] ?? null) === null) {
                        $pendingCalls[] = $call;
                    }
                }
            }

            $out[] = [
                'run_id' => $runId,
                'since' => $entry['since'],
                'deadline' => $deadline,
                'expired' => $expired,
                'completed_turns' => $entry['completed_turns'],
                'pending_calls' => $pendingCalls,
                'decisions' => $decisionsCache[$runId],
            ];
        }

        return $out;
    }

    /**
     * Detail for one pending run, or null when it is not awaiting approval.
     *
     * @return array<string, mixed>|null
     */
    public function get(string $runId): ?array
    {
        foreach ($this->pending() as $entry) {
            if ($entry['run_id'] === $runId) {
                return $entry;
            }
        }

        return null;
    }

    /**
     * Record one decision. Decision shape follows AgentRunner::resumeRun():
     * true or '' = allow, false or a non-empty string = reject (string is the
     * reason).
     *
     * @param mixed $decision
     */
    public function decide(string $runId, string $callId, $decision): void
    {
        $this->decideMany($runId, [$callId => $decision]);
    }

    public function approve(string $runId, string $callId): void
    {
        $this->decide($runId, $callId, true);
    }

    public function reject(string $runId, string $callId, string $reason = ''): void
    {
        $this->decide($runId, $callId, $reason !== '' ? $reason : false);
    }

    /**
     * Record several decisions atomically (all call ids are validated first).
     *
     * @param array<string, mixed> $decisions tool call id => decision
     */
    public function decideMany(string $runId, array $decisions): void
    {
        $checkpoint = $this->checkpoints->load($runId);
        if ($checkpoint === null) {
            throw new RelayException(sprintf('No checkpoint found for run "%s".', $runId));
        }
        if (! $checkpoint->isAwaitingApproval()) {
            throw new RelayException(sprintf('Run "%s" is not awaiting approval (status: %s).', $runId, $checkpoint->status));
        }

        $pendingIds = [];
        foreach ($checkpoint->pendingCalls as $call) {
            $pendingIds[$call->id] = true;
        }

        $stored = $this->decisions($runId);
        foreach ($decisions as $callId => $decision) {
            if (! is_string($callId) || ! isset($pendingIds[$callId])) {
                throw new RelayException(sprintf(
                    'Tool call "%s" is not pending approval in run "%s".',
                    (string) $callId,
                    $runId
                ));
            }
            if (! is_bool($decision) && ! is_string($decision)) {
                throw new RelayException(sprintf(
                    'Approval decision for call "%s" must be true, false or a string reason.',
                    $callId
                ));
            }
            $stored[$callId] = $decision;
        }

        $this->checkpoints->saveDecisions($runId, $stored);
    }

    /**
     * Decisions recorded for a run (may include ids from an earlier pause).
     *
     * @return array<string, mixed>
     */
    public function decisions(string $runId): array
    {
        return $this->checkpoints->loadDecisions($runId);
    }

    public function clear(string $runId): void
    {
        $this->checkpoints->clearDecisions($runId);
    }

    /**
     * Resume one run using stored decisions merged with explicit overrides
     * (explicit overrides win). Stored decisions are cleared on success —
     * including when the run pauses again with a new set of pending calls.
     *
     * @param array<string, mixed> $approvals extra decisions keyed by call id
     */
    public function resume(AgentRunner $runner, string $runId, array $approvals = []): AgentResult
    {
        $effective = array_merge($this->decisions($runId), $approvals);
        $result = $runner->resumeRun($runId, $effective);
        $this->checkpoints->clearDecisions($runId);

        return $result;
    }

    /**
     * Resume every pending run, isolating per-run failures.
     *
     * @param array<string, array<string, mixed>> $overrides runId => decisions
     * @return array<string, array{run_id: string, result: AgentResult|null, error: \Throwable|null}>
     */
    public function resumeAll(AgentRunner $runner, array $overrides = []): array
    {
        return $this->resumeMatching(
            $runner,
            $overrides,
            static function (array $entry): bool {
                return true;
            }
        );
    }

    /**
     * Resume only pending runs whose approval deadline has passed. Decisions
     * submitted after the deadline are discarded; the runner rejects every
     * pending call ("approval timed out") and continues the loop (which may
     * pause again with fresh pending calls).
     *
     * @return array<string, array{run_id: string, result: AgentResult|null, error: \Throwable|null}>
     */
    public function expireOverdue(AgentRunner $runner): array
    {
        $now = $this->now();
        $expiredIds = [];
        foreach ($this->pending() as $entry) {
            if (! empty($entry['expired'])) {
                $expiredIds[$entry['run_id']] = true;
            }
        }
        if ($expiredIds === []) {
            return [];
        }

        foreach (array_keys($expiredIds) as $runId) {
            // Discard stale decisions before resuming; the runner also ignores
            // them due to the expired deadline (defence in depth).
            $this->checkpoints->clearDecisions($runId);
        }

        return $this->resumeMatching(
            $runner,
            [],
            static function (array $entry) use ($expiredIds): bool {
                return isset($expiredIds[$entry['run_id']]);
            }
        );
    }

    /**
     * Drop stale pending-index entries (checkpoint expired / no longer
     * awaiting approval). Returns the number removed.
     */
    public function purge(): int
    {
        return $this->checkpoints->purgePending();
    }

    /**
     * @param array<string, array<string, mixed>> $overrides
     * @param callable(array<string, mixed>): bool $filter
     * @return array<string, array{run_id: string, result: AgentResult|null, error: \Throwable|null}>
     */
    private function resumeMatching(AgentRunner $runner, array $overrides, callable $filter): array
    {
        $out = [];
        foreach ($this->pending() as $entry) {
            if (! $filter($entry)) {
                continue;
            }
            $runId = $entry['run_id'];
            $extra = isset($overrides[$runId]) && is_array($overrides[$runId]) ? $overrides[$runId] : [];
            try {
                $result = $this->resume($runner, $runId, $extra);
                $out[$runId] = ['run_id' => $runId, 'result' => $result, 'error' => null];
            } catch (\Throwable $e) {
                $out[$runId] = ['run_id' => $runId, 'result' => null, 'error' => $e];
            }
        }

        return $out;
    }

    private function now(): float
    {
        $value = ($this->clock)();

        return is_numeric($value) ? (float) $value : microtime(true);
    }
}
