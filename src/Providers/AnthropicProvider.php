<?php

declare(strict_types=1);

namespace Relay\Providers;

use Generator;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Psr7\Utils;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\JsonSchema;
use Relay\DTO\StreamDelta;
use Relay\DTO\Usage;
use Relay\Exceptions\ProviderException;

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
 * - structured output (json_schema) is approximated with a system
 *   instruction; conformance is enforced client-side by Relay::chatJson()
 *
 * Implements the same Provider contract as OpenAICompatibleProvider, so it
 * participates in the same retry / fallback / circuit-breaker orchestration.
 */
final class AnthropicProvider implements Provider
{
    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var string */
    private string $anthropicVersion;

    /** @var ClientInterface */
    private ClientInterface $client;

    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        ClientInterface $client,
        string $anthropicVersion = '2023-06-01'
    ) {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->client = $client;
        $this->anthropicVersion = $anthropicVersion;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        try {
            $response = $this->client->request('POST', rtrim($this->baseUri, '/').'/messages', [
                'json' => $this->buildPayload($request),
                'headers' => $this->headers(),
            ]);
        } catch (GuzzleException $e) {
            throw new ProviderException(
                sprintf('[%s] HTTP request failed: %s', $this->name, $e->getMessage()),
                0, $e
            );
        }

        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw new ProviderException(sprintf('[%s] HTTP %d: %s', $this->name, $status, $body), $status);
        }

        $data = json_decode($body, true);
        if (! is_array($data)) {
            throw new ProviderException(sprintf('[%s] invalid JSON response', $this->name));
        }

        return new ChatResponse(
            self::joinTextBlocks($data),
            (string) ($data['model'] ?? ''),
            $this->name,
            isset($data['usage']) && is_array($data['usage']) ? self::usageFromArray($data['usage']) : null,
            isset($data['id']) ? (string) $data['id'] : null
        );
    }

    public function stream(ChatRequest $request): Generator
    {
        try {
            $response = $this->client->request('POST', rtrim($this->baseUri, '/').'/messages', [
                'json' => $this->buildPayload($request),
                'headers' => $this->headers(),
                'stream' => true,
            ]);
        } catch (GuzzleException $e) {
            throw new ProviderException(
                sprintf('[%s] HTTP request failed: %s', $this->name, $e->getMessage()),
                0, $e
            );
        }

        $status = $response->getStatusCode();
        $body = $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw new ProviderException(sprintf('[%s] HTTP %d: %s', $this->name, $status, $body), $status);
        }

        while (! $body->eof()) {
            $line = trim(Utils::readLine($body));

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
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(ChatRequest $request): array
    {
        $systemParts = [];
        $messages = [];
        foreach ($request->messages as $message) {
            if ($message->role === 'system') {
                $systemParts[] = $message->content;

                continue;
            }
            $messages[] = ['role' => $message->role, 'content' => $message->content];
        }

        $payload = [
            'model' => $request->model,
            'messages' => $messages,
            // Anthropic requires max_tokens; default to 4096 when unset.
            'max_tokens' => $request->maxTokens !== null ? $request->maxTokens : 4096,
        ];

        if ($systemParts !== []) {
            $payload['system'] = implode("\n\n", $systemParts);
        }
        if ($request->temperature !== null) {
            $payload['temperature'] = $request->temperature;
        }
        if ($request->jsonSchema !== null) {
            $payload['system'] = trim(($payload['system'] ?? '')."\n\n".$this->jsonSchemaInstruction($request->jsonSchema));
        }

        return array_replace($payload, $request->extra ?? []);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => $this->anthropicVersion,
        ];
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
     * Map Anthropic usage (input_tokens / output_tokens) onto the shared DTO.
     *
     * @param array<string, mixed> $data
     */
    private static function usageFromArray(array $data): Usage
    {
        $input = (int) ($data['input_tokens'] ?? 0);
        $output = (int) ($data['output_tokens'] ?? 0);

        return new Usage($input, $output, $input + $output);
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

        if ($type === 'content_block_delta') {
            $delta = isset($data['delta']) && is_array($data['delta']) ? $data['delta'] : [];
            if (($delta['type'] ?? '') === 'text_delta') {
                return new StreamDelta((string) ($delta['text'] ?? ''), null, null, null, $provider);
            }

            return null;
        }

        if ($type === 'message_start') {
            $usage = isset($data['message']['usage']) && is_array($data['message']['usage'])
                ? $data['message']['usage']
                : [];
            $input = (int) ($usage['input_tokens'] ?? 0);

            return new StreamDelta(null, 'assistant', null, new Usage($input, 0, $input), $provider);
        }

        if ($type === 'message_delta') {
            $usage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : [];
            $output = (int) ($usage['output_tokens'] ?? 0);
            $stopReason = isset($data['delta']['stop_reason']) ? (string) $data['delta']['stop_reason'] : null;

            return new StreamDelta(null, null, $stopReason, new Usage(0, $output, $output), $provider);
        }

        return null;
    }
}
