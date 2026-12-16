<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * DOCX → Document loader with optional dependency bridging.
 *
 * Text extraction is delegated to one of:
 *  1. a custom `extractor` callable — fn(string $path): string;
 *  2. phpoffice/phpword (optional: composer require phpoffice/phpword).
 *
 * The loader emits one Document per file with plain text (paragraphs separated
 * by blank lines, table rows as `cell | cell`). KnowledgeBase's splitter then
 * handles chunking. Headers/footers, text boxes and embedded images are not
 * reconstructed; password-protected or malformed files throw RelayException.
 *
 * Options:
 *   'driver'    => 'auto' | 'phpword'
 *   'extractor' => ?callable
 */
final class DocxLoader implements DocumentLoader
{
    /** @var array<string, mixed> */
    private array $metadata;

    private string $driver;

    /** @var callable|null */
    private $extractor;

    /**
     * @param array<string, mixed> $metadata merged into every document
     * @param array<string, mixed> $options
     */
    public function __construct(array $metadata = [], array $options = [])
    {
        $driver = strtolower((string) ($options['driver'] ?? 'auto'));
        if (! in_array($driver, ['auto', 'phpword'], true)) {
            throw new RelayException('DocxLoader: "driver" must be "auto" or "phpword".');
        }
        $extractor = $options['extractor'] ?? null;
        if ($extractor !== null && ! is_callable($extractor)) {
            throw new RelayException('DocxLoader: "extractor" must be a callable.');
        }

        $this->metadata = $metadata;
        $this->driver = $driver;
        $this->extractor = $extractor;
    }

    /**
     * @return list<Document>
     */
    public function load(string $source): array
    {
        if (! is_file($source) || ! is_readable($source)) {
            throw new RelayException(sprintf('DocxLoader: cannot read "%s".', $source));
        }

        $text = $this->extractText($source);
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;
        $text = trim($text);

        if ($text === '') {
            return [];
        }

        return [new Document($text, array_merge($this->metadata, ['source' => $source]))];
    }

    private function extractText(string $source): string
    {
        if ($this->extractor !== null) {
            try {
                $result = ($this->extractor)($source);
            } catch (\Throwable $e) {
                throw new RelayException(sprintf('DocxLoader: custom extractor failed for "%s": %s', $source, $e->getMessage()), 0, $e);
            }
            if (! is_string($result)) {
                throw new RelayException(sprintf('DocxLoader: extractor for "%s" must return a string.', $source));
            }

            return $result;
        }

        if (! class_exists('PhpOffice\\PhpWord\\IOFactory')) {
            throw new RelayException(
                'DocxLoader: phpoffice/phpword is not installed. Run: composer require phpoffice/phpword'
            );
        }

        try {
            $phpWord = \PhpOffice\PhpWord\IOFactory::load($source);
        } catch (\Throwable $e) {
            throw new RelayException(sprintf('DocxLoader: failed to parse "%s": %s', $source, $e->getMessage()), 0, $e);
        }

        $blocks = [];
        if (method_exists($phpWord, 'getSections')) {
            foreach ($phpWord->getSections() as $section) {
                if (! is_object($section) || ! method_exists($section, 'getElements')) {
                    continue;
                }
                foreach ($section->getElements() as $element) {
                    $block = trim($this->extractElement($element));
                    if ($block !== '') {
                        $blocks[] = $block;
                    }
                }
            }
        }

        return implode("\n\n", $blocks);
    }

    /**
     * @param mixed $element
     */
    private function extractElement($element): string
    {
        if (! is_object($element)) {
            return is_scalar($element) ? (string) $element : '';
        }

        $class = get_class($element);
        $short = ($pos = strrpos($class, '\\')) !== false ? substr($class, $pos + 1) : $class;

        if ($short === 'TextBreak' || $short === 'PageBreak') {
            return "\n";
        }

        if (method_exists($element, 'getRows')) {
            $lines = [];
            foreach ($element->getRows() as $row) {
                $cells = [];
                if (is_object($row) && method_exists($row, 'getCells')) {
                    foreach ($row->getCells() as $cell) {
                        $cells[] = trim($this->extractElement($cell));
                    }
                }
                $line = trim(implode(' | ', array_filter($cells, static function (string $cell): bool {
                    return $cell !== '';
                })));
                if ($line !== '') {
                    $lines[] = $line;
                }
            }

            return implode("\n", $lines);
        }

        if (method_exists($element, 'getElements')) {
            $parts = [];
            foreach ($element->getElements() as $child) {
                $parts[] = $this->extractElement($child);
            }

            return implode('', $parts);
        }

        if (method_exists($element, 'getText')) {
            $text = $element->getText();
            if (is_string($text)) {
                return $text;
            }
            if (is_array($text)) {
                $parts = [];
                foreach ($text as $part) {
                    if (is_string($part) || is_numeric($part)) {
                        $parts[] = (string) $part;
                    }
                }

                return implode('', $parts);
            }
        }

        return '';
    }
}
