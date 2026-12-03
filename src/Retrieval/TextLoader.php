<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Loads a plain-text file as a single Document.
 *
 * The whole file becomes one unit; KnowledgeBase's splitter handles oversized
 * content. Useful as the default for unknown-but-textual formats.
 */
final class TextLoader implements DocumentLoader
{
    /** @var array<string, mixed> extra metadata merged into every document */
    private array $metadata;

    /** @param array<string, mixed> $metadata */
    public function __construct(array $metadata = [])
    {
        $this->metadata = $metadata;
    }

    public function load(string $source): array
    {
        $content = $this->readFile($source);
        if (trim($content) === '') {
            return [];
        }

        return [new Document($content, array_merge($this->metadata, ['source' => $source]))];
    }

    /**
     * @throws RelayException when the file cannot be read
     */
    protected function readFile(string $path): string
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new RelayException(sprintf('TextLoader: cannot read "%s".', $path));
        }

        return $content;
    }
}
