<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\Exceptions\RelayException;
use Relay\Relay;
use Relay\RelayFactory;

final class RelayFactoryTest extends TestCase
{
    public function testBuildsRelayFromConfigAndChats(): void
    {
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'factory ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
        ];

        $relay = RelayFactory::fromArray($config);
        $chain = RelayFactory::defaultChain($config);

        $response = $relay->chat($chain, new ChatRequest('deepseek-chat', [RelayFactory::userMessage('hi')]));

        self::assertSame('factory ok', $response->content);
        self::assertSame(['deepseek'], $chain);
    }

    public function testDefaultChainFollowsProviderOrder(): void
    {
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1'],
                ['name' => 'qwen', 'api_key' => 'k', 'base_uri' => 'https://b.example.com/v1'],
            ],
        ];

        self::assertSame(['deepseek', 'qwen'], RelayFactory::defaultChain($config));
    }

    public function testDefaultChainRespectsExplicitChain(): void
    {
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1'],
                ['name' => 'qwen', 'api_key' => 'k', 'base_uri' => 'https://b.example.com/v1'],
            ],
            'chain' => ['qwen', 'deepseek'],
        ];

        self::assertSame(['qwen', 'deepseek'], RelayFactory::defaultChain($config));
    }

    public function testMissingProvidersThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('"providers" must be a non-empty array');

        RelayFactory::fromArray([]);
    }

    public function testProviderMissingFieldsThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('providers[1] is missing');

        RelayFactory::fromArray([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1'],
                ['name' => 'qwen', 'api_key' => '', 'base_uri' => 'https://b.example.com/v1'],
            ],
        ]);
    }

    public function testDefaultChainThrowsWhenNothingDerivable(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('cannot derive a provider chain');

        RelayFactory::defaultChain(['providers' => [['incomplete' => true]]]);
    }

    public function testHooksAreWiredFromConfig(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'ok']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $retryCalls = 0;
        $fallbackCalls = 0;

        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
            'max_retries' => 1,
            'retry_delay_ms' => 0,
            'on_retry' => function () use (&$retryCalls): void {
                $retryCalls++;
            },
            'on_fallback' => function () use (&$fallbackCalls): void {
                $fallbackCalls++;
            },
        ];

        $relay = RelayFactory::fromArray($config);
        $response = $relay->chat(RelayFactory::defaultChain($config), new ChatRequest('deepseek-chat', [RelayFactory::userMessage('hi')]));

        self::assertSame('ok', $response->content);
        self::assertSame(1, $retryCalls);
        self::assertSame(0, $fallbackCalls, 'retry succeeded, no fall-through');
    }

    public function testAnthropicProviderTypeIsBuiltAndInteroperates(): void
    {
        $anthropicMock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_9',
                'model' => 'claude-3-5-haiku',
                'content' => [['type' => 'text', 'text' => 'hi from claude']],
                'usage' => ['input_tokens' => 4, 'output_tokens' => 3],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $config = [
            'providers' => [
                ['name' => 'claude', 'type' => 'anthropic', 'api_key' => 'k', 'base_uri' => 'https://api.anthropic.com/v1', 'client' => new Client(['handler' => HandlerStack::create($anthropicMock)])],
            ],
        ];

        $relay = RelayFactory::fromArray($config);
        $response = $relay->chat(['claude'], new ChatRequest('claude-3-5-haiku', [RelayFactory::userMessage('hi')]));

        self::assertSame('hi from claude', $response->content);
        self::assertSame('claude', $response->provider);
        self::assertSame(7, $response->usage !== null ? $response->usage->totalTokens : null);
    }

    public function testUnknownProviderTypeThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('unknown type "anthroipc"');

        RelayFactory::fromArray([
            'providers' => [
                ['name' => 'claude', 'type' => 'anthroipc', 'api_key' => 'k', 'base_uri' => 'https://api.anthropic.com/v1'],
            ],
        ]);
    }

    public function testCircuitBreakerConfigIsApplied(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(200, [], json_encode([
                'model' => 'deepseek-chat',
                'choices' => [['message' => ['content' => 'recovered']]],
            ], JSON_THROW_ON_ERROR)),
        ]);

        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
            'max_retries' => 2,
            'retry_delay_ms' => 0,
            'failure_threshold' => 2,
            'reset_timeout_ms' => 60000,
        ];

        $relay = RelayFactory::fromArray($config);
        $chain = RelayFactory::defaultChain($config);
        $request = new ChatRequest('deepseek-chat', [RelayFactory::userMessage('hi')]);

        try {
            $relay->chat($chain, $request);
            self::fail('First call must fail.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed.', $e->getMessage());
        }

        try {
            $relay->chat($chain, $request);
            self::fail('Second call must be skipped by the breaker.');
        } catch (RelayException $e) {
            self::assertSame('All providers in the chain are currently circuit-broken.', $e->getMessage());
        }

        self::assertSame(1, count($mock), 'no request sent while breaker is open');
    }
}
