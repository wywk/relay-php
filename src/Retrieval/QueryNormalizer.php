<?php

declare(strict_types=1);

namespace Relay\Retrieval;

/**
 * Normalizes user queries so that trivially-different spellings of the same
 * question collapse onto one cache key.
 *
 * Built-in steps, in order (each individually switchable):
 *  1. trim + fold consecutive whitespace to a single space
 *  2. full-width -> half-width conversion (letters, digits, punctuation,
 *     U+FF01-U+FF5E, U+3000). Hand-rolled mapping — no ext-intl needed.
 *  3. lowercase (mb_strtolower)
 *  4. strip punctuation (optional, off by default; uses Unicode \p{P}\p{S})
 *  5. synonym replacement via strtr (optional)
 *  6. user-supplied custom steps (callables string->string, run last)
 *
 * Deliberately NOT done: traditional/simplified conversion, pinyin,
 * tokenization — they need heavy deps and easily damage product codes,
 * names and other exact-match terms.
 */
final class QueryNormalizer
{
    private bool $collapseWhitespace;
    private bool $convertWidth;
    private bool $lowercase;
    private bool $stripPunctuation;

    /** @var array<string, string> */
    private array $synonyms;

    /** @var list<callable(string): string> */
    private array $customSteps;

    /**
     * Options:
     *  - collapse_whitespace: bool (default true)
     *  - convert_width:       bool (default true)
     *  - lowercase:           bool (default true)
     *  - strip_punctuation:   bool (default false)
     *  - synonyms:            array<string, string> — matched against the
     *                         normalized text, keys are normalized for you
     *  - steps:               list<callable(string): string>
     *
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->collapseWhitespace = $options['collapse_whitespace'] ?? true;
        $this->convertWidth = $options['convert_width'] ?? true;
        $this->lowercase = $options['lowercase'] ?? true;
        $this->stripPunctuation = $options['strip_punctuation'] ?? false;
        $this->synonyms = isset($options['synonyms']) && is_array($options['synonyms'])
            ? $options['synonyms']
            : [];
        $this->customSteps = isset($options['steps']) && is_array($options['steps'])
            ? array_values($options['steps'])
            : [];

        // Normalize synonym keys once so they match the produced text even
        // when written with full-width characters or mixed case.
        foreach ($this->synonyms as $key => $value) {
            $normalizedKey = $this->baseNormalize((string) $key);
            if ($normalizedKey !== (string) $key) {
                unset($this->synonyms[$key]);
                $this->synonyms[$normalizedKey] = $value;
            }
        }
    }

    public function normalize(string $query): string
    {
        $normalized = $this->baseNormalize($query);

        if ($this->synonyms !== []) {
            $normalized = strtr($normalized, $this->synonyms);
            if ($this->collapseWhitespace) {
                $normalized = preg_replace('/\s+/u', ' ', trim($normalized));
            }
        }

        foreach ($this->customSteps as $step) {
            $normalized = (string) $step($normalized);
        }

        return $normalized;
    }

    /**
     * The shared prefix of normalize(): trim/whitespace, width, case,
     * punctuation. Used both for queries and for synonym keys.
     */
    private function baseNormalize(string $query): string
    {
        if ($this->convertWidth) {
            $query = self::convertWidth($query);
        }

        if ($this->stripPunctuation) {
            $query = preg_replace('/[\p{P}\p{S}]+/u', ' ', $query);
        }

        if ($this->lowercase) {
            $query = mb_strtolower($query, 'UTF-8');
        }

        if ($this->collapseWhitespace) {
            $query = preg_replace('/\s+/u', ' ', trim($query));
        }

        return $query;
    }

    /**
     * Full-width (U+FF01..U+FF5E) -> ASCII, ideographic space -> space.
     */
    public static function convertWidth(string $text): string
    {
        $text = str_replace("\xE3\x80\x80", ' ', $text);

        return (string) preg_replace_callback(
            '/[\x{FF01}-\x{FF5E}]/u',
            static function (array $m): string {
                return chr(mb_ord($m[0], 'UTF-8') - 0xFEE0);
            },
            $text
        );
    }
}
