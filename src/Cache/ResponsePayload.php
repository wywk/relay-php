<?php

declare(strict_types=1);

namespace Relay\Cache;

use Relay\DTO\ChatResponse;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;

/**
 * Serialization helpers shared by ResponseCache and SemanticResponseCache so
 * both store and restore ChatResponse objects in the same safe format.
 *
 * Anything decoded here is treated as untrusted cache data: malformed payloads
 * throw, and callers turn that into a cache miss.
 */
final class ResponsePayload
{
    /**
     * @return array<string, mixed>
     */
    public static function encode(ChatResponse $response): array
    {
        $toolCalls = [];
        foreach ($response->toolCalls as $call) {
            $toolCalls[] = [
                'id' => $call->id,
                'name' => $call->name,
                'arguments' => $call->arguments,
            ];
        }

        $usage = null;
        if ($response->usage !== null) {
            $u = $response->usage;
            $usage = [
                'prompt_tokens' => $u->promptTokens,
                'completion_tokens' => $u->completionTokens,
                'total_tokens' => $u->totalTokens,
                'prompt_tokens_details' => ['cached_tokens' => $u->cachedTokens],
                'cache_creation_input_tokens' => $u->cacheWriteTokens,
                'completion_tokens_details' => ['reasoning_tokens' => $u->reasoningTokens],
            ];
        }

        return [
            'content' => $response->content,
            'model' => $response->model,
            'provider' => $response->provider,
            'usage' => $usage,
            'request_id' => $response->requestId,
            'tool_calls' => $toolCalls,
            'finish_reason' => $response->finishReason,
            'reasoning' => $response->reasoning,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function decode(array $data): ChatResponse
    {
        if (! isset($data['content'], $data['model']) || ! is_string($data['content']) || ! is_string($data['model'])) {
            throw new \RuntimeException('Malformed cached response.');
        }

        $usage = isset($data['usage']) && is_array($data['usage'])
            ? Usage::fromArray($data['usage'])
            : null;

        $toolCalls = [];
        if (isset($data['tool_calls']) && is_array($data['tool_calls'])) {
            foreach ($data['tool_calls'] as $call) {
                if (is_array($call)) {
                    $toolCalls[] = new ToolCall(
                        (string) ($call['id'] ?? ''),
                        (string) ($call['name'] ?? ''),
                        (string) ($call['arguments'] ?? '')
                    );
                }
            }
        }

        return new ChatResponse(
            $data['content'],
            $data['model'],
            isset($data['provider']) && is_string($data['provider']) ? $data['provider'] : null,
            $usage,
            isset($data['request_id']) && is_string($data['request_id']) ? $data['request_id'] : null,
            $toolCalls,
            isset($data['finish_reason']) && is_string($data['finish_reason']) ? $data['finish_reason'] : null,
            isset($data['reasoning']) && is_string($data['reasoning']) ? $data['reasoning'] : null
        );
    }

    /**
     * Recursively sort associative arrays while preserving list order, so
     * ['a' => 1, 'b' => 2] and ['b' => 2, 'a' => 1] hash to the same value.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function canonicalize($value)
    {
        if (! is_array($value)) {
            return $value;
        }

        $isList = true;
        $expected = 0;
        foreach ($value as $key => $ignored) {
            if ($key !== $expected) {
                $isList = false;
                break;
            }
            $expected++;
        }

        if ($isList) {
            $list = [];
            foreach ($value as $item) {
                $list[] = self::canonicalize($item);
            }

            return $list;
        }

        ksort($value);
        $map = [];
        foreach ($value as $key => $item) {
            $map[$key] = self::canonicalize($item);
        }

        return $map;
    }
}
