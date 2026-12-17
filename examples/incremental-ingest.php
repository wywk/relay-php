<?php

declare(strict_types=1);

/**
 * Offline demo: incremental RAG ingestion + cached embeddings.
 *
 * - First ingest embeds and upserts every chunk.
 * - Re-ingesting unchanged content makes zero embedding calls and zero upserts.
 * - Editing one paragraph re-embeds only that paragraph.
 * - Metadata-only changes rewrite the payload but reuse the cached text vector.
 * - Dropping a paragraph removes the stale chunk from vector store + manifest.
 * - resetIngestState() forgets fingerprints so the next ingest rebuilds everything.
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\TextSplitter;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\IngestReport;
use Relay\DTO\Usage;
use Relay\KnowledgeBase;
use Relay\Providers\CachedEmbedder;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

/** Counts every provider call so we can see what incremental ingest actually saves. */
final class DemoCountingEmbedder implements EmbeddingProvider
{
    /** @var list<list<string>> */
    public array $calls = [];

    public function name(): string
    {
        return 'demo';
    }

    public function cacheNamespace(): string
    {
        return 'demo:demo-embed-v1';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $this->calls[] = array_values($texts);
        $vectors = [];
        foreach ($texts as $text) {
            $vectors[] = self::vec($text);
        }

        return new EmbeddingResponse($vectors, 'demo-embed-v1', 'demo', new Usage(count($texts), 0, count($texts)));
    }

    /**
     * @return list<float>
     */
    public static function vec(string $text): array
    {
        $sum = 0;
        $len = strlen($text);
        for ($i = 0; $i < $len; $i++) {
            $sum += ord($text[$i]);
        }
        $hash = crc32($text);

        return [
            (float) ($sum % 97 + 1),
            (float) ($hash % 89 + 1),
            (float) ($len % 13 + 1),
            1.0,
        ];
    }

    public function texts(): int
    {
        $n = 0;
        foreach ($this->calls as $batch) {
            $n += count($batch);
        }

        return $n;
    }
}

/** Splits documents on "\n---\n" so each paragraph is exactly one chunk. */
final class DemoBlockSplitter implements TextSplitter
{
    public function split(Document $document): array
    {
        $out = [];
        $index = 0;
        foreach (preg_split('/\n---\n/', trim($document->content)) ?: [] as $block) {
            $block = trim($block);
            if ($block === '') {
                continue;
            }
            $metadata = $document->metadata;
            $metadata['chunk_index'] = $index;
            $out[] = new Document($block, $metadata);
            $index++;
        }

        return $out;
    }
}

$raw = new DemoCountingEmbedder();
$cache = new ArrayCache();
$embedder = new CachedEmbedder($raw, $cache, ['prefix' => 'demo:embedding:']);
$manifest = new ArrayCache();
$kb = new KnowledgeBase(
    $embedder,
    new InMemoryVectorStore(),
    new DemoBlockSplitter(),
    'faq',
    3,
    0.01,
    null,
    '',
    [],
    $manifest
);

$doc = static function (string $text, array $extra = []): Document {
    return new Document($text, array_merge(['source' => 'faq.md'], $extra));
};

$show = static function (string $label, IngestReport $r) use ($raw): void {
    printf(
        "%-26s total=%d written=%d skipped=%d removed=%d | provider calls=%d texts=%d\n",
        $label,
        $r->total,
        $r->written,
        $r->skipped,
        $r->removed,
        count($raw->calls),
        $raw->texts()
    );
};

$v1 = "退货：签收后 7 天内可无理由退货。\n---\n"
    ."退款：退款 1-7 个工作日内原路退回。\n---\n"
    ."运费：质量问题由商家承担退货运费。\n---\n"
    ."发票：电子发票在确认收货后 3 天内开具。";

echo "== 1) first ingest ==\n";
$show('first ingest', $kb->ingestWithReport([$doc($v1)]));

echo "\n== 2) re-ingest identical content ==\n";
$show('identical re-ingest', $kb->ingestWithReport([$doc($v1)]));

echo "\n== 3) edit one paragraph (invoice 3 days -> 5 days) ==\n";
$v2 = str_replace('3 天内开具', '5 天内开具', $v1);
$show('edit one paragraph', $kb->ingestWithReport([$doc($v2)]));

echo "\n== 4) metadata-only change (same text) ==\n";
// Fingerprint changes (metadata), payload is rewritten, but CachedEmbedder
// serves the vectors without touching the provider.
$r4 = $kb->ingestWithReport([$doc($v2, ['version' => '2'])]);
$show('metadata-only change', $r4);

echo "\n== 5) drop the last paragraph ==\n";
$v3 = "退货：签收后 7 天内可无理由退货。\n---\n"
    ."退款：退款 1-7 个工作日内原路退回。\n---\n"
    ."运费：质量问题由商家承担退货运费。";
$show('drop a paragraph', $kb->ingestWithReport([$doc($v3, ['version' => '2'])]));

echo "\n== 6) reset manifest, then full re-ingest ==\n";
echo 'resetIngestState() removed fingerprints: '.$kb->resetIngestState()."\n";
$show('re-ingest after reset', $kb->ingestWithReport([$doc($v3, ['version' => '2'])]));

echo "\n== search still works after incremental updates ==\n";
$hits = $kb->search('退款多久到账', ['top_k' => 1]);
echo 'top hit: '.($hits[0]['text'] ?? '(none)')."\n";
echo 'documents in kb: '.count($kb->documents())."\n";
echo 'manifest key: '.$kb->ingestManifestKey()."\n";
