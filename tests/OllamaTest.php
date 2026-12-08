<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\RelayException;
use Relay\Providers\OllamaEmbedder;
use Relay\RelayFactory;

final class OllamaTest extends TestCase
{
    public function testOllamaProviderNeedsNoApiKey(): void
    {
        $relay = RelayFactory::fromArray([
            'providers' => [
                ['name' => 'ollama', 'type' => 'ollama', 'base_uri' => 'http://127.0.0.1:11434/v1'],
            ],
        ]);

        self::assertInstanceOf(\Relay\Relay::class, $relay);
        self::assertContains('ollama', RelayFactory::defaultChain([
            'providers' => [
                ['name' => 'ollama', 'type' => 'ollama', 'base_uri' => 'http://127.0.0.1:11434/v1'],
            ],
        ]));
    }

    public function testHostedProviderStillRequiresApiKey(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('api_key');

        RelayFactory::fromArray([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => '', 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
        ]);
    }

    public function testRelayFactoryOllamaHelperBuildsChain(): void
    {
        $relay = RelayFactory::ollama();
        self::assertInstanceOf(\Relay\Relay::class, $relay);
        self::assertSame(['ollama'], RelayFactory::defaultChain([
            'providers' => [['name' => 'ollama', 'type' => 'ollama', 'base_uri' => 'x']],
        ]));
    }

    public function testAIOllamaHelperUsesQwenDefaultModel(): void
    {
        $ai = AI::ollama();
        self::assertSame('qwen2.5', $ai->model());
        self::assertSame(['ollama'], $ai->chainNames());
    }

    public function testAIOllamaHonorsCustomModelAndBaseUri(): void
    {
        $ai = AI::ollama('llama3.1', ['base_uri' => 'http://localhost:11434/v1']);
        self::assertSame('llama3.1', $ai->model());
    }

    public function testFactoryEmbedderBuildsOllamaEmbedderWithoutKey(): void
    {
        $embedder = RelayFactory::embedder([
            'type' => 'ollama',
            'name' => 'ollama',
            'base_uri' => 'http://127.0.0.1:11434',
            'model' => 'bge-m3',
        ]);
        self::assertInstanceOf(OllamaEmbedder::class, $embedder);
        self::assertSame('ollama', $embedder->name());
    }

    public function testNativeEmbedResponseIsParsed(): void
    {
        $body = json_encode([
            'model' => 'bge-m3',
            'embeddings' => [[0.1, 0.2], [0.3, 0.4]],
        ]);
        [$embedder, $history] = $this->embedderWith([new Response(200, [], $body)], 'http://127.0.0.1:11434');

        $result = $embedder->embed(['a', 'b']);

        self::assertInstanceOf(EmbeddingResponse::class, $result);
        self::assertSame(2, $result->count());
        self::assertSame([0.1, 0.2], $result->vectors[0]);
        self::assertSame('bge-m3', $result->model);
        $request = $history[0]['request'];
        self::assertStringEndsWith('/api/embed', (string) $request->getUri());
        $sent = json_decode((string) $request->getBody(), true);
        self::assertSame(['a', 'b'], $sent['input']);
        self::assertFalse($request->hasHeader('Authorization'));
    }

    public function testOpenAICompatibleEmbedResponseIsParsedAndReordered(): void
    {
        $body = json_encode([
            'model' => 'bge-m3',
            'data' => [
                ['index' => 1, 'embedding' => [0.3, 0.4]],
                ['index' => 0, 'embedding' => [0.1, 0.2]],
            ],
        ]);
        [$embedder, $history] = $this->embedderWith([new Response(200, [], $body)], 'http://127.0.0.1:11434/v1');

        $result = $embedder->embed(['a', 'b']);

        self::assertSame([0.1, 0.2], $result->vectors[0]);
        self::assertSame([0.3, 0.4], $result->vectors[1]);
        self::assertStringEndsWith('/v1/embeddings', (string) $history[0]['request']->getUri());
    }

    public function testEmptyTextsReturnEmptyResponseWithoutHttpCall(): void
    {
        [$embedder, $history] = $this->embedderWith([], 'http://127.0.0.1:11434');
        $result = $embedder->embed([]);
        self::assertSame(0, $result->count());
        self::assertCount(0, $history);
    }

    /**
     * @param list<Response> $responses
     * @return array{0: OllamaEmbedder, 1: \ArrayObject}
     */
    private function embedderWith(array $responses, string $baseUri): array
    {
        $history = new \ArrayObject();
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleMiddleware::history($history));
        $client = new Client(['handler' => $stack]);

        $embedder = new OllamaEmbedder('ollama', $baseUri, 'bge-m3', $client);

        return [$embedder, $history];
    }
}
