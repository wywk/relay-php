<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Contracts\Retriever;
use Relay\KnowledgeBase;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\HybridRetriever;
use Relay\Retrieval\InMemoryVectorStore;
use Relay\Retrieval\KeywordReranker;
use Relay\Retrieval\RerankingRetriever;

/**
 * Offline tests for the default RAG chain wiring: ragRetriever() composition
 * order, AI's retriever-first answer path, and backward-compatible fallbacks.
 */
final class RagDefaultChainTest extends TestCase
{
    private function knowledgeBase(): KnowledgeBase
    {
        $kb = new KnowledgeBase(new KeywordTestEmbedder(), new InMemoryVectorStore());
        $kb->ingestText('退货流程介绍，联系客服处理');
        return $kb;
    }

    public function testRagRetrieverDefaultsToHybridOnly(): void
    {
        $r = RelayFactory::ragRetriever($this->knowledgeBase());
        self::assertInstanceOf(HybridRetriever::class, $r);
    }

    public function testRagRetrieverWrapsRerankAndCacheInOrder(): void
    {
        $r = RelayFactory::ragRetriever($this->knowledgeBase(), [
            'reranker' => new KeywordReranker(),
            'cache' => ['store' => new ArrayCache()],
        ]);
        self::assertInstanceOf(CachedRetriever::class, $r);
        self::assertSame('hybrid', $this->peekInnerName($r));
    }

    public function testRagRetrieverWithRerankOnly(): void
    {
        $r = RelayFactory::ragRetriever($this->knowledgeBase(), [
            'reranker' => new KeywordReranker(),
        ]);
        self::assertInstanceOf(RerankingRetriever::class, $r);
        self::assertSame('hybrid', $this->peekInnerName($r));
    }

    public function testCachedChainStillReturnsRows(): void
    {
        $r = RelayFactory::ragRetriever($this->knowledgeBase(), [
            'cache' => ['store' => new ArrayCache()],
        ]);
        $rows = $r->retrieve('退货');
        self::assertIsArray($rows);
        self::assertNotEmpty($rows);
        self::assertSame($rows, $r->retrieve('退货'), 'second call is a cache hit');
    }

    // -----------------------------------------------------------------
    // AI wiring
    // -----------------------------------------------------------------

    public function testAiMakeWithRagUsesConfiguredChainForAnswers(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('ok'), $requests);
        $kb = $this->knowledgeBase();

        $ai = AI::make([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'sk-test', 'base_uri' => 'https://api.deepseek.com/v1', 'client' => $client],
            ],
            'model' => 'deepseek-chat',
            'knowledge_base' => $kb,
            'rag' => [],
        ]);

        $result = $ai->answerWithContext('退货');
        self::assertNotEmpty($result['sources']);
        self::assertInstanceOf(HybridRetriever::class, $this->aiRetriever($ai));
    }

    public function testAiWithRetrieverTakesPrecedence(): void
    {
        $requests = [];
        $client = $this->client($this->chatMock('ok'), $requests);
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => $client]);

        $sentinel = new class implements Retriever {
            public function retrieve(string $query, array $options = []): array
            {
                return [['id' => 'sentinel', 'text' => 'from custom retriever', 'metadata' => []]];
            }
        };

        $result = $ai->withRetriever($sentinel)->answerWithContext('q?');
        self::assertSame('sentinel', $result['sources'][0]['id']);

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertStringContainsString('from custom retriever', $body['messages'][1]['content']);
    }

    public function testWithKnowledgeBaseDropsOldRetriever(): void
    {
        $ai = AI::preset('deepseek', 'sk-test');
        $sentinel = new class implements Retriever {
            public function retrieve(string $query, array $options = []): array
            {
                return [];
            }
        };
        $withRetriever = $ai->withRetriever($sentinel);
        self::assertNotNull($this->aiRetriever($withRetriever));

        $swapped = $withRetriever->withKnowledgeBase($this->knowledgeBase());
        self::assertNull($this->aiRetriever($swapped));
    }

    public function testNoKnowledgeBaseAndNoRetrieverStillThrows(): void
    {
        $ai = AI::preset('deepseek', 'sk-test');
        $this->expectException(\Relay\Exceptions\RelayException::class);
        $this->expectExceptionMessage('no knowledge base');
        $ai->askWithContext('hi');
    }

    // -----------------------------------------------------------------
    // helpers
    // -----------------------------------------------------------------

    private function aiRetriever(AI $ai): ?Retriever
    {
        $prop = new \ReflectionProperty(AI::class, 'retriever');
        $prop->setAccessible(true);
        return $prop->getValue($ai);
    }

    private function peekInnerName(Retriever $r): string
    {
        $ref = new \ReflectionObject($r);
        if (! $ref->hasProperty('inner')) {
            return get_class($r);
        }
        $prop = $ref->getProperty('inner');
        $prop->setAccessible(true);
        $inner = $prop->getValue($r);
        if ($inner instanceof HybridRetriever) {
            return 'hybrid';
        }
        if ($inner instanceof CachedRetriever || $inner instanceof RerankingRetriever) {
            return $this->peekInnerName($inner);
        }
        return get_class($inner);
    }

    private function client(MockHandler $mock, ?array &$history = null): Client
    {
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(Middleware::history($history));
        }
        return new Client(['handler' => $stack]);
    }

    private function chatMock(string $content): MockHandler
    {
        return new MockHandler([new Response(200, [], json_encode([
            'id' => 'chatcmpl-test',
            'object' => 'chat.completion',
            'created' => 1,
            'model' => 'deepseek-chat',
            'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content]]],
        ], JSON_THROW_ON_ERROR))]);
    }
}
