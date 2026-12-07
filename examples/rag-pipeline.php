<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\KnowledgeBase;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

// Fully offline demo of the complete RAG chain introduced in v1.18.0:
//   ingest → BM25(auto-persisted) → hybrid(RRF) → [rerank] → [cache]
//   → context budget + [n] citations → AI answer
// A tiny deterministic embedder stands in for bge-m3 so no API key is needed.

final class DemoEmbedder implements EmbeddingProvider
{
    /** @var list<string> */
    private array $vocab = ['退货', '退款', '物流', '订单', '客服', '天气'];

    public function name(): string { return 'demo-keyword'; }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $v = [];
            foreach ($this->vocab as $word) {
                $v[] = (float) substr_count($text, $word);
            }
            $vectors[] = $v;
        }
        return new EmbeddingResponse($vectors, 'demo', $this->name());
    }
}

$cache = new ArrayCache();           // in production: Redis / Hyperf, shared across workers
$key = 'demo:bm25:faq';

function buildKb(ArrayCache $cache, string $key): KnowledgeBase
{
    return new KnowledgeBase(
        new DemoEmbedder(),
        new InMemoryVectorStore(),
        null, 'faq', 5, 0.01,
        $cache, $key
    );
}

$kb = buildKb($cache, $key);
$kb->ingest([
    new Document('退货流程：进入订单详情，点击申请退货，联系客服处理', ['source' => 'faq.md']),
    new Document('物流查询：订单号 ORD-2024-8891 的配送状态', ['source' => 'logistics.md']),
    new Document('退款说明：审核通过后原路退回', ['source' => 'refund.md']),
]);
echo "ingested chunk rows: ".count($kb->documents())."\n";
echo "BM25 persisted: ".($cache->get($key) !== null ? 'yes' : 'no')."\n\n";

// Simulate a restart: no ingest in this process, yet the keyword stage recovers.
$kb2 = buildKb($cache, $key);
echo "BM25 rows after restart: ".$kb2->bm25Index()->count()."\n\n";

// Build the full chain: vector → hybrid → (optional rerank) → cache.
$retriever = RelayFactory::ragRetriever($kb2, [
    'hybrid' => ['top_k' => 3, 'over_fetch' => 4, 'rrf_k' => 60],
    'reranker' => null,                       // set to ['type' => 'cohere', ...] to enable
    'cache' => ['store' => $cache, 'ttl' => 300],
]);

echo "chain: ".get_class($retriever)."\n";
foreach (['退货怎么弄', 'ORD-2024-8891 物流'] as $q) {
    $rows = $retriever->retrieve($q);
    echo "\nQ: {$q}\n";
    foreach ($rows as $i => $row) {
        printf("  [%d] %.4f  %s\n", $i + 1, $row['score'], mb_substr($row['text'], 0, 40));
    }
}

echo "\nNote: feed this chain to AI via \$ai->withRetriever(\$retriever), then call\n";
echo "      answerWithContext(\$q, null, null, [], ['max_context_tokens' => 2000, 'locale' => 'zh'])\n";
echo "      to get [n]-cited answers with a bounded prompt.\n";
