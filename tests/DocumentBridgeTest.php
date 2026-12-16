<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;
use Relay\RelayFactory;
use Relay\Retrieval\DocxLoader;
use Relay\Retrieval\PdfLoader;

final class DocumentBridgeTest extends TestCase
{
    /** @var string|null */
    private static ?string $tempDir = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$tempDir === null || ! is_dir(self::$tempDir)) {
            return;
        }
        foreach (glob(self::$tempDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir(self::$tempDir);
        self::$tempDir = null;
    }

    public function testPdfLoaderSplitsPagesWithInjectedExtractor(): void
    {
        $path = self::writeFile('pages.pdf', '%PDF-fake');

        $loader = new PdfLoader(['category' => 'manual'], [
            'extractor' => static function (string $source): array {
                return [" 第一页内容 \r\n", "   \n", '第三页内容'];
            },
        ]);
        $docs = $loader->load($path);

        self::assertCount(2, $docs);
        self::assertSame('第一页内容', $docs[0]->content);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame('manual', $docs[0]->metadata['category']);
        self::assertSame(1, $docs[0]->metadata['page']);
        self::assertSame(3, $docs[0]->metadata['page_count']);
        self::assertSame('第三页内容', $docs[1]->content);
        self::assertSame(3, $docs[1]->metadata['page']);
        self::assertSame(3, $docs[1]->metadata['page_count']);
    }

    public function testPdfLoaderStringFormFeedAndMergeMode(): void
    {
        $path = self::writeFile('formfeed.pdf', '%PDF-fake');
        $extractor = static function (string $source): string {
            return "page one\fpage two";
        };

        $pages = (new PdfLoader([], ['extractor' => $extractor]))->load($path);
        self::assertCount(2, $pages);
        self::assertSame(1, $pages[0]->metadata['page']);
        self::assertSame(2, $pages[0]->metadata['page_count']);
        self::assertSame('page two', $pages[1]->content);

        $merged = (new PdfLoader(['split' => 'x'], [
            'extractor' => $extractor,
            'split_pages' => false,
        ]))->load($path);
        self::assertCount(1, $merged);
        self::assertSame("page one\n\npage two", $merged[0]->content);
        self::assertSame(2, $merged[0]->metadata['page_count']);
        self::assertArrayNotHasKey('page', $merged[0]->metadata);
        self::assertSame('x', $merged[0]->metadata['split']);
    }

    public function testPdfLoaderEmptyAndInvalidExtractorHandling(): void
    {
        $path = self::writeFile('empty.pdf', '%PDF-fake');

        self::assertSame([], (new PdfLoader([], [
            'extractor' => static function (): array {
                return ["  \n", ''];
            },
        ]))->load($path));

        try {
            (new PdfLoader([], [
                'extractor' => static function () {
                    return 123;
                },
            ]))->load($path);
            self::fail('Expected invalid extractor result to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('string or a list', $e->getMessage());
        }

        try {
            (new PdfLoader([], [
                'extractor' => static function (): array {
                    throw new \RuntimeException('extract failed');
                },
            ]))->load($path);
            self::fail('Expected extractor exception to be wrapped.');
        } catch (RelayException $e) {
            self::assertStringContainsString('custom extractor failed', $e->getMessage());
            self::assertStringContainsString('extract failed', $e->getMessage());
        }

        try {
            (new PdfLoader())->load($path.'-missing');
            self::fail('Expected missing file error.');
        } catch (RelayException $e) {
            self::assertStringContainsString('cannot read', $e->getMessage());
        }
    }

    public function testPdfLoaderValidationAndDriverErrors(): void
    {
        $path = self::writeFile('validation.pdf', '%PDF-fake');

        try {
            new PdfLoader([], ['driver' => 'ghost']);
            self::fail('Expected driver validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('driver', $e->getMessage());
        }
        try {
            new PdfLoader([], ['extractor' => 'not-a-callable']);
            self::fail('Expected extractor validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('extractor', $e->getMessage());
        }
        try {
            new PdfLoader([], ['timeout' => 0]);
            self::fail('Expected timeout validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('timeout', $e->getMessage());
        }

        if (! class_exists('Smalot\\PdfParser\\Parser')) {
            try {
                (new PdfLoader([], ['driver' => 'smalot']))->load($path);
                self::fail('Expected missing smalot error.');
            } catch (RelayException $e) {
                self::assertStringContainsString('smalot/pdfparser', $e->getMessage());
            }
        }

        try {
            (new PdfLoader([], ['driver' => 'pdftotext', 'pdftotext_bin' => '/nonexistent/pdftotext']))->load($path);
            self::fail('Expected missing pdftotext binary error.');
        } catch (RelayException $e) {
            self::assertStringContainsString('was not found', $e->getMessage());
        }
    }

    public function testPdfLoaderCliDriverUsesFakePdftotextScript(): void
    {
        $path = self::writeFile('cli.pdf', '%PDF-fake');
        $bin = self::writeFile('fake-pdftotext.sh', "#!/bin/sh\nprintf 'CLI page one\\fCLI page two\\f'\nexit 0\n");
        @chmod($bin, 0755);

        $docs = (new PdfLoader([], [
            'driver' => 'pdftotext',
            'pdftotext_bin' => $bin,
        ]))->load($path);

        self::assertCount(2, $docs);
        self::assertSame('CLI page one', $docs[0]->content);
        self::assertSame(1, $docs[0]->metadata['page']);
        self::assertSame(2, $docs[0]->metadata['page_count']);
        self::assertSame('CLI page two', $docs[1]->content);

        $failing = self::writeFile('fake-pdftotext-fail.sh', "#!/bin/sh\necho 'boom' >&2\nexit 3\n");
        @chmod($failing, 0755);
        try {
            (new PdfLoader([], ['driver' => 'pdftotext', 'pdftotext_bin' => $failing]))->load($path);
            self::fail('Expected pdftotext failure to be reported.');
        } catch (RelayException $e) {
            self::assertStringContainsString('pdftotext failed', $e->getMessage());
            self::assertStringContainsString('boom', $e->getMessage());
        }
    }

    public function testDocxLoaderExtractsWithInjectedExtractorAndValidates(): void
    {
        $path = self::writeFile('sample.docx', 'PK-fake-docx');

        $docs = (new DocxLoader(['category' => 'hr'], [
            'extractor' => static function (string $source): string {
                return "  员工手册\r\n\r\n\r\n第一章 总则  ";
            },
        ]))->load($path);

        self::assertCount(1, $docs);
        self::assertSame("员工手册\n\n第一章 总则", $docs[0]->content);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame('hr', $docs[0]->metadata['category']);

        self::assertSame([], (new DocxLoader([], [
            'extractor' => static function (): string {
                return "  \n\n ";
            },
        ]))->load($path));

        try {
            (new DocxLoader([], [
                'extractor' => static function () {
                    return ['not', 'a', 'string'];
                },
            ]))->load($path);
            self::fail('Expected non-string extractor result to be rejected.');
        } catch (RelayException $e) {
            self::assertStringContainsString('must return a string', $e->getMessage());
        }

        try {
            (new DocxLoader([], ['extractor' => 'nope']));
            self::fail('Expected extractor validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('extractor', $e->getMessage());
        }
        try {
            new DocxLoader([], ['driver' => 'ghost']);
            self::fail('Expected driver validation.');
        } catch (RelayException $e) {
            self::assertStringContainsString('driver', $e->getMessage());
        }

        if (! class_exists('PhpOffice\\PhpWord\\IOFactory')) {
            try {
                (new DocxLoader())->load($path);
                self::fail('Expected missing phpword error.');
            } catch (RelayException $e) {
                self::assertStringContainsString('phpoffice/phpword', $e->getMessage());
            }
        }
    }

    public function testFactoryBuildsPdfAndDocxLoaders(): void
    {
        $pdf = self::writeFile('factory.pdf', '%PDF-fake');
        $docx = self::writeFile('factory.docx', 'PK-fake');

        $pdfDocs = RelayFactory::documentLoader([
            'type' => 'pdf',
            'metadata' => ['category' => 'manual'],
            'split_pages' => false,
            'extractor' => static function (): string {
                return "factory pdf\fignored";
            },
        ])->load($pdf);
        self::assertCount(1, $pdfDocs);
        self::assertSame("factory pdf\n\nignored", $pdfDocs[0]->content);
        self::assertSame('manual', $pdfDocs[0]->metadata['category']);

        $docxDocs = RelayFactory::documentLoader([
            'type' => 'word',
            'extractor' => static function (): string {
                return 'factory docx';
            },
        ])->load($docx);
        self::assertCount(1, $docxDocs);
        self::assertInstanceOf(Document::class, $docxDocs[0]);
        self::assertSame('factory docx', $docxDocs[0]->content);

        try {
            RelayFactory::documentLoader(['type' => 'exotic']);
            self::fail('Expected unknown loader type error.');
        } catch (RelayException $e) {
            self::assertStringContainsString('pdf', $e->getMessage());
            self::assertStringContainsString('docx', $e->getMessage());
        }
    }

    private static function tempDir(): string
    {
        if (self::$tempDir === null) {
            $dir = sys_get_temp_dir().'/relay-doc-bridge-'.bin2hex(random_bytes(4));
            if (! @mkdir($dir, 0777, true) && ! is_dir($dir)) {
                throw new \RuntimeException('Cannot create temp dir: '.$dir);
            }
            self::$tempDir = $dir;
        }

        return self::$tempDir;
    }

    private static function writeFile(string $name, string $content): string
    {
        $path = self::tempDir().'/'.$name;
        file_put_contents($path, $content);

        return $path;
    }
}
