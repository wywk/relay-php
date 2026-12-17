<?php

declare(strict_types=1);

namespace Relay\Providers;

use Generator;
use Relay\Async\PromiseInterface;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\JsonSchema;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\RequestHeaders;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;

/**
 * Talks to the Anthropic Messages API (Claude models).
 *
 * Differences from the OpenAI-compatible protocol this class maps away:
 * - auth via "x-api-key" header + "anthropic-version"
 * - system prompts are a top-level "system" string, not a message
 * - "max_tokens" is required (defaults to 4096 when not set)
 * - response content is a list of typed blocks (text, tool_use, ...)
 * - SSE chunks carry their event type inside the data payload ("type"),
 *   so no "event:" line tracking is needed
 * - tools use input_schema / tool_use blocks / tool_result blocks instead
 *   of OpenAI's function/tool_calls/role=tool shape
 * - structured output (json_schema) is approximated with a system
 *   instruction; conformance is enforced client-side by Relay::chatJson()
 *
 * Implements the same Provider contract as OpenAICompatibleProvider, so it
 * participates in the same retry / fallback / circuit-breaker orchestration.
 */
final class AnthropicProvider implements AsyncProvider
{
    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var string */
    private string $anthropicVersion;

    /** @var Transport */
    private Transport $transport;

    /** @var array<string, string|null> custom headers merged over the defaults (null removes a default) */
    private array $customHeaders;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers  custom headers; compared case-insensitively,
     *                                               a null value removes the default header
     */
    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        $http = null,
        string $anthropicVersion = '2023-06-01',
        float $timeout = 30.0,
        array $headers = []
    ) {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->anthropicVersion = $anthropicVersion;
        $this->customHeaders = $headers;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        try {
            return $this->parseResponse($this->transport->send($this->httpRequest($request, false)));
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }
    }

    public function chatAsync(ChatRequest $request): PromiseInterface
    {
        return $this->transport->sendAsync($this->httpRequest($request, false))->then(
            function (HttpResponse $response): ChatResponse {
                return $this->parseResponse($response);
            },
            function (\Throwable $e): ChatResponse {
                if ($e instanceof TransportException) {
                    throw ProviderErrorMapper::fromTransport($this->name, $e);
                }

                throw $e;
            }
        );
    }

    private function parseResponse(HttpResponse $response): ChatResponse
    {
        if (! $response->isSuccessful()) {
            throw ProviderErrorMapper::fromStatus(
                $this->name,
                $response->status(),
                $response->headers(),
                $response->body()
            );
        }

        $data = json_decode($response->body(), true);
        if (! is_array($data)) {
            throw new ProviderException(sprintf('[%s] invalid JSON response', $this->name));
        }

        return new ChatResponse(
            self::joinTextBlocks($data),
            (string) ($data['model'] ?? ''),
            $this->name,
            isset($data['usage']) && is_array($data['usage']) ? self::usageFromArray($data['usage']) : null,
            isset($data['id']) ? (string) $data['id'] : null,
            self::toolCallsFromBlocks($data),
            self::normalizeStopReason(isset($data['stop_reason']) ? (string) $data['stop_reason'] : null),
            self::joinThinkingBlocks($data)
        );
    }

    public function stream(ChatRequest $request): Generator
    {
        $streaming = $this->transport->stream($this->httpRequest($request, true));

        try {
            foreach ($streaming->lines() as $line) {
                $line = trim($line);

                // Skip empty lines, SSE comments, and "event:" lines — each data
                // payload already carries its event type in the "type" field.
                if ($line === '' || strpos($line, ':') === 0) {
                    continue;
                }
                if (strpos($line, 'data:') !== 0) {
                    continue;
                }

                $payload = trim(substr($line, 5));
                if ($payload === '[DONE]') {
                    break;
                }

                $data = json_decode($payload, true);
                if (! is_array($data)) {
                    throw new ProviderException(sprintf('[%s] invalid JSON chunk in stream', $this->name));
                }

                $delta = self::deltaFromAnthropicEvent($data, $this->name);
                if ($delta !== null) {
                    yield $delta;
                }
            }
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }
    }

    private function httpRequest(ChatRequest $request, bool $stream): HttpRequest
    {
        $headers = RequestHeaders::merge(
            [
                'x-api-key' => $this->apiKey,
                'anthropic-version' => $this->anthropicVersion,
                'Accept' => $stream ? 'text/event-stream' : 'application/json',
            ],
            $this->customHeaders
        );

        return HttpRequest::json(
            'POST',
            rtrim($this->baseUri, '/').'/messages',
            $this->buildPayload($request),
            $headers
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(ChatRequest $request): array
    {
        $systemParts = [];
        $systemCacheable = false;
        $messages = [];
        foreach ($request->messages as $message) {
            if ($message->role === 'system') {
                $systemParts[] = $message->content;
                if ($message->cacheable) {
                    $systemCacheable = true;
                }

                continue;
            }
            $messages[] = self::messageToAnthropic($message);
        }

        $payload = [
            'model' => $request->model,
            'messages' => $messages,
            // Anthropic requires max_tokens; default to 4096 when unset.
            'max_tokens' => $request->maxTokens !== null ? $request->maxTokens : 4096,
        ];

        if ($systemParts !== []) {
            $payload['system'] = self::systemPayload(implode("\n\n", $systemParts), $systemCacheable);
        }
        if ($request->temperature !== null) {
            $payload['temperature'] = $request->temperature;
        }
        if ($request->jsonSchema !== null) {
            $payload['system'] = self::appendSystemInstruction(
                $payload['system'] ?? null,
                $this->jsonSchemaInstruction($request->jsonSchema)
            );
        }
        if ($request->tools !== null && $request->tools !== []) {
            $tools = [];
            foreach ($request->tools as $tool) {
                $tools[] = $tool->toAnthropicArray();
            }
            $payload['tools'] = $tools;

            $choice = self::toolChoiceToAnthropic($request->toolChoice);
            if ($choice !== null) {
                $payload['tool_choice'] = $choice;
            }
        }

        return array_replace($payload, $request->extra ?? []);
    }

    /**
     * System prompt payload: plain string normally; when a cacheable system
     * message was supplied, emit a text block carrying an ephemeral
     * cache_control breakpoint so the prefix is cached across calls.
     *
     * @return string|list<array<string, mixed>>
     */
    private static function systemPayload(string $text, bool $cacheable)
    {
        if (! $cacheable) {
            return $text;
        }

        return [[
            'type' => 'text',
            'text' => $text,
            'cache_control' => ['type' => 'ephemeral'],
        ]];
    }

    /**
     * Append the structured-output instruction to the system payload,
     * whichever shape it currently has. When the system is a cached block
     * list, the instruction becomes an extra block AFTER the cache
     * breakpoint — the stable prefix stays cached, the instruction (which
     * varies per schema) does not pollute the cache key.
     *
     * @param string|list<array<string, mixed>>|null $system
     * @return string|list<array<string, mixed>>
     */
    private static function appendSystemInstruction($system, string $instruction)
    {
        if (is_array($system)) {
            $system[] = ['type' => 'text', 'text' => $instruction];

            return $system;
        }

        return trim((string) $system."\n\n".$instruction);
    }

    /**
     * Map a Relay message onto Anthropic's block-based message shape.
     *
     * @return array<string, mixed>
     */
    private static function messageToAnthropic(\Relay\DTO\Message $message): array
    {
        // A tool result is a user-role message carrying a tool_result block.
        if ($message->role === 'tool') {
            return [
                'role' => 'user',
                'content' => [[
                    'type' => 'tool_result',
                    'tool_use_id' => (string) $message->toolCallId,
                    'content' => $message->content,
                ]],
            ];
        }

        // An assistant tool-use message must use content blocks, not a string.
        if ($message->toolCalls !== null && $message->toolCalls !== []) {
            $blocks = [];
            if ($message->content !== '') {
                $blocks[] = ['type' => 'text', 'text' => $message->content];
            }
            foreach ($message->toolCalls as $call) {
                $input = $call->argumentsArray();
                $blocks[] = [
                    'type' => 'tool_use',
                    'id' => $call->id,
                    'name' => $call->name,
                    'input' => $input === [] ? new \stdClass() : $input,
                ];
            }

            return ['role' => 'assistant', 'content' => $blocks];
        }

        // Multimodal: Anthropic content is an ordered list of typed blocks.
        if ($message->parts !== null && $message->parts !== []) {
            $blocks = [];
            if ($message->content !== '') {
                $blocks[] = ['type' => 'text', 'text' => $message->content];
            }
            foreach ($message->parts as $part) {
                $blocks[] = $part->toAnthropicArray();
            }

            return ['role' => $message->role, 'content' => $blocks];
        }

        return ['role' => $message->role, 'content' => $message->content];
    }

    /**
     * OpenAI-style tool_choice → Anthropic tool_choice.
     * "none" is expressed by omitting tools altogether (Anthropic has no "none").
     *
     * @param string|array<string, mixed>|null $choice
     * @return array<string, mixed>|null
     */
    private static function toolChoiceToAnthropic($choice): ?array
    {
        if ($choice === null || $choice === 'none') {
            return null;
        }
        if ($choice === 'required' || $choice === 'any') {
            return ['type' => 'any'];
        }
        if ($choice === 'auto') {
            return ['type' => 'auto'];
        }
        if (is_array($choice)) {
            // {"type":"function","function":{"name":"..."}} → named tool
            if (isset($choice['function']) && is_array($choice['function']) && isset($choice['function']['name'])) {
                return ['type' => 'tool', 'name' => (string) $choice['function']['name']];
            }
            if (isset($choice['name'])) {
                return ['type' => 'tool', 'name' => (string) $choice['name']];
            }
            if (isset($choice['type'])) {
                return ['type' => (string) $choice['type']];
            }
        }

        return null;
    }

    private function jsonSchemaInstruction(JsonSchema $schema): string
    {
        return 'Respond with ONLY a single valid JSON object (no markdown fences, no explanation) '
            .'that conforms to this JSON schema: '.json_encode($schema->schema);
    }

    /**
     * Concatenate all text blocks of a Messages API response.
     *
     * @param array<string, mixed> $data
     */
    private static function joinTextBlocks(array $data): string
    {
        $text = '';
        $blocks = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }

        return $text;
    }

    /**
     * Concatenate all extended-thinking blocks of an Anthropic Messages API
     * response. Returns null when no thinking block is present so the DTO's
     * hasReasoning() stays false for ordinary responses.
     *
     * @param array<string, mixed> $data
     */
    private static function joinThinkingBlocks(array $data): ?string
    {
        $blocks = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];
        $text = '';
        $found = false;

        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? '') === 'thinking') {
                $text .= (string) ($block['thinking'] ?? '');
                $found = true;
            }
        }

        return $found ? $text : null;
    }

    /**
     * Extract tool_use blocks into protocol-neutral ToolCall objects.
     *
     * @param array<string, mixed> $data
     * @return list<ToolCall>
     */
    private static function toolCallsFromBlocks(array $data): array
    {
        $calls = [];
        $blocks = isset($data['content']) && is_array($data['content']) ? $data['content'] : [];

        foreach ($blocks as $block) {
            if (! is_array($block) || ($block['type'] ?? '') !== 'tool_use') {
                continue;
            }

            $input = isset($block['input']) && is_array($block['input']) ? $block['input'] : [];
            $calls[] = new ToolCall(
                (string) ($block['id'] ?? ''),
                (string) ($block['name'] ?? ''),
                $input === [] ? '{}' : (string) json_encode($input)
            );
        }

        return $calls;
    }

    /**
     * Map Anthropic's "tool_use" stop reason onto the shared "tool_calls"
     * vocabulary; all other reasons stay as the provider reported them.
     */
    private static function normalizeStopReason(?string $reason): ?string
    {
        return $reason === 'tool_use' ? 'tool_calls' : $reason;
    }

    /**
     * Map Anthropic usage (input_tokens / output_tokens) onto the shared DTO.
     *
     * @param array<string, mixed> $data
     */
    private static function usageFromArray(array $data): Usage
    {
        $input = (int) ($data['input_tokens'] ?? 0);
        $output = (int) ($data['output_tokens'] ?? 0);

        // Anthropic does not expose a separate thinking-token counter (they are
        // included in output_tokens), but some compatible gateways do.
        $reasoningTokens = (int) ($data['reasoning_tokens'] ?? 0);

        return new Usage(
            $input,
            $output,
            $input + $output,
            (int) ($data['cache_read_input_tokens'] ?? 0),
            (int) ($data['cache_creation_input_tokens'] ?? 0),
            $reasoningTokens
        );
    }

    /**
     * Translate one Anthropic SSE event into a StreamDelta; null for events
     * that carry no incremental content (ping, block start/stop, message_stop).
     *
     * @param array<string, mixed> $data
     */
    private static function deltaFromAnthropicEvent(array $data, string $provider): ?StreamDelta
    {
        $type = isset($data['type']) ? (string) $data['type'] : '';
        $index = isset($data['index']) ? (int) $data['index'] : 0;

        if ($type === 'content_block_start') {
            $block = isset($data['content_block']) && is_array($data['content_block']) ? $data['content_block'] : [];
            if (($block['type'] ?? '') === 'tool_use') {
                return new StreamDelta(
                    null, null, null, null, $provider,
                    [[
                        'index' => $index,
                        'id' => (string) ($block['id'] ?? ''),
                        'name' => (string) ($block['name'] ?? ''),
                        'arguments' => '',
                    ]]
                );
            }

            return null;
        }

        if ($type === 'content_block_delta') {
            $delta = isset($data['delta']) && is_array($data['delta']) ? $data['delta'] : [];
            if (($delta['type'] ?? '') === 'text_delta') {
                return new StreamDelta((string) ($delta['text'] ?? ''), null, null, null, $provider);
            }
            if (($delta['type'] ?? '') === 'thinking_delta') {
                return new StreamDelta(
                    null, null, null, null, $provider, null,
                    (string) ($delta['thinking'] ?? '')
                );
            }
            if (($delta['type'] ?? '') === 'input_json_delta') {
                return new StreamDelta(
                    null, null, null, null, $provider,
                    [['index' => $index, 'arguments' => (string) ($delta['partial_json'] ?? '')]]
                );
            }

            return null;
        }

        if ($type === 'message_start') {
            $usage = isset($data['message']['usage']) && is_array($data['message']['usage'])
                ? $data['message']['usage']
                : [];
            $input = (int) ($usage['input_tokens'] ?? 0);
            $read = (int) ($usage['cache_read_input_tokens'] ?? 0);
            $write = (int) ($usage['cache_creation_input_tokens'] ?? 0);

            return new StreamDelta(
                null, 'assistant', null, new Usage($input, 0, $input, $read, $write), $provider
            );
        }

        if ($type === 'message_delta') {
            $usage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : [];
            $output = (int) ($usage['output_tokens'] ?? 0);
            $stopReason = isset($data['delta']['stop_reason']) ? (string) $data['delta']['stop_reason'] : null;
            $read = (int) ($usage['cache_read_input_tokens'] ?? 0);
            $write = (int) ($usage['cache_creation_input_tokens'] ?? 0);
            $reasoning = (int) ($usage['reasoning_tokens'] ?? 0);

            return new StreamDelta(
                null, null, self::normalizeStopReason($stopReason),
                new Usage(0, $output, $output, $read, $write, $reasoning), $provider
            );
        }

        return null;
    }
}
