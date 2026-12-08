<?php

declare(strict_types=1);

/**
 * 全本地、零 key 的 RAG 示例（Ollama）。
 *
 * 运行前需先启动 Ollama 并拉取模型：
 *   ollama serve
 *   ollama pull qwen2.5
 *   ollama pull bge-m3
 *
 * 本示例会真实调用本地 Ollama（http://127.0.0.1:11434）。
 */
require __DIR__.'/../vendor/autoload.php';

use Relay\AI;
use Relay\RelayFactory;

$baseUri = getenv('OLLAMA_BASE_URI') ?: 'http://127.0.0.1:11434';

echo "== Ollama 全本地 RAG ==\n\n";

// 1) 生成模型：一行接入，无需 key
$ai = AI::ollama('qwen2.5', [
    'base_uri' => $baseUri.'/v1',
    'timeout' => 120,
]);
echo "生成模型：{$ai->model()} @ {$baseUri}\n";

// 2) 向量化模型：bge-m3（根地址 → 走原生 /api/embed）
$kb = RelayFactory::knowledgeBase([
    'embedder' => [
        'type' => 'ollama',
        'name' => 'ollama',
        'base_uri' => $baseUri,
        'model' => 'bge-m3',
        'timeout' => 120,
    ],
    'splitter' => ['type' => 'character', 'chunk_size' => 500, 'chunk_overlap' => 50],
    'index' => 'ollama-demo',
]);

$kb->ingest([
    new \Relay\DTO\Document('退货需在签收后 7 天内申请，运费由卖家承担。', ['title' => '退货政策']),
    new \Relay\DTO\Document('订单使用顺丰发货，通常 2-3 天送达。', ['title' => '物流时效']),
]);
echo "知识库：已入库 {$kb->documents()} 个切片\n\n";

// 3) 带上知识库提问
$ai = $ai->withKnowledgeBase($kb);
$result = $ai->answerWithContext('退货期限是多久？运费谁承担？', null, null, [], [
    'locale' => 'zh',
    'on_empty' => 'refuse',
]);

echo "问题：退货期限是多久？运费谁承担？\n";
echo "回答：{$result['answer']}\n\n";
echo "来源：\n";
foreach ($result['sources'] as $i => $source) {
    $title = $source['metadata']['title'] ?? '未知';
    echo sprintf("  [%d] %s\n", $i + 1, $title);
}

echo "\n提示：本示例需要本地 Ollama 服务，未启动时会报连接错误。\n";
