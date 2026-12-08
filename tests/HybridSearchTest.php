<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Contracts\Retriever;
use Relay\RelayFactory;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\HybridRetriever;

final class HybridSearchTest extends TestCase
{
    // ---------- BM25Index ----------

    public function testBm25RanksExactTokensAndNumbers(): void
    {
        $index = new BM25Index([
            ['id' => 'refund', 'score' => 0.0, 'text' => '如何申请退款流程', 'metadata' => ['src' => 'faq']],
            ['id' => 'order', 'score' => 0.0, 'text' => '订单 ORD-2024-8891 物流查询', 'metadata' => ['src' => 'logistics']],
            ['id' => 'weather', 'score' => 0.0, 'text' => '北京天气 晴 28度', 'metadata' => ['src' => 'w']],
        ]);

        $hits = $index->search('ORD-2024-8891 订单号', 3);
        self::assertSame('order', $hits[0]['id']);
        self::assertGreaterThan(0.0, $hits[0]['score']);
        self::assertSame('logistics', $hits[0]['metadata']['src']);
        self::assertArrayHasKey('bm25_score', $hits[0]['metadata']);
    }

    public function testBm25ChineseQueryAndFieldPreservation(): void
    {
        $index = new BM25Index([
            ['id' => 'a', 'score' => 0.0, 'text' => '完全无关', 'metadata' => ['k' => 1]],
            ['id' => 'b', 'score' => 0.0, 'text' => '退货与退款到账时间', 'metadata' => ['k' => 2]],
        ]);

        $hits = $index->search('退款', 2);
        self::assertSame('b', $hits[0]['id']);
        self::assertSame(2, $hits[0]['metadata']['k']);
    }

    public function testBm25EmptyQueryAndEmptyIndex(): void
    {
        $index = new BM25Index([['id' => 'a', 'score' => 0.0, 'text' => 'hello', 'metadata' => []]]);
        self::assertSame([], $index->search('###', 5));
        self::assertSame([], (new BM25Index())->search('hello', 5));
        self::assertSame(0, (new BM25Index())->count());
    }

    public function testBm25AddReplacesByIdWithoutDuplicating(): void
    {
        $index = new BM25Index();
        $index->add(['id' => 'x', 'score' => 0.0, 'text' => 'alpha beta', 'metadata' => []]);
        $index->add(['id' => 'x', 'score' => 0.0, 'text' => 'gamma', 'metadata' => []]);
        self::assertSame(1, $index->count());
        self::assertSame([], $index->search('alpha', 5)); // old tokens gone
        self::assertCount(1, $index->search('gamma', 5));
    }

    public function testBm25RejectsEmptyId(): void
    {
        $this->expectException(\Relay\Exceptions\RelayException::class);
        new BM25Index([['id' => '', 'score' => 0.0, 'text' => 'x', 'metadata' => []]]);
    }

    // ---------- HybridRetriever / RRF ----------

    public function testRrfFusesRanksAndPromotesAgreement(): void
    {
        // Vector ranking: a, b, c.  BM25 ranking: a, c.
        // 'a' ranked #1 in both → highest fused score; deduped, no 'b' duplication.
        $vector = new ClosureRetriever(static function (string $q, array $o): array {
            return [
                ['id' => 'a', 'score' => 0.9, 'text' => 'A', 'metadata' => []],
                ['id' => 'b', 'score' => 0.8, 'text' => 'B', 'metadata' => []],
                ['id' => 'c', 'score' => 0.7, 'text' => 'C', 'metadata' => []],
            ];
        });
        $bm25 = new BM25Index([
            ['id' => 'a', 'score' => 0.0, 'text' => 'A keyword', 'metadata' => []],
            ['id' => 'c', 'score' => 0.0, 'text' => 'C keyword', 'metadata' => []],
        ]);

        $hybrid = new HybridRetriever($vector, $bm25, ['top_k' => 3, 'over_fetch' => 1]);
        $out = $hybrid->retrieve('keyword');

        self::assertSame(['a', 'c', 'b'], array_column($out, 'id'));
        // 'a' accumulates from both lists → strictly greater than a single-list row.
        self::assertGreaterThan($out[1]['score'], $out[0]['score']);
        // Original scores preserved for debugging.
        self::assertEqualsWithDelta(0.9, $out[0]['metadata']['vector_score'], 0.0001);
        self::assertArrayHasKey('bm25_score', $out[0]['metadata']);
        self::assertSame(1, $hybrid->getStats()['fusions']);
    }

    public function testRrfTieBreakUsesStageScoreEvidence(): void
    {
        $vector = new ClosureRetriever(static function (string $q, array $o): array {
            return [
                ['id' => 'faq', 'score' => 0.5, 'text' => 'generic match', 'metadata' => []],
                ['id' => 'order', 'score' => 0.5, 'text' => 'ORD-2024-8891', 'metadata' => []],
            ];
        });
        $bm25 = new BM25Index([
            ['id' => 'faq', 'text' => 'ORD-2024-8891 generic', 'metadata' => []],
            ['id' => 'order', 'text' => 'ORD-2024-8891 ORD-2024-8891 exact', 'metadata' => []],
        ]);
        $hybrid = new HybridRetriever($vector, $bm25, ['top_k' => 2, 'over_fetch' => 1]);

        // Both documents appear at rank #2/#1 in opposite stages, so RRF is
        // tied. The much stronger BM25 evidence must break the tie.
        $out = $hybrid->retrieve('ORD-2024-8891');
        self::assertSame('order', $out[0]['id']);
        self::assertEqualsWithDelta($out[0]['score'], $out[1]['score'], 0.00000001);
    }

    public function testWeightsCanFavorKeywordStage(): void
    {
        $vector = new ClosureRetriever(static function (string $q, array $o): array {
            return [['id' => 'semantic', 'score' => 0.95, 'text' => 'semantic', 'metadata' => []]];
        });
        $bm25 = new BM25Index([
            ['id' => 'keyword', 'score' => 0.0, 'text' => 'keyword exact', 'metadata' => []],
        ]);

        $hybrid = new HybridRetriever($vector, $bm25, [
            'top_k' => 2, 'over_fetch' => 1, 'vector_weight' => 0.2, 'bm25_weight' => 3.0,
        ]);
        $out = $hybrid->retrieve('keyword');
        self::assertSame('keyword', $out[0]['id']);
    }

    public function testOneStageFailureDegradesToTheOther(): void
    {
        $failing = new ClosureRetriever(static function (string $q, array $o): array {
            throw new \RuntimeException('embedder down');
        });
        $bm25 = new BM25Index([
            ['id' => 'k', 'score' => 0.0, 'text' => 'keyword hit', 'metadata' => ['src' => 'k']],
        ]);
        $errors = [];
        $hybrid = new HybridRetriever($failing, $bm25, [
            'top_k' => 1,
            'on_hybrid_error' => static function (\Throwable $e, string $stage) use (&$errors): void {
                $errors[] = $stage.':'.$e->getMessage();
            },
        ]);

        $out = $hybrid->retrieve('keyword');
        self::assertSame('k', $out[0]['id']);
        self::assertSame(['vector:embedder down'], $errors);
        self::assertSame(1, $hybrid->getStats()['bm25_only']);
    }

    public function testBothStagesEmptyReturnsEmpty(): void
    {
        $vector = new ClosureRetriever(static function (string $q, array $o): array { return []; });
        $hybrid = new HybridRetriever($vector, new BM25Index(), ['top_k' => 3]);
        self::assertSame([], $hybrid->retrieve('anything'));
        self::assertSame(1, $hybrid->getStats()['empty']);
    }

    public function testVectorOnlyWhenBm25HasNoMatch(): void
    {
        $vector = new ClosureRetriever(static function (string $q, array $o): array {
            return [['id' => 'v', 'score' => 0.8, 'text' => 'semantic', 'metadata' => []]];
        });
        $bm25 = new BM25Index([['id' => 'x', 'score' => 0.0, 'text' => 'unrelated', 'metadata' => []]]);
        $hybrid = new HybridRetriever($vector, $bm25, ['top_k' => 2, 'over_fetch' => 1]);

        self::assertSame('v', $hybrid->retrieve('semantic')[0]['id']);
        self::assertSame(1, $hybrid->getStats()['vector_only']);
    }

    public function testTopKOverrideAndOverFetchPassedToVectorStage(): void
    {
        $seen = [];
        $vector = new ClosureRetriever(static function (string $q, array $o) use (&$seen): array {
            $seen[] = $o['top_k'] ?? null;
            return [
                ['id' => 'a', 'score' => 0.9, 'text' => 'a keyword', 'metadata' => []],
                ['id' => 'b', 'score' => 0.8, 'text' => 'b', 'metadata' => []],
            ];
        });
        $bm25 = new BM25Index([['id' => 'a', 'score' => 0.0, 'text' => 'a keyword', 'metadata' => []]]);
        $hybrid = new HybridRetriever($vector, $bm25, ['top_k' => 5, 'over_fetch' => 2]);

        $out = $hybrid->retrieve('keyword', ['top_k' => 1]);
        self::assertSame(2, $seen[0]); // overridden top_k(1) * over_fetch(2)
        self::assertCount(1, $out);
    }

    // ---------- Factory ----------

    public function testFactoryBuildsFromRowsAndFromKnowledgeBase(): void
    {
        $vector = new ClosureRetriever(static function (string $q, array $o): array {
            return [['id' => 'r', 'score' => 0.5, 'text' => 'result keyword', 'metadata' => []]];
        });
        $rows = [
            ['id' => 'r', 'score' => 0.0, 'text' => 'result keyword doc', 'metadata' => []],
            ['id' => 'other', 'score' => 0.0, 'text' => 'other', 'metadata' => []],
        ];

        $fromRows = RelayFactory::hybridRetriever([
            'inner' => $vector, 'documents' => $rows, 'top_k' => 1, 'over_fetch' => 1,
        ]);
        self::assertSame('r', $fromRows->retrieve('keyword')[0]['id']);

        $index = new BM25Index($rows);
        $fromIndex = RelayFactory::hybridRetriever([
            'inner' => $vector, 'bm25' => $index, 'top_k' => 1, 'over_fetch' => 1,
        ]);
        self::assertSame('r', $fromIndex->retrieve('keyword')[0]['id']);
    }

    public function testFactoryRejectsMissingSources(): void
    {
        $this->expectException(\Relay\Exceptions\RelayException::class);
        RelayFactory::hybridRetriever([
            'inner' => new ClosureRetriever(static function (string $q, array $o): array { return []; }),
        ]);
    }

    public function testKnowledgeBaseDocumentsFeedHybrid(): void
    {
        $embedder = new class implements \Relay\Contracts\EmbeddingProvider {
            public function name(): string { return 'toy'; }
            public function embed(array $texts): \Relay\DTO\EmbeddingResponse
            {
                $vectors = [];
                foreach ($texts as $text) {
                    $vectors[] = [mb_strpos($text, '订单') !== false ? 1.0 : 0.1, 0.2];
                }
                return new \Relay\DTO\EmbeddingResponse($vectors, 'toy', 'toy');
            }
        };
        $kb = RelayFactory::knowledgeBase(['embedder' => $embedder]);
        $kb->ingest([
            new \Relay\DTO\Document('订单 ORD-2024-8891 物流查询', ['source' => 'logistics.md']),
            new \Relay\DTO\Document('北京天气 晴', ['source' => 'w.txt']),
        ]);

        self::assertCount(2, $kb->documents());
        $hybrid = RelayFactory::hybridRetriever([
            'inner' => $kb->retriever(), 'documents' => $kb, 'top_k' => 2, 'over_fetch' => 2,
        ]);
        $ids = array_column($kb->documents(), 'id');
        $out = $hybrid->retrieve('ORD-2024-8891');
        // Ids from the KB rows are reused so fusion dedupes against the vector stage.
        self::assertTrue(in_array($out[0]['id'], $ids, true));
        self::assertArrayHasKey('bm25_score', $out[0]['metadata']);
    }
}
