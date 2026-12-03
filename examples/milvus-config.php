<?php

declare(strict_types=1);

/**
 * Milvus 接入完整配置示例（relay-php/relay v1.10.0）
 *
 * 把 Milvus 相关的全部配置键、两种用法（知识库 / 语义缓存）、
 * 四种接入形态（纯数组 / AI 门面 / 框架配置 / 底层直用）放在一起，可直接复制。
 *
 * 运行方式：
 *   1) 只看配置（默认，不联网）：
 *        php examples/milvus-config.php
 *   2) 真跑「入库 + 检索 + 生成」（需要 Milvus 已启动 + 两个 API Key）：
 *        RUN=1 \
 *        MILVUS_BASE_URI=http://127.0.0.1:19530 \
 *        MILVUS_TOKEN=root:Milvus \
 *        SILICONFLOW_API_KEY=sk-xxx \
 *        DEEPSEEK_API_KEY=sk-xxx \
 *        php examples/milvus-config.php
 *
 * 前提：relay 走 Milvus REST API v2（端口 19530），不需要 PHP SDK。
 * 部署见 docs/rag/milvus-deployment.md，用法见 docs/rag/knowledge-base.md。
 */

require __DIR__ . '/../vendor/autoload.php';

use Relay\AI;
use Relay\DTO\Document;
use Relay\RelayFactory;
use Relay\Retrieval\MilvusVectorStore;

// ---------------------------------------------------------------------------
// 0. 环境变量（生产环境请放 .env / 配置中心，不要硬编码）
// ---------------------------------------------------------------------------
$milvusBaseUri = getenv('MILVUS_BASE_URI') ?: 'http://127.0.0.1:19530';
$milvusToken   = getenv('MILVUS_TOKEN') ?: '';      // 未开鉴权留空；开了填 user:password（不要加 Bearer）
$siliconKey    = getenv('SILICONFLOW_API_KEY') ?: '';
$deepseekKey   = getenv('DEEPSEEK_API_KEY') ?: '';

// ---------------------------------------------------------------------------
// 1. Embedding：维度必须与 Milvus 的 dimension 严格一致
//    DeepSeek 没有 /embeddings 接口，这里用硅基流动 bge-m3（1024 维）。
//
//    常见模型维度：
//      BAAI/bge-m3（硅基流动）                              1024
//      text-embedding-3-small（OpenAI）                     1536
//      text-embedding-3-large（OpenAI）                     3072
//      embedding-3（智谱，dimensions 可配 256/512/1024/2048） 默认 2048
//      text-embedding-v3（阿里百炼）                          1024
// ---------------------------------------------------------------------------
$embedderConfig = [
    'name'       => 'siliconflow',                     // 任意标识，用于日志/统计
    'api_key'    => $siliconKey,
    'base_uri'   => 'https://api.siliconflow.cn/v1',   // 任意 OpenAI 兼容 /embeddings 端点
    'model'      => 'BAAI/bge-m3',
    'dimensions' => 1024,                              // 可选；模型支持自定义维度时才需要
    'timeout'    => 30,
];

// ---------------------------------------------------------------------------
// 2. Milvus 向量库：完整键集合（就是下面这些，没有隐藏项）
// ---------------------------------------------------------------------------
$milvusConfig = [
    'type' => 'milvus',            // 向量库类型；'memory' 表示进程内实现（仅测试/单进程）

    // 必填 1/4：REST v2 地址。端口 19530（REST 与 gRPC 同端口），
    // 路径由 relay 自动拼 /v2/vectordb/...，这里只写协议 + host + port。
    'base_uri' => $milvusBaseUri,

    // 必填 2/4：鉴权 token，裸值 user:password。Milvus 不接受 "Bearer xxx"。
    // 未开启鉴权时传空字符串。
    'token' => $milvusToken,

    // 必填 3/4：collection 名。不存在时 relay 自动创建并 load（见 auto_create）。
    'collection' => 'relay_knowledge',

    // 必填 4/4：向量维度，必须等于 embedding 模型输出维度，否则插入/检索报错。
    'dimension' => 1024,

    // 相似度度量：COSINE（推荐）/ L2 / IP。选 IP 时把 score_mode 改成 'ip'。
    'metric_type' => 'COSINE',

    // 距离 → 相似度的换算：
    //   'cosine'   （默认）similarity = 1 - distance，适配 COSINE
    //   'ip'       直接用返回分数，适配 IP
    //   'identity' 原样返回，适配已返回相似度的自建网关
    'score_mode' => 'cosine',

    // 是否自动建 collection 并 load：默认 true（首次使用懒加载）。
    // 需要自己管理 schema 时设 false 并手工建表。
    'auto_create' => true,

    // HTTP 超时（秒），仅作用于 Milvus 请求。
    'timeout' => 30,

    // 可选：注入自定义 Guzzle client（连接池 / 统一代理 / 离线 MockHandler）。
    // 'client' => new \GuzzleHttp\Client(['timeout' => 10]),
];

// ---------------------------------------------------------------------------
// 3. 知识库：文档 → 切片 → 向量 → 检索 → 带出处回答
// ---------------------------------------------------------------------------
$knowledgeBaseConfig = [
    'embedder'     => $embedderConfig,
    'vector_store' => $milvusConfig,

    // 切片：按 Unicode 字符切（中文安全），优先在句号/换行处断句。
    // 800 字约 300~600 token，配合 top_k=5 一般不会撑爆上下文预算。
    'splitter' => [
        'type'          => 'character',
        'chunk_size'    => 800,
        'chunk_overlap' => 100,
    ],

    // 同一个 collection 存多个知识库时用 index 做逻辑隔离：
    // 写入自动打标，检索只返回本 index 的切片。
    'index'     => 'faq',

    'top_k'     => 5,      // 每次检索返回的切片数
    'min_score' => 0.01,   // 过滤完全无关（正交）命中，默认 0.01
];

// ---------------------------------------------------------------------------
// 4. AI 门面配置：knowledge_base 直接复用上面的数组
// ---------------------------------------------------------------------------
$aiConfig = [
    'providers' => [
        [
            'name'     => 'deepseek',
            'api_key'  => $deepseekKey,
            'base_uri' => 'https://api.deepseek.com/v1',
        ],
    ],
    'model'          => 'deepseek-chat',
    'max_retries'    => 2,
    'retry_delay_ms' => 300,
    'knowledge_base' => $knowledgeBaseConfig,
];

// ---------------------------------------------------------------------------
// 5. 语义缓存配置（inner 需要知识库实例，在下面 RUN 段注入）
//    与知识库共用同一 Milvus，但用独立 collection，互不干扰。
// ---------------------------------------------------------------------------
$semanticCacheConfig = [
    'inner'    => null,            // ← 运行时注入：function ($query, $options) use ($kb) { return $kb->search(...); }
    'embedder' => $embedderConfig,
    'vector_store' => array_merge($milvusConfig, [
        'collection' => 'relay_semantic_cache',
    ]),
    'index'       => 'faq',
    'threshold'   => 0.92,         // ≥ 0.92 视为同一问题；命中率低就下调，误命中就上调
    'top_k'       => 1,
    'ttl'         => 300,          // 缓存 5 分钟；0 = 永不过期
    'cache_empty' => false,        // 是否缓存「检索为空」的结果
    // 'on_semantic_hit'   => function (string $index, string $id, float $score, string $query, array $results) {},
    // 'on_semantic_miss'  => function (string $index, string $query, array $options) {},
    // 'on_semantic_error' => function (\Throwable $e) {},
];

// ---------------------------------------------------------------------------
// 6. 打印当前配置（不发起任何网络请求）
// ---------------------------------------------------------------------------
echo "=== Milvus 配置概览 ===\n";
printf("base_uri    : %s\n", $milvusConfig['base_uri']);
printf("collection  : %s\n", $milvusConfig['collection']);
printf("dimension   : %d (metric %s, score_mode %s)\n",
    $milvusConfig['dimension'], $milvusConfig['metric_type'], $milvusConfig['score_mode']);
printf("token       : %s\n", $milvusConfig['token'] === '' ? '(空，未开鉴权)' : '(已设置)');
printf("embedder    : %s / %s\n", $embedderConfig['name'], $embedderConfig['model']);
printf("splitter    : chunk=%d overlap=%d, top_k=%d, min_score=%.2f\n",
    $knowledgeBaseConfig['splitter']['chunk_size'],
    $knowledgeBaseConfig['splitter']['chunk_overlap'],
    $knowledgeBaseConfig['top_k'],
    $knowledgeBaseConfig['min_score']);
printf("semantic    : threshold=%.2f, ttl=%ds, collection=%s\n",
    $semanticCacheConfig['threshold'],
    $semanticCacheConfig['ttl'],
    $semanticCacheConfig['vector_store']['collection']);

if (getenv('RUN') !== '1') {
    echo "\n[预览模式] 未连接 Milvus。设置 RUN=1 并提供 MILVUS_BASE_URI / SILICONFLOW_API_KEY / DEEPSEEK_API_KEY 后真跑。\n";
    exit(0);
}

if ($siliconKey === '' || $deepseekKey === '') {
    fwrite(STDERR, "缺少 SILICONFLOW_API_KEY 或 DEEPSEEK_API_KEY，无法真实运行。\n");
    exit(1);
}

// ---------------------------------------------------------------------------
// 7. 真跑：入库 → 检索 → 生成 → 语义缓存
// ---------------------------------------------------------------------------
$kb = RelayFactory::knowledgeBase($knowledgeBaseConfig);

echo "\n=== 1) 文档入库 ===\n";
$written = $kb->ingest([
    new Document(
        '退货政策：签收后 7 天内可无理由退货，商品需保持完好，运费由买家承担。',
        ['source' => 'policy/returns.md', 'category' => '售后']
    ),
    new Document(
        '发货时效：现货商品在付款后 24 小时内发出，遇大促顺延 48 小时。',
        ['source' => 'policy/shipping.md', 'category' => '物流']
    ),
]);
printf("写入切片数：%d（重复执行覆盖，不重复堆积）\n", $written);

echo "\n=== 2) 向量检索 ===\n";
$hits = $kb->search('几天内可以退货', ['top_k' => 3, 'min_score' => 0.3]);
foreach ($hits as $hit) {
    printf("  score=%.4f  source=%-20s %s\n",
        $hit['score'],
        isset($hit['metadata']['source']) ? $hit['metadata']['source'] : '-',
        mb_substr($hit['text'], 0, 40));
}

echo "\n=== 3) 带上下文的回答 ===\n";
$ai = AI::make($aiConfig);
$result = $ai->answerWithContext('几天内可以退货？');
echo $result['answer'], "\n";
printf("引用来源：%d 条\n", count($result['sources']));

echo "\n=== 4) 语义缓存命中率 ===\n";
$semanticCacheConfig['inner'] = function (string $query, array $options) use ($kb): array {
    return $kb->search($query, $options);
};
$cached = RelayFactory::semanticRetriever($semanticCacheConfig);
$cached->retrieve('几天内可以退货', ['top_k' => 3]);
$cached->retrieve('几天内能退货吗', ['top_k' => 3]);   // 近似问法，应命中
$stats = $cached->getStats();
printf("hits=%d misses=%d writes=%d errors=%d hit_rate=%.2f\n",
    $stats['hits'], $stats['misses'], $stats['writes'], $stats['errors'], $stats['hit_rate']);

// ---------------------------------------------------------------------------
// 8. 底层直用：只需要向量能力，不经过知识库 / AI 门面
// ---------------------------------------------------------------------------
// $store = new MilvusVectorStore($milvusConfig);
// $store->upsert('doc-1', [0.01, 0.02, /* ... 共 1024 维 ... */], ['text' => '...', 'index' => 'faq']);
// $rows  = $store->search([/* 查询向量 */], 5, 0.3);  // [['id'=>..., 'score'=>..., 'payload'=>[...]]]
// $store->delete('doc-1');
// $store->clear();                                    // 清空 collection 内全部实体

// ---------------------------------------------------------------------------
// 9. 框架配置文件形态
// ---------------------------------------------------------------------------
// Laravel：config/relay.php
//   'knowledge_base' => [
//       'embedder'     => ['name' => 'siliconflow', 'api_key' => env('SILICONFLOW_API_KEY'), ...],
//       'vector_store' => ['type' => 'milvus', 'base_uri' => env('MILVUS_BASE_URI', 'http://127.0.0.1:19530'), ...],
//   ],
//   使用：app(\Relay\AI::class)->askWithContext('...');
//
// Hyperf：config/autoload/relay.php
//   return ['relay' => ['providers' => [...], 'knowledge_base' => [...]]];
//   使用：注入 Relay\AI $ai（ConfigProvider 已自动注册）
//
// 原生 PHP：就是本文件第 0~7 节。
