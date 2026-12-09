<?php

declare(strict_types=1);

namespace Relay\Async;

/**
 * Minimal promise contract for the asynchronous provider and tool paths.
 *
 * This exists so Relay's public contracts (AsyncProvider, AsyncToolExecutor)
 * no longer leak a third-party promise type. It is deliberately small: the
 * only things Relay needs are "chain a callback", "block until settled" and
 * "tell me the state".
 *
 * Implementations must be able to make progress while {@see wait()} spins.
 * Transports install a tick driver (see Promise::setTick()) so a pending
 * promise backed by curl_multi advances on every iteration.
 */
interface PromiseInterface
{
    /**
     * Register callbacks and return a new promise for the chained result.
     *
     * A handler returning a promise is assimilated: the child settles with
     * whatever that promise settles with. A handler throwing rejects the child.
     */
    public function then(?callable $onFulfilled = null, ?callable $onRejected = null): PromiseInterface;

    /**
     * Block until settled, then return the value or throw the rejection reason.
     *
     * @return mixed
     */
    public function wait();

    /** @return string one of "pending", "fulfilled", "rejected" */
    public function getState(): string;

    public function isPending(): bool;

    public function isFulfilled(): bool;

    public function isRejected(): bool;
}
