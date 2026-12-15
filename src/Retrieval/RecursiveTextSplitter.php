<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\TextSplitter;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Recursive character text splitter: tries paragraph breaks first, then line
 * breaks, sentence punctuation, spaces, and finally hard character slicing —
 * only descending to the next separator when a piece is still too long.
 *
 * Zero dependencies. Unlike CharacterTextSplitter (which cuts fixed windows
 * and prefers a punctuation break in the second half), this keeps naturally
 * separated blocks intact whenever they fit, which produces much cleaner
 * chunks for Markdown documents, help-center FAQs and Chinese prose.
 *
 * Parameters:
 *  - chunk_size: max chunk length (default 800)
 *  - chunk_overlap: how many trailing characters of the previous chunk are
 *    repeated at the start of the next one (default 100, must be < chunk_size)
 *  - separators: ordered list of split strings; if omitted a built-in list for
 *    paragraphs / lines / Chinese & English sentence punctuation / spaces is used
 *  - length_function: optional `fn(string $text): int` used to measure pieces
 *    (e.g. a token estimator); defaults to Unicode character count
 */
final class RecursiveTextSplitter implements TextSplitter
{
    private const DEFAULT_SEPARATORS = ["\n\n", "\n", '。', '！', '？', '；', '. ', '! ', '? ', '; ', ' ', ''];

    private int $chunkSize;

    private int $chunkOverlap;

    /** @var list<string> */
    private array $separators;

    /** @var callable(string): int */
    private $length;

    private bool $customLength;

    /**
     * @param list<string>|null $separators
     * @param callable|null     $lengthFunction fn(string $text): int
     */
    public function __construct(
        int $chunkSize = 800,
        int $chunkOverlap = 100,
        ?array $separators = null,
        ?callable $lengthFunction = null
    ) {
        if ($chunkSize < 1) {
            throw new RelayException('RecursiveTextSplitter: chunk_size must be at least 1.');
        }
        if ($chunkOverlap < 0 || $chunkOverlap >= $chunkSize) {
            throw new RelayException('RecursiveTextSplitter: chunk_overlap must be >= 0 and < chunk_size.');
        }

        if ($separators !== null) {
            $clean = [];
            foreach ($separators as $separator) {
                if (! is_string($separator)) {
                    throw new RelayException('RecursiveTextSplitter: every separator must be a string.');
                }
                $clean[] = $separator;
            }
            $separators = $clean;
        }

        $this->chunkSize = $chunkSize;
        $this->chunkOverlap = $chunkOverlap;
        $this->separators = $separators ?? self::DEFAULT_SEPARATORS;
        $this->customLength = $lengthFunction !== null;
        $this->length = $lengthFunction ?? static function (string $text): int {
            return function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        };
    }

    /**
     * @return list<Document>
     */
    public function split(Document $document): array
    {
        if ($document->content === '') {
            return [];
        }

        $pieces = $this->splitWithSeparators($document->content, $this->separators);
        $merged = $this->mergePieces($pieces);

        $chunks = [];
        foreach ($merged as $text) {
            $text = trim($text);
            if ($text === '') {
                continue;
            }

            $metadata = $document->metadata;
            $metadata['source'] = isset($metadata['source']) && is_string($metadata['source']) && $metadata['source'] !== ''
                ? $metadata['source']
                : $document->id();
            $metadata['chunk_index'] = count($chunks);

            $chunks[] = new Document($text, $metadata);
        }

        return $chunks;
    }

    /**
     * Break $text into pieces no longer than chunk_size, descending through
     * the separator list only for pieces that are still too large.
     *
     * @param list<string> $separators
     * @return list<string>
     */
    private function splitWithSeparators(string $text, array $separators): array
    {
        if ($text === '') {
            return [];
        }
        if ($this->measure($text) <= $this->chunkSize) {
            return [$text];
        }
        if ($separators === []) {
            return $this->hardSplit($text);
        }

        $separator = array_shift($separators);
        if ($separator === '') {
            return $this->hardSplit($text);
        }
        if (strpos($text, $separator) === false) {
            return $this->splitWithSeparators($text, $separators);
        }

        $parts = explode($separator, $text);
        $count = count($parts);
        $pieces = [];

        foreach ($parts as $i => $part) {
            $segment = $part.($i < $count - 1 ? $separator : '');
            if ($segment === '') {
                continue;
            }
            if ($this->measure($segment) > $this->chunkSize) {
                foreach ($this->splitWithSeparators($segment, $separators) as $sub) {
                    $pieces[] = $sub;
                }
            } else {
                $pieces[] = $segment;
            }
        }

        return $pieces;
    }

    /**
     * Greedily merge pieces into chunks up to chunk_size, carrying a trailing
     * overlap slice of the previous chunk into the next chunk.
     *
     * @param list<string> $pieces
     * @return list<string>
     */
    private function mergePieces(array $pieces): array
    {
        $chunks = [];
        $current = '';
        $currentLen = 0;

        foreach ($pieces as $piece) {
            if ($piece === '') {
                continue;
            }
            $pieceLen = $this->measure($piece);

            if ($currentLen > 0 && $currentLen + $pieceLen > $this->chunkSize) {
                $chunks[] = $current;

                $overlap = $this->chunkOverlap > 0 ? $this->tail($current, $this->chunkOverlap) : '';
                $overlapLen = $this->measure($overlap);
                if ($overlap !== '' && $overlapLen + $pieceLen > $this->chunkSize) {
                    $overlap = '';
                    $overlapLen = 0;
                }

                $current = $overlap;
                $currentLen = $overlapLen;
            }

            $current .= $piece;
            $currentLen += $pieceLen;
        }

        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * @return list<string>
     */
    private function hardSplit(string $text): array
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            // Invalid UTF-8: fall back to bytes rather than dropping content.
            $chars = str_split($text);
        }

        $pieces = [];
        if (! $this->customLength) {
            foreach (array_chunk($chars, $this->chunkSize) as $part) {
                $pieces[] = implode('', $part);
            }

            return $pieces;
        }

        $buffer = '';
        foreach ($chars as $char) {
            $candidate = $buffer.$char;
            if ($buffer !== '' && $this->measure($candidate) > $this->chunkSize) {
                $pieces[] = $buffer;
                $buffer = $char;
            } else {
                $buffer = $candidate;
            }
        }
        if ($buffer !== '') {
            $pieces[] = $buffer;
        }

        return $pieces;
    }

    private function tail(string $text, int $limit): string
    {
        if ($limit <= 0 || $text === '') {
            return '';
        }
        if (! $this->customLength && function_exists('mb_substr')) {
            return mb_substr($text, -$limit, null, 'UTF-8');
        }

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            $chars = str_split($text);
        }

        $buffer = '';
        for ($i = count($chars) - 1; $i >= 0; $i--) {
            $candidate = $chars[$i].$buffer;
            if ($this->measure($candidate) > $limit) {
                break;
            }
            $buffer = $candidate;
        }

        return $buffer;
    }

    private function measure(string $text): int
    {
        return (int) ($this->length)($text);
    }
}
