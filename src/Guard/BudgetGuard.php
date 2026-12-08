<?php

declare(strict_types=1);

namespace Relay\Guard;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\Contracts\CacheStore;
use Relay\Contracts\Guard;
use Relay\DTO\ChatRequest;
use Relay\DTO\Usage;
use Relay\Exceptions\BudgetExceededException;
use Relay\Observability\CostEstimator;

/**
 * Hard spend ceiling, denominated in USD.
 *
 * `CostEstimator` answers "what did this call cost"; this guard answers "may I
 * afford the next one". It accumulates the estimate after every successful
 * call and refuses to start a new one once the running total reaches `$limit`.
 *
 * The check happens *before* a call and the total is updated *after* it, so a
 * single call can overshoot the limit by its own cost — there is no way to know
 * the output size in advance. The guard's job is to stop the *next* call, not
 * to abort one in flight.
 *
 * ## Periods
 *
 * With `$period = 'day'` or `'month'` the counter rolls over automatically at
 * the UTC boundary: the state carries the window it belongs to, and a stale
 * window resets to zero on first use. `'total'` never rolls over.
 *
 * ## Unknown models
 *
 * If the price table has no entry for a model, the estimate is 0 and the call
 * is effectively free against the budget. That is a footgun, so the guard
 * writes an `relay.guard.budget.unknown_model` warning whenever it happens —
 * pass a complete price table, or the cap silently stops protecting you.
 *
 * ## Example
 *
 *     $guard = new BudgetGuard(5.00, new CostEstimator($myPrices), $store, 'day', $logger);
 *     $relay->addGuard($guard);
 *
 *     try {
 *         $relay->chat(['deepseek'], $request);
 *     } catch (BudgetExceededException $e) {
 *         // $e->spent / $e->limit / $e->remaining()
 *     }
 */
final class BudgetGuard implements Guard
{
    /** @var float ceiling in USD */
    private float $limit;

    private CostEstimator $estimator;

    private ?CacheStore $store;

    /** @var string 'total' | 'day' | 'month' */
    private string $period;

    private string $keyPrefix;

    private LoggerInterface $logger;

    /** @var callable(): int  returns the current Unix timestamp */
    private $clock;

    /** @var array{spent: float, window: string}|null in-process state */
    private ?array $state = null;

    /**
     * @param float              $limit     ceiling in USD, must be > 0
     * @param CostEstimator|null $estimator price table; defaults to the built-in one
     * @param CacheStore|null    $store     shared store so workers share one counter
     * @param string             $period    'total' | 'day' | 'month'
     * @param LoggerInterface|null $logger  receives the unknown-model warning
     * @param string             $keyPrefix key namespace inside $store
     * @param callable|null      $clock     injectable clock returning a Unix timestamp
     */
    public function __construct(
        float $limit,
        ?CostEstimator $estimator = null,
        ?CacheStore $store = null,
        string $period = 'total',
        ?LoggerInterface $logger = null,
        string $keyPrefix = 'relay:budget:',
        ?callable $clock = null
    ) {
        if ($limit <= 0.0) {
            throw new \InvalidArgumentException('BudgetGuard limit must be greater than 0.');
        }

        $period = strtolower($period);
        if (! in_array($period, ['total', 'day', 'month'], true)) {
            throw new \InvalidArgumentException(
                sprintf('BudgetGuard period must be "total", "day" or "month"; got "%s".', $period)
            );
        }

        $this->limit = $limit;
        $this->estimator = $estimator ?? new CostEstimator();
        $this->store = $store;
        $this->period = $period;
        $this->logger = $logger ?? new NullLogger();
        $this->keyPrefix = $keyPrefix;
        $this->clock = $clock ?? static function (): int {
            return time();
        };
    }

    public function beforeCall(string $provider, ChatRequest $request): void
    {
        $spent = $this->currentSpent();

        // `>=` rather than `>`: once the ceiling is reached, the next call is
        // not allowed — waiting for a strictly greater value would let an
        // exactly-on-budget account keep spending.
        if ($spent >= $this->limit) {
            throw new BudgetExceededException($spent, $this->limit, $this->period);
        }
    }

    public function afterCall(string $provider, string $model, ?Usage $usage): void
    {
        if ($usage === null) {
            // No usage → no way to price the call. Charging zero is the only
            // safe option; guessing would make the counter drift.
            return;
        }

        $estimate = $this->estimator->estimate($model, $usage, $provider);
        if ($estimate['matched'] === null) {
            $this->logger->warning('relay.guard.budget.unknown_model', [
                'provider' => $provider,
                'model' => $model,
                'hint' => 'Add this model to the price table, otherwise it is charged as 0 against the budget.',
            ]);
        }

        $this->addSpend((float) $estimate['total']);
    }

    /**
     * Spent so far in the current period.
     */
    public function spent(): float
    {
        return $this->currentSpent();
    }

    /**
     * Remaining allowance; negative once a call has overshot.
     */
    public function remaining(): float
    {
        return $this->limit - $this->currentSpent();
    }

    public function limit(): float
    {
        return $this->limit;
    }

    /**
     * Record an amount that did not come through {@see afterCall} — e.g. a
     * batch job billed out of band, or a manual correction.
     */
    public function addSpend(float $usd): void
    {
        if ($usd <= 0.0) {
            return;
        }

        $window = $this->currentWindow();
        $state = $this->load($window);
        $state['spent'] += $usd;
        $state['window'] = $window;
        $this->state = $state;
        $this->persist($state);
    }

    /**
     * Zero the current period.
     */
    public function reset(): void
    {
        $window = $this->currentWindow();
        $this->state = ['spent' => 0.0, 'window' => $window];

        if ($this->store !== null) {
            try {
                $this->store->set($this->keyPrefix.$window, $this->state, $this->ttlSeconds());
            } catch (\Throwable $e) {
                // best effort
            }
        }
    }

    private function currentSpent(): float
    {
        $window = $this->currentWindow();
        $state = $this->load($window);

        return $state['spent'];
    }

    /**
     * @return array{spent: float, window: string}
     */
    private function load(string $window): array
    {
        if ($this->store !== null) {
            $stored = $this->safeGet($this->keyPrefix.$window);
            if (is_array($stored) && isset($stored['spent']) && is_numeric($stored['spent'])) {
                return ['spent' => (float) $stored['spent'], 'window' => $window];
            }

            return ['spent' => 0.0, 'window' => $window];
        }

        if ($this->state === null || $this->state['window'] !== $window) {
            return ['spent' => 0.0, 'window' => $window];
        }

        return $this->state;
    }

    /**
     * @param array{spent: float, window: string} $state
     */
    private function persist(array $state): void
    {
        if ($this->store === null) {
            return;
        }

        try {
            $this->store->set($this->keyPrefix.$state['window'], $state, $this->ttlSeconds());
        } catch (\Throwable $e) {
            // A broken store must not block traffic: the counter degrades to
            // per-process, which still protects a single worker.
        }
    }

    /**
     * Identifier of the current accounting window. UTC on purpose — billing
     * periods are not local-time concepts, and a fixed boundary keeps the
     * rollover identical on every host.
     */
    private function currentWindow(): string
    {
        if ($this->period === 'total') {
            return 'total';
        }

        $now = (int) call_user_func($this->clock);

        return $this->period === 'day'
            ? gmdate('Y-m-d', $now)
            : gmdate('Y-m', $now);
    }

    private function ttlSeconds(): int
    {
        if ($this->period === 'day') {
            return 3 * 86400;   // keep yesterday readable for debugging
        }
        if ($this->period === 'month') {
            return 70 * 86400;
        }

        return 10 * 365 * 86400;
    }

    /**
     * @return mixed|null
     */
    private function safeGet(string $key)
    {
        try {
            return $this->store->get($key);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
