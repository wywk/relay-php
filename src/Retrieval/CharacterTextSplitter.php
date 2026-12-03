<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\TextSplitter;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Zero-dependency splitter that cuts by Unicode characters with overlap.
 *
 * It prefers a natural break point (newline or sentence punctuation) in the
 * second half of each window, so Chinese and English text both stay readable.
 * Operations run on a Unicode character array rather than bytes, so a UTF-8
 * Chinese character is never split in half.
 */
final class CharacterTextSplitter implements TextSplitter
{
    /** @var int */
    private int $chunkSize;

    /** @var int */
    private int $chunkOverlap;

    /** @var list<string> */
    private array $breakChars;

    /**
     * @param list<string>|null $breakChars
     */
    public function __construct(int $chunkSize = 800, int $chunkOverlap = 100, ?array $breakChars = null)
    {
        if ($chunkSize < 1) {
            throw new RelayException('CharacterTextSplitter: chunk_size must be at least 1.');
        }
        if ($chunkOverlap < 0 || $chunkOverlap >= $chunkSize) {
            throw new RelayException('CharacterTextSplitter: chunk_overlap must be >= 0 and < chunk_size.');
        }

        $this->chunkSize = $chunkSize;
        $this->chunkOverlap = $chunkOverlap;
        $this->breakChars = $breakChars ?? ["\n", '。', '！', '？', '；', '.', '!', '?', ';'];
    }

    /**
     * @return list<Document>
     */
    public function split(Document $document): array
    {
        $chars = preg_split('//u', $document->content, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            // Invalid UTF-8: fall back to byte slicing rather than dropping the document.
            $chars = str_split($document->content);
        }

        $total = count($chars);
        if ($total === 0) {
            return [];
        }

        $chunks = [];
        $start = 0;
        $lowerBound = intdiv($this->chunkSize, 2);

        while ($start < $total) {
            $end = min($start + $this->chunkSize, $total);

            // Look for a sentence boundary in the latter half of the window.
            if ($end < $total) {
                $floor = $start + $lowerBound;
                for ($i = $end - 1; $i >= $floor; $i--) {
                    if (in_array($chars[$i], $this->breakChars, true)) {
                        $end = $i + 1;
                        break;
                    }
                }
            }

            // Safety net: a punctuation-only tail must still make progress.
            if ($end <= $start) {
                $end = min($start + $this->chunkSize, $total);
            }

            $metadata = $document->metadata;
            $metadata['source'] = isset($metadata['source']) && is_string($metadata['source']) && $metadata['source'] !== ''
                ? $metadata['source']
                : $document->id();
            $metadata['chunk_index'] = count($chunks);

            $chunks[] = new Document(
                implode('', array_slice($chars, $start, $end - $start)),
                $metadata
            );

            if ($end >= $total) {
                break;
            }

            $next = $end - $this->chunkOverlap;
            $start = $next > $start ? $next : $end;
        }

        return $chunks;
    }
}
