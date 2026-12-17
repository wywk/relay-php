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
use Relay\Http\RequestHeaders;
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

    /** @var array<string, string|null> custom headers merged over the defaults (null removes a default) */
    private array $customHeaders;

    /** @var array<string, scalar> query parameters appended to every request URL (Azure api-version) */
    private array $query;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers  custom headers; compared case-insensitively,
     *                                               a null value removes the default header
     * @param  array<string, scalar>  $query  query parameters appended to /chat/completions
     */
    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        $http = null,
        float $timeout = 30.0,
        array $headers = [],
        array $query = []
    ) {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->customHeaders = $headers;
        $this->query = $query;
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

        $headers = RequestHeaders::merge(
            [
                'Authorization' => 'Bearer '.$this->apiKey,
                'Accept' => $stream ? 'text/event-stream' : 'application/json',
            ],
            $this->customHeaders
        );

        return HttpRequest::json(
            'POST',
            $this->endpoint('/chat/completions'),
            $payload,
            $headers
        );
    }

    private function endpoint(string $path): string
    {
        $url = rtrim($this->baseUri, '/').$path;
        if ($this->query !== []) {
            $encoded = http_build_query($this->query, '', '&', PHP_QUERY_RFC3986);
            if ($encoded !== '') {
                $url .= (strpos($url, '?') === false ? '?' : '&').$encoded;
            }
        }

        return $url;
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
