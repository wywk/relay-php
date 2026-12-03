<?php

declare(strict_types=1);

/**
 * Semantic cache: embed the query, find a similar cached query and reuse its
 * retrieval results. Fully offline — a fake embedder + in-memory vector store
 * stand in for SiliconFlow bge-m3 + Milvus.
 *
 * Run with: php examples/semantic-cache.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\RelayFactory;
use Relay\Retrieval\InMemoryVectorStore;

// --- A fake embedder: map a few intents onto distinct 3-dim vectors ---
$embedder = new class implements EmbeddingProvider {
    public function name(): string
    {
        return 'fake';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            if (mb_strpos($text, '退款') !== false || mb_strpos($text, '退货') !== false) {
                $vectors[] = [1.0, 0.0, 0.0];
            } elseif (mb_strpos($text, '发货') !== false) {
                $vectors[] = [0.0, 1.0, 0.0];
            } else {
                $vectors[] = [0.0, 0.0, 1.0];
            }
        }

        return new EmbeddingResponse($vectors, 'fake-model', 'fake');
    }
};

$upstreamCalls = 0;
$knowledgeBase = [
    '退款' => '签收后 7 天内可无理由退款。',
    '发货' => '现货商品 48 小时内发出。',
];

$retriever = RelayFactory::semanticRetriever([
    'inner' => static function (string $query, array $options) use (&$upstreamCalls, $knowledgeBase): array {
        $upstreamCalls++;
        $key = (mb_strpos($query, '退款') !== false || mb_strpos($query, '退货') !== false) ? '退款' : '发货';

        return [['text' => $knowledgeBase[$key] ?? '暂无资料']];
    },
    'embedder' => $embedder,
    'vector_store' => new InMemoryVectorStore(),
    'threshold' => 0.9,
    'ttl' => 300,
    'on_semantic_hit' => static function (string $index, string $id, float $score, string $query, array $results): void {
        printf("  [语义命中] score=%.3f\n", $score);
    },
]);

$queries = ['怎么退款', '如何退货', '申请退货流程', '发货要多久'];
foreach ($queries as $query) {
    $results = $retriever->retrieve($query);
    printf("%s => %s\n", $query, $results[0]['text']);
}

echo "\n上游检索调用次数: {$upstreamCalls}（4 条查询，退款/退货语义合并为 1 次）\n";
print_r($retriever->getStats());
