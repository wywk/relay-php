<?php

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\AI;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\KnowledgeBase;
use Relay\RelayFactory;
use Relay\Retrieval\InMemoryVectorStore;

// Fully offline demo. This toy embedder maps each keyword to one dimension;
// in real applications use RelayFactory::embedder([...]) (OpenAI-compatible).
$embedder = new class implements EmbeddingProvider {
    /** @var list<string> */
    private array $vocab = ['退货', '退款', '物流', '配送', '订单', '密码', '登录'];

    public function name(): string
    {
        return 'demo-keyword';
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $vector = [];
            foreach ($this->vocab as $word) {
                $vector[] = (float) substr_count($text, $word);
            }
            $vectors[] = $vector;
        }

        return new EmbeddingResponse($vectors, 'demo-model', $this->name());
    }
};

// 1) Build a knowledge base: documents -> chunks -> vectors -> index.
$kb = new KnowledgeBase($embedder, new InMemoryVectorStore(), null, 'faq');
$written = $kb->ingest([
    new Document(
        '退货流程：登录账户后联系客服申请退货，商品寄回后 3 天内退款。',
        ['id' => 'faq-1', 'source' => 'help-center/return']
    ),
    new Document(
        '物流查询：在订单详情页查看运单号，客服可协助催单。',
        ['id' => 'faq-2', 'source' => 'help-center/shipping']
    ),
    new Document(
        '密码重置：点击登录页的忘记密码，通过手机验证码重置。',
        ['id' => 'faq-3', 'source' => 'help-center/account']
    ),
]);
echo sprintf("已入库 %d 个切片\n", $written);

// 2) Search directly — hits carry score, text and your original metadata.
foreach ($kb->search('怎么退货', ['top_k' => 2]) as $i => $hit) {
    echo sprintf('[%d] score=%.3f %s', $i + 1, $hit['score'], $hit['text']).PHP_EOL;
}

// 3) Wrap the retriever with the existing cache layer — no new code path.
$retriever = RelayFactory::cachedRetriever([
    'inner' => $kb->retriever(),
    'store' => 'array',
    'ttl' => 300,
]);
$retriever->retrieve('怎么退货');
$retriever->retrieve('怎么退货'); // served from cache
echo '缓存统计: '.json_encode($retriever->getStats()).PHP_EOL;

// 4) One-line RAG: retrieval -> prompt -> generation, with sources to cite.
$mock = new MockHandler([
    new Response(200, [], json_encode([
        'id' => 'demo',
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'message' => [
                'role' => 'assistant',
                'content' => '登录账户后联系客服申请退货，商品寄回后 3 天内退款。',
            ],
        ]],
    ], JSON_THROW_ON_ERROR)),
]);
$ai = AI::preset('deepseek', 'demo-key', null, [
    'client' => new Client(['handler' => HandlerStack::create($mock)]),
])->withKnowledgeBase($kb);

$answer = $ai->answerWithContext('怎么退货？');
echo '回答: '.$answer['answer'].PHP_EOL;
echo '引用来源: '.implode(', ', array_column(array_column($answer['sources'], 'metadata'), 'source')).PHP_EOL;
