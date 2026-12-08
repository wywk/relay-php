<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * Base class for a guard refusing a call.
 *
 * Distinct from {@see ProviderException}: nothing was sent upstream, so there
 * is no request id and no response body. The one decision the orchestrator
 * needs is whether trying the *next* provider could help.
 */
class GuardException extends RelayException
{
    /**
     * Whether the chain may continue with the next provider.
     *
     * False by default: most guards describe a condition that applies to every
     * provider (an exhausted budget, a suspended tenant), so falling through
     * would just burn the remaining chain.
     */
    public function allowsFallback(): bool
    {
        return false;
    }
}
