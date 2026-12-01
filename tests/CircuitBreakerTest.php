<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\CircuitBreaker;

final class CircuitBreakerTest extends TestCase
{
    public function testAllowsWhenClosed(): void
    {
        $breaker = new CircuitBreaker(2, 5000);

        self::assertTrue($breaker->allows());
        self::assertFalse($breaker->isOpen());
    }

    public function testOpensAfterThresholdAndReportsTransition(): void
    {
        $breaker = new CircuitBreaker(2, 5000);

        self::assertFalse($breaker->recordFailure(), 'first failure must not trip');
        self::assertFalse($breaker->isOpen());

        self::assertTrue($breaker->recordFailure(), 'threshold reached: breaker trips open');
        self::assertTrue($breaker->isOpen());
    }

    public function testSuccessResetsFailureCount(): void
    {
        $breaker = new CircuitBreaker(2, 5000);

        $breaker->recordFailure();
        $breaker->recordSuccess();
        $tripped = $breaker->recordFailure();

        self::assertFalse($tripped, 'count was reset, one failure is not enough');
        self::assertFalse($breaker->isOpen());
    }

    public function testRejectsWhileCooldownIsRunning(): void
    {
        $breaker = new CircuitBreaker(1, 80);
        $breaker->recordFailure();

        self::assertTrue($breaker->isOpen());
        self::assertFalse($breaker->allows());
    }

    public function testAllowsOneProbeAfterCooldown(): void
    {
        $breaker = new CircuitBreaker(1, 20);
        $breaker->recordFailure();
        usleep(30000);

        self::assertTrue($breaker->allows(), 'cooldown elapsed: one probe passes');
        self::assertTrue($breaker->isProbing());

        self::assertFalse($breaker->allows(), 'concurrent calls during the probe are rejected');
    }

    public function testSuccessfulProbeClosesBreaker(): void
    {
        $breaker = new CircuitBreaker(1, 20);
        $breaker->recordFailure();
        usleep(30000);

        self::assertTrue($breaker->allows());
        $breaker->recordSuccess();

        self::assertFalse($breaker->isOpen());
        self::assertFalse($breaker->isProbing());
        self::assertTrue($breaker->allows());
    }

    public function testFailedProbeReopensBreaker(): void
    {
        $breaker = new CircuitBreaker(1, 20);
        $breaker->recordFailure();
        usleep(30000);

        self::assertTrue($breaker->allows());
        self::assertFalse($breaker->isOpen());

        $breaker->recordFailure();

        self::assertTrue($breaker->isOpen(), 'failed probe re-opens the breaker');
        self::assertFalse($breaker->isProbing());
        self::assertFalse($breaker->allows(), 'fresh cooldown starts');
    }
}
