<?php

declare(strict_types=1);

/**
 * RAG 进阶四件套（完全离线，无需 API key）：
 *  1. 查询改写（自定义生成器，无额外模型调用）
 *  2. 元数据过滤
 *  3. 引用面包屑
 *  4. Prompt Injection 隔离（<sources> 包裹 + 强化 system 指令）
 *
 * 运行：php examples/rag-advanced.php
 */
require __DIR__.'/../vendor/autoload.php';

use Relay\AI;
use Relay\Context\ContextPacker;
use Relay\Retrieval\ClosureRetriever;
use Relay\Retrieval\MetadataFilterRetriever;
use Relay\Retrieval\QueryRewriter;
use Relay\Retrieval\RewritingRetriever;

echo "== RAG 进阶四件套（离线）==\n\n";

// 一批带 metadata 的模拟检索结果
$corpus = [
    ['id' => '1', 'text' => '签收后 7 天内可申请退货，运费由卖家承担。', 'metadata' => ['title' => '退货政策', 'section' => '时效', 'category' => 'faq']],
    ['id' => '2', 'text' => '顺丰发货，通常 2-3 天送达。', 'metadata' => ['title' => '物流说明', 'section' => '时效', 'category' => 'faq']],
    ['id' => '3', 'text' => '会员享 95 折。', 'metadata' => ['title' => '会员权益', 'category' => 'promo']],
];

// 1) 查询改写：把追问补全为独立问题
$base = new ClosureRetriever(static function (string $q, array $o) use ($corpus): array {
    // 简单模拟：问题里带"退货"就返回 faq 行
    return strpos($q, '退货') !== false ? array_slice($corpus, 0, 2) : [];
});
$rewriter = new QueryRewriter(static function (string $q, array $h): string {
    return '退货政策 '.$q;
});
$retriever = new RewritingRetriever($base, $rewriter);
$rows = $retriever->retrieve('它多久？', ['history' => [['role' => 'user', 'content' => '退货']]]);
echo "1) 查询改写\n";
echo '   改写后：'.$retriever->lastQuery().'  命中 '.count($rows)." 条\n";

// 2) 元数据过滤：只要 faq 类
$filtered = new MetadataFilterRetriever(
    new ClosureRetriever(static function () use ($corpus): array {
        return $corpus;
    }),
    ['where' => ['category' => 'faq'], 'top_k' => 5, 'over_fetch' => 4]
);
$kept = $filtered->retrieve('任意');
echo "\n2) 元数据过滤（category=faq）\n";
echo '   保留 '.count($kept)." 条：".implode(', ', array_column($kept, 'id'))."\n";

// 3) + 4) 面包屑 + 注入隔离
$packed = ContextPacker::pack($kept, [
    'show_source' => true,
    'wrap_sources' => true,
]);
echo "\n3) 引用面包屑 + 4) <sources> 注入隔离\n";
echo $packed['context']."\n";

echo "\n默认 system 指令（节选）：\n";
$ref = new \ReflectionMethod(AI::class, 'contextSystemPrompt');
$ref->setAccessible(true);
echo '   '.$ref->invoke(null, 'zh')."\n";

echo "\n完成。组合与配置见 docs/rag/advanced.md。\n";
