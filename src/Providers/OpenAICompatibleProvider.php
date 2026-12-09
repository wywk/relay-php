<?php

declare(strict_types=1);

namespace Relay\Providers;

use Generator;
use Relay\Async\PromiseInterface;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;

/**
 * Talks to any provider that exposes an OpenAI-compatible /chat/completions endpoint.
 * Covers OpenAI, DeepSeek, Qwen (DashScope), Moonshot, Zhipu and most self-hosted runtimes.
 *
 * The fourth constructor argument accepts a Transport, a Guzzle client, or null.
 * Passing a Guzzle client keeps v1 code working unchanged; passing nothing uses
 * the dependency-free CurlTransport.
 */
final class OpenAICompatibleProvider implements AsyncProvider
{
    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var Transport */
    private Transport $transport;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     */
    public function __construct(string $name, string $apiKey, string $baseUri, $http = null, float $timeout = 30.0)
    {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->transport = TransportResolver::resolve($http, $timeout);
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

    public function stream(ChatRequest $request): Generator
    {
        $streaming = $this->transport->stream($this->httpRequest($request, true));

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

                yield StreamDelta::fromOpenAIChunk($data, $this->name);
            }
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }
    }

    private function httpRequest(ChatRequest $request, bool $stream): HttpRequest
    {
        $payload = $stream
            ? array_replace($request->toArray(), [
                'stream' => true,
                'stream_options' => ['include_usage' => true],
            ])
            : $request->toArray();

        $headers = $stream
            ? [
                'Authorization' => 'Bearer '.$this->apiKey,
                'Accept' => 'text/event-stream',
            ]
            : $this->headers();

        return HttpRequest::json(
            'POST',
            rtrim($this->baseUri, '/').'/chat/completions',
            $payload,
            $headers
        );
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'application/json',
        ];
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

        return ChatResponse::fromOpenAIArray($data, $this->name);
    }
}
