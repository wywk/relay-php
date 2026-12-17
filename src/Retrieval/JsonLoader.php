<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Loads JSON / JSONL / NDJSON files as Documents.
 *
 *  - A top-level JSON array yields one Document per element.
 *  - A single JSON object yields one Document.
 *  - An array of scalars yields one Document per scalar.
 *  - JSONL reads one JSON value per non-empty line; parse errors report the
 *    offending line number.
 *
 * Each record is rendered as "key: value" lines (shared with CsvLoader via
 * StructuredRecordText), or its `text_field` value is used verbatim when that
 * option is set. Metadata always carries `source` and `record_index` (0-based),
 * plus optional `id` (from `id_field`) and copied `metadata_fields`.
 *
 * Options:
 *   format (auto | json | jsonl, default auto)
 *   text_field (?string)      — use this field as the Document content
 *   id_field (?string)        — copy this field into metadata['id']
 *   metadata_fields (list<string>) — copy these fields into metadata
 */
final class JsonLoader implements DocumentLoader
{
    /** @var array<string, mixed> */
    private array $metadata;

    /** @var string 'auto' | 'json' | 'jsonl' */
    private string $format;

    /** @var string|null */
    private ?string $textField;

    /** @var string|null */
    private ?string $idField;

    /** @var list<string> */
    private array $metadataFields;

    /**
     * @param array<string, mixed> $metadata
     * @param array<string, mixed> $options
     */
    public function __construct(array $metadata = [], array $options = [])
    {
        $this->metadata = $metadata;

        $format = isset($options['format']) && is_string($options['format'])
            ? strtolower(trim($options['format']))
            : 'auto';
        if (! in_array($format, ['auto', 'json', 'jsonl'], true)) {
            throw new RelayException(sprintf(
                'JsonLoader: unknown format "%s" (expected auto, json or jsonl).',
                $format
            ));
        }
        $this->format = $format;

        $this->textField = isset($options['text_field']) && is_string($options['text_field']) && $options['text_field'] !== ''
            ? $options['text_field']
            : null;
        $this->idField = isset($options['id_field']) && is_string($options['id_field']) && $options['id_field'] !== ''
            ? $options['id_field']
            : null;
        $this->metadataFields = self::stringList($options['metadata_fields'] ?? []);
    }

    public function load(string $source): array
    {
        if (! is_file($source) || ! is_readable($source)) {
            throw new RelayException(sprintf('JsonLoader: "%s" is not a readable file.', $source));
        }

        $raw = file_get_contents($source);
        if ($raw === false) {
            throw new RelayException(sprintf('JsonLoader: failed to read "%s".', $source));
        }

        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        if (trim($raw) === '') {
            return [];
        }

        $records = $this->parse($raw, $source);
        if ($records === []) {
            return [];
        }

        $documents = [];
        $emitted = 0;
        foreach ($records as $record) {
            $meta = $this->metadata;
            $meta['source'] = $source;
            $meta['record_index'] = $emitted;

            if ($this->idField !== null && is_array($record) && array_key_exists($this->idField, $record)) {
                $idValue = $record[$this->idField];
                if (is_string($idValue) || is_int($idValue)) {
                    $meta['id'] = (string) $idValue;
                } elseif (is_float($idValue)) {
                    $meta['id'] = (string) $idValue;
                }
            }

            foreach ($this->metadataFields as $field) {
                if (is_array($record) && array_key_exists($field, $record)) {
                    $value = $record[$field];
                    $meta[$field] = is_array($value) || is_object($value)
                        ? StructuredRecordText::formatValue($value)
                        : $value;
                }
            }

            if ($this->textField !== null) {
                if (! is_array($record) || ! array_key_exists($this->textField, $record)) {
                    throw new RelayException(sprintf(
                        'JsonLoader: text_field "%s" is missing in record %d of "%s".',
                        $this->textField,
                        $emitted,
                        $source
                    ));
                }
                $content = StructuredRecordText::formatValue($record[$this->textField]);
            } elseif (is_array($record)) {
                $content = StructuredRecordText::render($record);
            } else {
                $content = StructuredRecordText::formatValue($record);
            }

            $content = trim($content);
            if ($content === '') {
                continue;
            }

            $documents[] = new Document($content, $meta);
            $emitted++;
        }

        return $documents;
    }

    /**
     * @return list<mixed>
     */
    private function parse(string $raw, string $source): array
    {
        $format = $this->format;
        if ($format === 'auto') {
            json_decode($raw, true);
            $format = json_last_error() === JSON_ERROR_NONE ? 'json' : 'jsonl';
        }

        if ($format === 'json') {
            $decoded = json_decode($raw, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RelayException(sprintf(
                    'JsonLoader: invalid JSON in "%s": %s.',
                    $source,
                    json_last_error_msg()
                ));
            }
            if (is_array($decoded) && StructuredRecordText::isList($decoded)) {
                return array_values($decoded);
            }

            return [$decoded];
        }

        $records = [];
        $lines = preg_split('/\r\n|\n|\r/', $raw);
        if ($lines === false) {
            return [];
        }
        foreach ($lines as $offset => $line) {
            if (trim($line) === '') {
                continue;
            }
            $decoded = json_decode($line, true);
            if (json_last_error() !== JSON_ERROR_NONE) {
                throw new RelayException(sprintf(
                    'JsonLoader: invalid JSONL at line %d in "%s": %s.',
                    $offset + 1,
                    $source,
                    json_last_error_msg()
                ));
            }
            $records[] = $decoded;
        }

        return $records;
    }

    /**
     * @param mixed $value
     * @return list<string>
     */
    private static function stringList($value): array
    {
        if ($value === null) {
            return [];
        }
        if (! is_array($value)) {
            throw new RelayException('JsonLoader: "metadata_fields" must be a list of strings.');
        }
        $list = [];
        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                throw new RelayException('JsonLoader: "metadata_fields" must be a list of non-empty strings.');
            }
            $list[] = $item;
        }

        return $list;
    }
}
