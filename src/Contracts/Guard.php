<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\ChatRequest;
use Relay\DTO\Usage;

/**
 * A call-level guard: rate limiting, spend caps, tenant quotas.
 *
 * Guards run in the hot path of every provider attempt — once before the
 * request is sent and once after usage is known. They differ from
 * {@see Middleware} in two ways that matter:
 *
 *  1. A middleware only rewrites the ChatRequest; a guard may *block* the
 *     call by throwing, and can see per-provider identity.
 *  2. A middleware never sees the response; a guard is told the actual usage,
 *     which is what spend tracking needs.
 *
 * A guard throwing {@see \Relay\Exceptions\GuardException} aborts the attempt:
 * the exception decides whether the chain may fall through to the next
 * provider ({@see \Relay\Exceptions\GuardException::allowsFallback()}).
 *
 * Guards must be cheap: they run on every attempt, including retries.
 */
interface Guard
{
    /**
     * Called before a provider attempt. Throw to block it.
     *
     * @throws \Relay\Exceptions\GuardException to veto this attempt
     */
    public function beforeCall(string $provider, ChatRequest $request): void;

    /**
     * Called after a successful attempt (or a finished stream) so the guard
     * can account for the tokens actually consumed.
     *
     * Implementations must tolerate a null usage — some providers omit it —
     * and must never throw: the response has already been paid for.
     */
    public function afterCall(string $provider, string $model, ?Usage $usage): void;
}
