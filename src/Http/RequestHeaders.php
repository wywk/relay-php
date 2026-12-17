<?php

declare(strict_types=1);

namespace Relay\Http;

/**
 * Merges user-supplied request headers over a provider's defaults.
 *
 * Header names are compared case-insensitively so a custom "authorization"
 * replaces the default "Authorization" instead of being sent twice. A custom
 * value of null removes the default header entirely — used by the Azure
 * OpenAI preset to drop "Authorization: Bearer ..." in favour of "api-key".
 */
final class RequestHeaders
{
    /**
     * @param array<string, string> $defaults
     * @param array<string, string|null> $custom
     * @return array<string, string>
     */
    public static function merge(array $defaults, array $custom): array
    {
        if ($custom === []) {
            return $defaults;
        }

        $result = $defaults;
        foreach ($custom as $name => $value) {
            $header = trim((string) $name);
            if ($header === '') {
                continue;
            }

            foreach (array_keys($result) as $existing) {
                if (strcasecmp((string) $existing, $header) === 0) {
                    unset($result[$existing]);
                }
            }

            if ($value === null) {
                continue;
            }

            $result[$header] = (string) $value;
        }

        return $result;
    }
}
