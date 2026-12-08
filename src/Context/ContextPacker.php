<?php

declare(strict_types=1);

namespace Relay\Context;

/**
 * Selects and renders retrieved sources for a grounded prompt.
 *
 * Retrieval order is the relevance prior. ContextPacker keeps that prior while
 * optionally penalising redundant chunks, deduplicating overlap, truncating
 * individual sources and enforcing a token budget. It is pure PHP and shared
 * by every AI::answerWith*() entry point.
 */
final class ContextPacker
{
    /**
     * @param list<array<string, mixed>> $sources
     * @param array<string, mixed> $options
     *        max_context_tokens (0 = unlimited)
     *        max_items (0 = unlimited)
     *        max_source_chars (0 = unlimited, Unicode-safe)
     *        dedupe_threshold (0..1; 0 = exact duplicates only)
     *        diversity (0..1; MMR redundancy penalty)
     *        show_source (bool; prepend a metadata breadcrumb to each row)
     *        source_format (string; template with {title}/{section}/{path}/{id},
     *                       default "{title} > {section} > {path}")
     *        source_fields (list<string>; extra metadata keys to expose, used by
     *                       a callable source_format)
     *        wrap_sources (bool; wrap the context in <sources>...</sources> to
     *                      isolate untrusted text from the question)
     * @return array{context: string, sources: list<array<string, mixed>>}
     */
    public static function pack(array $sources, array $options = []): array
    {
        $maxTokens = isset($options['max_context_tokens']) ? max(0, (int) $options['max_context_tokens']) : 0;
        $maxItems = isset($options['max_items']) ? max(0, (int) $options['max_items']) : 0;
        $maxSourceChars = isset($options['max_source_chars']) ? max(0, (int) $options['max_source_chars']) : 0;
        $dedupeThreshold = isset($options['dedupe_threshold'])
            ? max(0.0, min(1.0, (float) $options['dedupe_threshold']))
            : 0.0;
        $diversity = isset($options['diversity'])
            ? max(0.0, min(1.0, (float) $options['diversity']))
            : 0.0;

        $candidates = [];
        $exactSeen = [];
        foreach ($sources as $index => $source) {
            $text = self::text($source);
            if ($text === '') {
                continue;
            }

            $truncated = false;
            if ($maxSourceChars > 0) {
                $shortened = self::truncate($text, $maxSourceChars);
                $truncated = $shortened !== $text;
                $text = $shortened;
            }

            $exactKey = strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
            if (isset($exactSeen[$exactKey])) {
                continue;
            }
            $exactSeen[$exactKey] = true;

            $row = $source;
            $row['text'] = $text;
            if ($truncated) {
                $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
                $metadata['truncated'] = true;
                $row['metadata'] = $metadata;
            }

            $candidates[] = [
                'index' => $index,
                'row' => $row,
                'text' => $text,
                'tokens' => self::shingles($text),
                'cost' => MessageWindow::estimateTokens($text),
            ];
        }

        $selected = [];
        $remaining = $candidates;
        $usedTokens = 0;

        while ($remaining !== [] && ($maxItems === 0 || count($selected) < $maxItems)) {
            $bestPosition = null;
            $bestScore = -PHP_FLOAT_MAX;
            foreach ($remaining as $position => $candidate) {
                $relevance = 1.0 / ($candidate['index'] + 1);
                $redundancy = self::maxSimilarity($candidate, $selected);
                $score = $relevance - ($diversity * $redundancy);
                if ($score > $bestScore) {
                    $bestScore = $score;
                    $bestPosition = $position;
                }
            }

            /** @var array<string, mixed> $candidate */
            $candidate = $remaining[$bestPosition];
            unset($remaining[$bestPosition]);

            if ($dedupeThreshold > 0.0 && self::maxSimilarity($candidate, $selected) >= $dedupeThreshold) {
                continue;
            }

            // Preserve the historical guarantee that at least one non-empty
            // source is kept. Later oversized sources are skipped so a small
            // relevant source can still use the remaining budget.
            if ($selected !== [] && $maxTokens > 0 && $usedTokens + $candidate['cost'] > $maxTokens) {
                continue;
            }

            $selected[] = $candidate;
            $usedTokens += $candidate['cost'];
        }

        usort($selected, static function (array $a, array $b): int {
            return $a['index'] <=> $b['index'];
        });

        $showSource = isset($options['show_source']) && (bool) $options['show_source'];
        $sourceFormat = isset($options['source_format']) && is_string($options['source_format'])
            ? $options['source_format']
            : '{title} > {section} > {path}';
        $wrapSources = isset($options['wrap_sources']) && (bool) $options['wrap_sources'];

        $lines = [];
        $rows = [];
        foreach ($selected as $candidate) {
            $number = count($rows) + 1;
            $prefix = $showSource ? self::breadcrumb($candidate['row'], $sourceFormat) : '';
            $lines[] = sprintf('[%d] %s%s', $number, $prefix, $candidate['text']);
            $rows[] = $candidate['row'];
        }

        $context = implode("\n", $lines);
        if ($wrapSources && $context !== '') {
            $context = "<sources>\n{$context}\n</sources>";
        }

        return ['context' => $context, 'sources' => $rows];
    }

    /**
     * Render a metadata breadcrumb prefix. Fills {title}/{section}/{path}/{id}
     * placeholders from the row's metadata, then collapses empty segments and
     * the "> " separators so a row with only a title yields "标题 > " etc.
     * Returns '' when no breadcrumb field is present.
     *
     * @param array<string, mixed> $source
     */
    private static function breadcrumb(array $source, string $format): string
    {
        $metadata = isset($source['metadata']) && is_array($source['metadata']) ? $source['metadata'] : [];
        $values = [
            'title' => self::metaString($metadata, 'title'),
            'section' => self::metaString($metadata, 'section'),
            'path' => self::metaString($metadata, 'path'),
            'id' => isset($source['id']) && is_string($source['id']) ? $source['id'] : self::metaString($metadata, 'id'),
        ];

        $label = $format;
        foreach ($values as $key => $value) {
            $label = str_replace('{'.$key.'}', $value, $label);
        }
        // Drop empty " > " segments and trim leftover separators/whitespace.
        $parts = array_values(array_filter(array_map('trim', explode('>', $label)), static function (string $p): bool {
            return $p !== '';
        }));
        if ($parts === []) {
            return '';
        }

        return implode(' > ', $parts).' — ';
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private static function metaString(array $metadata, string $key): string
    {
        if (isset($metadata[$key]) && is_string($metadata[$key])) {
            return trim($metadata[$key]);
        }

        return '';
    }

    private static function text(array $source): string
    {
        if (isset($source['text']) && is_string($source['text'])) {
            return trim($source['text']);
        }
        if (isset($source['content']) && is_string($source['content'])) {
            return trim($source['content']);
        }

        return '';
    }

    private static function truncate(string $text, int $limit): string
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false) {
            return substr($text, 0, $limit);
        }
        if (count($chars) <= $limit) {
            return $text;
        }

        return implode('', array_slice($chars, 0, $limit));
    }

    /**
     * Character bigrams are language-agnostic and work for both Chinese and
     * English without mbstring. Very short strings use the whole string.
     *
     * @return array<string, true>
     */
    private static function shingles(string $text): array
    {
        $compact = strtolower(preg_replace('/\s+/u', '', $text) ?? $text);
        $chars = preg_split('//u', $compact, -1, PREG_SPLIT_NO_EMPTY);
        if ($chars === false || $chars === []) {
            return [];
        }
        if (count($chars) === 1) {
            return [$chars[0] => true];
        }

        $tokens = [];
        for ($i = 0, $n = count($chars) - 1; $i < $n; $i++) {
            $tokens[$chars[$i].$chars[$i + 1]] = true;
        }

        return $tokens;
    }

    /**
     * @param array<string, mixed> $candidate
     * @param list<array<string, mixed>> $selected
     */
    private static function maxSimilarity(array $candidate, array $selected): float
    {
        if ($selected === [] || $candidate['tokens'] === []) {
            return 0.0;
        }

        $max = 0.0;
        foreach ($selected as $other) {
            if ($other['tokens'] === []) {
                continue;
            }
            $intersection = count(array_intersect_key($candidate['tokens'], $other['tokens']));
            $union = count($candidate['tokens']) + count($other['tokens']) - $intersection;
            $similarity = $union > 0 ? $intersection / $union : 0.0;
            $max = max($max, $similarity);
        }

        return $max;
    }
}
