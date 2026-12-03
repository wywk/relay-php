<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * One source document for the knowledge base pipeline.
 *
 * Metadata is opaque to Relay: it is carried through chunking, vector payloads
 * and retrieval hits so your application can attach source URLs, titles,
 * timestamps or access-control tags. Relay never interprets it.
 */
final class Document
{
    /** @var string */
    public string $content;

    /** @var array<string, mixed> */
    public array $metadata;

    /**
     * @param array<string, mixed> $metadata
     */
    public function __construct(string $content, array $metadata = [])
    {
        $this->content = $content;
        $this->metadata = $metadata;
    }

    /**
     * A stable identity for this document. An explicit metadata['id'] wins;
     * otherwise derive one from the content so repeated ingestion overwrites
     * instead of duplicating.
     */
    public function id(): string
    {
        if (isset($this->metadata['id']) && is_string($this->metadata['id']) && $this->metadata['id'] !== '') {
            return $this->metadata['id'];
        }

        return sha1($this->content);
    }
}
