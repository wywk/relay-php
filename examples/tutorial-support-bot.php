<?php

declare(strict_types=1);

/**
 * 实战教程配套示例 — 电商客服助手（全链路，离线可跑）
 *
 * 把 docs/tutorial.md 的每个阶段串成一个能直接运行的脚本：
 *   0. 最小聊天      1. RAG 知识库      2. 混合检索 + Rerank
 *   3. 上下文预算/引用  4. 检索缓存        5. 工具调用 / Agent
 *   6. Vision 看图    7. 流式输出        8. 生产配置（降级链）
 *
 * 全程零 API key：模型响应用 Guzzle MockHandler 模拟，embedding 用
 * 关键词 relation 的确定性实现代替 bge-m3。网络、缓存、向量库全部本地。
 *
 * Run with: php examples/tutorial-support-bot.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\AI;
use Relay\Agent\AgentRunner;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\Document;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\ImagePart;
use Relay\DTO\Tool;
use Relay\KnowledgeBase;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\ArrayCache;
use Relay\Retrieval\InMemoryVectorStore;

// ---------------------------------------------------------------------------
// Test doubles: deterministic embedder + canned provider responses
// ---------------------------------------------------------------------------

final class SupportEmbedder implements EmbeddingProvider
{
    /** @var list<string> */
    private array $vocab = ['退货', '退款', '物流', '订单', '七天', '运输', '型号', '客服'];

    public function name(): string { return 'support-keyword'; }

    public function embed(array $texts): EmbeddingResponse
    {
        $vectors = [];
        foreach ($texts as $text) {
            $v = [];
            foreach ($this->vocab as $word) {
                $v[] = (float) substr_count($text, $word);
            }
            // 避免全零向量导致 cosine 除零
            $v[0] += 0.01;
            $vectors[] = $v;
        }
        return new EmbeddingResponse($vectors, 'support-demo', $this->name());
    }
}

function chatResponse(string $content): Response
{
    return new Response(200, [], json_encode([
        'id' => 'chatcmpl-demo',
        'object' => 'chat.completion',
        'model' => 'demo-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
        'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 20, 'total_tokens' => 60],
    ], JSON_THROW_ON_ERROR));
}

function clientWith(array $responses): Client
{
    return new Client(['handler' => HandlerStack::create(new MockHandler($responses))]);
}

function heading(int $n, string $title): void
{
    echo "\n=== 第 {$n} 步：{$title} ===\n";
}

function buildKb(ArrayCache $store, string $key): KnowledgeBase
{
    return new KnowledgeBase(
        new SupportEmbedder(),
        new InMemoryVectorStore(),
        null, 'support', 5, 0.01,
        $store, $key
    );
}

// ---------------------------------------------------------------------------
$store = new ArrayCache();   // 生产换 Redis / 框架缓存，跨进程共享 BM25 索引
$key = 'tutorial:bm25:support';

echo "电商客服助手 · 全链路离线演示\n";
echo str_repeat('-', 40), "\n";

// ---- 第 0 步：最小聊天 -----------------------------------------------------
heading(0, '最小可跑版本');
$ai0 = AI::make([
    'providers' => [[
        'name' => 'demo', 'api_key' => 'sk-demo',
        'base_uri' => 'https://api.demo.local/v1',
        'client' => clientWith([chatResponse('您好，我是客服助手，有什么可以帮您？')]),
    ]],
    'model' => 'demo-chat',
]);
echo 'AI: '.$ai0->ask('你好'), "\n";

// ---- 第 1 步：知识库入库 ---------------------------------------------------
heading(1, 'RAG 知识库入库');
$kb = buildKb($store, $key);
$kb->ingest([
    new Document(
        '七天无理由退货：进入订单详情点击申请退货，商品寄回后联系客服处理，审核通过后原路退款。',
        ['source' => '退货政策.md', 'heading_path' => '售后政策 > 退货流程']
    ),
    new Document(
        '物流查询：订单 ORD-2024-8891 当前处于运输中，预计明天送达。',
        ['source' => '物流说明.md', 'heading_path' => '配送 > 时效']
    ),
    new Document(
        '型号识别：本店商品 SKU-7788 为旗舰版，SKU-5566 为标准版。',
        ['source' => '商品目录.md', 'heading_path' => '商品 > 型号']
    ),
]);
echo '入库段落数: '.count($kb->documents())."\n";
echo 'BM25 已持久化: '.($store->get($key) !== null ? 'yes' : 'no')."\n";

// ---- 第 2 步：混合检索 + Rerank --------------------------------------------
heading(2, '混合检索 + Rerank（订单号精确命中）');
// 模拟重启：本进程不 ingest，BM25 仍从 store 恢复
$kb2 = buildKb($store, $key);
$retriever = RelayFactory::ragRetriever($kb2, [
    'hybrid' => ['top_k' => 3, 'over_fetch' => 4],
    // 用零依赖关键词精排兜底；生产可换 ['type' => 'cohere', ...] 免费 bge-reranker
]);
echo '链路: '.(new ReflectionClass($retriever))->getShortName()."\n";
foreach (['ORD-2024-8891 物流', '退货流程'] as $q) {
    $rows = $retriever->retrieve($q);
    echo "Q: {$q}\n";
    foreach ($rows as $i => $row) {
        printf("  [%d] %.4f  %s\n", $i + 1, $row['score'], mb_substr($row['text'], 0, 42));
    }
}

// ---- 第 3 步：上下文预算 / 引用 --------------------------------------------
heading(3, '带 [n] 出处的回答 + 上下文预算');
$ai3 = AI::make([
    'providers' => [[
        'name' => 'demo', 'api_key' => 'sk-demo',
        'base_uri' => 'https://api.demo.local/v1',
        'client' => clientWith([chatResponse('请按 [1] 的退货流程操作。[2]')]),
    ]],
    'model' => 'demo-chat',
    'knowledge_base' => $kb2,
    'rag' => ['hybrid' => ['top_k' => 3]],
]);
$answer = $ai3->answerWithContext(
    '怎么退货？', null, null, [],
    ['max_context_tokens' => 500, 'locale' => 'zh']
);
echo '回答: '.$answer['answer']."\n";
echo '引用来源数: '.count($answer['sources'])."\n";

// ---- 第 4 步：检索缓存 -----------------------------------------------------
heading(4, '检索缓存（命中跳过全部检索阶段）');
$cached = RelayFactory::ragRetriever($kb2, [
    'hybrid' => ['top_k' => 3],
    'cache' => ['store' => $store, 'ttl' => 300],
]);
$cached->retrieve('退货流程');           // 首次：真检索并写入缓存
$hit = $cached->retrieve('退货流程');    // 第二次：命中缓存
echo '第二次命中返回 '.count($hit)." 条（来自缓存）\n";

// ---- 第 5 步：工具调用 / Agent --------------------------------------------
heading(5, 'Agent 工具调用（查订单）');
$ai5 = AI::make([
    'providers' => [[
        'name' => 'demo', 'api_key' => 'sk-demo',
        'base_uri' => 'https://api.demo.local/v1',
        'client' => clientWith([
            // turn 1: 模型请求调用工具
            new Response(200, [], json_encode([
                'id' => 'chatcmpl-tool', 'object' => 'chat.completion', 'model' => 'demo-chat',
                'choices' => [[
                    'index' => 0, 'finish_reason' => 'tool_calls',
                    'message' => [
                        'role' => 'assistant', 'content' => '',
                        'tool_calls' => [[
                            'id' => 'call_1', 'type' => 'function',
                            'function' => [
                                'name' => 'get_order_status',
                                'arguments' => json_encode(['order_id' => 'ORD-2024-8891']),
                            ],
                        ]],
                    ],
                ]],
                'usage' => ['prompt_tokens' => 30, 'completion_tokens' => 10],
            ], JSON_THROW_ON_ERROR)),
            // turn 2: 看到工具结果后给最终回答
            chatResponse('订单 ORD-2024-8891 正在运输中，预计明天送达。'),
        ]),
    ]],
    'model' => 'demo-chat',
]);
$lookup = new Tool('get_order_status', '根据订单号查询配送状态', [
    'type' => 'object',
    'properties' => ['order_id' => ['type' => 'string']],
    'required' => ['order_id'],
]);
$agent = (new AgentRunner($ai5->relay(), ['demo'], 'demo-chat', null, [
    'max_turns' => 5, 'max_repeats' => 3, 'system' => '你是电商客服助手。',
]))->register($lookup, static function (array $args): string {
    return json_encode(
        ['order_id' => $args['order_id'] ?? '', 'status' => '运输中', 'eta' => '明天'],
        JSON_UNESCAPED_UNICODE
    );
});
$agentResult = $agent->run('订单 ORD-2024-8891 到哪了？');
echo '回答: '.$agentResult->answer."\n";
echo '工具调用次数: '.count($agentResult->toolCalls)."\n";

// ---- 第 6 步：Vision 看图 --------------------------------------------------
heading(6, 'Vision 商品图识别');
$png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==';
$ai6 = AI::make([
    'providers' => [[
        'name' => 'demo', 'api_key' => 'sk-demo',
        'base_uri' => 'https://api.demo.local/v1',
        'client' => clientWith([chatResponse('这是 SKU-7788 旗舰版。')]),
    ]],
    'model' => 'demo-chat',
]);
echo '识别: '.$ai6->askVision(
    '这是什么型号？', [ImagePart::fromBase64($png, 'image/png')], '你是商品识别助手。'
), "\n";

// ---- 第 7 步：流式输出 -----------------------------------------------------
heading(7, '流式输出（SSE 增量）');
$sse = "data: {\"id\":\"c1\",\"model\":\"demo-chat\",\"choices\":[{\"index\":0,\"delta\":{\"role\":\"assistant\"}}]}\n\n"
     . "data: {\"id\":\"c1\",\"model\":\"demo-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"正在\"}}]}\n\n"
     . "data: {\"id\":\"c1\",\"model\":\"demo-chat\",\"choices\":[{\"index\":0,\"delta\":{\"content\":\"查询\"},\"finish_reason\":\"stop\"}]}\n\n"
     . "data: [DONE]\n\n";
$ai7 = AI::make([
    'providers' => [[
        'name' => 'demo', 'api_key' => 'sk-demo',
        'base_uri' => 'https://api.demo.local/v1',
        'client' => new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'text/event-stream'], $sse),
        ]))]),
    ]],
    'model' => 'demo-chat',
]);
echo '流: ';
foreach ($ai7->askStream('查一下物流') as $chunk) {
    echo $chunk;
}
echo "\n";

// ---- 第 8 步：生产配置（降级链） -------------------------------------------
heading(8, '生产配置（主备降级链）');
// primary 用始终抛错的 mock（模拟宕机），fallback 正常 → 自动降级
$brokenClient = new Client(['handler' => HandlerStack::create(new MockHandler([
    new \GuzzleHttp\Exception\ConnectException('connection refused',
        new \GuzzleHttp\Psr7\Request('POST', 'https://primary.local/v1/chat/completions')),
]))]);
$ai8 = AI::make([
    'providers' => [
        ['name' => 'primary', 'api_key' => 'sk-primary', 'base_uri' => 'https://primary.local/v1',
         'client' => $brokenClient],
        ['name' => 'fallback', 'api_key' => 'sk-fallback', 'base_uri' => 'https://fallback.local/v1',
         'client' => clientWith([chatResponse('（来自备用模型）您好，我在。')])],
    ],
    'model' => 'demo-chat',
    'max_retries' => 0,
    'failure_threshold' => 1,
    'reset_timeout_ms' => 1000,
]);
echo '降级: '.$ai8->ask('你好')."\n";

echo "\n全部 9 个阶段完成（离线，无真实网络请求）。\n";
echo "改造自己的项目时，把每个阶段的 mock client 换成真实 provider 配置即可。\n";
