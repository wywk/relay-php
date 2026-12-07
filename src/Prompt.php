<?php

declare(strict_types=1);

namespace Relay;

use Relay\DTO\ChatRequest;
use Relay\DTO\ImagePart;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;

/**
 * Convenience helpers for assembling prompts without hand-writing message arrays.
 *
 * All helpers return plain Message lists or ChatRequest objects — Relay never
 * hides the DTOs from you, it just removes the boilerplate.
 */
final class Prompt
{
    /**
     * The most common one-shot shape: an optional system prompt + one user turn,
     * wrapped straight into a ChatRequest.
     */
    public static function chat(
        string $model,
        string $user,
        ?string $system = null,
        ?float $temperature = null,
        ?int $maxTokens = null,
        ?array $extra = null
    ): ChatRequest {
        $messages = $system !== null
            ? [Message::system($system), Message::user($user)]
            : [Message::user($user)];

        return new ChatRequest($model, $messages, $temperature, $maxTokens, $extra);
    }

    /**
     * Multimodal one-shot: an optional system prompt plus one user turn mixing
     * text and images. Images are ImagePart instances (path/base64/url/data URI).
     *
     * @param list<ImagePart> $images
     */
    public static function image(
        string $model,
        string $user,
        array $images,
        ?string $system = null,
        ?float $temperature = null,
        ?int $maxTokens = null
    ): ChatRequest {
        $userMessage = Message::withImages($user, $images);
        $messages = $system !== null
            ? [Message::system($system), $userMessage]
            : [$userMessage];

        return new ChatRequest($model, $messages, $temperature, $maxTokens);
    }

    /**
     * Build a few-shot prompt: optional system prompt, an instruction turn, then
     * alternating user/assistant example pairs the model can imitate.
     *
     * Each example must be a two-element array: [userText, assistantText].
     *
     * @param list<array{0: string, 1: string}> $examples
     *
     * @return list<Message>
     */
    public static function fewShot(string $instruction, array $examples, ?string $system = null): array
    {
        if ($examples === []) {
            throw new RelayException('fewShot() requires at least one example pair.');
        }

        $messages = [];

        if ($system !== null) {
            $messages[] = Message::system($system);
        }

        foreach ($examples as $index => $example) {
            if (! is_array($example) || count($example) !== 2
                || ! isset($example[0], $example[1])
                || ! is_string($example[0]) || ! is_string($example[1])
            ) {
                throw new RelayException(sprintf(
                    'fewShot() example #%d must be a [userText, assistantText] string pair.',
                    $index
                ));
            }

            $messages[] = Message::user($example[0]);
            $messages[] = Message::assistant($example[1]);
        }

        $messages[] = Message::user($instruction);

        return $messages;
    }

    /**
     * Interpolate `{{placeholder}}` variables into a prompt template.
     *
     * Placeholders may be written as {{name}} or {{ name }}. A placeholder with
     * no matching variable throws — silently sending a half-filled prompt to the
     * model is almost always a bug.
     *
     * @param array<string, string> $vars
     */
    public static function template(string $template, array $vars): string
    {
        $missing = [];

        $filled = preg_replace_callback(
            '/\{\{\s*([A-Za-z_][A-Za-z0-9_]*)\s*\}\}/',
            static function (array $match) use ($vars, &$missing): string {
                $key = $match[1];

                if (! array_key_exists($key, $vars)) {
                    $missing[] = $key;

                    return $match[0];
                }

                return (string) $vars[$key];
            },
            $template
        );

        if ($missing !== []) {
            throw new RelayException(sprintf(
                'Template variables not provided: %s',
                implode(', ', array_unique($missing))
            ));
        }

        return $filled;
    }
}
