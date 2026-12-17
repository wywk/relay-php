<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Loads a CSV file as Documents — one Document per data row.
 *
 * Options:
 *   delimiter (string, default ',')      — single character
 *   enclosure (string, default '"')      — single character
 *   escape (string, default '\\')        — PHP fgetcsv escape character ('' disables)
 *   header (bool, default true)          — first non-empty row is the header;
 *                                          false names columns column_1..
 *   input_encoding (string, default 'UTF-8') — GBK / GB18030 etc. converted to UTF-8
 *   text_fields (list<string>|null)      — columns to render, in order (default all)
 *   id_field (?string)                   — copy this column into metadata['id']
 *   metadata_fields (list<string>)       — copy these columns into metadata
 *   skip_empty (bool, default true)      — skip rows whose cells are all blank
 *
 * Header cells are trimmed; empty headers become column_N and duplicates are
 * disambiguated with _2, _3... Short rows are padded with empty strings, long
 * rows are truncated to the column count. Metadata carries `source` and
 * `row_index` (1-based data row).
 */
final class CsvLoader implements DocumentLoader
{
    /** @var array<string, mixed> */
    private array $metadata;

    /** @var string */
    private string $delimiter;

    /** @var string */
    private string $enclosure;

    /** @var string */
    private string $escape;

    /** @var bool */
    private bool $header;

    /** @var string|null null when input is already UTF-8 */
    private ?string $inputEncoding;

    /** @var list<string>|null */
    private ?array $textFields;

    /** @var string|null */
    private ?string $idField;

    /** @var list<string> */
    private array $metadataFields;

    /** @var bool */
    private bool $skipEmpty;

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $options
     */
    public function __construct(array $metadata = [], array $options = [])
    {
        $this->metadata = $metadata;

        $delimiter = isset($options['delimiter']) ? (string) $options['delimiter'] : ',';
        if (strlen($delimiter) !== 1) {
            throw new RelayException('CsvLoader: "delimiter" must be a single character.');
        }
        $this->delimiter = $delimiter;

        $enclosure = isset($options['enclosure']) ? (string) $options['enclosure'] : '"';
        if (strlen($enclosure) !== 1) {
            throw new RelayException('CsvLoader: "enclosure" must be a single character.');
        }
        $this->enclosure = $enclosure;

        $escape = array_key_exists('escape', $options) ? (string) $options['escape'] : '\\';
        if (strlen($escape) > 1) {
            throw new RelayException('CsvLoader: "escape" must be a single character or an empty string.');
        }
        $this->escape = $escape;

        $this->header = array_key_exists('header', $options)
            ? filter_var($options['header'], FILTER_VALIDATE_BOOLEAN)
            : true;

        $encoding = isset($options['input_encoding']) && is_string($options['input_encoding'])
            ? trim($options['input_encoding'])
            : 'UTF-8';
        $normalized = strtoupper(str_replace(['-', '_', ' '], '', $encoding));
        $this->inputEncoding = ($normalized === '' || $normalized === 'UTF8') ? null : $encoding;

        $this->textFields = self::optionalStringList($options['text_fields'] ?? null, 'text_fields');
        $this->idField = isset($options['id_field']) && is_string($options['id_field']) && $options['id_field'] !== ''
            ? $options['id_field']
            : null;
        $this->metadataFields = self::optionalStringList($options['metadata_fields'] ?? null, 'metadata_fields') ?? [];
        $this->skipEmpty = array_key_exists('skip_empty', $options)
            ? filter_var($options['skip_empty'], FILTER_VALIDATE_BOOLEAN)
            : true;
    }

    public function load(string $source): array
    {
        if (! is_file($source) || ! is_readable($source)) {
            throw new RelayException(sprintf('CsvLoader: "%s" is not a readable file.', $source));
        }

        $stream = $this->openStream($source);
        try {
            $documents = [];

            if ($this->header) {
                $headerRow = null;
                while (($candidate = $this->readRow($stream)) !== null) {
                    if (! $this->isBlankRow($candidate)) {
                        $headerRow = $candidate;
                        break;
                    }
                }
                if ($headerRow === null) {
                    return [];
                }

                $columns = $this->normalizeHeader($headerRow);
                $this->validateColumns($columns, $source);

                $rowNumber = 0;
                while (($row = $this->readRow($stream)) !== null) {
                    $rowNumber++;
                    $document = $this->rowToDocument($row, $columns, $rowNumber, $source);
                    if ($document !== null) {
                        $documents[] = $document;
                    }
                }

                return $documents;
            }

            $firstRow = null;
            while (($candidate = $this->readRow($stream)) !== null) {
                if (! $this->isBlankRow($candidate)) {
                    $firstRow = $candidate;
                    break;
                }
            }
            if ($firstRow === null) {
                return [];
            }

            $columns = [];
            for ($i = 1; $i <= count($firstRow); $i++) {
                $columns[] = 'column_'.$i;
            }
            $this->validateColumns($columns, $source);

            $rowNumber = 1;
            $firstDocument = $this->rowToDocument($firstRow, $columns, $rowNumber, $source);
            if ($firstDocument !== null) {
                $documents[] = $firstDocument;
            }

            while (($row = $this->readRow($stream)) !== null) {
                $rowNumber++;
                $document = $this->rowToDocument($row, $columns, $rowNumber, $source);
                if ($document !== null) {
                    $documents[] = $document;
                }
            }

            return $documents;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }
    }

    /**
     * @return resource
     */
    private function openStream(string $source)
    {
        if ($this->inputEncoding === null) {
            $handle = fopen($source, 'rb');
            if ($handle === false) {
                throw new RelayException(sprintf('CsvLoader: failed to open "%s".', $source));
            }
            $bom = fread($handle, 3);
            if ($bom !== "\xEF\xBB\xBF") {
                rewind($handle);
            }

            return $handle;
        }

        $raw = file_get_contents($source);
        if ($raw === false) {
            throw new RelayException(sprintf('CsvLoader: failed to read "%s".', $source));
        }
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }

        if (function_exists('mb_convert_encoding')) {
            $converted = mb_convert_encoding($raw, 'UTF-8', $this->inputEncoding);
        } elseif (function_exists('iconv')) {
            $converted = iconv($this->inputEncoding, 'UTF-8//IGNORE', $raw);
        } else {
            throw new RelayException('CsvLoader: converting input_encoding requires mbstring or iconv.');
        }
        if ($converted === false) {
            throw new RelayException(sprintf(
                'CsvLoader: failed to convert "%s" from %s to UTF-8.',
                $source,
                $this->inputEncoding
            ));
        }

        $handle = fopen('php://temp', 'r+b');
        if ($handle === false) {
            throw new RelayException('CsvLoader: failed to open a temporary stream.');
        }
        fwrite($handle, $converted);
        rewind($handle);

        return $handle;
    }

    /**
     * @param resource $stream
     * @return list<string|null>|null null on EOF
     */
    private function readRow($stream): ?array
    {
        $row = fgetcsv($stream, 0, $this->delimiter, $this->enclosure, $this->escape);
        if ($row === false) {
            return null;
        }

        return array_values($row);
    }

    /**
     * @param list<string|null> $row
     */
    private function isBlankRow(array $row): bool
    {
        foreach ($row as $cell) {
            if ($cell !== null && trim($cell) !== '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string|null> $headerRow
     * @return list<string>
     */
    private function normalizeHeader(array $headerRow): array
    {
        $columns = [];
        $seen = [];
        foreach ($headerRow as $i => $cell) {
            $name = trim((string) ($cell ?? ''));
            if ($name === '') {
                $name = 'column_'.($i + 1);
            }
            $base = $name;
            $suffix = 2;
            while (isset($seen[$name])) {
                $name = $base.'_'.$suffix;
                $suffix++;
            }
            $seen[$name] = true;
            $columns[] = $name;
        }

        return $columns;
    }

    /**
     * @param list<string> $columns
     */
    private function validateColumns(array $columns, string $source): void
    {
        $lookup = array_flip($columns);

        if ($this->textFields !== null) {
            foreach ($this->textFields as $field) {
                if (! isset($lookup[$field])) {
                    throw new RelayException(sprintf(
                        'CsvLoader: text_fields contains unknown column "%s" in "%s".',
                        $field,
                        $source
                    ));
                }
            }
        }

        if ($this->idField !== null && ! isset($lookup[$this->idField])) {
            throw new RelayException(sprintf(
                'CsvLoader: id_field "%s" is not a column in "%s".',
                $this->idField,
                $source
            ));
        }

        foreach ($this->metadataFields as $field) {
            if (! isset($lookup[$field])) {
                throw new RelayException(sprintf(
                    'CsvLoader: metadata_fields contains unknown column "%s" in "%s".',
                    $field,
                    $source
                ));
            }
        }
    }

    /**
     * @param list<string|null> $row
     * @param list<string> $columns
     */
    private function rowToDocument(array $row, array $columns, int $rowNumber, string $source): ?Document
    {
        $assoc = [];
        foreach ($columns as $i => $column) {
            $value = $row[$i] ?? '';
            if ($value === null) {
                $value = '';
            }
            $assoc[$column] = is_string($value) ? $value : (string) $value;
        }

        $blank = true;
        foreach ($assoc as $value) {
            if (trim($value) !== '') {
                $blank = false;
                break;
            }
        }
        if ($blank && $this->skipEmpty) {
            return null;
        }

        $meta = $this->metadata;
        $meta['source'] = $source;
        $meta['row_index'] = $rowNumber;

        if ($this->idField !== null && isset($assoc[$this->idField]) && $assoc[$this->idField] !== '') {
            $meta['id'] = $assoc[$this->idField];
        }
        foreach ($this->metadataFields as $field) {
            if (array_key_exists($field, $assoc)) {
                $meta[$field] = $assoc[$field];
            }
        }

        $fields = $this->textFields !== null ? $this->textFields : $columns;
        $record = [];
        foreach ($fields as $field) {
            if (isset($assoc[$field]) && $assoc[$field] !== '') {
                $record[$field] = $assoc[$field];
            }
        }

        $content = StructuredRecordText::render($record);
        if ($content === '' && $this->skipEmpty) {
            return null;
        }

        return new Document($content, $meta);
    }

    /**
     * @param mixed $value
     * @return list<string>|null
     */
    private static function optionalStringList($value, string $option): ?array
    {
        if ($value === null) {
            return null;
        }
        if (! is_array($value)) {
            throw new RelayException(sprintf('CsvLoader: "%s" must be a list of strings.', $option));
        }
        $list = [];
        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw new RelayException(sprintf('CsvLoader: "%s" must be a list of non-empty strings.', $option));
            }
            $list[] = $item;
        }

        return $list === [] ? null : $list;
    }
}
