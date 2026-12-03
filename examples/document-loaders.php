<?php

declare(strict_types=1);

/**
 * 文档加载器：文件 → 语义分段 → Document，喂给知识库入库。
 *
 * 完全离线可跑 —— 示例在临时目录生成样例 Markdown / HTML / TXT，
 * 用四个加载器逐个加载并打印分段结果；入库部分代码放在注释里。
 *
 * 运行：php examples/document-loaders.php
 * 不需要任何 API key。
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\DTO\Document;
use Relay\RelayFactory;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\HtmlLoader;
use Relay\Retrieval\MarkdownLoader;
use Relay\Retrieval\TextLoader;

$dir = sys_get_temp_dir().'/relay-loaders-demo-'.getmypid();
if (! is_dir($dir)) {
    mkdir($dir, 0777, true);
}

// ---------- 生成样例文件 ----------
file_put_contents($dir.'/guide.md', <<<MD
---
title: 售后手册
owner: 客服部
---

# 售后手册

本手册覆盖退货与物流政策。

## 退货政策

签收后 7 天内可无理由退货，商品需保持完好。

## 物流时效

现货商品付款后 24 小时内发出。

### 大促说明

大促期间顺延 48 小时。
MD);

file_put_contents($dir.'/notice.html', <<<'HTML'
<html><head><title>服务公告</title></head>
<body>
<script>track("should vanish");</script>
<h1>服务公告</h1>
<p>系统将于周日 02:00 &ndash; 04:00 维护。</p>
</body></html>
HTML);

file_put_contents($dir.'/notes.txt', "内部备忘：季度复盘安排在下周一。\n");
file_put_contents($dir.'/logo.png', 'fake binary');

// ---------- 1. MarkdownLoader：按标题切分，带祖先链 ----------
echo "=== 1) MarkdownLoader（front matter + 标题切分） ===\n";
$sections = (new MarkdownLoader())->load($dir.'/guide.md');
foreach ($sections as $doc) {
    printf("  [%d] %-30s %s\n",
        $doc->metadata['level'] ?? 0,
        $doc->metadata['heading_path'] ?? '(intro)',
        $doc->content);
}
echo "  front matter 已并入 metadata：title=".($sections[0]->metadata['title'] ?? '-')
    ." owner=".($sections[0]->metadata['owner'] ?? '-')."\n";

// ---------- 2. HtmlLoader：剥标签提正文 ----------
echo "\n=== 2) HtmlLoader（剥 script/style/标签/实体） ===\n";
$htmlDocs = (new HtmlLoader())->load($dir.'/notice.html');
printf("  title=%s\n  content=%s\n",
    $htmlDocs[0]->metadata['title'] ?? '-',
    $htmlDocs[0]->content);

// ---------- 3. TextLoader：整个文件一个 Document ----------
echo "\n=== 3) TextLoader（整文件单段） ===\n";
$textDocs = (new TextLoader(['category' => 'internal']))->load($dir.'/notes.txt');
printf("  content=%s metadata=%s\n", trim($textDocs[0]->content), json_encode($textDocs[0]->metadata, JSON_UNESCAPED_UNICODE));

// ---------- 4. DirectoryLoader：整个目录按扩展名分发 ----------
echo "\n=== 4) DirectoryLoader（目录树，.png 被跳过） ===\n";
$all = (new DirectoryLoader())->load($dir);
printf("  共加载 %d 个分段：\n", count($all));
foreach ($all as $doc) {
    printf("    %-46s %s\n",
        isset($doc->metadata['source']) ? basename((string) $doc->metadata['source']) : '-',
        mb_substr(str_replace("\n", ' ', $doc->content), 0, 24).'…');
}

// ---------- 5. 配置化构建（框架无关） ----------
echo "\n=== 5) RelayFactory::documentLoader() ===\n";
$loader = RelayFactory::documentLoader(['type' => 'markdown', 'metadata' => ['kb' => 'demo']]);
printf("  type=markdown -> %s\n", get_class($loader));

// ---------- 6. 接入知识库（需要 embedder，见注释） ----------
echo "\n=== 6) 入库用法（注释示例） ===\n";
echo <<<PHP
    \$kb = RelayFactory::knowledgeBase([
        'embedder'     => ['name' => 'siliconflow', 'api_key' => \$key,
                           'base_uri' => 'https://api.siliconflow.cn/v1', 'model' => 'BAAI/bge-m3'],
        'vector_store' => ['type' => 'milvus', 'base_uri' => \$milvusUri, 'token' => \$token,
                           'collection' => 'kb_docs', 'dimension' => 1024],
        'index'        => 'docs',
    ]);
    // 加载器产出的分段已经带 source / heading_path 元数据，
    // 入库后检索结果可直接引用出处。
    \$kb->ingest((new MarkdownLoader())->load(\$dir.'/guide.md'));
    // 目录一把梭：
    \$kb->ingest((new DirectoryLoader())->load('/path/to/docs'));
PHP;
echo "\n";

// 清理临时文件
$files = glob($dir.'/*') ?: [];
foreach ($files as $f) {
    @unlink($f);
}
@rmdir($dir);
