<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Providers\OpenAICompatibleEmbedder;
use Relay\RelayFactory;

final class EmbeddingTest extends TestCase
{
    public function testEmbedSendsCorrectRequestAndParsesVectors(): void
    {
        $body = json_encode([
            'object' => 'list',
            'model' => 'BAAI/bge-m3',
            'data' => [
                ['object' => 'embedding', 'index' => 0, 'embedding' => [0.1, 0.2, 0.3]],
                ['object' => 'embedding', 'index' => 1, 'embedding' => [0.4, 0.5, 0.6]],
            ],
            'usage' => ['prompt_tokens' => 12, 'total_tokens' => 12],
        ]);

        [$embedder, $history] = $this->embedderWith([new Response(200, [], $body)]);
        $result = $embedder->embed(['第一个问题', '第二个问题']);

        self::assertSame('siliconflow', $embedder->name());
        self::assertInstanceOf(EmbeddingResponse::class, $result);
        self::assertSame(2, $result->count());
        self::assertSame([0.1, 0.2, 0.3], $result->first());
        self::assertSame('BAAI/bge-m3', $result->model);
        self::assertSame(12, $result->usage->promptTokens);

        $request = $history[0]['request'];
        self::assertSame('POST', $request->getMethod());
        self::assertStringEndsWith('/embeddings', (string) $request->getUri());
        self::assertSame('Bearer sk-test', $request->getHeaderLine('Authorization'));
        $sent = json_decode((string) $request->getBody(), true);
        self::assertSame(['第一个问题', '第二个问题'], $sent['input']);
        self::assertSame('BAAI/bge-m3', $sent['model']);
        self::assertArrayNotHasKey('dimensions', $sent);
    }

    public function testResponseItemsAreReorderedByIndex(): void
    {
        $body = json_encode([
            'model' => 'text-embedding-3-small',
            'data' => [
                ['index' => 1, 'embedding' => [0.4, 0.5]],
                ['index' => 0, 'embedding' => [0.1, 0.2]],
            ],
        ]);

        [$embedder] = $this->embedderWith([new Response(200, [], $body)]);
        $result = $embedder->embed(['a', 'b']);

        self::assertSame([0.1, 0.2], $result->vectors[0]);
        self::assertSame([0.4, 0.5], $result->vectors[1]);
    }

    public function testDimensionsAreForwardedWhenConfigured(): void
    {
        $body = json_encode([
            'model' => 'text-embedding-3-large',
            'data' => [['index' => 0, 'embedding' => [0.1, 0.2]]],
        ]);

        $history = new \ArrayObject();
        $embedder = new OpenAICompatibleEmbedder(
            'openai', 'sk-test', 'https://api.openai.com/v1',
            'text-embedding-3-large', $this->clientWith([new Response(200, [], $body)], $history), 512
        );
        $embedder->embed(['hello']);

        $sent = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame(512, $sent['dimensions']);
    }

    public function testEmptyInputSkipsHttpCall(): void
    {
        [$embedder, $history] = $this->embedderWith([]);
        $result = $embedder->embed([]);

        self::assertSame(0, $result->count());
        self::assertNull($result->first());
        self::assertCount(0, $history);
    }

    public function testNonStringInputThrows(): void
    {
        [$embedder] = $this->embedderWith([]);

        $this->expectException(RelayException::class);
        $embedder->embed(['ok', 42]);
    }

    public function testInvalidResponseShapeThrows(): void
    {
        [$embedder] = $this->embedderWith([new Response(200, [], '{"foo":"bar"}')]);

        $this->expectException(ProviderException::class);
        $embedder->embed(['hello']);
    }

    public function testHttpErrorsAreClassifiedIntoExceptionHierarchy(): void
    {
        $cases = [
            [401, AuthenticationException::class],
            [429, RateLimitException::class],
            [503, \Relay\Exceptions\ServerException::class],
        ];

        foreach ($cases as $case) {
            [$embedder] = $this->embedderWith([new Response($case[0], [], '{"error":{"message":"oops"}}')]);
            try {
                $embedder->embed(['hello']);
                self::fail('Expected exception for status '.$case[0]);
            } catch (ProviderException $e) {
                self::assertInstanceOf($case[1], $e);
                self::assertSame($case[0], $e->statusCode);
            }
        }
    }

    public function testFactoryBuildsEmbedderFromConfig(): void
    {
        $body = json_encode([
            'model' => 'embedding-3',
            'data' => [['index' => 0, 'embedding' => [1.0, 2.0]]],
        ]);

        $history = new \ArrayObject();
        $embedder = RelayFactory::embedder([
            'name' => 'zhipu',
            'api_key' => 'sk-zhipu',
            'base_uri' => 'https://open.bigmodel.cn/api/paas/v4',
            'model' => 'embedding-3',
            'client' => $this->clientWith([new Response(200, [], $body)], $history),
        ]);

        $result = $embedder->embed(['你好']);
        self::assertSame('zhipu', $embedder->name());
        self::assertSame([1.0, 2.0], $result->first());
        self::assertStringEndsWith('/embeddings', (string) $history[0]['request']->getUri());
    }

    public function testFactoryRequiresAllFields(): void
    {
        $this->expectException(RelayException::class);

        RelayFactory::embedder(['name' => 'x', 'api_key' => 'k', 'base_uri' => 'https://x']);
    }

    /**
     * @param list<Response> $responses
     * @return array{0: OpenAICompatibleEmbedder, 1: \ArrayObject}
     */
    private function embedderWith(array $responses): array
    {
        $history = new \ArrayObject();
        $client = $this->clientWith($responses, $history);

        return [
            new OpenAICompatibleEmbedder('siliconflow', 'sk-test', 'https://api.siliconflow.cn/v1', 'BAAI/bge-m3', $client),
            $history,
        ];
    }

    /**
     * @param list<Response> $responses
     * @param \ArrayObject $history shared transaction log
     */
    private function clientWith(array $responses, \ArrayObject $history): Client
    {
        $stack = HandlerStack::create(new MockHandler($responses));
        $stack->push(GuzzleMiddleware::history($history));

        return new Client(['handler' => $stack]);
    }
}
