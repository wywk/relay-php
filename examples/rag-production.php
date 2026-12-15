<?php

declare(strict_types=1);

/**
 * RAG production components demo — fully offline, no API key.
 *
 * Shows the recursive splitter (paragraphs → lines → sentences → chars) with
 * overlap, plus a KnowledgeBase that can later swap its in-memory store for
 * QdrantVectorStore or PgVectorStore without changing any ingest/search code.
 *
 * Run with: php examples/rag-production.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\KnowledgeBase;
use Relay\Retrieval\InMemoryVectorStore;
use Relay\Retrieval\RecursiveTextSplitter;

$markdown = <<<'MD'
# 退货政策

自签收之日起 7 天内，商品未拆封且不影响二次销售的情况下可以申请退货。

## 退款时效

审核通过后，退款将在 1-3 个工作日原路退回。银行卡到账时间以发卡行为准。

## 运费说明

质量问题导致的退换货由商家承担运费；个人原因退货由买家承担寄回运费。
MD;

$splitter = new RecursiveTextSplitter(80, 16);
$chunks = $splitter->split(new Document($markdown, ['source' => 'policy.md']));

echo "--- recursive chunks (chunk_size=80, overlap=16) ---\n";
foreach ($chunks as $chunk) {
    echo sprintf("[%d] (%d chars) %s\n", $chunk->metadata['chunk_index'], mb_strlen($chunk->content, 'UTF-8'), str_replace("\n", ' / ', $chunk->content));
}

$kb = new KnowledgeBase(new DemoEmbedder(), new InMemoryVectorStore(), $splitter, 'policy');
$kb->ingest([new Document($markdown, ['source' => 'policy.md'])]);

echo "\n--- search: 退款多久到账？ ---\n";
foreach ($kb->search('退款多久到账？', ['top_k' => 2]) as $hit) {
    echo sprintf("score=%.3f source=%s chunk=%d\n  %s\n", $hit['score'], $hit['metadata']['source'], $hit['metadata']['chunk_index'], $hit['text']);
}

/**
 * Tiny deterministic Chinese-character embedding (hashed bag of chars).
 */
final class DemoEmbedder implements EmbeddingProvider
{
    public function name(): string
    {
        return 'demo-hash-embedder';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = array_fill(0, 16, 0.0);
            $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($chars as $char) {
                $vector[ord($char) % 16] += 1.0;
            }
            $vectors[] = $vector;
        }

        return new EmbeddingResponse($vectors, 'demo-model', $this->name());
    }
}
