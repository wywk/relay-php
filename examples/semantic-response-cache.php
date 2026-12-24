<?php

declare(strict_types=1);

/**
 * Semantic response cache example — fully offline, no API key.
 *
 * Shows SemanticResponseCache layering on top of the exact ResponseCache:
 *  1. first question "怎么退货？" -> miss, provider is called, response cached;
 *  2. identical question -> exact cache hit (source=exact, zero provider calls);
 *  3. paraphrase "如何申请退货？" -> semantic cache hit via embedding similarity
 *     (source=semantic, similarity in trace + log, zero provider calls);
 *  4. different system prompt -> scope isolation miss (provider called again);
 *  5. unrelated question below threshold -> miss (provider called again).
 *
 * Run with: php examples/semantic-response-cache.php
 *
 * Production wiring (RelayFactory):
 *   'response_cache' => [
 *       'store' => 'redis',
 *       'ttl'   => 3600,
 *       'allow_any_temperature' => false,
 *       'semantic' => [
 *           'embedder' => [
 *               'name' => 'embedding', 'api_key' => getenv('EMBEDDING_API_KEY'),
 *               'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3',
 *           ],
 *           'vector_store' => ['type' => 'qdrant', 'base_uri' => 'http://127.0.0.1:6333', 'collection' => 'response_cache'],
 *           'threshold' => 0.93,
 *           'top_k' => 3,
 *           'ttl' => 3600,
 *       ],
 *   ],
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\Cache\ResponseCache;
use Relay\Cache\SemanticResponseCache;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\Message;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

/**
 * Tiny keyword embedder: 3-d one-hot vectors make similarity obvious offline.
 */
final class ExampleSemanticEmbedder implements EmbeddingProvider
{
    public function name(): string
    {
        return 'example-keyword-embed';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            if (strpos($text, '退货') !== false || strpos($text, '退换') !== false) {
                $vectors[] = [1.0, 0.0, 0.0];
            } elseif (strpos($text, '运费') !== false || strpos($text, '物流') !== false || strpos($text, '快递') !== false) {
                $vectors[] = [0.0, 1.0, 0.0];
            } else {
                $vectors[] = [0.0, 0.0, 1.0];
            }
        }

        return new EmbeddingResponse($vectors, 'example-embed', $this->name());
    }
}

function exampleReply(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
        'usage' => ['prompt_tokens' => 50, 'completion_tokens' => 20, 'total_tokens' => 70],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// Scripted provider: three misses -> three scripted answers.
$history = new ArrayObject();
$mock = new MockHandler([
    exampleReply('退货流程：进入订单详情 → 申请退货 → 寄回商品。'),
    exampleReply('（新 system prompt 下的回答）请联系客服处理退货。'),
    exampleReply('运费：满 99 元包邮，未满收取 8 元运费。'),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));

$relay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client(['handler' => $stack]))
);

$exact = new ResponseCache(new ArrayCache(), ['ttl' => 3600]);
$semantic = new SemanticResponseCache(
    $exact,
    new ExampleSemanticEmbedder(),
    new InMemoryVectorStore(),
    ['threshold' => 0.95, 'top_k' => 3, 'ttl' => 3600]
);
$relay->responseCache($semantic);

$ask = static function (string $user, string $system = '你是电商客服。') use ($relay): array {
    $trace = new CallTrace();
    $request = new ChatRequest('deepseek-chat', [
        Message::system($system),
        Message::user($user),
    ], 0.0);
    $response = $relay->chat(['deepseek'], $request, $trace);
    $hit = null;
    foreach ($trace->events as $event) {
        if (($event['type'] ?? '') === 'cache_hit') {
            $hit = $event;
        }
    }

    return ['answer' => $response->content, 'trace' => $trace, 'hit' => $hit];
};

$show = static function (string $label, array $result, int $httpCalls): void {
    $hit = $result['hit'];
    echo "== {$label}\n";
    echo "  answer: {$result['answer']}\n";
    echo '  cache_hit: '.($hit === null
        ? 'no (provider called)'
        : 'yes (source='.($hit['source'] ?? 'exact')
            .(isset($hit['similarity']) ? ', similarity='.$hit['similarity'] : '').')')."\n";
    echo "  upstream HTTP requests so far: {$httpCalls}\n\n";
};

$result = $ask('怎么退货？');
$show('1) first question (miss)', $result, count($history));

$result = $ask('怎么退货？');
$show('2) identical question (exact hit)', $result, count($history));

$result = $ask('如何申请退货？');
$show('3) paraphrase (semantic hit)', $result, count($history));

$result = $ask('如何申请退货？', '你是财务专员，只回答金额问题。');
$show('4) same wording but different system prompt (scope miss)', $result, count($history));

$result = $ask('运费怎么算？');
$show('5) unrelated question below threshold (miss)', $result, count($history));

$stats = $semantic->stats();
echo "SemanticResponseCache stats: "
    .'exact_hits='.$stats['exact_hits']
    .', semantic_hits='.$stats['hits']
    .', misses='.$stats['misses']
    .', writes='.$stats['writes']
    .', errors='.$stats['errors']."\n";
echo "Notes: keys are exact (source=exact) before semantic matching; temperature policy is\n";
echo "inherited from ResponseCache; tool requests / tool_calls responses stay exact-only;\n";
echo "embedding/vector-store failures are fail-open. See docs/semantic-response-cache.md.\n";
