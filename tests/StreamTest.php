<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class StreamTest extends TestCase
{
    public function testItParsesSseChunksRoleContentFinishAndUsage(): void
    {
        $mock = new MockHandler([
            $this->sseResponse($this->sampleSse()),
        ]);

        $relay = (new Relay())->addProvider($this->provider('deepseek', $mock));

        $deltas = iterator_to_array($relay->stream(['deepseek'], $this->request()), false);

        $content = implode('', array_map(
            static fn ($d) => $d->content ?? '', $deltas,
        ));
        self::assertSame('你好', $content);

        $roles = array_values(array_filter(array_map(static fn ($d) => $d->role, $deltas)));
        self::assertSame(['assistant'], $roles);

        $finishReasons = array_values(array_filter(array_map(static fn ($d) => $d->finishReason, $deltas)));
        self::assertSame(['stop'], $finishReasons);

        $usages = array_values(array_filter(array_map(static fn ($d) => $d->usage, $deltas)));
        self::assertCount(1, $usages);
        self::assertSame(5, $usages[0]->totalTokens);
        self::assertSame('deepseek', $deltas[0]->provider);
    }

    public function testItRequestsSseWithUsageIncluded(): void
    {
        $requests = [];
        $mock = new MockHandler([
            $this->sseResponse($this->sampleSse()),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $provider = new OpenAICompatibleProvider(
            'deepseek',
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => $stack]),
        );
        $relay = (new Relay())->addProvider($provider);

        foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
            // drain
        }

        /** @var Request $sent */
        $sent = $requests[0]['request'];
        $payload = json_decode((string) $sent->getBody(), true, 512, JSON_THROW_ON_ERROR);

        self::assertTrue($payload['stream']);
        self::assertTrue($payload['stream_options']['include_usage']);
    }

    public function testItRetriesBeforeFirstChunk(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'server error'),
            $this->sseResponse($this->sampleSse()),
        ]);

        $relay = (new Relay(1, 0))
            ->addProvider($this->provider('deepseek', $mock));

        $deltas = iterator_to_array($relay->stream(['deepseek'], $this->request()), false);

        self::assertNotSame([], $deltas);
        self::assertCount(0, $mock);
    }

    public function testItFallsBackBeforeFirstChunk(): void
    {
        $primary = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);
        $backup = new MockHandler([
            $this->sseResponse($this->sampleSse()),
        ]);

        $relay = (new Relay(2, 0))
            ->addProvider($this->provider('primary', $primary))
            ->addProvider($this->provider('backup', $backup));

        $content = '';
        foreach ($relay->stream(['primary', 'backup'], $this->request()) as $delta) {
            $content .= $delta->content ?? '';
        }

        self::assertSame('你好', $content);
        self::assertCount(0, $backup);
    }

    public function testItDoesNotRetryOnceStreamingHasStarted(): void
    {
        // First response streams a valid chunk, then an invalid JSON line.
        // Second response would be a valid retry target — but must NOT be used.
        $broken = $this->sseResponse(
            "data: {\"id\":\"1\",\"model\":\"m\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"ok\"}}]}\n\n"
            ."data: NOT-JSON\n\n",
        );
        $mock = new MockHandler([
            $broken,
            $this->sseResponse($this->sampleSse()),
        ]);

        $relay = (new Relay(2, 0))
            ->addProvider($this->provider('deepseek', $mock));

        $chunks = [];
        try {
            foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
                $chunks[] = $delta;
            }
            self::fail('Expected an exception once the stream breaks mid-way.');
        } catch (RelayException $e) {
            // mid-stream failures surface to the caller — never replayed
        }

        self::assertNotSame([], $chunks);
        self::assertSame(1, count($mock), 'A queued response exists: retry must NOT have consumed it.');
    }

    public function testItThrowsWhenAllProvidersFailBeforeFirstChunk(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
        ]);

        $relay = (new Relay(1, 0))
            ->addProvider($this->provider('deepseek', $mock));

        $this->expectException(RelayException::class);

        foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
            // drain
        }
    }

    public function testStreamFeedsCircuitBreakerBeforeFirstChunk(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            $this->sseResponse($this->sampleSse()),
        ]);

        // threshold 1 + long cooldown: the first failure trips the breaker, so
        // the second stream() must be skipped without touching the queued SSE.
        $relay = (new Relay(0, 0, null, 1, 60000))
            ->addProvider($this->provider('deepseek', $mock));

        try {
            foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
                // drain
            }
            self::fail('First stream must fail.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed before streaming started.', $e->getMessage());
        }

        try {
            foreach ($relay->stream(['deepseek'], $this->request()) as $delta) {
                // drain
            }
            self::fail('Second stream must be skipped by the open breaker.');
        } catch (RelayException $e) {
            self::assertSame('All providers in the chain are currently circuit-broken.', $e->getMessage());
        }

        self::assertSame(1, count($mock), 'The queued SSE response proves no request was made.');
    }

    private function sampleSse(): string
    {
        return
            "data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"role\":\"assistant\"}}]}\n\n"
            ."data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"你\"}}]}\n\n"
            ."data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"好\"},\"finish_reason\":\"stop\"}]}\n\n"
            ."data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[],\"usage\":{\"prompt_tokens\":3,\"completion_tokens\":2,\"total_tokens\":5}}\n\n"
            ."data: [DONE]\n\n";
    }

    private function sseResponse(string $body): Response
    {
        return new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($body));
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('hi')]);
    }

    private function provider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)]),
        );
    }
}
