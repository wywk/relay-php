<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Loads every supported file in a directory tree, dispatching to the right
 * loader by extension. This is the "point me at the docs folder" loader:
 *
 *   $docs = (new DirectoryLoader())->load('/path/to/docs');
 *   $kb->ingest($docs);
 *
 * Extension map (override with $loaders): md/markdown -> MarkdownLoader,
 * html/htm -> HtmlLoader, txt/text -> TextLoader. Unknown extensions are
 * skipped silently — a docs directory usually mixes in images / assets.
 */
final class DirectoryLoader implements DocumentLoader
{
    /** @var array<string, string> extension => loader type */
    private array $extensions;

    /** @var array<string, DocumentLoader>|null pre-built override loaders */
    private ?array $loaders;

    /** @var bool walk subdirectories */
    private bool $recursive;

    /** @var array<string, mixed> extra metadata merged into every document */
    private array $metadata;

    /**
     * @param array<string, string>|null $extensions extension => type (markdown/text/html)
     * @param array<string, DocumentLoader>|null $loaders extension => loader instance overrides
     * @param array<string, mixed> $metadata
     */
    public function __construct(
        ?array $extensions = null,
        ?array $loaders = null,
        bool $recursive = true,
        array $metadata = []
    ) {
        $this->extensions = $extensions ?? [
            'md' => 'markdown',
            'markdown' => 'markdown',
            'html' => 'html',
            'htm' => 'html',
            'txt' => 'text',
            'text' => 'text',
        ];
        $this->loaders = $loaders;
        $this->recursive = $recursive;
        $this->metadata = $metadata;
    }

    public function load(string $source): array
    {
        if (! is_dir($source)) {
            throw new RelayException(sprintf('DirectoryLoader: "%s" is not a directory.', $source));
        }

        $iterator = $this->recursive
            ? new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS)
            )
            : new \DirectoryIterator($source);

        $documents = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file instanceof SplFileInfo || ! $file->isFile() || ! $file->isReadable()) {
                continue;
            }

            $extension = strtolower($file->getExtension());
            $type = $this->extensions[$extension] ?? null;
            if ($type === null) {
                continue;
            }

            foreach ($this->loaderFor($type)->load($file->getPathname()) as $document) {
                $documents[] = $document;
            }
        }

        // Deterministic order: by source path, then section index.
        usort($documents, static function (Document $a, Document $b): int {
            $sourceA = isset($a->metadata['source']) ? (string) $a->metadata['source'] : '';
            $sourceB = isset($b->metadata['source']) ? (string) $b->metadata['source'] : '';
            return $sourceA <=> $sourceB
                ?: ((int) ($a->metadata['section_index'] ?? 0)) <=> ((int) ($b->metadata['section_index'] ?? 0));
        });

        return $documents;
    }

    private function loaderFor(string $type): DocumentLoader
    {
        if (isset($this->loaders[$type])) {
            return $this->loaders[$type];
        }

        switch ($type) {
            case 'markdown':
            case 'md':
                return new MarkdownLoader($this->metadata);
            case 'html':
                return new HtmlLoader($this->metadata);
            case 'text':
            case 'txt':
                return new TextLoader($this->metadata);
            case 'pdf':
                return new PdfLoader($this->metadata);
            case 'docx':
            case 'word':
                return new DocxLoader($this->metadata);
            case 'json':
                return new JsonLoader($this->metadata);
            case 'jsonl':
            case 'ndjson':
                return new JsonLoader($this->metadata, ['format' => 'jsonl']);
            case 'csv':
                return new CsvLoader($this->metadata);
            default:
                throw new RelayException(sprintf('DirectoryLoader: unknown loader type "%s".', $type));
        }
    }
}
