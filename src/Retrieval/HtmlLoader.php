<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\DocumentLoader;
use Relay\DTO\Document;
use Relay\Exceptions\RelayException;

/**
 * Loads an HTML file as plain text: strips script/style/comments and tags,
 * decodes entities, collapses whitespace. The <title> is kept as metadata.
 *
 * Structure-aware splitting (per <h1>/<h2>) is deliberately not done here —
 * HTML markup in the wild is too messy for reliable heading detection; use
 * MarkdownLoader for structured sources and let the KnowledgeBase splitter
 * handle HTML text.
 */
final class HtmlLoader implements DocumentLoader
{
    /** @var array<string, mixed> extra metadata merged into the document */
    private array $metadata;

    /** @param array<string, mixed> $metadata */
    public function __construct(array $metadata = [])
    {
        $this->metadata = $metadata;
    }

    public function load(string $source): array
    {
        $html = @file_get_contents($source);
        if ($html === false) {
            throw new RelayException(sprintf('HtmlLoader: cannot read "%s".', $source));
        }

        $text = $this->toText($html, $title);
        if (trim($text) === '') {
            return [];
        }

        $metadata = array_merge($this->metadata, ['source' => $source]);
        if ($title !== null && $title !== '') {
            $metadata['title'] = $title;
        }

        return [new Document($text, $metadata)];
    }

    /**
     * Strip an HTML string down to readable text; $title receives <title>.
     */
    public function toText(string $html, ?string &$title = null): string
    {
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $m) === 1) {
            $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        // Drop non-content blocks entirely (with their bodies), then comments.
        $html = preg_replace('/<(script|style|noscript|template)\b[^>]*>.*?<\/\1>/is', '', $html) ?? $html;
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? $html;

        // Turn block-closing / break tags into newlines so paragraphs stay separated.
        $html = preg_replace('/<\/(p|div|h[1-6]|li|tr|section|article|header|footer|blockquote|pre)>/i', "\n", $html) ?? $html;
        $html = preg_replace('/<(br|hr)\s*\/?>/i', "\n", $html) ?? $html;

        // Strip whatever tags remain.
        $text = strip_tags($html);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // Normalise whitespace: trim each line, collapse runs of blanks.
        $lines = [];
        foreach (explode("\n", $text) as $line) {
            $line = trim(preg_replace('/[ \t]+/', ' ', $line) ?? $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }
}
