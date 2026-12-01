<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Integrations\ThinkPHP\ThinkLogAdapter;

final class ThinkLogAdapterTest extends TestCase
{
    public function testItForwardsInfoToRecord(): void
    {
        $spy = $this->spy();
        $adapter = new ThinkLogAdapter($spy);

        $adapter->info('relay.chat.ok', [
            'provider' => 'deepseek',
            'duration_ms' => 120,
        ]);

        self::assertCount(1, $spy->calls);
        self::assertSame('relay.chat.ok', $spy->calls[0][0]);
        self::assertSame('info', $spy->calls[0][1]);
        self::assertSame(['provider' => 'deepseek', 'duration_ms' => 120], $spy->calls[0][2]);
    }

    public function testItForwardsWarningAndArbitraryLevels(): void
    {
        $spy = $this->spy();
        $adapter = new ThinkLogAdapter($spy);

        $adapter->warning('relay.chat.retry', ['attempt' => 2]);
        $adapter->log('custom-level', 'something odd');

        self::assertCount(2, $spy->calls);
        self::assertSame('warning', $spy->calls[0][1]);
        self::assertSame('custom-level', $spy->calls[1][1]);
        self::assertSame('something odd', $spy->calls[1][0]);
    }

    public function testItInterpolatesPsr3Placeholders(): void
    {
        $spy = $this->spy();
        $adapter = new ThinkLogAdapter($spy);

        $adapter->info('provider {name} failed after {attempt} attempts', [
            'name' => 'deepseek',
            'attempt' => 3,
        ]);

        self::assertSame(
            'provider deepseek failed after 3 attempts',
            $spy->calls[0][0]
        );
    }

    public function testItNeverThrowsWhenRecordFails(): void
    {
        $adapter = new ThinkLogAdapter(new class {
            public function record($msg, $type = 'info', array $context = []): void
            {
                throw new \RuntimeException('log storage down');
            }
        });

        $adapter->info('relay.chat.ok');

        // If we reach this line, the exception was swallowed — logging must not break chat calls.
        self::assertTrue(true);
    }

    /**
     * Duck-typed stand-in for think\LogManager (record() API shared by TP6 and TP8).
     */
    private function spy(): object
    {
        return new class {
            /** @var list<array{0:string,1:string,2:array}> */
            public $calls = [];

            public function record($msg, $type = 'info', array $context = []): void
            {
                $this->calls[] = [(string) $msg, (string) $type, $context];
            }
        };
    }
}
