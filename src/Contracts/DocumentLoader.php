<?php

declare(strict_types=1);

namespace Relay\Contracts;

use Relay\DTO\Document;

/**
 * Turns an external source into a list of Documents.
 *
 * A loader sits at the very front of the RAG pipeline:
 *
 *   file / directory --loader--> list<Document> --splitter--> chunks --embed--> store
 *
 * Loaders split by *structure* (markdown headings, HTML sections), so each
 * returned Document is already a semantically coherent unit; the TextSplitter
 * in KnowledgeBase::ingest() then only has to deal with oversized ones.
 *
 * The meaning of $source is loader-specific: a file path for the file loaders,
 * a directory path for DirectoryLoader.
 */
interface DocumentLoader
{
    /**
     * @param string $source loader-specific source location
     * @return list<Document> semantically coherent documents (possibly empty)
     */
    public function load(string $source): array;
}
