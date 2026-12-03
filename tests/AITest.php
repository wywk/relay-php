<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Exceptions\RelayException;

final class AITest extends TestCase
{
    public function testPresetAskUsesDefaultModelAndReturnsContent(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('你好'), $requests);

        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $client]);

        self::assertSame(['deepseek'], $ai->chainNames());
        self::assertSame('deepseek-chat', $ai->model());
        self::assertSame('你好', $ai->ask('hi'));
        self::assertSame('deepseek-chat', $this->requestModel($requests[0]));
    }

    public function testPresetModelOverride(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('ok'), $requests);

        $ai = AI::preset('deepseek', 'sk-test', 'deepseek-reasoner', ['client' => $client]);
        self::assertSame('ok', $ai->ask('hi', null, 'deepseek-reasoner'));
        self::assertSame('deepseek-reasoner', $this->requestModel($requests[0]));
    }

    public function testAliasResolvesToCanonicalPreset(): void
    {
        $ai = AI::preset('moonshot', 'sk-test');
        self::assertSame(['kimi'], $ai->chainNames());
        self::assertSame('moonshot-v1-8k', $ai->model());
    }

    public function testChainFallsBackToSecondProvider(): void
    {
        $mock = new MockHandler([
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            new Response(500, [], 'down'),
            $this->chatMock('from qwen', 'qwen-plus'),
        ]);

        $ai = AI::chain(
            ['deepseek' => 'k1', 'qwen' => 'k2'],
            null,
            ['client' => $this->client($mock), 'max_retries' => 2]
        );

        self::assertSame(['deepseek', 'qwen'], $ai->chainNames());
        self::assertSame('from qwen', $ai->ask('hi'));
        self::assertSame(0, count($mock));
    }

    public function testAskJsonReturnsValidatedArray(): void
    {
        $client = $this->client($this->chatMock('{"name":"张三","score":9}'));
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $client]);

        $data = $ai->askJson('给我一个人', [
            'type' => 'object',
            'properties' => [
                'name' => ['type' => 'string'],
                'score' => ['type' => 'number'],
            ],
            'required' => ['name', 'score'],
        ]);

        self::assertSame(['name' => '张三', 'score' => 9], $data);
    }

    public function testAskStreamYieldsNonEmptyTextOnly(): void
    {
        $sse =
            "data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"role\":\"assistant\"}}]}\n\n"
            ."data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"你\"}}]}\n\n"
            ."data: {\"id\":\"c1\",\"model\":\"deepseek-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"好\"},\"finish_reason\":\"stop\"}]}\n\n"
            ."data: [DONE]\n\n";
        $response = new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($sse));
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $this->client(new MockHandler([$response]))]);

        self::assertSame(['你', '好'], iterator_to_array($ai->askStream('hi'), false));
    }

    public function testAskBatchKeepsInputKeys(): void
    {
        $mock = new MockHandler([
            $this->chatMock('first'),
            $this->chatMock('second'),
        ]);
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $this->client($mock)]);

        $results = $ai->askBatch(['a' => 'one', 'b' => 'two']);

        self::assertSame(['a', 'b'], array_keys($results));
        self::assertSame('first', $results['a']->response !== null ? $results['a']->response->content : null);
        self::assertSame('second', $results['b']->response !== null ? $results['b']->response->content : null);
    }

    public function testMakeReadsModelFromConfig(): void
    {
        $ai = AI::make([
            'providers' => [
                ['name' => 'custom', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1'],
            ],
            'model' => 'my-model',
        ]);

        self::assertSame('my-model', $ai->model());
        self::assertSame(['custom'], $ai->chainNames());
    }

    public function testAskThrowsWithoutDefaultModel(): void
    {
        $ai = AI::make([
            'providers' => [
                ['name' => 'custom', 'api_key' => 'k', 'base_uri' => 'https://api.example.com/v1'],
            ],
        ]);

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('no default model');
        $ai->ask('hi');
    }

    public function testUnknownPresetThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('Unknown AI preset');
        AI::preset('not-a-provider', 'sk-test');
    }

    public function testPresetsListsBuiltInNames(): void
    {
        $presets = AI::presets();
        foreach (['deepseek', 'qwen', 'kimi', 'zhipu', 'siliconflow', 'openai', 'claude', 'ollama'] as $name) {
            self::assertContains($name, $presets);
        }
    }

    private function chatMock(string $content, string $model = 'deepseek-chat'): Response
    {
        return new Response(200, [], json_encode([
            'id' => 'chatcmpl-test',
            'model' => $model,
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * @param MockHandler|Response $mock
     * @param array<int, array<string, mixed>>|null $history
     */
    private function client($mock, ?array &$history = null): Client
    {
        if ($mock instanceof Response) {
            $mock = new MockHandler([$mock]);
        }
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }

        return new Client(['handler' => $stack]);
    }

    /**
     * @param array<string, mixed> $transaction
     */
    private function requestModel(array $transaction): ?string
    {
        $body = (string) $transaction['request']->getBody();
        /** @var array<string, mixed> $data */
        $data = json_decode($body, true);

        return isset($data['model']) && is_string($data['model']) ? $data['model'] : null;
    }
}
