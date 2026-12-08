<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Context\ContextPacker;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\Retriever;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\KnowledgeBase;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\CharacterTextSplitter;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\InMemoryVectorStore;

/**
 * Offline regression tests for the RAG quality refinements: stronger default
 * tokenization, context packing, empty-evidence refusal and stale chunk cleanup.
 */
final class RagQualityTest extends TestCase
{
    public function testChineseBigramsRankAnExactPhraseAboveSharedCharacters(): void
    {
        $index = new BM25Index([
            ['id' => 'loose', 'text' => '今天天气不错，适合出门', 'metadata' => []],
            ['id' => 'phrase', 'text' => '天气预报说明天有雨', 'metadata' => []],
        ]);

        $hits = $index->search('天气预报', 2);
        self::assertSame('phrase', $hits[0]['id']);
    }

    public function testIdentifierIsIndexedAsAWholeAndAsComponents(): void
    {
        $index = new BM25Index([
            ['id' => 'exact', 'text' => '订单 ORD-2024-8891 已发货', 'metadata' => []],
            ['id' => 'partial', 'text' => '订单 8891 尚未生成', 'metadata' => []],
        ]);

        self::assertSame('exact', $index->search('ORD-2024-8891', 2)[0]['id']);
        self::assertContains('exact', array_column($index->search('8891', 2), 'id'));
    }

    public function testBm25DeleteAndRowsSupportMaintenance(): void
    {
        $index = new BM25Index([
            ['id' => 'a', 'text' => 'alpha', 'metadata' => ['source' => 'doc-a']],
            ['id' => 'b', 'text' => 'beta', 'metadata' => ['source' => 'doc-b']],
        ]);

        self::assertCount(2, $index->rows());
        self::assertTrue($index->delete('a'));
        self::assertFalse($index->delete('a'));
        self::assertSame(['b'], array_column($index->rows(), 'id'));
        self::assertSame([], $index->search('alpha', 5));
    }

    public function testContextPackerDeduplicatesAndRenumbers(): void
    {
        $packed = ContextPacker::pack([
            ['id' => 'a', 'text' => 'same text'],
            ['id' => 'b', 'text' => ' same   text '],
            ['id' => 'c', 'text' => 'different'],
        ]);

        self::assertSame(['a', 'c'], array_column($packed['sources'], 'id'));
        self::assertSame("[1] same text\n[2] different", $packed['context']);
    }

    public function testContextPackerCanDropNearDuplicates(): void
    {
        $packed = ContextPacker::pack([
            ['id' => 'a', 'text' => '退货流程：联系客服申请退货'],
            ['id' => 'b', 'text' => '退货流程：联系客服申请退货并寄回'],
            ['id' => 'c', 'text' => '密码重置：使用手机验证码'],
        ], ['dedupe_threshold' => 0.75]);

        self::assertSame(['a', 'c'], array_column($packed['sources'], 'id'));
    }

    public function testContextPackerDiversityCanPromoteANonRedundantChunk(): void
    {
        $packed = ContextPacker::pack([
            ['id' => 'a', 'text' => 'alpha beta gamma delta'],
            ['id' => 'b', 'text' => 'alpha beta gamma epsilon'],
            ['id' => 'c', 'text' => 'completely different topic'],
        ], ['diversity' => 1.0, 'max_items' => 2]);

        self::assertSame(['a', 'c'], array_column($packed['sources'], 'id'));
    }

    public function testContextPackerSkipsOversizedLaterChunksInsteadOfStopping(): void
    {
        $packed = ContextPacker::pack([
            ['id' => 'a', 'text' => 'aaaa'],
            ['id' => 'large', 'text' => str_repeat('x', 400)],
            ['id' => 'b', 'text' => 'bbbb'],
        ], ['max_context_tokens' => 4]);

        self::assertSame(['a', 'b'], array_column($packed['sources'], 'id'));
    }

    public function testContextPackerTruncatesUnicodeSafely(): void
    {
        $packed = ContextPacker::pack(
            [['id' => 'a', 'text' => '退货流程说明', 'metadata' => []]],
            ['max_source_chars' => 2]
        );

        self::assertSame('退货', $packed['sources'][0]['text']);
        self::assertTrue($packed['sources'][0]['metadata']['truncated']);
        self::assertSame('[1] 退货', $packed['context']);
    }

    public function testEmptyEvidenceCanRefuseWithoutCallingTheModel(): void
    {
        $requests = [];
        $stack = HandlerStack::create(new MockHandler());
        $stack->push(Middleware::history($requests));
        $ai = AI::preset('deepseek', 'sk-test', null, ['client' => new Client(['handler' => $stack])]);
        $retriever = new ClosureRetriever(static function (string $query, array $options): array {
            return [];
        });

        $result = $ai->answerWithRetriever('q?', $retriever, null, null, [], [
            'on_empty' => 'refuse',
            'locale' => 'en',
        ]);

        self::assertSame('I could not find relevant information in the knowledge base.', $result['answer']);
        self::assertSame([], $result['sources']);
        self::assertSame([], $requests);
    }

    public function testReingestingShorterSourceRemovesStaleChunks(): void
    {
        $kb = new KnowledgeBase(
            new QualityTestEmbedder(),
            new InMemoryVectorStore(),
            new CharacterTextSplitter(4, 0)
        );
        $kb->ingestText('退货流程说明', ['id' => 'doc']);
        self::assertGreaterThan(1, $kb->documents());

        $kb->ingestText('密码', ['id' => 'doc']);

        self::assertCount(1, $kb->documents());
        self::assertCount(1, $kb->bm25Index()->rows());
        self::assertSame([], $kb->search('退货', ['top_k' => 10]));
        self::assertSame([], $kb->bm25Index()->search('退货', 10));
    }

    public function testPersistedIndexAllowsStaleCleanupAfterRestart(): void
    {
        $vectors = new InMemoryVectorStore();
        $cache = new ArrayCache();
        $first = new KnowledgeBase(
            new QualityTestEmbedder(),
            $vectors,
            new CharacterTextSplitter(4, 0),
            'restart-clean',
            5,
            0.01,
            $cache
        );
        $first->ingestText('退货流程说明', ['id' => 'doc']);
        self::assertGreaterThan(1, $first->documents());

        $restarted = new KnowledgeBase(
            new QualityTestEmbedder(),
            $vectors,
            new CharacterTextSplitter(4, 0),
            'restart-clean',
            5,
            0.01,
            $cache
        );
        $restarted->ingestText('密码', ['id' => 'doc']);

        self::assertCount(1, $restarted->documents());
        self::assertCount(1, $restarted->bm25Index()->rows());
        self::assertSame([], $restarted->search('退货', ['top_k' => 10]));
    }

    public function testPersistedIndexIsUpdatedWhenASourceIsEmptied(): void
    {
        $vectors = new InMemoryVectorStore();
        $cache = new ArrayCache();
        $first = new KnowledgeBase(
            new QualityTestEmbedder(),
            $vectors,
            new CharacterTextSplitter(4, 0),
            'restart-empty',
            5,
            0.01,
            $cache
        );
        $first->ingestText('退货流程说明', ['id' => 'doc']);

        $restarted = new KnowledgeBase(
            new QualityTestEmbedder(),
            $vectors,
            new CharacterTextSplitter(4, 0),
            'restart-empty',
            5,
            0.01,
            $cache
        );
        self::assertSame(0, $restarted->ingestText('', ['id' => 'doc']));

        $verified = new KnowledgeBase(
            new QualityTestEmbedder(),
            $vectors,
            new CharacterTextSplitter(4, 0),
            'restart-empty',
            5,
            0.01,
            $cache
        );
        self::assertSame(0, $verified->bm25Index()->count());
        self::assertSame([], $verified->search('退货'));
    }

    public function testReingestingEmptySourceRemovesAllPreviousChunks(): void
    {
        $kb = new KnowledgeBase(
            new QualityTestEmbedder(),
            new InMemoryVectorStore(),
            new CharacterTextSplitter(4, 0)
        );
        $kb->ingestText('退货流程说明', ['id' => 'doc']);

        self::assertSame(0, $kb->ingestText('', ['id' => 'doc']));
        self::assertSame([], $kb->documents());
        self::assertSame([], $kb->search('退货'));
    }
}

final class QualityTestEmbedder implements EmbeddingProvider
{
    public function name(): string
    {
        return 'quality-test';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = [
                (float) substr_count($text, '退货'),
                (float) substr_count($text, '密码'),
                (float) substr_count($text, '物流'),
            ];
        }

        return new EmbeddingResponse($vectors, 'quality-test', $this->name());
    }
}
