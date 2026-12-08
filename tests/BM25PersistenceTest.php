<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\KnowledgeBase;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\InMemoryVectorStore;

/**
 * Offline tests for BM25 index serialization/restoration, the optional
 * tokenizer hook, and KnowledgeBase's durable keyword index. These cover the
 * "restart survival" guarantee of hybrid retrieval without any network calls.
 */
final class BM25PersistenceTest extends TestCase
{
    public function testToArrayAndFromArrayRoundTripPreservesSearchResults(): void
    {
        $rows = [
            ['id' => 'a', 'text' => 'hello world 中文', 'metadata' => []],
            ['id' => 'b', 'text' => 'hello php', 'metadata' => []],
            ['id' => 'c', 'text' => 'completely different', 'metadata' => []],
        ];

        $original = new BM25Index($rows);
        $data = $original->toArray();

        self::assertSame(2, $data['version']);
        self::assertCount(3, $data['docs']);
        self::assertSame($original->count(), BM25Index::fromArray($data)->count());

        $originalHits = $original->search('hello', 5);
        $restoredHits = BM25Index::fromArray($data)->search('hello', 5);
        self::assertSame(
            array_column($originalHits, 'id'),
            array_column($restoredHits, 'id')
        );
        self::assertEqualsWithDelta(
            $originalHits[0]['score'],
            $restoredHits[0]['score'],
            0.000001
        );
    }

    public function testFromArrayWithUnknownVersionStillRestores(): void
    {
        $data = (new BM25Index([
            ['id' => 'a', 'text' => 'alpha beta', 'metadata' => []],
        ]))->toArray();
        $data['version'] = 999;

        $index = BM25Index::fromArray($data); // must not throw
        self::assertCount(1, $index->search('alpha', 5));
    }

    public function testVersionOneIndexWithoutPhraseBoostStillRestores(): void
    {
        $data = (new BM25Index([
            ['id' => 'a', 'text' => '退货流程', 'metadata' => []],
        ]))->toArray();
        $data['version'] = 1;
        unset($data['phrase_boost']);

        $index = BM25Index::fromArray($data);
        self::assertCount(1, $index->search('退货', 5));
    }

    public function testCustomTokenizerHookIsUsedForIndexingAndQuery(): void
    {
        // Split into 2-char CJK bigrams instead of single characters.
        $bigrams = static function (string $text): array {
            $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $out = [];
            for ($i = 0, $n = count($chars) - 1; $i < $n; $i++) {
                $out[] = $chars[$i].$chars[$i + 1];
            }
            return $out;
        };

        $index = new BM25Index(
            [['id' => 'c', 'text' => '自然语言处理', 'metadata' => []]],
            ['tokenizer' => $bigrams]
        );

        // "语言处理" is covered by the bigrams 语言/言处/处理.
        self::assertCount(1, $index->search('语言处理', 5));
        self::assertSame([], $index->search('xyz', 5));
    }

    public function testKnowledgeBaseRestoresKeywordIndexFromCacheStore(): void
    {
        $store = new ArrayCache();
        $key = 'relay:bm25:test-restart';

        $kb = new KnowledgeBase(
            new KeywordTestEmbedder(),
            new InMemoryVectorStore(),
            null,
            'test-restart',
            5,
            0.01,
            $store,
            $key
        );
        $kb->ingestText('退货流程介绍');

        self::assertNotNull($store->get($key), 'ingest should persist the BM25 index');

        // Simulate a process restart: a fresh KnowledgeBase with no ingested
        // rows, sharing the same durable store.
        $restarted = new KnowledgeBase(
            new KeywordTestEmbedder(),
            new InMemoryVectorStore(),
            null,
            'test-restart',
            5,
            0.01,
            $store,
            $key
        );
        $index = $restarted->bm25Index();
        self::assertSame(1, $index->count());
        self::assertCount(1, $index->search('退货', 5));
    }
}
