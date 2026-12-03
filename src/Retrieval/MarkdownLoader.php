<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Splits a Markdown file into one Document per heading section.
 *
 * Behaviour modelled after LangChain's MarkdownHeaderTextSplitter:
 *  - every ATX heading (#..######) starts a new section;
 *  - each section carries the full ancestor chain in `heading_path`
 *    (e.g. "部署 > Milvus 部署指南 > Standalone"), so retrieval can cite
 *    context that got trimmed;
 *  - front matter (leading `---` block with flat `key: value` lines) is
 *    parsed into metadata;
 *  - text before the first heading becomes an intro section (level 0).
 *
 * Oversized sections are still chunked by the KnowledgeBase splitter.
 */
final class MarkdownLoader implements DocumentLoader
{
    /** @var array<string, mixed> extra metadata merged into every section */
    private array $metadata;

    /** @param array<string, mixed> $metadata */
    public function __construct(array $metadata = [])
    {
        $this->metadata = $metadata;
    }

    public function load(string $source): array
    {
        $content = @file_get_contents($source);
        if ($content === false) {
            throw new RelayException(sprintf('MarkdownLoader: cannot read "%s".', $source));
        }

        $frontMatter = [];
        $content = $this->stripFrontMatter($content, $frontMatter);

        // Normalise line endings so ^...$m anchors behave identically everywhere.
        $content = str_replace("\r\n", "\n", $content);

        // Collect heading lines (ATX style, 1-6 hashes, ignore fenced code blocks).
        $lines = explode("\n", $content);
        $sections = [];      // [level, title, contentLines[]]
        $inFence = false;    // inside ``` / ~~~ fence
        $currentLevel = 0;   // 0 = intro before any heading
        $currentTitle = null;
        $buffer = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (preg_match('/^(```|~~~)/', $trimmed) === 1) {
                $inFence = ! $inFence;
            }

            $heading = (! $inFence && preg_match('/^(#{1,6})\s+(\S.*)$/', $trimmed, $m) === 1)
                ? ['level' => strlen($m[1]), 'title' => trim($m[2])]
                : null;

            if ($heading !== null) {
                if ($buffer !== [] || $currentTitle !== null) {
                    $sections[] = ['level' => $currentLevel, 'title' => $currentTitle, 'lines' => $buffer];
                }
                $currentLevel = $heading['level'];
                $currentTitle = $heading['title'];
                $buffer = [];

                continue;
            }

            $buffer[] = $line;
        }
        if ($buffer !== [] || $currentTitle !== null) {
            $sections[] = ['level' => $currentLevel, 'title' => $currentTitle, 'lines' => $buffer];
        }

        // Build documents with ancestor heading paths.
        $documents = [];
        $stack = [];   // [level, title] ancestors currently open
        foreach ($sections as $section) {
            $level = $section['level'];
            $title = $section['title'];

            if ($level > 0) {
                while ($stack !== [] && $stack[count($stack) - 1]['level'] >= $level) {
                    array_pop($stack);
                }
                $stack[] = ['level' => $level, 'title' => (string) $title];
            }

            $body = trim(implode("\n", $section['lines']));
            if ($body === '') {
                continue;   // heading with no body: not worth an empty chunk
            }

            $headingPath = [];
            foreach ($stack as $entry) {
                $headingPath[] = $entry['title'];
            }

            $metadata = array_merge($this->metadata, $frontMatter, [
                'source' => $source,
                'section_index' => count($documents),
            ]);
            if ($level > 0) {
                // Front matter / caller metadata take precedence over the
                // heading text for the "title" key.
                if (! isset($metadata['title'])) {
                    $metadata['title'] = (string) $title;
                }
                $metadata['level'] = $level;
                $metadata['heading_path'] = implode(' > ', $headingPath);
            }

            $documents[] = new Document($body, $metadata);
        }

        return $documents;
    }

    /**
     * Parse and remove a leading `---` front-matter block. Only flat
     * `key: value` scalar lines are understood; anything else is ignored.
     *
     * @param array<string, string> $out parsed key => value pairs
     */
    private function stripFrontMatter(string $content, array &$out): string
    {
        $out = [];
        if (strpos(ltrim($content), "---\n") !== 0 && ltrim($content) !== "---\n") {
            return $content;
        }

        $start = strpos($content, '---');
        $end = strpos($content, "\n---", $start + 3);
        if ($end === false) {
            return $content;
        }

        $block = substr($content, $start + 3, $end - $start - 3);
        foreach (explode("\n", ltrim($block, "\n")) as $line) {
            $line = trim($line);
            if ($line === '' || strpos($line, ':') === false) {
                continue;
            }
            list($key, $value) = explode(':', $line, 2);
            $key = trim($key);
            $value = trim($value);
            if ($key !== '' && $value !== '' && preg_match('/^[A-Za-z0-9_\-]+$/', $key) === 1) {
                $out[$key] = $value;
            }
        }

        return substr($content, $end + 4);
    }
}
