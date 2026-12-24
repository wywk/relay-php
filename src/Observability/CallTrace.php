<?php

declare(strict_types=1);

namespace Relay\Observability;

use Relay\DTO\Usage;
use Relay\Exceptions\GuardException;
use Relay\Exceptions\ThrottledException;

/**
 * Per-call trace: a timeline of everything the gateway did to satisfy one
 * chat / stream / chatJson call — circuit skips, every attempt (ok or
 * failed, with duration and delay), fallback decisions, and the final
 * outcome.
 *
 * Pass a fresh instance to Relay::chat($chain, $request, $trace) (or the
 * stream / chatJson variants, or AI::askWithTrace / AI::sendWithTrace) and
 * inspect it after the call. Plain assoc-array events keep the object
 * json_encode()-able for structured logging or request IDs in dashboards.
 *
 * Tracing is fully opt-in: methods behave identically when no trace is
 * passed, and the collector adds no dependencies.
 */
final class CallTrace
{
    /** @var string "chat" | "stream" | "chat_json" */
    public string $operation = '';

    /** @var string 32-char lowercase hex trace id (OTLP/W3C style) */
    public string $traceId = '';

    /** @var string 16-char lowercase hex span id (OTLP/W3C style) */
    public string $spanId = '';

    /** @var list<string> provider chain as requested (before skipping) */
    public array $chain = [];

    /** @var float|null microtime of gateway entry */
    public ?float $startedAt = null;

    /** @var float|null microtime of terminal outcome (ok or failed) */
    public ?float $finishedAt = null;

    /** @var string "ok" | "failed" | "running" */
    public string $status = 'running';

    /** @var string|null terminal error message when status is "failed" */
    public ?string $error = null;

    /** @var string|null provider that produced the final response / first chunk */
    public ?string $providerUsed = null;

    /** @var string|null finish reason of the final response */
    public ?string $finishReason = null;

    /** @var Usage|null usage of the final response */
    public ?Usage $usage = null;

    /** @var string|null model reported by the final response */
    public ?string $model = null;

    /**
     * Timeline events. Shapes:
     * - {type: circuit_skip, provider, ts}
     * - {type: attempt_ok, provider, attempt, duration_ms, usage_total_tokens, ts}
     * - {type: attempt_failed, provider, attempt, error, error_class, delay_ms, ts}
     * - {type: fallback, from, to, error, ts}
     * - {type: context_trim, provider, attempt, round, messages_before, messages_after, ts}
     * - {type: cache_hit, provider, model, source?, similarity?, ts}
     *
     * @var list<array<string, mixed>>
     */
    public array $events = [];

    public function __construct()
    {
        $this->ensureIds();
    }

    /**
     * Populate traceId/spanId if they are still empty (e.g. a trace built
     * manually without start()). Idempotent.
     */
    public function ensureIds(): void
    {
        if ($this->traceId === '') {
            $this->traceId = bin2hex(random_bytes(16));
        }
        if ($this->spanId === '') {
            $this->spanId = bin2hex(random_bytes(8));
        }
    }

    /**
     * Mark the start of a gateway call. Called internally by Relay.
     *
     * @param list<string> $chain
     */
    public function start(string $operation, array $chain): void
    {
        $this->ensureIds();
        $this->operation = $operation;
        $this->chain = array_values($chain);
        $this->startedAt = microtime(true);
    }

    /**
     * Record the terminal success state. Called internally by Relay.
     */
    public function finishOk(string $provider, ?string $finishReason, ?Usage $usage, ?string $model): void
    {
        $this->status = 'ok';
        $this->finishedAt = microtime(true);
        $this->providerUsed = $provider;
        $this->finishReason = $finishReason;
        $this->usage = $usage;
        $this->model = $model;
    }

    /**
     * Record the terminal failure state (all providers exhausted). The trace
     * stays inspectable after Relay re-throws. Called internally by Relay.
     */
    public function finishError(\Throwable $e): void
    {
        $this->status = 'failed';
        $this->finishedAt = microtime(true);
        $this->error = $e->getMessage();
    }

    /**
     * @internal called by Relay
     */
    public function recordCircuitSkip(string $provider): void
    {
        $this->events[] = ['type' => 'circuit_skip', 'provider' => $provider, 'ts' => microtime(true)];
    }

    /**
     * A guard vetoed the attempt before the request left the process.
     *
     * @internal called by Relay
     */
    public function recordGuardBlock(string $provider, \Throwable $error): void
    {
        $event = [
            'type' => 'guard_block',
            'provider' => $provider,
            'guard' => get_class($error),
            'error' => $error->getMessage(),
            'ts' => microtime(true),
        ];

        if ($error instanceof GuardException) {
            $event['fallback'] = $error->allowsFallback();
        }
        if ($error instanceof ThrottledException) {
            $event['retry_after_ms'] = $error->retryAfterMs;
        }

        $this->events[] = $event;
    }

    /**
     * @internal called by Relay
     */
    public function recordAttemptOk(string $provider, int $attempt, int $durationMs, ?Usage $usage, string $model): void
    {
        $this->events[] = [
            'type' => 'attempt_ok',
            'provider' => $provider,
            'attempt' => $attempt,
            'duration_ms' => $durationMs,
            'usage_total_tokens' => $usage !== null ? $usage->totalTokens : null,
            'ts' => microtime(true),
        ];
        $this->providerUsed = $provider;
        if ($usage !== null) {
            $this->usage = $usage;
        }
        $this->model = $model;
    }

    /**
     * @internal called by Relay
     */
    public function recordAttemptOkStream(string $provider, int $attempt, int $ttfbMs): void
    {
        $this->events[] = [
            'type' => 'attempt_ok',
            'provider' => $provider,
            'attempt' => $attempt,
            'ttfb_ms' => $ttfbMs,
            'ts' => microtime(true),
        ];
        $this->providerUsed = $provider;
    }

    /**
     * @internal called by Relay
     */
    public function recordAttemptFailed(string $provider, int $attempt, \Throwable $e, int $delayMs): void
    {
        $this->events[] = [
            'type' => 'attempt_failed',
            'provider' => $provider,
            'attempt' => $attempt,
            'error' => $e->getMessage(),
            'error_class' => get_class($e),
            'delay_ms' => $delayMs,
            'ts' => microtime(true),
        ];
    }

    /**
     * Record a JSON auto-repair step inside an attempt (local clean or a
     * repair-prompt round-trip). @internal called by Relay
     */
    public function recordRepair(string $provider, int $attempt, bool $localClean, int $repairRound): void
    {
        $this->events[] = [
            'type' => 'repair',
            'provider' => $provider,
            'attempt' => $attempt,
            'local_clean' => $localClean,
            'repair_round' => $repairRound,
            'ts' => microtime(true),
        ];
    }

    /**
     * @internal called by Relay
     */
    public function recordFallback(string $from, ?string $to, ?\Throwable $error): void
    {
        $this->events[] = [
            'type' => 'fallback',
            'from' => $from,
            'to' => $to,
            'error' => $error !== null ? $error->getMessage() : null,
            'ts' => microtime(true),
        ];
    }

    /**
     * The provider rejected the prompt as too long and Relay shrank the message
     * history before retrying the same provider (auto-trim). @internal called
     * by Relay
     */
    public function recordContextTrim(
        string $provider,
        int $attempt,
        int $messagesBefore,
        int $messagesAfter,
        int $round
    ): void {
        $this->events[] = [
            'type' => 'context_trim',
            'provider' => $provider,
            'attempt' => $attempt,
            'round' => $round,
            'messages_before' => $messagesBefore,
            'messages_after' => $messagesAfter,
            'ts' => microtime(true),
        ];
    }

    /**
     * The response came from the response cache instead of a provider call.
     * @internal called by Relay
     */
    /**
     * @param array<string, mixed> $meta extra fields such as source (exact|semantic) and similarity
     */
    public function recordCacheHit(?string $provider, string $model, array $meta = []): void
    {
        $event = [
            'type' => 'cache_hit',
            'provider' => $provider,
            'model' => $model,
            'ts' => microtime(true),
        ];
        foreach ($meta as $key => $value) {
            if (! isset($event[$key])) {
                $event[$key] = $value;
            }
        }
        $this->events[] = $event;
    }

    // ---- Convenience accessors ------------------------------------------------

    /**
     * Total gateway wall time in milliseconds (0 when the call never finished).
     */
    public function totalMs(): int
    {
        if ($this->startedAt === null) {
            return 0;
        }
        $end = $this->finishedAt ?? microtime(true);

        return (int) round(($end - $this->startedAt) * 1000);
    }

    /**
     * Number of failed attempts recorded (0 when the first try succeeded).
     */
    public function failureCount(): int
    {
        $n = 0;
        foreach ($this->events as $event) {
            if (($event['type'] ?? '') === 'attempt_failed') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * Number of providers that were skipped because their circuit was open.
     */
    public function circuitSkipCount(): int
    {
        $n = 0;
        foreach ($this->events as $event) {
            if (($event['type'] ?? '') === 'circuit_skip') {
                $n++;
            }
        }

        return $n;
    }

    /**
     * True when the call was satisfied by a non-first provider in the chain.
     */
    public function fellBack(): bool
    {
        foreach ($this->events as $event) {
            if (($event['type'] ?? '') === 'fallback') {
                return true;
            }
        }

        return false;
    }

    /**
     * True when nothing went wrong before the response: no retries, no
     * fallbacks, no circuit skips, no failures.
     */
    public function wasClean(): bool
    {
        return $this->status === 'ok' && $this->failureCount() === 0
            && $this->circuitSkipCount() === 0 && ! $this->fellBack();
    }

    /**
     * True when the response was served from the response cache without a
     * provider call.
     */
    public function wasCacheHit(): bool
    {
        foreach ($this->events as $event) {
            if (($event['type'] ?? '') === 'cache_hit') {
                return true;
            }
        }

        return false;
    }

    /**
     * JSON-serializable snapshot for structured logging / dashboards.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'operation' => $this->operation,
            'trace_id' => $this->traceId,
            'span_id' => $this->spanId,
            'chain' => $this->chain,
            'status' => $this->status,
            'error' => $this->error,
            'provider_used' => $this->providerUsed,
            'finish_reason' => $this->finishReason,
            'model' => $this->model,
            'usage_total_tokens' => $this->usage !== null ? $this->usage->totalTokens : null,
            'usage' => $this->usage !== null ? [
                'prompt_tokens' => $this->usage->promptTokens,
                'completion_tokens' => $this->usage->completionTokens,
                'total_tokens' => $this->usage->totalTokens,
                'cached_tokens' => $this->usage->cachedTokens,
                'reasoning_tokens' => $this->usage->reasoningTokens,
            ] : null,
            'total_ms' => $this->totalMs(),
            'fell_back' => $this->fellBack(),
            'events' => $this->events,
        ];
    }
}
