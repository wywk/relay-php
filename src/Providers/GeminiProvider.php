<?php

declare(strict_types=1);

namespace Relay\Providers;

use Generator;
use Relay\Async\PromiseInterface;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\ImagePart;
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
 * Talks to Google's Gemini API (generativelanguage) natively.
 *
 * Mapping notes (Relay → Gemini):
 *  - auth: "x-goog-api-key" header
 *  - endpoint: {base}/v1beta/models/{model}:generateContent
 *              {base}/v1beta/models/{model}:streamGenerateContent?alt=sse
 *  - system messages → top-level systemInstruction
 *  - user / assistant → contents[].role = "user" / "model"
 *  - images → inlineData (base64) or fileData (URL)
 *  - tools → tools[0].functionDeclarations; toolChoice → toolConfig
 *  - assistant tool calls → functionCall parts; tool results → user-role
 *    functionResponse parts (name resolved from the earlier call id)
 *  - JSON Schema → generationConfig.responseMimeType = application/json plus a
 *    schema instruction appended to systemInstruction (validated client-side
 *    by Relay::chatJson())
 *  - usage → promptTokenCount / candidatesTokenCount / totalTokenCount /
 *    cachedContentTokenCount / thoughtsTokenCount
 *  - thought parts (part.thought = true) → ChatResponse::$reasoning
 */
final class GeminiProvider implements AsyncProvider
{
    private const DEFAULT_BASE_URI = 'https://generativelanguage.googleapis.com';

    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var Transport */
    private Transport $transport;

    /** @var array<string, string|null> custom headers merged over the defaults */
    private array $customHeaders;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers
     */
    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri = self::DEFAULT_BASE_URI,
        $http = null,
        float $timeout = 30.0,
        array $headers = []
    ) {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri !== '' ? $baseUri : self::DEFAULT_BASE_URI;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->customHeaders = $headers;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        try {
            return $this->parseResponse($this->transport->send($this->httpRequest($request, false)), $request);
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }
    }

    public function chatAsync(ChatRequest $request): PromiseInterface
    {
        return $this->transport->sendAsync($this->httpRequest($request, false))->then(
            function (HttpResponse $response) use ($request): ChatResponse {
                return $this->parseResponse($response, $request);
            },
            function (\Throwable $e): ChatResponse {
                if ($e instanceof TransportException) {
                    throw ProviderErrorMapper::fromTransport($this->name, $e);
                }

                throw $e;
            }
        );
    }

    public function stream(ChatRequest $request): Generator
    {
        $streaming = $this->transport->stream($this->httpRequest($request, true));

        $callIndex = 0;
        $roleSent = false;
        $hasToolCalls = false;

        try {
            foreach ($streaming->lines() as $line) {
                $line = trim($line);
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
                if (isset($data['error']) && is_array($data['error'])) {
                    throw self::errorFromArray($data['error'], $this->name);
                }

                $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
                    ? $data['candidates'][0]
                    : [];
                $parts = isset($candidate['content']['parts']) && is_array($candidate['content']['parts'])
                    ? $candidate['content']['parts']
                    : [];

                $content = null;
                $reasoning = null;
                $toolDeltas = null;

                foreach ($parts as $part) {
                    if (! is_array($part)) {
                        continue;
                    }
                    if (isset($part['thought']) && $part['thought'] === true && isset($part['text']) && is_string($part['text'])) {
                        $reasoning = ($reasoning ?? '').$part['text'];
                        continue;
                    }
                    if (isset($part['text']) && is_string($part['text'])) {
                        $content = ($content ?? '').$part['text'];
                        continue;
                    }
                    if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                        $callIndex++;
                        $hasToolCalls = true;
                        $toolDeltas = $toolDeltas ?? [];
                        $toolDeltas[] = self::functionCallDelta($part['functionCall'], $callIndex);
                    }
                }

                $usage = isset($data['usageMetadata']) && is_array($data['usageMetadata'])
                    ? self::usageFromArray($data['usageMetadata'])
                    : null;
                $finish = isset($candidate['finishReason']) && is_string($candidate['finishReason']) && $candidate['finishReason'] !== ''
                    ? self::mapFinishReason($candidate['finishReason'], $hasToolCalls)
                    : null;

                if ($content === null && $reasoning === null && $toolDeltas === null && $usage === null && $finish === null) {
                    continue;
                }

                $delta = new StreamDelta(
                    $content,
                    $roleSent ? null : 'assistant',
                    $finish,
                    $usage,
                    $this->name,
                    $toolDeltas,
                    $reasoning
                );
                $roleSent = true;
                yield $delta;
            }
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }
    }

    private function httpRequest(ChatRequest $request, bool $stream): HttpRequest
    {
        $headers = RequestHeaders::merge(
            [
                'x-goog-api-key' => $this->apiKey,
                'Accept' => $stream ? 'text/event-stream' : 'application/json',
            ],
            $this->customHeaders
        );

        $action = $stream ? 'streamGenerateContent' : 'generateContent';

        return HttpRequest::json(
            'POST',
            $this->endpoint($request->model, $action, $stream),
            $this->buildPayload($request),
            $headers
        );
    }

    private function endpoint(string $model, string $action, bool $stream): string
    {
        $base = rtrim($this->baseUri, '/');
        if (! preg_match('#/v1(beta)?$#', $base)) {
            $base .= '/v1beta';
        }
        $model = (string) preg_replace('#^models/#', '', $model);
        $url = $base.'/models/'.rawurlencode($model).':'.$action;

        if ($stream) {
            $url .= (strpos($url, '?') === false ? '?' : '&').'alt=sse';
        }

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPayload(ChatRequest $request): array
    {
        $systemParts = [];
        $contents = [];
        /** @var array<string, string> $callNames toolCallId => function name */
        $callNames = [];

        foreach ($request->messages as $message) {
            if ($message->role === 'system') {
                $systemParts[] = $message->content;
                continue;
            }

            if ($message->role === 'tool') {
                $callId = (string) $message->toolCallId;
                $name = $callNames[$callId] ?? $callId;
                $contents[] = [
                    'role' => 'user',
                    'parts' => [[
                        'functionResponse' => [
                            'name' => $name,
                            'response' => self::toolResponsePayload($message->content),
                        ],
                    ]],
                ];
                continue;
            }

            if ($message->toolCalls !== null && $message->toolCalls !== []) {
                $parts = [];
                if ($message->content !== '') {
                    $parts[] = ['text' => $message->content];
                }
                foreach ($message->toolCalls as $call) {
                    $callNames[$call->id] = $call->name;
                    $args = $call->argumentsArray();
                    $parts[] = [
                        'functionCall' => [
                            'name' => $call->name,
                            'args' => $args === [] ? new \stdClass() : $args,
                        ],
                    ];
                }
                $contents[] = ['role' => 'model', 'parts' => $parts];
                continue;
            }

            $role = $message->role === 'assistant' ? 'model' : 'user';
            $parts = [];

            $hasParts = $message->parts !== null && $message->parts !== [];
            if ($message->content !== '' || ! $hasParts) {
                $parts[] = ['text' => $message->content];
            }
            if ($hasParts) {
                foreach ($message->parts as $image) {
                    if ($image instanceof ImagePart) {
                        $parts[] = self::imageToPart($image);
                    }
                }
            }

            $contents[] = ['role' => $role, 'parts' => $parts];
        }

        $payload = ['contents' => $contents];

        $generation = [];
        if ($request->temperature !== null) {
            $generation['temperature'] = $request->temperature;
        }
        if ($request->maxTokens !== null) {
            $generation['maxOutputTokens'] = $request->maxTokens;
        }

        $systemText = implode("\n\n", $systemParts);
        if ($request->jsonSchema !== null) {
            $generation['responseMimeType'] = 'application/json';
            $instruction = 'Respond with ONLY a single valid JSON object (no markdown fences, no explanation) '
                .'that conforms to this JSON schema: '.json_encode($request->jsonSchema->schema);
            $systemText = $systemText === '' ? $instruction : $systemText."\n\n".$instruction;
        }

        if ($systemText !== '') {
            $payload['systemInstruction'] = ['parts' => [['text' => $systemText]]];
        }
        if ($generation !== []) {
            $payload['generationConfig'] = $generation;
        }

        if ($request->tools !== null && $request->tools !== []) {
            $declarations = [];
            foreach ($request->tools as $tool) {
                $declaration = [
                    'name' => $tool->name,
                    'parameters' => $tool->parameters,
                ];
                if ($tool->description !== '') {
                    $declaration['description'] = $tool->description;
                }
                $declarations[] = $declaration;
            }
            $payload['tools'] = [['functionDeclarations' => $declarations]];

            $config = self::toolConfig($request->toolChoice);
            if ($config !== null) {
                $payload['toolConfig'] = $config;
            }
        }

        return array_replace($payload, $request->extra ?? []);
    }

    /**
     * @param array<string, mixed> $toolCall
     * @return array<string, mixed>
     */
    private static function functionCallDelta(array $toolCall, int $index): array
    {
        $args = isset($toolCall['args']) ? $toolCall['args'] : [];
        if ($args === null || $args === []) {
            $arguments = '{}';
        } else {
            $encoded = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $arguments = $encoded === false ? '{}' : $encoded;
        }

        $id = isset($toolCall['id']) && is_string($toolCall['id']) && $toolCall['id'] !== ''
            ? $toolCall['id']
            : 'call_'.$index;

        return [
            'index' => $index - 1,
            'id' => $id,
            'type' => 'function',
            'function' => [
                'name' => (string) ($toolCall['name'] ?? ''),
                'arguments' => $arguments,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function imageToPart(ImagePart $image): array
    {
        $storage = $image->toStorageArray();
        if ($storage['kind'] === 'base64') {
            return [
                'inlineData' => [
                    'mimeType' => $storage['media_type'],
                    'data' => $storage['data'],
                ],
            ];
        }

        return ['fileData' => ['fileUri' => $storage['data']]];
    }

    /**
     * Tool result payload for functionResponse.response. JSON object results are
     * passed through as the response object; anything else is wrapped under
     * "result".
     *
     * @return array<string, mixed>
     */
    private static function toolResponsePayload(string $content): array
    {
        $decoded = json_decode($content, true);
        if (is_array($decoded) && $decoded !== [] && ! self::isList($decoded)) {
            return $decoded;
        }

        return ['result' => $content];
    }

    /**
     * @param string|array<string, mixed>|null $choice
     * @return array<string, mixed>|null
     */
    private static function toolConfig($choice): ?array
    {
        if ($choice === null || $choice === 'auto') {
            return null;
        }
        if ($choice === 'none') {
            return ['functionCallingConfig' => ['mode' => 'NONE']];
        }
        if ($choice === 'required' || $choice === 'any') {
            return ['functionCallingConfig' => ['mode' => 'ANY']];
        }
        if (is_array($choice)) {
            $name = null;
            if (isset($choice['function']) && is_array($choice['function']) && isset($choice['function']['name'])) {
                $name = (string) $choice['function']['name'];
            } elseif (isset($choice['name'])) {
                $name = (string) $choice['name'];
            }
            if ($name !== null && $name !== '') {
                return ['functionCallingConfig' => ['mode' => 'ANY', 'allowedFunctionNames' => [$name]]];
            }
        }

        return null;
    }

    private function parseResponse(HttpResponse $response, ChatRequest $request): ChatResponse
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
        if (isset($data['error']) && is_array($data['error'])) {
            throw self::errorFromArray($data['error'], $this->name);
        }

        $candidate = isset($data['candidates'][0]) && is_array($data['candidates'][0])
            ? $data['candidates'][0]
            : [];
        $parts = isset($candidate['content']['parts']) && is_array($candidate['content']['parts'])
            ? $candidate['content']['parts']
            : [];

        $content = '';
        $reasoning = '';
        $calls = [];
        $callIndex = 0;

        foreach ($parts as $part) {
            if (! is_array($part)) {
                continue;
            }
            if (isset($part['thought']) && $part['thought'] === true && isset($part['text']) && is_string($part['text'])) {
                $reasoning .= $part['text'];
                continue;
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $content .= $part['text'];
                continue;
            }
            if (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $callIndex++;
                $fc = $part['functionCall'];
                $args = isset($fc['args']) && is_array($fc['args']) && $fc['args'] !== []
                    ? $fc['args']
                    : new \stdClass();
                $encoded = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $id = isset($fc['id']) && is_string($fc['id']) && $fc['id'] !== ''
                    ? $fc['id']
                    : 'call_'.$callIndex;
                $calls[] = new ToolCall(
                    $id,
                    (string) ($fc['name'] ?? ''),
                    $encoded === false ? '{}' : $encoded
                );
            }
        }

        $model = isset($data['modelVersion']) && is_string($data['modelVersion']) && $data['modelVersion'] !== ''
            ? $data['modelVersion']
            : $request->model;
        $model = (string) preg_replace('#^models/#', '', $model);

        $finishRaw = isset($candidate['finishReason']) && is_string($candidate['finishReason'])
            ? $candidate['finishReason']
            : null;
        $finish = $finishRaw !== null && $finishRaw !== ''
            ? self::mapFinishReason($finishRaw, $calls !== [])
            : ($calls !== [] ? 'tool_calls' : null);

        $requestId = null;
        if (isset($data['responseId']) && is_string($data['responseId'])) {
            $requestId = $data['responseId'];
        } elseif (isset($data['id']) && is_string($data['id'])) {
            $requestId = $data['id'];
        }

        return new ChatResponse(
            $content,
            $model,
            $this->name,
            isset($data['usageMetadata']) && is_array($data['usageMetadata'])
                ? self::usageFromArray($data['usageMetadata'])
                : null,
            $requestId,
            $calls,
            $finish,
            $reasoning === '' ? null : $reasoning
        );
    }

    private static function mapFinishReason(string $reason, bool $hasToolCalls): string
    {
        $upper = strtoupper($reason);
        if ($upper === 'STOP') {
            return $hasToolCalls ? 'tool_calls' : 'stop';
        }
        if ($upper === 'MAX_TOKENS') {
            return 'length';
        }
        if (in_array($upper, [
            'SAFETY',
            'RECITATION',
            'BLOCKLIST',
            'PROHIBITED_CONTENT',
            'SPII',
            'IMAGE_SAFETY',
        ], true)) {
            return 'content_filter';
        }

        return strtolower($upper);
    }

    /**
     * @param array<string, mixed> $usage
     */
    private static function usageFromArray(array $usage): Usage
    {
        $prompt = (int) ($usage['promptTokenCount'] ?? 0);
        $completion = (int) ($usage['candidatesTokenCount'] ?? 0);
        $total = isset($usage['totalTokenCount'])
            ? (int) $usage['totalTokenCount']
            : $prompt + $completion;

        return new Usage(
            $prompt,
            $completion,
            $total,
            (int) ($usage['cachedContentTokenCount'] ?? 0),
            0,
            (int) ($usage['thoughtsTokenCount'] ?? 0)
        );
    }

    /**
     * @param array<string, mixed> $error
     */
    private static function errorFromArray(array $error, string $provider): ProviderException
    {
        $message = isset($error['message']) && is_string($error['message'])
            ? $error['message']
            : 'unknown error';
        $code = isset($error['code']) && is_numeric($error['code']) ? (int) $error['code'] : 0;

        return new ProviderException(sprintf('[%s] %s', $provider, $message), $code);
    }

    /**
     * @param array<mixed> $value
     */
    private static function isList(array $value): bool
    {
        $expected = 0;
        foreach ($value as $key => $ignored) {
            if ($key !== $expected) {
                return false;
            }
            $expected++;
        }

        return true;
    }
}
