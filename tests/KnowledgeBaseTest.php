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
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Retriever;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\RelayException;
use Relay\KnowledgeBase;
use Relay\RelayFactory;
use Relay\Retrieval\CharacterTextSplitter;
use Relay\Retrieval\InMemoryVectorStore;

final class KnowledgeBaseTest extends TestCase
{
    public function testSplitterKeepsUtf8IntactAndCarriesMetadata(): void
    {
        $doc = new Document(
            '退货流程：第一步联系客服。第二步寄回商品。第三步等待退款。',
            ['id' => 'faq-1']
        );

        $chunks = (new CharacterTextSplitter(12, 2))->split($doc);

        self::assertGreaterThan(1, count($chunks));
        self::assertNotFalse(json_encode($chunks));
        foreach ($chunks as $index => $chunk) {
            self::assertSame('faq-1', $chunk->metadata['source']);
            self::assertSame($index, $chunk->metadata['chunk_index']);
            self::assertNotSame('', $chunk->content);
        }
    }

    public function testEmptyDocumentProducesNoChunks(): void
    {
        $kb = $this->knowledgeBase();
        self::assertSame(0, $kb->ingest([new Document('')]));
        self::assertSame([], $kb->search('退货'));
    }

    public function testIngestAndSearchReturnRelevantChunks(): void
    {
        $kb = $this->knowledgeBase(new CharacterTextSplitter(200, 0));
        $written = $kb->ingest([
            new Document('退货流程：联系客服申请退货，然后寄回商品。', ['id' => 'faq-1']),
            new Document('登录问题：忘记密码请点击重置密码。', ['id' => 'faq-2']),
        ]);

        self::assertSame(2, $written);
        $hits = $kb->search('怎么退货', ['top_k' => 2]);
        self::assertNotEmpty($hits);
        self::assertStringContainsString('退货', $hits[0]['text']);
        self::assertSame('faq-1', $hits[0]['metadata']['id']);
        self::assertGreaterThan(0.0, $hits[0]['score']);
    }

    public function testIndexIsolationWhenSharingOneStore(): void
    {
        $store = new InMemoryVectorStore();
        $embedder = new KeywordTestEmbedder();
        $faq = new KnowledgeBase($embedder, $store, null, 'faq');
        $manual = new KnowledgeBase($embedder, $store, null, 'manual');

        $faq->ingestText('退货请联系客服', ['id' => 'a']);
        $manual->ingestText('密码重置流程', ['id' => 'b']);

        // Both documents score against this mixed query; namespace filtering
        // must still keep only the "faq" entry.
        $hits = $faq->search('退货 密码', ['top_k' => 10]);
        self::assertCount(1, $hits);
        self::assertSame('a', $hits[0]['metadata']['id']);
    }

    public function testTopKOptionLimitsResults(): void
    {
        $kb = $this->knowledgeBase(new CharacterTextSplitter(3, 0));
        $kb->ingestText('退货一。退货二。退货三。', ['id' => 'x']);

        self::assertCount(1, $kb->search('退货', ['top_k' => 1]));
        self::assertGreaterThan(1, count($kb->search('退货')));
    }

    public function testRetrieverIsAPluggableRetrieverContract(): void
    {
        self::assertInstanceOf(Retriever::class, $this->knowledgeBase()->retriever());
    }

    public function testFactoryBuildsKnowledgeBaseFromConfig(): void
    {
        $kb = RelayFactory::knowledgeBase([
            'embedder' => new KeywordTestEmbedder(),
            'splitter' => ['type' => 'character', 'chunk_size' => 100, 'chunk_overlap' => 0],
        ]);

        self::assertSame('default', $kb->index());
        $kb->ingestText('退货流程说明', ['id' => 'x']);
        self::assertNotEmpty($kb->search('退货'));
    }

    public function testAiMakeBuildsKnowledgeBaseFromConfig(): void
    {
        $ai = AI::make([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
            'model' => 'deepseek-chat',
            'knowledge_base' => ['embedder' => new KeywordTestEmbedder()],
        ]);

        self::assertInstanceOf(KnowledgeBase::class, $ai->knowledgeBase());
    }

    public function testAskWithContextEndToEnd(): void
    {
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'c1',
                'model' => 'deepseek-chat',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => '联系客服退货'],
                ]],
            ], JSON_THROW_ON_ERROR)),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $kb = $this->knowledgeBase();
        $kb->ingestText('退货流程：联系客服申请退货。', ['id' => 'faq-1']);

        $ai = AI::preset('deepseek', 'sk-test', null, [
            'client' => new Client(['handler' => $stack]),
        ])->withKnowledgeBase($kb);

        $result = $ai->answerWithContext('怎么退货？');

        self::assertSame('联系客服退货', $result['answer']);
        self::assertNotEmpty($result['sources']);

        $body = json_decode((string) $requests[0]['request']->getBody(), true);
        self::assertStringContainsString('参考资料', $body['messages'][1]['content']);
        self::assertStringContainsString('退货流程', $body['messages'][1]['content']);
    }

    public function testAskWithContextWithoutKnowledgeBaseThrows(): void
    {
        $ai = AI::preset('deepseek', 'sk-test');

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('no knowledge base');
        $ai->askWithContext('hi');
    }

    private function knowledgeBase(?CharacterTextSplitter $splitter = null): KnowledgeBase
    {
        return new KnowledgeBase(
            new KeywordTestEmbedder(),
            new InMemoryVectorStore(),
            $splitter
        );
    }
}

/**
 * Deterministic, offline embedding provider for tests and runnable examples.
 * Each vocabulary word is one dimension; similarity is plain cosine.
 */
final class KeywordTestEmbedder implements EmbeddingProvider
{
    /** @var list<string> */
    private array $vocab;

    /** @param list<string>|null $vocab */
    public function __construct(?array $vocab = null)
    {
        $this->vocab = $vocab ?? ['退货', '退款', '物流', '配送', '订单', '密码', '登录'];
    }

    public function name(): string
    {
        return 'test-keyword';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = [];
            foreach ($this->vocab as $word) {
                $vector[] = (float) substr_count($text, $word);
            }
            $vectors[] = $vector;
        }

        return new EmbeddingResponse($vectors, 'test-model', $this->name());
    }
}
