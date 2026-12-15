<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * The provider rejected the request because the prompt (messages + tools +
 * max_tokens) exceeds the model's context window.
 *
 * Subtype of ProviderException, so existing `catch (ProviderException)` blocks
 * keep working; it replaces InvalidRequestException for overflow responses.
 *
 * Behaviour inside Relay:
 *  - when auto-trim is enabled, Relay shrinks the message history (keeping
 *    system messages and tool call/result pairs) and retries the same provider;
 *  - the same oversized request is never retried blindly, and the failure does
 *    not count toward the circuit breaker (the provider is healthy, the prompt
 *    is too big);
 *  - if trimming is disabled or cannot shrink further, Relay moves on to the
 *    next provider in the chain.
 */
final class ContextLengthException extends ProviderException
{
}
