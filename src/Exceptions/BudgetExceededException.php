<?php

declare(strict_types=1);

namespace Relay\Exceptions;

/**
 * The spend cap was reached, so no further calls are allowed.
 *
 * Deliberately non-fallbackable: a budget is a global ceiling, not a
 * per-provider one. Trying the next provider would spend the same money that
 * the cap exists to protect.
 *
 * The cap is checked *before* a call and updated *after* it, so a single call
 * may overshoot the limit by its own cost — the guard stops the next one.
 */
final class BudgetExceededException extends GuardException
{
    /** @var float amount already spent in the current period */
    public float $spent;

    /** @var float configured ceiling */
    public float $limit;

    /** @var string 'total' | 'day' | 'month' */
    public string $period;

    public function __construct(float $spent, float $limit, string $period = 'total', ?string $message = null)
    {
        $this->spent = $spent;
        $this->limit = $limit;
        $this->period = $period;
        parent::__construct($message ?? sprintf(
            'Budget exceeded: spent %.6f of %.6f USD (period: %s).',
            $spent,
            $limit,
            $period
        ));
    }

    /**
     * How much is left. Negative when the last call already overshot.
     */
    public function remaining(): float
    {
        return $this->limit - $this->spent;
    }
}
