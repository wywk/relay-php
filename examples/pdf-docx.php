<?php

declare(strict_types=1);

/**
 * PDF / DOCX loader bridge demo — fully offline, no external packages.
 *
 * Uses custom `extractor` callables so you can see the document shape without
 * installing smalot/pdfparser or phpoffice/phpword. In production simply omit
 * `extractor` and rely on the driver chain:
 *
 *   PDF : composer require smalot/pdfparser   OR   apt install poppler-utils
 *   DOCX: composer require phpoffice/phpword
 *
 * Run with: php examples/pdf-docx.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Retrieval\DocxLoader;
use Relay\Retrieval\PdfLoader;

$dir = sys_get_temp_dir().'/relay-pdf-docx-demo-'.bin2hex(random_bytes(4));
mkdir($dir, 0777, true);
$pdfPath = $dir.'/handbook.pdf';
$docxPath = $dir.'/policy.docx';
file_put_contents($pdfPath, '%PDF-1.4 fake');
file_put_contents($docxPath, 'PK fake docx');

try {
    // --- PDF: page-split with an injected extractor ---
    $pdf = new PdfLoader(['category' => 'handbook'], [
        'extractor' => static function (string $path): array {
            return [
                "员工手册\n\n欢迎加入。",
                "第二章 考勤\n\n工作日 9:00-18:00。",
            ];
        },
    ]);

    echo "--- PDF pages ---\n";
    foreach ($pdf->load($pdfPath) as $doc) {
        echo sprintf(
            "[page %d/%d] %s\n",
            $doc->metadata['page'],
            $doc->metadata['page_count'],
            str_replace("\n", ' / ', $doc->content)
        );
    }

    // --- PDF: whole file as one Document ---
    $merged = new PdfLoader([], [
        'split_pages' => false,
        'extractor' => static function (): string {
            return "第一页\f第二页";
        },
    ]);
    $whole = $merged->load($pdfPath);
    echo "\n--- PDF merged ---\n";
    echo $whole[0]->content."\n";

    // --- DOCX: bridge to phpword or custom extractor ---
    $docx = new DocxLoader(['category' => 'policy'], [
        'extractor' => static function (string $path): string {
            return "报销制度\n\n差旅发票需在 30 天内提交。";
        },
    ]);
    echo "\n--- DOCX ---\n";
    foreach ($docx->load($docxPath) as $doc) {
        echo $doc->metadata['source'].' ('.$doc->metadata['category'].")\n".$doc->content."\n";
    }

    echo "\n--- production snippets ---\n";
    echo "PDF  (smalot):   new PdfLoader();                       // auto-detects Smalot\\PdfParser\\Parser\n";
    echo "PDF  (poppler):  new PdfLoader([], ['driver' => 'pdftotext']);\n";
    echo "DOCX (phpword):  new DocxLoader();                      // auto-detects PhpOffice\\PhpWord\\IOFactory\n";
} finally {
    @unlink($pdfPath);
    @unlink($docxPath);
    @rmdir($dir);
}
