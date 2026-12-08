<?php

declare(strict_types=1);

namespace Relay\Middleware;

/**
 * Single source of truth for PII redaction patterns.
 *
 * Both the outbound path (RedactionMiddleware scrubbing message text) and the
 * observability path (RedactingTraceSink scrubbing traces before they are
 * written) draw from here, so the two never mask differently.
 *
 * These are best-effort heuristics, NOT a compliance tool: callers own the
 * patterns and decide what is sensitive in their domain. Add domain rules via
 * the second constructor argument of the middleware/sink.
 */
final class PiiRules
{
    /**
     * The long-standing defaults: phone (mainland China mobile), email, and
     * 18-digit Chinese ID card. Kept byte-for-byte identical to the previous
     * RedactionMiddleware::commonRules() output for backward compatibility.
     *
     * @return array<string, string> regex => replacement
     */
    public static function commonRules(): array
    {
        return [
            '/\b1[3-9]\d{9}\b/' => '[REDACTED_PHONE]',
            '/\b[A-Za-z0-9._%+\-]+@[A-Za-z0-9.\-]+\.[A-Za-z]{2,}\b/' => '[REDACTED_EMAIL]',
            '/\b\d{17}[\dXx]\b/' => '[REDACTED_ID]',
        ];
    }

    /**
     * A broader preset for teams that want "reasonable PII coverage" out of the
     * box: the common rules plus bank card numbers (16–19 digits with optional
     * separators) and a generic 15-digit ID variant.
     *
     * @return array<string, string> regex => replacement
     */
    public static function piiRules(): array
    {
        return array_merge(self::commonRules(), [
            // Bank card: 16-19 digits, optional spaces/dashes every 4.
            '/\b(?:\d[ -]?){15,18}\d\b/' => '[REDACTED_CARD]',
            // Older 15-digit ID card.
            '/\b\d{15}\b/' => '[REDACTED_ID]',
        ]);
    }

    /**
     * Apply a rule set to a string. Null from preg_replace (e.g. a malformed
     * pattern supplied by the caller) is ignored so one bad rule cannot wipe
     * the text or throw.
     *
     * @param array<string, string> $rules
     */
    public static function redact(string $text, array $rules): string
    {
        foreach ($rules as $pattern => $replacement) {
            $result = @preg_replace($pattern, (string) $replacement, $text);
            if ($result !== null) {
                $text = $result;
            }
        }

        return $text;
    }
}
