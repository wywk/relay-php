<?php

declare(strict_types=1);

namespace Relay\Providers;

use Generator;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Relay\Contracts\AsyncProvider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;

/**
 * Talks to any provider that exposes an OpenAI-compatible /chat/completions endpoint.
 * Covers OpenAI, DeepSeek, Qwen (DashScope), Moonshot, Zhipu and most self-hosted runtimes.
 */
final class OpenAICompatibleProvider implements AsyncProvider
{
    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var ClientInterface */
    private ClientInterface $client;

    public function __construct(string $name, string $apiKey, string $baseUri, ClientInterface $client)
    {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->client = $client;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        try {
            $response = $this->client->request('POST', rtrim($this->baseUri, '/').'/chat/completions', [
                'json' => $request->toArray(),
                'headers' => $this->headers(),
            ]);
        } catch (GuzzleException $e) {
            throw ProviderErrorMapper::fromThrowable($this->name, $e);
        }

        return $this->parseResponse($response);
    }

    public function chatAsync(ChatRequest $request): PromiseInterface
    {
        $promise = $this->client->requestAsync('POST', rtrim($this->baseUri, '/').'/chat/completions', [
            'json' => $request->toArray(),
            'headers' => $this->headers(),
        ]);

        // With http_errors=true a non-2xx rejects; fromThrowable recovers the
        // response to classify 401/429/etc. Success goes through the same
        // parser as chat() so both paths stay in sync.
        return $promise->then(
            function (ResponseInterface $response): ChatResponse {
                return $this->parseResponse($response);
            },
            function (\Throwable $e): ChatResponse {
                throw ProviderErrorMapper::fromThrowable($this->name, $e);
            }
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

    private function parseResponse(ResponseInterface $response): ChatResponse
    {
        $status = $response->getStatusCode();
        $body = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw ProviderErrorMapper::fromResponse($this->name, $response);
        }

        $data = json_decode($body, true);
        if (! is_array($data)) {
            throw new ProviderException(sprintf('[%s] invalid JSON response', $this->name));
        }

        return ChatResponse::fromOpenAIArray($data, $this->name);
    }

    public function stream(ChatRequest $request): \Generator
    {
        try {
            $response = $this->client->request('POST', rtrim($this->baseUri, '/').'/chat/completions', [
                'json' => array_replace($request->toArray(), [
                    'stream' => true,
                    'stream_options' => ['include_usage' => true],
                ]),
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Accept' => 'text/event-stream',
                ],
                'stream' => true,
            ]);
        } catch (GuzzleException $e) {
            throw ProviderErrorMapper::fromThrowable($this->name, $e);
        }

        $status = $response->getStatusCode();
        $body = $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw ProviderErrorMapper::fromResponse($this->name, $response);
        }

        while (! $body->eof()) {
            $line = trim(Utils::readLine($body));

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
    }
}
