<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\Document;

/**
 * Splits one source document into smaller chunks for vector indexing.
 *
 * Implementations must preserve the source metadata on every chunk so callers
 * can trace a retrieval hit back to its origin.
 */
interface TextSplitter
{
    /**
     * @return list<Document>
     */
    public function split(Document $document): array;
}
