<?php

declare(strict_types=1);

namespace Relay\Async;

use LogicException;
use Throwable;

/**
 * Default promise implementation.
 *
 * A promise is driven by an optional "tick" callable. {@see wait()} spins on
 * that callable until the promise settles, which is how a curl_multi backed
 * transport makes progress without an event loop. Promises created by then()
 * inherit the tick of their parent, so waiting on a child also drives the
 * underlying transfer.
 *
 * resolve() / reject() are marked @internal: they exist so transports can
 * settle a promise, not as user-facing API. Calling them twice is a no-op,
 * which keeps "first settlement wins" semantics intact.
 */
final class Promise implements PromiseInterface
{
    public const PENDING = 'pending';
    public const FULFILLED = 'fulfilled';
    public const REJECTED = 'rejected';

    /** @var string */
    private string $state = self::PENDING;

    /** @var mixed */
    private $value;

    /** @var Throwable|null */
    private $reason;

    /** @var list<array{0: callable|null, 1: callable|null, 2: Promise}> */
    private array $handlers = [];

    /** @var callable|null advances the underlying transport by one step */
    private $tick;

    /**
     * An already-fulfilled promise.
     *
     * @param  mixed  $value
     */
    public static function value($value): PromiseInterface
    {
        $promise = new self();
        $promise->resolve($value);

        return $promise;
    }

    /**
     * An already-rejected promise.
     */
    public static function error(Throwable $reason): PromiseInterface
    {
        $promise = new self();
        $promise->reject($reason);

        return $promise;
    }

    /**
     * Normalise a foreign thenable (e.g. a Guzzle promise) into this type.
     *
     * Providers and tool handlers written against v1 may still return a Guzzle
     * promise. Adapting here keeps them working without a rewrite, and keeps
     * the rest of the chain typed.
     *
     * @param  mixed  $candidate
     */
    public static function adapt($candidate): PromiseInterface
    {
        if ($candidate instanceof PromiseInterface) {
            return $candidate;
        }

        if (is_object($candidate) && method_exists($candidate, 'then') && method_exists($candidate, 'wait')) {
            $promise = new self();

            try {
                $candidate->then(
                    static function ($value) use ($promise): void {
                        $promise->resolve($value);
                    },
                    static function ($reason) use ($promise): void {
                        $promise->reject(
                            $reason instanceof Throwable ? $reason : new LogicException((string) $reason)
                        );
                    }
                );

                // Guzzle's then() only *queues* the handler; an already
                // fulfilled promise settles nothing until the queue runs.
                self::runForeignQueue();
            } catch (Throwable $e) {
                $promise->reject($e);
            }

            $promise->setTick(static function () use ($candidate): void {
                self::runForeignQueue();

                try {
                    $candidate->wait();
                } catch (Throwable $e) {
                    // Delivered through the onRejected handler above.
                }

                // wait() may resolve the foreign promise, which queues the
                // handler for a second drain.
                self::runForeignQueue();
            });

            return $promise;
        }

        return self::value($candidate);
    }

    /**
     * Drain Guzzle's global task queue when Guzzle is present.
     *
     * Foreign thenables are adapted, but their callbacks live in that queue;
     * without a drain an already settled Guzzle promise never notifies us.
     */
    private static function runForeignQueue(): void
    {
        if (class_exists(\GuzzleHttp\Promise\Utils::class)) {
            \GuzzleHttp\Promise\Utils::queue()->run();
        }
    }

    /**
     * Wait for every promise without failing fast.
     *
     * Fulfils with, per key, either ['state' => 'fulfilled', 'value' => …] or
     * ['state' => 'rejected', 'reason' => Throwable]. Keys keep the input
     * order, which is what AgentRunner relies on to align tool outputs.
     *
     * @param  array<array-key, PromiseInterface|mixed>  $promises
     */
    public static function allSettled(array $promises): PromiseInterface
    {
        $result = new self();
        $remaining = count($promises);

        if ($remaining === 0) {
            $result->resolve([]);

            return $result;
        }

        $states = [];

        foreach ($promises as $key => $promise) {
            if (! $promise instanceof PromiseInterface) {
                $states[$key] = ['state' => self::FULFILLED, 'value' => $promise];

                if (--$remaining === 0) {
                    ksort($states);
                    $result->resolve($states);
                }

                continue;
            }

            $promise->then(
                static function ($value) use (&$states, &$remaining, $key, $result): void {
                    $states[$key] = ['state' => Promise::FULFILLED, 'value' => $value];
                    if (--$remaining === 0) {
                        ksort($states);
                        $result->resolve($states);
                    }
                },
                static function (Throwable $reason) use (&$states, &$remaining, $key, $result): void {
                    $states[$key] = ['state' => Promise::REJECTED, 'reason' => $reason];
                    if (--$remaining === 0) {
                        ksort($states);
                        $result->resolve($states);
                    }
                }
            );
        }

        $result->setTick(self::driveAll($promises));

        return $result;
    }

    /**
     * Settle when every promise settles. Fulfils with the same keys, rejects
     * with the first failure (fail-fast, matching the old Utils::all()).
     *
     * Non-promise values are treated as already fulfilled.
     *
     * @param  array<array-key, PromiseInterface|mixed>  $promises
     */
    public static function all(array $promises): PromiseInterface
    {
        $result = new self();
        $remaining = count($promises);

        if ($remaining === 0) {
            $result->resolve([]);

            return $result;
        }

        $values = [];

        foreach ($promises as $key => $promise) {
            if (! $promise instanceof self) {
                $values[$key] = $promise;
                if (--$remaining === 0) {
                    ksort($values);
                    $result->resolve($values);
                }
                continue;
            }

            $promise->then(
                static function ($value) use (&$values, &$remaining, $key, $result): void {
                    $values[$key] = $value;
                    if (--$remaining === 0) {
                        ksort($values);
                        $result->resolve($values);
                    }
                },
                static function (Throwable $reason) use ($result): void {
                    $result->reject($reason);
                }
            );
        }

        $result->setTick(self::driveAll($promises));

        return $result;
    }

    public function then(?callable $onFulfilled = null, ?callable $onRejected = null): PromiseInterface
    {
        $child = new self();
        $child->tick = $this->tick;

        if ($this->state === self::PENDING) {
            $this->handlers[] = [$onFulfilled, $onRejected, $child];

            return $child;
        }

        $this->settleChild($child, $onFulfilled, $onRejected);

        return $child;
    }

    public function wait()
    {
        while ($this->state === self::PENDING) {
            if ($this->tick === null) {
                throw new LogicException(
                    'Promise is still pending but no tick driver was installed; it can never settle.'
                );
            }

            ($this->tick)();
        }

        if ($this->state === self::REJECTED) {
            throw $this->reason;
        }

        return $this->value;
    }

    public function getState(): string
    {
        return $this->state;
    }

    public function isPending(): bool
    {
        return $this->state === self::PENDING;
    }

    public function isFulfilled(): bool
    {
        return $this->state === self::FULFILLED;
    }

    public function isRejected(): bool
    {
        return $this->state === self::REJECTED;
    }

    /**
     * Install the driver used by wait(). Transports call this once.
     *
     * @internal
     */
    public function setTick(callable $tick): void
    {
        $this->tick = $tick;
    }

    /**
     * @internal
     *
     * @param  mixed  $value
     */
    public function resolve($value): void
    {
        if ($this->state !== self::PENDING) {
            return;
        }

        if ($value instanceof PromiseInterface) {
            $value->then(
                function ($inner): void {
                    $this->resolve($inner);
                },
                function (Throwable $reason): void {
                    $this->reject($reason);
                }
            );

            return;
        }

        $this->state = self::FULFILLED;
        $this->value = $value;
        $this->flush();
    }

    /**
     * @internal
     */
    public function reject(Throwable $reason): void
    {
        if ($this->state !== self::PENDING) {
            return;
        }

        $this->state = self::REJECTED;
        $this->reason = $reason;
        $this->flush();
    }

    /**
     * Build a tick that advances every still-pending member once per call.
     *
     * Driving only one member deadlocks as soon as that member settles while
     * the others are still pending — which is exactly what happens with two
     * independent wait-fn promises, or with curl handles where the first
     * transfer finishes before the rest.
     *
     * @param  array<array-key, mixed>  $promises
     */
    private static function driveAll(array $promises): callable
    {
        return static function () use ($promises): void {
            foreach ($promises as $promise) {
                if ($promise instanceof self && $promise->state === self::PENDING && $promise->tick !== null) {
                    ($promise->tick)();
                }
            }
        };
    }

    private function flush(): void
    {
        $handlers = $this->handlers;
        $this->handlers = [];

        foreach ($handlers as $handler) {
            $this->settleChild($handler[2], $handler[0], $handler[1]);
        }
    }

    private function settleChild(Promise $child, ?callable $onFulfilled, ?callable $onRejected): void
    {
        try {
            if ($this->state === self::FULFILLED) {
                if ($onFulfilled === null) {
                    $child->resolve($this->value);
                } else {
                    $child->resolve($onFulfilled($this->value));
                }

                return;
            }

            if ($onRejected === null) {
                $child->reject($this->reason);
            } else {
                $child->resolve($onRejected($this->reason));
            }
        } catch (Throwable $e) {
            $child->reject($e);
        }
    }
}
