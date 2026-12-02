<?php

declare(strict_types=1);

/**
 * Retrieval cache: query normalization + result caching for RAG pipelines.
 *
 * Fully offline — the "knowledge base" is a small in-memory array behind a
 * ClosureRetriever, so you can watch cache hits/misses without any API key.
 *
 * Run with: php examples/retrieval-cache.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\CachedRetriever;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\QueryNormalizer;

// --- A fake knowledge-base search: counts calls so we can prove caching ---
$upstreamCalls = 0;
$knowledgeBase = [
    '退款政策' => ['退款', '退货'],
    '发货时效' => ['发货', '时效'],
    '会员权益' => ['会员', '优惠券'],
];

$retriever = new CachedRetriever(
    new ClosureRetriever(static function (string $query, array $options) use (&$upstreamCalls, $knowledgeBase): array {
        $upstreamCalls++;

        $hits = [];
        foreach ($knowledgeBase as $title => $keywords) {
            foreach ($keywords as $keyword) {
                if (mb_strpos($query, $keyword) !== false) {
                    $hits[] = ['title' => $title];
                    break;
                }
            }
        }

        return array_slice($hits, 0, $options['top_k'] ?? 3);
    }),
    new QueryNormalizer([
        // 全角/半角、大小写、空白折叠默认开启；这里再加标点剔除 + 同义词归一
        'strip_punctuation' => true,
        'synonyms' => [
            '怎么退货' => '退货',
            '如何退货' => '退货',
        ],
    ]),
    new ArrayCache(),
    [
        'index' => 'faq',
        'ttl' => 300,
        'on_cache_hit' => static function (string $index, string $key, string $query): void {
            echo "  [cache HIT ] {$query}".PHP_EOL;
        },
        'on_cache_miss' => static function (string $index, string $key, string $query): void {
            echo "  [cache MISS] {$query}".PHP_EOL;
        },
    ]
);

// --- Five near-duplicate queries, two upstream calls ---
$queries = [
    '怎么退货',              // MISS -> upstream
    '如何退货',              // hit via synonyms
    '  怎么退货  ',          // hit via whitespace fold
    '怎么退货？',            // hit via width conversion + whitespace fold
    '发货时效',              // MISS -> upstream (different question)
];

foreach ($queries as $query) {
    $results = $retriever->retrieve($query, ['top_k' => 2]);
    echo '「'.$query.'」 '.count($results).' hits'.PHP_EOL;
}

echo PHP_EOL.'upstream calls: '.$upstreamCalls.' (5 queries, 2 upstream)'.PHP_EOL;
print_r($retriever->getStats());

// --- Knowledge base was updated? Drop this instance's entries explicitly ---
$retriever->invalidate('faq');
echo 'after invalidate():'.PHP_EOL;
$retriever->retrieve('怎么退货');
echo 'upstream calls: '.$upstreamCalls.PHP_EOL;
