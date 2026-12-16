<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * PDF → Documents loader with optional dependency bridging.
 *
 * Relay keeps zero hard dependencies; PDF text extraction is delegated to one
 * of (in priority order):
 *
 *  1. a custom `extractor` callable — fn(string $path): string|list<string>;
 *  2. Smalot\PdfParser\Parser (optional: composer require smalot/pdfparser);
 *  3. the `pdftotext` CLI from poppler (optional: apt install poppler-utils).
 *
 * By default (`split_pages => true`) each non-empty page becomes its own
 * Document carrying metadata `source`, `page` (1-based) and `page_count`, so
 * retrieval hits can cite the exact page. Set `split_pages => false` to emit
 * one Document for the whole file. Scanned/image-only PDFs return [] — this
 * loader does not perform OCR.
 *
 * Options:
 *   'driver'        => 'auto' | 'smalot' | 'pdftotext'
 *   'split_pages'   => true
 *   'extractor'     => ?callable
 *   'pdftotext_bin' => 'pdftotext'
 *   'timeout'       => 30.0 (seconds, CLI driver only)
 */
final class PdfLoader implements DocumentLoader
{
    /** @var array<string, mixed> */
    private array $metadata;

    private string $driver;

    private bool $splitPages;

    /** @var callable|null */
    private $extractor;

    private string $pdftotextBin;

    private float $timeout;

    /**
     * @param array<string, mixed> $metadata merged into every document
     * @param array<string, mixed> $options  see class docblock
     */
    public function __construct(array $metadata = [], array $options = [])
    {
        $driver = strtolower((string) ($options['driver'] ?? 'auto'));
        if (! in_array($driver, ['auto', 'smalot', 'pdftotext'], true)) {
            throw new RelayException('PdfLoader: "driver" must be "auto", "smalot" or "pdftotext".');
        }

        $extractor = $options['extractor'] ?? null;
        if ($extractor !== null && ! is_callable($extractor)) {
            throw new RelayException('PdfLoader: "extractor" must be a callable.');
        }

        $timeout = isset($options['timeout']) ? (float) $options['timeout'] : 30.0;
        if ($timeout <= 0) {
            throw new RelayException('PdfLoader: "timeout" must be a positive number of seconds.');
        }

        $this->metadata = $metadata;
        $this->driver = $driver;
        $this->splitPages = ! isset($options['split_pages'])
            || filter_var($options['split_pages'], FILTER_VALIDATE_BOOLEAN);
        $this->extractor = $extractor;
        $this->pdftotextBin = isset($options['pdftotext_bin']) && is_string($options['pdftotext_bin']) && $options['pdftotext_bin'] !== ''
            ? $options['pdftotext_bin']
            : 'pdftotext';
        $this->timeout = $timeout;
    }

    /**
     * @return list<Document>
     */
    public function load(string $source): array
    {
        if (! is_file($source) || ! is_readable($source)) {
            throw new RelayException(sprintf('PdfLoader: cannot read "%s".', $source));
        }

        $pages = $this->extractPages($source);
        $pageCount = count($pages);

        /** @var list<string> $clean */
        $clean = [];
        foreach ($pages as $i => $page) {
            $text = self::normalizeText($page);
            if ($text === '') {
                continue;
            }
            $clean[$i] = $text;
        }

        if ($clean === []) {
            return [];
        }

        if (! $this->splitPages) {
            $joined = implode("\n\n", array_values($clean));
            $metadata = array_merge($this->metadata, [
                'source' => $source,
                'page_count' => $pageCount,
            ]);

            return [new Document($joined, $metadata)];
        }

        $documents = [];
        foreach ($clean as $index => $text) {
            $metadata = array_merge($this->metadata, [
                'source' => $source,
                'page' => $index + 1,
                'page_count' => $pageCount,
            ]);
            $documents[] = new Document($text, $metadata);
        }

        return $documents;
    }

    /**
     * @return list<string> raw page texts in document order
     */
    private function extractPages(string $source): array
    {
        if ($this->extractor !== null) {
            return $this->runExtractor($source);
        }

        if ($this->driver === 'smalot') {
            return $this->extractWithSmalot($source);
        }
        if ($this->driver === 'pdftotext') {
            return $this->extractWithPdftotext($source);
        }

        if (class_exists('Smalot\\PdfParser\\Parser')) {
            return $this->extractWithSmalot($source);
        }
        if (self::findExecutable($this->pdftotextBin) !== null) {
            return $this->extractWithPdftotext($source);
        }

        throw new RelayException(
            'PdfLoader: no PDF extractor available. Install smalot/pdfparser (composer require smalot/pdfparser), '
            .'install poppler-utils (pdftotext), or pass a custom "extractor" callable.'
        );
    }

    /**
     * @return list<string>
     */
    private function runExtractor(string $source): array
    {
        try {
            $result = ($this->extractor)($source);
        } catch (\Throwable $e) {
            throw new RelayException(sprintf('PdfLoader: custom extractor failed for "%s": %s', $source, $e->getMessage()), 0, $e);
        }

        return self::toPages($result, $source);
    }

    /**
     * @param mixed $result
     * @return list<string>
     */
    private static function toPages($result, string $source): array
    {
        if (is_string($result)) {
            return explode("\f", $result);
        }
        if (is_array($result)) {
            $pages = [];
            foreach ($result as $page) {
                if (! is_string($page)) {
                    throw new RelayException(sprintf(
                        'PdfLoader: extractor for "%s" must return a string or a list of strings.',
                        $source
                    ));
                }
                $pages[] = $page;
            }

            return $pages;
        }

        throw new RelayException(sprintf(
            'PdfLoader: extractor for "%s" must return a string or a list of strings.',
            $source
        ));
    }

    /**
     * @return list<string>
     */
    private function extractWithSmalot(string $source): array
    {
        if (! class_exists('Smalot\\PdfParser\\Parser')) {
            throw new RelayException(
                'PdfLoader: smalot/pdfparser is not installed. Run: composer require smalot/pdfparser'
            );
        }

        try {
            $parser = new \Smalot\PdfParser\Parser();
            $pdf = $parser->parseFile($source);
            $pages = [];
            foreach ($pdf->getPages() as $page) {
                $pages[] = (string) $page->getText();
            }
            if ($pages === []) {
                $text = (string) $pdf->getText();
                if ($text !== '') {
                    $pages[] = $text;
                }
            }

            return $pages;
        } catch (\Throwable $e) {
            throw new RelayException(sprintf('PdfLoader: failed to parse "%s": %s', $source, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @return list<string>
     */
    private function extractWithPdftotext(string $source): array
    {
        $binary = self::findExecutable($this->pdftotextBin);
        if ($binary === null) {
            throw new RelayException(sprintf(
                'PdfLoader: pdftotext binary "%s" was not found. Install poppler-utils or configure "pdftotext_bin".',
                $this->pdftotextBin
            ));
        }

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open(
            [$binary, '-enc', 'UTF-8', '-q', $source, '-'],
            $descriptors,
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (! is_resource($process)) {
            throw new RelayException(sprintf('PdfLoader: failed to start pdftotext for "%s".', $source));
        }

        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + $this->timeout;
        $timedOut = false;

        while (true) {
            $read = [];
            if (! feof($pipes[1])) {
                $read[] = $pipes[1];
            }
            if (! feof($pipes[2])) {
                $read[] = $pipes[2];
            }
            if ($read === []) {
                break;
            }
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                $timedOut = true;
                break;
            }
            $write = null;
            $except = null;
            $sec = (int) floor($remaining);
            $usec = (int) (($remaining - $sec) * 1000000);
            $ready = @stream_select($read, $write, $except, $sec, max(0, $usec));
            if ($ready === false) {
                break;
            }
            if ($ready === 0) {
                continue;
            }
            foreach ($read as $stream) {
                $chunk = fread($stream, 8192);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                if ($stream === $pipes[1]) {
                    $stdout .= $chunk;
                } else {
                    $stderr .= $chunk;
                }
            }
        }

        if ($timedOut) {
            @proc_terminate($process, 9);
        }
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $exitCode = proc_close($process);

        if ($timedOut) {
            throw new RelayException(sprintf('PdfLoader: pdftotext timed out after %.1fs for "%s".', $this->timeout, $source));
        }
        if ($exitCode !== 0) {
            throw new RelayException(sprintf(
                'PdfLoader: pdftotext failed for "%s" (exit %d): %s',
                $source,
                $exitCode,
                trim($stderr) !== '' ? trim($stderr) : 'unknown error'
            ));
        }

        $pages = explode("\f", $stdout);
        // pdftotext terminates the last page with a form feed; drop the empty
        // artifact so page_count matches the real page count.
        if (count($pages) > 1 && trim((string) end($pages)) === '') {
            array_pop($pages);
        }

        return $pages;
    }

    private static function normalizeText(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+\n/', "\n", $text) ?? $text;
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private static function findExecutable(string $binary): ?string
    {
        if (strpos($binary, '/') !== false || strpos($binary, '\\') !== false) {
            return @is_file($binary) && @is_executable($binary) ? $binary : null;
        }

        $paths = getenv('PATH');
        if (! is_string($paths) || $paths === '') {
            return null;
        }
        foreach (explode(PATH_SEPARATOR, $paths) as $dir) {
            if ($dir === '') {
                continue;
            }
            $candidate = rtrim($dir, '/\\').DIRECTORY_SEPARATOR.$binary;
            if (@is_file($candidate) && @is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
