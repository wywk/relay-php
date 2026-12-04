<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\RelayFactory;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\KeywordReranker;

// A toy first-stage retriever (in practice: $kb->retriever() from a knowledge
// base). Vector search recalls broadly but ranks imperfectly — that is exactly
// what reranking fixes.
$retriever = new ClosureRetriever(static function (string $query, array $options): array {
    return [
        ['id' => 'doc-1', 'score' => 0.91, 'text' => '如何申请退款：进入订单详情点击退款', 'metadata' => ['src' => 'faq.md']],
        ['id' => 'doc-2', 'score' => 0.62, 'text' => '北京天气 晴 28度', 'metadata' => ['src' => 'weather.txt']],
        ['id' => 'doc-3', 'score' => 0.55, 'text' => '退货流程与退款到账时间说明', 'metadata' => ['src' => 'returns.md']],
    ];
});

echo "=== 1. KeywordReranker（零依赖本地兜底）===\n";
$local = RelayFactory::rerankingRetriever([
    'inner' => $retriever,
    'reranker' => ['type' => 'keyword'],
    'top_k' => 2,
    'over_fetch' => 4,
]);
foreach ($local->retrieve('退款 退货') as $row) {
    printf("  %s  rerank=%.3f  vector=%.3f  %s\n", $row['id'], $row['score'], $row['metadata']['vector_score'], $row['text']);
}
echo '  stats: '.json_encode($local->getStats())."\n\n";

echo "=== 2. Cohere 兼容 /rerank 端点（此处用 Mock 离线模拟）===\n";
$mock = new MockHandler([
    new Response(200, [], json_encode([
        'results' => [
            ['index' => 2, 'relevance_score' => 0.97],
            ['index' => 0, 'relevance_score' => 0.74],
            ['index' => 1, 'relevance_score' => 0.05],
        ],
    ])),
]);
$client = new Client(['handler' => HandlerStack::create($mock)]);

// 真实用法：把 client 换成 Guzzle 默认客户端，填自己的 api_key/base_uri/model。
// 支持 Cohere rerank-v3.5 / 硅基流动 bge-reranker / 百度 / 任意兼容端点。
$remote = RelayFactory::rerankingRetriever([
    'inner' => $retriever,
    'reranker' => [
        'type' => 'cohere',
        'api_key' => 'sk-demo',
        'base_uri' => 'https://api.cohere.com/v2',
        'model' => 'rerank-v3.5',
        'client' => $client,
    ],
    'top_k' => 2,
]);
foreach ($remote->retrieve('退款 退货') as $row) {
    printf("  %s  relevance=%.3f  vector=%.3f  %s\n", $row['id'], $row['score'], $row['metadata']['vector_score'], $row['text']);
}
echo '  stats: '.json_encode($remote->getStats())."\n\n";

echo "提示：生产用法把 rerankingRetriever() 交给 cachedRetriever() 包一层，\n";
echo "      缓存命中即可跳过按次收费的 rerank 调用。详见 docs/rag/rerank.md。\n";
