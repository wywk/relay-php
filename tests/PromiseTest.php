<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Promise\Promise as GuzzlePromise;
use GuzzleHttp\Promise\Utils as GuzzleUtils;
use LogicException;
use PHPUnit\Framework\TestCase;
use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use RuntimeException;
use Throwable;

/**
 * Relay's own promise, used instead of Guzzle's so the package has no runtime
 * dependency on guzzlehttp/promises.
 *
 * The interesting cases are the tick-driven ones: without an event loop a
 * pending promise can only settle because wait() keeps calling the transport's
 * tick, and a promise created by then() must inherit that tick or waiting on a
 * child would spin forever.
 */
final class PromiseTest extends TestCase
{
    public function testThenChainTransformsValue(): void
    {
        $promise = Promise::value(1)
            ->then(static function ($value) {
                return $value + 1;
            })
            ->then(static function ($value) {
                return $value * 10;
            });

        self::assertSame(20, $promise->wait());
    }

    public function testRejectionIsRecoverable(): void
    {
        $promise = Promise::error(new RuntimeException('boom'))->then(null, static function (Throwable $e) {
            return 'recovered:'.$e->getMessage();
        });

        self::assertSame('recovered:boom', $promise->wait());
    }

    public function testUnhandledRejectionThrowsOnWait(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('raw');

        Promise::error(new RuntimeException('raw'))->wait();
    }

    public function testHandlerReturningPromiseIsAssimilated(): void
    {
        $promise = Promise::value(2)->then(static function ($value) {
            return Promise::value($value * 3);
        });

        self::assertSame(6, $promise->wait());
    }

    public function testHandlerThrowingRejectsTheChild(): void
    {
        $promise = Promise::value(1)->then(static function () {
            throw new LogicException('handler blew up');
        });

        self::assertTrue($promise->isRejected());
        $this->expectException(LogicException::class);
        $promise->wait();
    }

    public function testAllKeepsKeysAndOrder(): void
    {
        $all = Promise::all([
            'b' => Promise::value('B'),
            'a' => Promise::value('A'),
            'c' => 'plain',
        ]);

        self::assertSame(['a' => 'A', 'b' => 'B', 'c' => 'plain'], $all->wait());
    }

    public function testAllFailsFast(): void
    {
        $all = Promise::all([
            'a' => Promise::value('A'),
            'b' => Promise::error(new LogicException('nope')),
        ]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('nope');
        $all->wait();
    }

    public function testAllWithEmptyInputResolvesImmediately(): void
    {
        self::assertSame([], Promise::all([])->wait());
        self::assertSame([], Promise::allSettled([])->wait());
    }

    public function testAllSettledReportsPerKeyState(): void
    {
        $settled = Promise::allSettled([
            'ok' => Promise::value('fine'),
            'bad' => Promise::error(new RuntimeException('nope')),
        ])->wait();

        self::assertSame(['state' => 'fulfilled', 'value' => 'fine'], $settled['ok']);
        self::assertSame('rejected', $settled['bad']['state']);
        self::assertSame('nope', $settled['bad']['reason']->getMessage());
    }

    public function testAllSettledSettlesAlreadyFulfilledMembers(): void
    {
        // Two independent already-settled promises: a naive implementation that
        // only drives the first member would spin forever here.
        $settled = Promise::allSettled([
            Promise::value('one'),
            Promise::value('two'),
        ])->wait();

        self::assertCount(2, $settled);
        self::assertSame('one', $settled[0]['value']);
        self::assertSame('two', $settled[1]['value']);
    }

    public function testTickDriverSettlesPendingPromise(): void
    {
        $deferred = new Promise();
        $steps = 0;

        $deferred->setTick(static function () use (&$steps, $deferred): void {
            $steps++;
            if ($steps >= 3) {
                $deferred->resolve('done');
            }
        });

        self::assertSame('done', $deferred->wait());
        self::assertSame(3, $steps);
    }

    public function testChildInheritsParentTick(): void
    {
        $parent = new Promise();
        $calls = 0;

        $parent->setTick(static function () use (&$calls, $parent): void {
            if (++$calls >= 2) {
                $parent->resolve('parent-ok');
            }
        });

        $child = $parent->then(static function ($value) {
            return $value.'!';
        });

        self::assertSame('parent-ok!', $child->wait());
    }

    public function testWaitOnUndrivenPromiseThrowsInsteadOfHanging(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('no tick driver');

        (new Promise())->wait();
    }

    public function testFirstSettlementWins(): void
    {
        $promise = new Promise();
        $promise->resolve(1);
        $promise->resolve(2);
        $promise->reject(new RuntimeException('ignored'));

        self::assertSame(1, $promise->wait());
    }

    public function testStateAccessors(): void
    {
        $promise = new Promise();
        self::assertTrue($promise->isPending());
        self::assertSame(Promise::PENDING, $promise->getState());

        $promise->resolve(null);
        self::assertTrue($promise->isFulfilled());
        self::assertFalse($promise->isPending());
        self::assertInstanceOf(PromiseInterface::class, $promise);
    }

    public function testAllSettledLetsOneRejectionThrough(): void
    {
        $settled = Promise::allSettled([
            'a' => Promise::error(new RuntimeException('a failed')),
            'b' => Promise::value('b ok'),
        ])->wait();

        self::assertSame('rejected', $settled['a']['state']);
        self::assertSame('b ok', $settled['b']['value']);
    }

    // ---- interop with foreign thenables ------------------------------------

    public function testAdaptReturnsRelayPromisesUntouched(): void
    {
        $promise = Promise::value('x');

        self::assertSame($promise, Promise::adapt($promise));
    }

    public function testAdaptWrapsPlainValues(): void
    {
        self::assertSame('plain', Promise::adapt('plain')->wait());
    }

    public function testAdaptDrivesAnAlreadyFulfilledGuzzlePromise(): void
    {
        // Guzzle's then() only queues the handler; without an explicit queue
        // drain an already fulfilled promise would never notify the adapter.
        $guzzle = new GuzzlePromise();
        GuzzleUtils::queue()->run();
        $guzzle->resolve('from guzzle');
        GuzzleUtils::queue()->run();

        $adapted = Promise::adapt($guzzle);

        self::assertInstanceOf(PromiseInterface::class, $adapted);
        self::assertSame('from guzzle', $adapted->wait());
    }

    public function testAdaptPropagatesGuzzleRejection(): void
    {
        $guzzle = new GuzzlePromise();
        GuzzleUtils::queue()->run();
        $guzzle->reject(new RuntimeException('guzzle said no'));
        GuzzleUtils::queue()->run();

        $adapted = Promise::adapt($guzzle);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('guzzle said no');
        $adapted->wait();
    }
}
