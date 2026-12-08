<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Relay\Contracts\TraceSink;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Observability\CostEstimator;
use Relay\Observability\JsonlTraceSink;
use Relay\Observability\PsrLoggerTraceSink;
use Relay\Observability\UsageMeter;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;

final class ObservabilityTest extends TestCase
{
    private function okResponse(array $usage = [3, 5, 8]): Response
    {
        return new Response(200, [], json_encode([
            'id' => 'r-1',
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['content' => 'final'], 'finish_reason' => 'stop']],
            'usage' => [
                'prompt_tokens' => $usage[0],
                'completion_tokens' => $usage[1],
                'total_tokens' => $usage[2],
            ],
        ], JSON_THROW_ON_ERROR));
    }

    private function relayWithOk(MockHandler $mock): Relay
    {
        $relay = new Relay(1, 0);
        $relay->addProvider(new OpenAICompatibleProvider(
            'p', 'sk-test', 'https://example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        ));

        return $relay;
    }

    // ---- onTrace hook -----------------------------------------------------

    public function testOnTraceHookFiresWithExplicitTrace(): void
    {
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse()]));
        $seen = [];
        $relay->onTrace(static function (CallTrace $t) use (&$seen): void {
            $seen[] = $t;
        });

        $trace = new CallTrace();
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]), $trace);

        self::assertCount(1, $seen);
        self::assertSame($trace, $seen[0]);
        self::assertSame('ok', $seen[0]->status);
    }

    public function testOnTraceAutoProvisionsTraceWhenSinksRegistered(): void
    {
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse()]));
        $seen = [];
        $relay->onTrace(static function (CallTrace $t) use (&$seen): void {
            $seen[] = $t;
        });

        // No trace passed — the hook should still receive an auto-created one.
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        self::assertCount(1, $seen);
        self::assertSame('ok', $seen[0]->status);
        self::assertSame('gpt-4o-mini', $seen[0]->model);
    }

    public function testThrowingSinkDoesNotBreakCall(): void
    {
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse()]));
        $relay->onTrace(static function (CallTrace $t): void {
            throw new \RuntimeException('sink boom');
        });

        $response = $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));
        self::assertSame('final', $response->content);
    }

    // ---- JsonlTraceSink ---------------------------------------------------

    public function testJsonlSinkWritesOneLinePerCall(): void
    {
        $dir = sys_get_temp_dir().'/relay_trace_test_'.uniqid('', true);
        $sink = new JsonlTraceSink($dir, 'relay');
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse(), $this->okResponse()]));
        $relay->onTrace($sink);

        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('a')]));
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('b')]));

        $files = glob($dir.'/relay-*.jsonl');
        self::assertCount(1, $files);
        $lines = array_values(array_filter(explode("\n", (string) file_get_contents($files[0]))));
        self::assertCount(2, $lines);
        $decoded = json_decode($lines[0], true);
        self::assertSame('ok', $decoded['status']);
        self::assertSame('chat', $decoded['operation']);

        @unlink($files[0]);
        @rmdir($dir);
    }

    public function testPsrLoggerSinkEmitsStructuredRecord(): void
    {
        $logger = new class extends AbstractLogger {
            public array $records = [];
            public function log($level, $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message, 'context' => $context];
            }
        };
        $sink = new PsrLoggerTraceSink($logger, 'info');
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse()]));
        $relay->onTrace($sink);
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        self::assertCount(1, $logger->records);
        self::assertSame('relay.trace', $logger->records[0]['message']);
        self::assertSame('ok', $logger->records[0]['context']['status']);
    }

    // ---- config wiring ----------------------------------------------------

    public function testTraceSinksConfigWiresJsonl(): void
    {
        $dir = sys_get_temp_dir().'/relay_cfg_test_'.uniqid('', true);
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'p', 'api_key' => 'sk-test', 'base_uri' => 'https://example.com/v1',
                 'client' => new Client(['handler' => HandlerStack::create(new MockHandler([$this->okResponse()]))])],
            ],
            'trace_sinks' => [
                ['type' => 'jsonl', 'directory' => $dir],
            ],
        ]);
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        $files = glob($dir.'/relay-*.jsonl');
        self::assertCount(1, $files);
        @unlink($files[0]);
        @rmdir($dir);
    }

    public function testUnknownSinkTypeThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('unknown trace sink type');

        RelayFactory::fromArray([
            'providers' => [
                ['name' => 'p', 'api_key' => 'sk-test', 'base_uri' => 'https://example.com/v1'],
            ],
            'trace_sinks' => [['type' => 'nope']],
        ]);
    }

    // ---- CostEstimator ----------------------------------------------------

    public function testOpenAiCostSubtractsCachedTokens(): void
    {
        $est = new CostEstimator();
        // OpenAI: prompt (1000) INCLUDES 500 cached → 500 billed at input, 500 at cached rate.
        $usage = new Usage(1000, 200, 1200, 500);
        $r = $est->estimate('gpt-4o-mini', $usage, 'openai');

        self::assertSame('openai', $r['protocol']);
        self::assertSame(500, $r['input_tokens']);
        self::assertSame(500, $r['cached_tokens']);
        // input: 500/1e6*0.15 = 0.000075; cached: 500/1e6*0.015=0.0000075; output: 200/1e6*0.6=0.00012
        self::assertEqualsWithDelta(0.000075, $r['input_cost'], 1e-9);
        self::assertEqualsWithDelta(0.0000075, $r['cache_cost'], 1e-9);
        self::assertEqualsWithDelta(0.00012, $r['output_cost'], 1e-9);
        self::assertEqualsWithDelta($r['input_cost'] + $r['output_cost'] + $r['cache_cost'], $r['total'], 1e-12);
        self::assertGreaterThan(0.0, $r['cache_savings']);
    }

    public function testAnthropicCostAddsCacheWriteTokens(): void
    {
        $est = new CostEstimator();
        // Anthropic: prompt EXCLUDES cache tokens.
        $usage = new Usage(100, 50, 150, 200, 40);
        $r = $est->estimate('claude-3-5-sonnet', $usage, 'claude');

        self::assertSame('anthropic', $r['protocol']);
        self::assertSame(100, $r['input_tokens']);
        self::assertSame(40, $r['cache_write_tokens']);
        // input 100/1e6*3=0.0003; cached 200/1e6*0.3=0.00006; write 40/1e6*3.75=0.00015
        self::assertEqualsWithDelta(0.0003, $r['input_cost'], 1e-9);
        self::assertEqualsWithDelta(0.00006 + 0.00015, $r['cache_cost'], 1e-9);
    }

    public function testCustomPriceTableOverridesDefaults(): void
    {
        $est = new CostEstimator([
            'm' => ['input' => 1.0, 'output' => 2.0, 'protocol' => 'openai'],
        ]);
        $r = $est->estimate('m', new Usage(1_000_000, 1_000_000, 2_000_000));
        self::assertEqualsWithDelta(3.0, $r['total'], 1e-9);
        self::assertSame('m', $r['matched']);
    }

    public function testUnpricedModelReturnsZeroWithoutError(): void
    {
        $est = new CostEstimator([]);
        $r = $est->estimate('totally-unknown', new Usage(10, 10, 20));
        self::assertNull($r['matched']);
        self::assertSame(0.0, $r['total']);
    }

    public function testReasoningTokensAreReportedButNotDoubleBilled(): void
    {
        $est = new CostEstimator();
        $usage = new Usage(100, 200, 300, 0, 0, 50);
        $r = $est->estimate('gpt-4o-mini', $usage);
        self::assertSame(50, $r['reasoning_tokens']);
        // output billed from completionTokens only; reasoning is already inside it.
        self::assertEqualsWithDelta(200 / 1e6 * 0.6, $r['output_cost'], 1e-9);
    }

    // ---- UsageMeter -------------------------------------------------------

    public function testUsageMeterAggregatesPerProviderModel(): void
    {
        $store = new ArrayCache();
        $meter = new UsageMeter($store, 'relay:metrics:test');

        $t1 = new CallTrace();
        $t1->start('chat', ['p']);
        $t1->finishOk('p', 'stop', new Usage(3, 5, 8), 'm');
        $meter->write($t1);

        $t2 = new CallTrace();
        $t2->start('chat', ['p']);
        $t2->finishError(new \RuntimeException('boom'));
        $meter->write($t2);

        $snap = $meter->snapshot();
        self::assertArrayHasKey('p|m', $snap);
        self::assertSame(1, $snap['p|m']['calls']);
        self::assertSame(8, $snap['p|m']['total_tokens']);
        // A failed trace has no providerUsed/model, so it groups under unknown.
        self::assertArrayHasKey('unknown|unknown', $snap);
        self::assertSame(1, $snap['unknown|unknown']['failures']);
    }

    public function testUsageMeterIsATraceSinkUsableViaOnTrace(): void
    {
        self::assertInstanceOf(TraceSink::class, new UsageMeter());
        $meter = new UsageMeter(new ArrayCache(), 'relay:metrics:hook');
        $relay = $this->relayWithOk(new MockHandler([$this->okResponse()]));
        $relay->onTrace($meter);
        $relay->chat(['p'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));

        $snap = $meter->snapshot();
        self::assertArrayHasKey('p|gpt-4o-mini', $snap);
        self::assertSame(1, $snap['p|gpt-4o-mini']['calls']);
        self::assertSame(8, $snap['p|gpt-4o-mini']['total_tokens']);
    }

    public function testUsageMeterIgnoresRunningTraces(): void
    {
        $meter = new UsageMeter(new ArrayCache(), 'relay:metrics:running');
        $t = new CallTrace();
        $t->start('chat', ['p']); // status stays "running"
        $meter->write($t);
        self::assertSame([], $meter->snapshot());
    }

    public function testUsageMeterResetClearsSnapshot(): void
    {
        $meter = new UsageMeter(new ArrayCache(), 'relay:metrics:reset');
        $t = new CallTrace();
        $t->start('chat', ['p']);
        $t->finishOk('p', 'stop', new Usage(1, 1, 2), 'm');
        $meter->write($t);
        self::assertNotSame([], $meter->snapshot());
        $meter->reset();
        self::assertSame([], $meter->snapshot());
    }
}
