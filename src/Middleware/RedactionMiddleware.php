<?php

declare(strict_types=1);

namespace Relay\Middleware;

use Relay\Contracts\Middleware;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;

/**
 * Redacts sensitive content in message text before it leaves the process.
 *
 * Rules are regex => replacement pairs applied with preg_replace to every
 * message's content. This is a best-effort client-side guard, not a compliance
 * tool — callers own the patterns and decide what is sensitive in their domain.
 *
 * System messages can optionally be skipped (they often carry deliberate
 * instructions rather than user data) while still scrubbing user/assistant/
 * tool text.
 */
final class RedactionMiddleware implements Middleware
{
    /** @var array<string, string> regex => replacement */
    private array $rules;

    /** @var bool */
    private bool $includeSystem;

    /**
     * @param array<string, string> $rules regex => replacement
     */
    public function __construct(array $rules = [], bool $includeSystem = true)
    {
        $this->rules = $rules;
        $this->includeSystem = $includeSystem;
    }

    /**
     * A few useful built-in patterns (phone / email / Chinese ID card).
     * Delegates to {@see PiiRules::commonRules()} — the single source shared
     * with the trace sinks, so outbound and persisted traces mask identically.
     *
     * @return array<string, string>
     */
    public static function commonRules(): array
    {
        return PiiRules::commonRules();
    }

    /**
     * A broader preset: common rules plus bank card and 15-digit ID variants.
     *
     * @return array<string, string>
     */
    public static function piiRules(): array
    {
        return PiiRules::piiRules();
    }

    public function handle(ChatRequest $request, callable $next): ChatRequest
    {
        if ($this->rules === []) {
            return $next($request);
        }

        $messages = [];
        foreach ($request->messages as $message) {
            if (! $this->includeSystem && $message->role === 'system') {
                $messages[] = $message;
                continue;
            }
            $messages[] = new Message(
                $message->role,
                $this->redact($message->content),
                $message->toolCallId,
                $message->toolCalls
            );
        }

        return $next($request->withMessages($messages));
    }

    private function redact(string $content): string
    {
        foreach ($this->rules as $pattern => $replacement) {
            $result = preg_replace($pattern, $replacement, $content);
            if ($result !== null) {
                $content = $result;
            }
        }

        return $content;
    }
}
