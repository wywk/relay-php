<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * Outcome of KnowledgeBase::ingestWithReport().
 *
 * - total:   chunks produced by splitting the input documents
 * - written: chunks embedded and upserted in this run (new or changed)
 * - skipped: chunks whose content + metadata fingerprint was unchanged
 *            (no embedding call, no vector upsert)
 * - removed: stale chunks deleted from the vector store
 */
final class IngestReport
{
    /** @var int */
    public int $total;

    /** @var int */
    public int $written;

    /** @var int */
    public int $skipped;

    /** @var int */
    public int $removed;

    public function __construct(int $total = 0, int $written = 0, int $skipped = 0, int $removed = 0)
    {
        $this->total = $total;
        $this->written = $written;
        $this->skipped = $skipped;
        $this->removed = $removed;
    }

    /**
     * @return array{total: int, written: int, skipped: int, removed: int}
     */
    public function toArray(): array
    {
        return [
            'total' => $this->total,
            'written' => $this->written,
            'skipped' => $this->skipped,
            'removed' => $this->removed,
        ];
    }
}
