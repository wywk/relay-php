<?php

declare(strict_types=1);

/**
 * JsonLoader / CsvLoader example — fully offline, no API key.
 *
 * Shows:
 *  - JSON array of records → one Document per record ("key: value" lines)
 *  - text_field / id_field / metadata_fields
 *  - JSONL (one JSON value per line)
 *  - CSV with header, quoted newlines, custom delimiter and GBK conversion
 *
 * Run with: php examples/structured-loaders.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\RelayFactory;

$dir = sys_get_temp_dir().'/relay_structured_example_'.getmypid();
if (! is_dir($dir)) {
    mkdir($dir, 0777, true);
}

try {
    // 1. JSON array of FAQ records; "answer" is the text, "id" becomes metadata['id'].
    $faqPath = $dir.'/faq.json';
    file_put_contents($faqPath, json_encode([
        ['id' => 'faq-1', 'question' => '怎么退货？', 'answer' => '签收后 7 天内可联系客服申请退货。', 'category' => '售后'],
        ['id' => 'faq-2', 'question' => '多久到账？', 'answer' => '寄回验收后 3 个工作日内原路退款。', 'category' => '售后'],
    ], JSON_UNESCAPED_UNICODE));

    $loader = RelayFactory::documentLoader([
        'type' => 'json',
        'metadata' => ['source_type' => 'faq'],
        'text_field' => 'answer',
        'id_field' => 'id',
        'metadata_fields' => ['category'],
    ]);
    $docs = $loader->load($faqPath);
    echo "== JSON with text_field/id_field ==\n";
    foreach ($docs as $doc) {
        echo '  ['.$doc->metadata['record_index'].'] id='.$doc->metadata['id']
            .' category='.$doc->metadata['category'].' content='.$doc->content."\n";
    }

    // 2. JSONL: one object per line, rendered as "key: value" lines.
    $jsonlPath = $dir.'/products.jsonl';
    file_put_contents($jsonlPath, "{\"sku\":\"A-1\",\"name\":\"保温杯\",\"price\":89}\n\n{\"sku\":\"B-2\",\"name\":\"背包\",\"price\":199}\n");
    $jsonlDocs = RelayFactory::documentLoader(['type' => 'jsonl'])->load($jsonlPath);
    echo "\n== JSONL ==\n";
    foreach ($jsonlDocs as $doc) {
        echo "  doc {$doc->metadata['record_index']}:\n    ".str_replace("\n", "\n    ", $doc->content)."\n";
    }

    // 3. CSV with a quoted newline and a custom delimiter.
    $csvPath = $dir.'/tickets.csv';
    file_put_contents($csvPath, "id;title;note\nT-1;无法登录;\"浏览器提示\n密码错误\"\nT-2;退款慢;\n");
    $csvDocs = RelayFactory::documentLoader([
        'type' => 'csv',
        'delimiter' => ';',
        'id_field' => 'id',
        'metadata_fields' => ['title'],
    ])->load($csvPath);
    echo "\n== CSV ==\n";
    foreach ($csvDocs as $doc) {
        echo '  row '.$doc->metadata['row_index'].' id='.$doc->metadata['id']
            .' title='.$doc->metadata['title']."\n    ".str_replace("\n", "\n    ", $doc->content)."\n";
    }

    // 4. GBK CSV converted to UTF-8 on read.
    $utf8 = "姓名,城市\n张三,北京\n";
    $gbk = function_exists('mb_convert_encoding')
        ? mb_convert_encoding($utf8, 'GBK', 'UTF-8')
        : iconv('UTF-8', 'GBK', $utf8);
    $gbkPath = $dir.'/people.csv';
    file_put_contents($gbkPath, (string) $gbk);
    $gbkDocs = RelayFactory::documentLoader([
        'type' => 'csv',
        'input_encoding' => 'GBK',
    ])->load($gbkPath);
    echo "\n== CSV GBK -> UTF-8 ==\n  ".str_replace("\n", "\n  ", $gbkDocs[0]->content)."\n";

    echo "\nDirectoryLoader stays opt-in for new types:\n";
    echo "  new DirectoryLoader(['json' => 'json', 'csv' => 'csv', 'md' => 'markdown'])\n";
} finally {
    foreach (glob($dir.'/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($dir);
}
