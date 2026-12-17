<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Exceptions\RelayException;
use Relay\RelayFactory;
use Relay\Retrieval\CsvLoader;
use Relay\Retrieval\DirectoryLoader;
use Relay\Retrieval\JsonLoader;

final class StructuredLoaderTest extends TestCase
{
    /** @var list<string> */
    private array $files = [];

    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
        foreach ($this->dirs as $dir) {
            if (is_dir($dir)) {
                foreach (glob($dir.'/*') ?: [] as $child) {
                    @unlink($child);
                }
                @rmdir($dir);
            }
        }
        $this->files = [];
        $this->dirs = [];
    }

    public function testJsonArrayOfRecordsRendersFieldsAndMetadata(): void
    {
        $path = $this->tempFile(json_encode([
            [
                'name' => 'Alice',
                'age' => 30,
                'tags' => ['vip', 'beta'],
                'note' => '',
            ],
            [
                'name' => 'Bob',
                'age' => 41,
                'meta' => ['city' => '上海'],
            ],
        ], JSON_UNESCAPED_UNICODE));

        $docs = (new JsonLoader(['category' => 'people']))->load($path);

        self::assertCount(2, $docs);
        self::assertSame("name: Alice\nage: 30\ntags: [\"vip\",\"beta\"]", $docs[0]->content);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame(0, $docs[0]->metadata['record_index']);
        self::assertSame('people', $docs[0]->metadata['category']);

        self::assertSame("name: Bob\nage: 41\nmeta: {\"city\":\"上海\"}", $docs[1]->content);
        self::assertSame(1, $docs[1]->metadata['record_index']);
    }

    public function testJsonSingleObjectAndScalarArray(): void
    {
        $objectPath = $this->tempFile('{"title":"Hi","body":"World"}');
        $docs = (new JsonLoader())->load($objectPath);
        self::assertCount(1, $docs);
        self::assertSame("title: Hi\nbody: World", $docs[0]->content);
        self::assertSame(0, $docs[0]->metadata['record_index']);

        $scalarPath = $this->tempFile('["a","b"]');
        $scalars = (new JsonLoader())->load($scalarPath);
        self::assertCount(2, $scalars);
        self::assertSame('a', $scalars[0]->content);
        self::assertSame('b', $scalars[1]->content);
        self::assertSame([0, 1], [$scalars[0]->metadata['record_index'], $scalars[1]->metadata['record_index']]);
    }

    public function testJsonTextFieldIdFieldAndMetadataFields(): void
    {
        $path = $this->tempFile(json_encode([
            ['id' => 'doc-1', 'text' => 'hello', 'title' => 'T', 'secret' => 'x'],
            ['id' => 'doc-2', 'text' => 'bye', 'title' => ''],
        ]));

        $docs = (new JsonLoader([], [
            'text_field' => 'text',
            'id_field' => 'id',
            'metadata_fields' => ['title'],
        ]))->load($path);

        self::assertCount(2, $docs);
        self::assertSame('hello', $docs[0]->content);
        self::assertSame('doc-1', $docs[0]->metadata['id']);
        self::assertSame('T', $docs[0]->metadata['title']);
        self::assertArrayNotHasKey('secret', $docs[0]->metadata);
        self::assertSame('bye', $docs[1]->content);
        self::assertSame('doc-2', $docs[1]->metadata['id']);
        self::assertSame('', $docs[1]->metadata['title']);

        $broken = $this->tempFile('[{"id":"x"}]');
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('text_field');
        (new JsonLoader([], ['text_field' => 'text']))->load($broken);
    }

    public function testJsonlParsesLinesSkipsBlanksAndReportsLineNumbers(): void
    {
        $path = $this->tempFile("\xEF\xBB\xBF\n".'{"a":1}'."\n\n".'{"a":2}'."\n");
        $docs = (new JsonLoader())->load($path);
        self::assertCount(2, $docs);
        self::assertSame('a: 1', $docs[0]->content);
        self::assertSame('a: 2', $docs[1]->content);

        $broken = $this->tempFile("\n\nnot json\n");
        try {
            (new JsonLoader())->load($broken);
            self::fail('expected invalid JSONL to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('line 3', $e->getMessage());
            self::assertStringContainsString($broken, $e->getMessage());
        }

        $single = $this->tempFile('{"a":1}');
        $explicit = (new JsonLoader([], ['format' => 'jsonl']))->load($single);
        self::assertCount(1, $explicit);
        self::assertSame('a: 1', $explicit[0]->content);
    }

    public function testJsonErrorsAndEmptyInput(): void
    {
        $empty = $this->tempFile("  \n");
        self::assertSame([], (new JsonLoader())->load($empty));

        $invalid = $this->tempFile('{bad');
        try {
            (new JsonLoader([], ['format' => 'json']))->load($invalid);
            self::fail('expected invalid JSON to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('invalid JSON', $e->getMessage());
        }

        try {
            (new JsonLoader([], ['metadata_fields' => ['ok', 123]]))->load($empty);
            self::fail('expected invalid metadata_fields to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('metadata_fields', $e->getMessage());
        }

        $this->expectException(RelayException::class);
        (new JsonLoader())->load('/nonexistent/relay-missing.json');
    }

    public function testCsvHeaderRowsNormalizationPaddingTruncationAndBlankRows(): void
    {
        $csv = "\xEF\xBB\xBF"
            ."id,name,note\n"
            ."1,Alice,\"hello\nworld\"\n"
            ."2,Bob\n"
            ."3,Carol,extra,ignored\n"
            ." , , \n"
            ."4,Dave,ok\n";
        $path = $this->tempFile($csv);

        $docs = (new CsvLoader(['category' => 'csv']))->load($path);

        self::assertCount(4, $docs);
        self::assertSame("id: 1\nname: Alice\nnote: hello\nworld", $docs[0]->content);
        self::assertSame(1, $docs[0]->metadata['row_index']);
        self::assertSame($path, $docs[0]->metadata['source']);
        self::assertSame('csv', $docs[0]->metadata['category']);

        self::assertSame("id: 2\nname: Bob", $docs[1]->content);
        self::assertSame(2, $docs[1]->metadata['row_index']);

        self::assertSame("id: 3\nname: Carol\nnote: extra", $docs[2]->content, 'extra cells are ignored');
        self::assertSame(3, $docs[2]->metadata['row_index']);

        self::assertSame("id: 4\nname: Dave\nnote: ok", $docs[3]->content);
        self::assertSame(5, $docs[3]->metadata['row_index'], 'the skipped blank row still counts');
    }

    public function testCsvNoHeaderCustomDelimiterAndFieldOptions(): void
    {
        $path = $this->tempFile("a;b;c\ny;x;id1\n");
        $docs = (new CsvLoader([], [
            'delimiter' => ';',
            'text_fields' => ['b', 'a'],
            'id_field' => 'c',
            'metadata_fields' => ['b'],
        ]))->load($path);
        self::assertCount(1, $docs);
        self::assertSame("b: x\na: y", $docs[0]->content);
        self::assertSame('id1', $docs[0]->metadata['id']);
        self::assertSame('x', $docs[0]->metadata['b']);
        self::assertSame(1, $docs[0]->metadata['row_index']);

        $noHeaderPath = $this->tempFile("1,2\n3,4\n");
        $noHeader = (new CsvLoader([], ['header' => false]))->load($noHeaderPath);
        self::assertCount(2, $noHeader);
        self::assertSame("column_1: 1\ncolumn_2: 2", $noHeader[0]->content);
        self::assertSame("column_1: 3\ncolumn_2: 4", $noHeader[1]->content);

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('unknown column');
        (new CsvLoader([], ['text_fields' => ['missing']]))->load($this->tempFile("a,b\n1,2\n"));
    }

    public function testCsvUnknownIdFieldThrows(): void
    {
        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('id_field');
        (new CsvLoader([], ['id_field' => 'nope']))->load($this->tempFile("a,b\n1,2\n"));
    }

    public function testCsvDuplicateAndEmptyHeaders(): void
    {
        $path = $this->tempFile("name,name,\nA,B,C\n");
        $docs = (new CsvLoader())->load($path);
        self::assertCount(1, $docs);
        self::assertSame("name: A\nname_2: B\ncolumn_3: C", $docs[0]->content);
    }

    public function testCsvGbkEncodingIsConvertedToUtf8(): void
    {
        if (! function_exists('mb_convert_encoding') && ! function_exists('iconv')) {
            self::markTestSkipped('mbstring and iconv are unavailable.');
        }
        $utf8 = "姓名,城市\n张三,北京\n";
        $gbk = function_exists('mb_convert_encoding')
            ? mb_convert_encoding($utf8, 'GBK', 'UTF-8')
            : iconv('UTF-8', 'GBK', $utf8);
        $path = $this->tempFile((string) $gbk);

        $docs = (new CsvLoader([], ['input_encoding' => 'GBK']))->load($path);
        self::assertCount(1, $docs);
        self::assertSame("姓名: 张三\n城市: 北京", $docs[0]->content);
    }

    public function testCsvErrorsAndOptionValidation(): void
    {
        try {
            new CsvLoader([], ['delimiter' => 'ab']);
            self::fail('expected multi-char delimiter to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('delimiter', $e->getMessage());
        }

        try {
            new CsvLoader([], ['enclosure' => '']);
            self::fail('expected empty enclosure to throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('enclosure', $e->getMessage());
        }

        $empty = $this->tempFile('   ');
        self::assertSame([], (new CsvLoader())->load($empty));

        $headerOnly = $this->tempFile("a,b\n");
        self::assertSame([], (new CsvLoader())->load($headerOnly));

        $this->expectException(RelayException::class);
        (new CsvLoader())->load('/nonexistent/relay-missing.csv');
    }

    public function testFactoryAndDirectoryLoaderWiring(): void
    {
        $jsonPath = $this->tempFile('[{"name":"Alice"}]');
        $docs = RelayFactory::documentLoader([
            'type' => 'json',
            'metadata' => ['kind' => 'json'],
            'id_field' => 'name',
        ])->load($jsonPath);
        self::assertCount(1, $docs);
        self::assertSame('name: Alice', $docs[0]->content);
        self::assertSame('json', $docs[0]->metadata['kind']);
        self::assertSame('Alice', $docs[0]->metadata['id']);

        $csvPath = $this->tempFile("a,b\n1,2\n");
        $csvDocs = RelayFactory::documentLoader(['type' => 'csv'])->load($csvPath);
        self::assertCount(1, $csvDocs);
        self::assertSame("a: 1\nb: 2", $csvDocs[0]->content);

        $jsonlPath = $this->tempFile("{\"a\":1}\n{\"a\":2}\n");
        $jsonlDocs = RelayFactory::documentLoader(['type' => 'jsonl'])->load($jsonlPath);
        self::assertCount(2, $jsonlDocs);

        // DirectoryLoader defaults stay unchanged; structured loaders are opt-in.
        $dir = sys_get_temp_dir().'/relay_structured_'.uniqid('', true);
        mkdir($dir);
        $this->dirs[] = $dir;
        file_put_contents($dir.'/data.json', '[{"k":"v"}]');
        file_put_contents($dir.'/data.csv', "x,y\n1,2\n");
        file_put_contents($dir.'/note.md', '# Title'."\n\nbody");

        $defaultDocs = (new DirectoryLoader())->load($dir);
        self::assertCount(1, $defaultDocs, 'default extension map only picks markdown/html/text');

        $explicit = (new DirectoryLoader([
            'md' => 'markdown',
            'json' => 'json',
            'csv' => 'csv',
        ]))->load($dir);
        self::assertCount(3, $explicit);
    }

    private function tempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'relay_loader_');
        if ($path === false) {
            self::fail('failed to create a temp file');
        }
        file_put_contents($path, $content);
        $this->files[] = $path;

        return $path;
    }
}
