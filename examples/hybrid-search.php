<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\Retriever;
use Relay\RelayFactory;
use Relay\Retrieval\BM25Index;
use Relay\Retrieval\ClosureRetriever;

// Fully offline demo. In production the "vector" stage is $kb->retriever()
// (semantic embeddings); here a tiny keyword mapper stands in for it so the
// example runs with no API key. The point is to show what BM25 adds.

$rows = [
    ['id' => 'faq', 'score' => 0.0, 'text' => '如何申请退款：进入订单详情点击退款', 'metadata' => ['src' => 'faq.md']],
    ['id' => 'logistics', 'score' => 0.0, 'text' => '订单号 ORD-2024-8891 的物流状态查询', 'metadata' => ['src' => 'logistics.md']],
    ['id' => 'weather', 'score' => 0.0, 'text' => '北京天气 晴 28度', 'metadata' => ['src' => 'weather.txt']],
];

// A deliberately crude "vector" retriever: it only notices 退款/订单/天气 and
// ranks by how many of those words appear — so it cannot tell ORD-2024-8891.
$vector = new ClosureRetriever(static function (string $q, array $options) use ($rows): array {
    $topK = $options['top_k'] ?? 3;
    $scored = [];
    foreach ($rows as $row) {
        $hits = 0;
        foreach (['退款', '订单', '天气'] as $word) {
            $hits += (mb_strpos($q, $word) !== false && mb_strpos($row['text'], $word) !== false) ? 1 : 0;
        }
        if ($hits > 0) {
            $r = $row;
            $r['score'] = $hits / 3;
            $scored[] = $r;
        }
    }
    usort($scored, static function ($a, $b) {
        return $a['score'] === $b['score'] ? 0 : ($a['score'] > $b['score'] ? -1 : 1);
    });
    return array_slice($scored, 0, $topK);
});

$query = '订单 ORD-2024-8891 物流';

echo "=== 1. 纯向量召回（对订单号无能为力）===\n";
foreach ($vector->retrieve($query) as $row) {
    printf("  %-10s score=%.3f  %s\n", $row['id'], $row['score'], $row['text']);
}

echo "\n=== 2. 纯 BM25（精准命中订单号）===\n";
$bm25 = new BM25Index($rows);
foreach ($bm25->search($query, 3) as $row) {
    printf("  %-10s bm25=%.3f  %s\n", $row['id'], $row['score'], $row['text']);
}

echo "\n=== 3. 混合检索（RRF 融合两路）===\n";
$hybrid = RelayFactory::hybridRetriever([
    'inner' => $vector,
    'bm25' => $bm25,
    'top_k' => 3,
    'over_fetch' => 4,
]);
foreach ($hybrid->retrieve($query) as $row) {
    printf(
        "  %-10s rrf=%.5f  vector=%s  bm25=%s\n",
        $row['id'],
        $row['score'],
        isset($row['metadata']['vector_score']) ? number_format($row['metadata']['vector_score'], 3) : '-',
        isset($row['metadata']['bm25_score']) ? number_format($row['metadata']['bm25_score'], 3) : '-'
    );
}
echo '  stats: '.json_encode($hybrid->getStats())."\n\n";

echo "提示：生产用法把 hybridRetriever() 交给 cachedRetriever() 包一层，\n";
echo "      并把 rerankingRetriever() 叠在融合之后做二次精排；详见 docs/rag/hybrid-search.md。\n";
