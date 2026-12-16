<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Exceptions\RelayException;
use Relay\RelayFactory;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\HtmlLoader;
use Relay\Retrieval\MarkdownLoader;
use Relay\Retrieval\TextLoader;

final class DocumentLoaderTest extends TestCase
{
    /** @var string|null */
    private static ?string $tempDir = null;

    public static function tearDownAfterClass(): void
    {
        if (self::$tempDir === null || ! is_dir(self::$tempDir)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::$tempDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir(self::$tempDir);
        self::$tempDir = null;
    }

    // ------------------------------------------------------------------
    // MarkdownLoader
    // ------------------------------------------------------------------

    public function testMarkdownSplitsByHeadingsWithAncestorPaths(): void
    {
        $path = self::write('guide.md', <<<'MD'
# 用户手册

欢迎阅读。

## 快速开始

先安装依赖。

### 环境要求

PHP 7.4 以上。

## 常见问题

见 FAQ。
MD);

        $docs = (new MarkdownLoader())->load($path);

        // 4 sections: H1 root, 快速开始, 环境要求, 常见问题
        self::assertCount(4, $docs);

        self::assertSame(1, $docs[0]->metadata['level']);
        self::assertSame('用户手册', $docs[0]->metadata['title']);
        self::assertSame('用户手册', $docs[0]->metadata['heading_path']);
        self::assertSame('欢迎阅读。', $docs[0]->content);

        self::assertSame('快速开始', $docs[1]->metadata['title']);
        self::assertSame(2, $docs[1]->metadata['level']);
        self::assertSame('用户手册 > 快速开始', $docs[1]->metadata['heading_path']);
        self::assertSame('先安装依赖。', $docs[1]->content);

        self::assertSame('用户手册 > 快速开始 > 环境要求', $docs[2]->metadata['heading_path']);
        self::assertSame('PHP 7.4 以上。', $docs[2]->content);

        // 环境要求 must not leak into 常见问题's path (stack resets on level 2).
        self::assertSame('用户手册 > 常见问题', $docs[3]->metadata['heading_path']);
        self::assertSame('见 FAQ。', $docs[3]->content);
    }

    public function testMarkdownParsesFrontMatterAndIgnoresFencedHashes(): void
    {
        $path = self::write('doc.md', <<<'MD'
---
title: 退货政策
category: 售后
---

# 正文

以下是代码示例：

```markdown
# 这不是标题
```

真正的段落内容。
MD);

        $docs = (new MarkdownLoader())->load($path);

        // Front matter merged into metadata; fenced "# 这不是标题" must NOT
        // start a section, so the fenced line stays inside section #0's body.
        self::assertCount(1, $docs);
        // Front-matter title wins over the heading text; the heading still
        // shows up in heading_path.
        self::assertSame('退货政策', $docs[0]->metadata['title']);
        self::assertSame('售后', $docs[0]->metadata['category']);
        self::assertSame('正文', $docs[0]->metadata['heading_path']);
        self::assertStringContainsString('# 这不是标题', $docs[0]->content);
        self::assertStringContainsString('真正的段落内容。', $docs[0]->content);
    }

    public function testMarkdownSkipsEmptySectionsAndCarriesSource(): void
    {
        $path = self::write('empty.md', "# A\n\n## B\n\n有内容。\n\n## C\n");

        $docs = (new MarkdownLoader())->load($path);

        // A and C have no body -> skipped; only B remains.
        self::assertCount(1, $docs);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame('有内容。', $docs[0]->content);
        self::assertSame(0, $docs[0]->metadata['section_index']);
    }

    public function testMarkdownMissingFileThrows(): void
    {
        $this->expectException(RelayException::class);
        (new MarkdownLoader())->load('/nonexistent/doc.md');
    }

    // ------------------------------------------------------------------
    // HtmlLoader
    // ------------------------------------------------------------------

    public function testHtmlStripsTagsScriptsAndDecodesEntities(): void
    {
        $path = self::write('page.html', <<<'HTML'
<!doctype html>
<html><head><title>退货说明</title>
<script>alert("should vanish");</script>
<style>.x { color: red; }</style>
</head>
<body>
<h1>退货政策</h1>
<p>签收后 7 天内可退，&amp; 运费买家承担。</p>
<div>客服时间：9:00-18:00</div>
<!-- 注释也消失 -->
</body></html>
HTML);

        $docs = (new HtmlLoader())->load($path);

        self::assertCount(1, $docs);
        self::assertSame('退货说明', $docs[0]->metadata['title']);
        $content = $docs[0]->content;
        self::assertStringContainsString('签收后 7 天内可退，& 运费买家承担。', $content);
        self::assertStringContainsString('客服时间：9:00-18:00', $content);
        self::assertStringNotContainsString('alert', $content);
        self::assertStringNotContainsString('color: red', $content);
        self::assertStringNotContainsString('注释也消失', $content);
        self::assertStringNotContainsString('<', $content);
    }

    public function testHtmlEmptyDocumentReturnsEmptyList(): void
    {
        $path = self::write('blank.html', '<html><body></body></html>');
        self::assertSame([], (new HtmlLoader())->load($path));
    }

    public function testHtmlMissingFileThrows(): void
    {
        $this->expectException(RelayException::class);
        (new HtmlLoader())->load('/nonexistent/page.html');
    }

    // ------------------------------------------------------------------
    // TextLoader
    // ------------------------------------------------------------------

    public function testTextLoaderReturnsSingleDocumentWithMetadata(): void
    {
        $path = self::write('notes.txt', "第一行。\n第二行。\n");
        $docs = (new TextLoader(['category' => 'notes']))->load($path);

        self::assertCount(1, $docs);
        // Raw file content is preserved as-is (trailing newline included).
        self::assertSame("第一行。\n第二行。\n", $docs[0]->content);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame('notes', $docs[0]->metadata['category']);
    }

    public function testTextLoaderEmptyFileReturnsEmptyList(): void
    {
        self::assertSame([], (new TextLoader())->load(self::write('blank.txt', "  \n\t\n")));
    }

    // ------------------------------------------------------------------
    // DirectoryLoader
    // ------------------------------------------------------------------

    public function testDirectoryWalksTreeAndDispatchesByExtension(): void
    {
        $tree = self::tempDir().'/tree1';
        self::write('tree1/readme.md', "# 入口\n\n总览页。\n");
        self::write('tree1/faq.html', '<html><body><p>常见问答。</p></body></html>');
        self::write('tree1/policy.txt', '政策全文。');
        self::write('tree1/logo.png', 'not really a png');
        self::write('tree1/nested/deep.md', "# 深层\n\n深层内容。\n");

        $docs = (new DirectoryLoader())->load($tree);

        // md -> 1 section each (2 files), html -> 1, txt -> 1; .png skipped.
        self::assertCount(4, $docs);
        $sources = array_map(static function ($doc): string {
            return isset($doc->metadata['source']) ? (string) $doc->metadata['source'] : '';
        }, $docs);
        // Deterministic order: faq.html < nested/deep.md < policy.txt < readme.md
        self::assertStringEndsWith('faq.html', $sources[0]);
        self::assertStringEndsWith('nested'.DIRECTORY_SEPARATOR.'deep.md', $sources[1]);
        self::assertStringEndsWith('policy.txt', $sources[2]);
        self::assertStringEndsWith('readme.md', $sources[3]);
        self::assertSame('常见问答。', $docs[0]->content);
        self::assertSame('深层内容。', $docs[1]->content);
        self::assertSame('政策全文。', $docs[2]->content);
        self::assertSame('总览页。', $docs[3]->content);
    }

    public function testDirectoryRecursiveFalseOnlyTopLevel(): void
    {
        $tree = self::tempDir().'/tree2';
        self::write('tree2/top.md', "# 顶层\n\n顶层内容。\n");
        self::write('tree2/nested/deep.md', "# 深层\n\n深层内容。\n");

        $flat = (new DirectoryLoader(null, null, false))->load($tree);
        self::assertCount(1, $flat);
        self::assertStringContainsString('顶层内容。', $flat[0]->content);

        $deep = (new DirectoryLoader(null, null, true))->load($tree);
        self::assertCount(2, $deep);
    }

    public function testDirectoryCustomExtensionMap(): void
    {
        $tree = self::tempDir().'/tree3';
        self::write('tree3/a.markdown', "# A\n\nA 内容。\n");
        self::write('tree3/b.md', "# B\n\nB 内容。\n");

        $docs = (new DirectoryLoader(['markdown' => 'markdown']))->load($tree);
        self::assertCount(1, $docs);   // plain .md not in the custom map
        self::assertStringContainsString('A 内容。', $docs[0]->content);
    }

    public function testDirectoryMissingDirThrows(): void
    {
        $this->expectException(RelayException::class);
        (new DirectoryLoader())->load('/nonexistent/directory');
    }

    // ------------------------------------------------------------------
    // RelayFactory::documentLoader()
    // ------------------------------------------------------------------

    public function testFactoryBuildsEachLoaderType(): void
    {
        self::assertInstanceOf(TextLoader::class, RelayFactory::documentLoader(['type' => 'text']));
        self::assertInstanceOf(MarkdownLoader::class, RelayFactory::documentLoader(['type' => 'markdown']));
        self::assertInstanceOf(HtmlLoader::class, RelayFactory::documentLoader(['type' => 'html']));
        self::assertInstanceOf(DirectoryLoader::class, RelayFactory::documentLoader(['type' => 'directory']));
        self::assertInstanceOf(MarkdownLoader::class, RelayFactory::documentLoader(['type' => 'md']));
    }

    public function testFactoryPassesThroughLoaderInstanceAndRejectsUnknownType(): void
    {
        $loader = new MarkdownLoader();
        self::assertSame($loader, RelayFactory::documentLoader(['loader' => $loader]));

        $this->expectException(RelayException::class);
        RelayFactory::documentLoader(['type' => 'excel']);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    private static function tempDir(): string
    {
        if (self::$tempDir === null) {
            $dir = sys_get_temp_dir().'/relay-loader-test-'.getmypid();
            if (! is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            self::$tempDir = $dir;
        }

        return self::$tempDir;
    }

    private static function write(string $relative, string $content): string
    {
        $path = self::tempDir().'/'.$relative;
        $dir = \dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        self::assertNotFalse(\file_put_contents($path, $content));

        return $path;
    }
}
