<?php

declare(strict_types=1);

/**
 * Embeddings: call any OpenAI-compatible /embeddings endpoint through the
 * generic provider, then a tiny cosine-similarity demo.
 *
 * Fully offline: a Guzzle MockHandler stands in for the remote API, so you
 * can see the request shape and vector math without a key or network.
 *
 * Run with: php examples/embeddings.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Providers\OpenAICompatibleEmbedder;
use Relay\RelayFactory;

// --- A canned /embeddings response: two 3-dim vectors ---
$canned = json_encode([
    'object' => 'list',
    'model' => 'BAAI/bge-m3',
    'data' => [
        ['object' => 'embedding', 'index' => 0, 'embedding' => [0.9, 0.1, 0.0]],
        ['object' => 'embedding', 'index' => 1, 'embedding' => [0.8, 0.2, 0.0]],
    ],
    'usage' => ['prompt_tokens' => 8, 'total_tokens' => 8],
]);
$client = new Client(['handler' => HandlerStack::create(new MockHandler([new Response(200, [], $canned)]))]);

echo "== RelayFactory::embedder() ==\n";
$embedder = RelayFactory::embedder([
    'name' => 'siliconflow',
    'api_key' => 'sk-...',
    'base_uri' => 'https://api.siliconflow.cn/v1',
    'model' => 'BAAI/bge-m3',
    'client' => $client, // 生产环境省略此项，Factory 自建 Guzzle client
]);

$result = $embedder->embed(['怎么退款', '如何退货']);

echo 'provider: '.$embedder->name()."\n";
echo 'model:    '.$result->model."\n";
echo 'vectors:  '.$result->count()." 条，每条 ".count($result->first())." 维\n";
echo 'tokens:   '.$result->usage->totalTokens."\n\n";

echo "== 余弦相似度（语义相近的两条 query 应接近 1）==\n";
function cosine(array $a, array $b): float
{
    $dot = $sumA = $sumB = 0.0;
    foreach ($a as $i => $v) {
        $dot += $v * $b[$i];
        $sumA += $v * $v;
        $sumB += $b[$i] * $b[$i];
    }

    return $dot / (sqrt($sumA) * sqrt($sumB));
}

printf("sim(怎么退款, 如何退货) = %.4f\n", cosine($result->vectors[0], $result->vectors[1]));

echo "\n提示：DeepSeek 没有 embeddings 接口，生成仍走 DeepSeek，\n";
echo "向量化换成硅基流动 bge-m3 / 智谱 embedding-3 / 阿里 text-embedding-v3 即可。\n";
