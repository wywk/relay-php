<?php

declare(strict_types=1);

namespace Relay\Providers;

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\RequestHeaders;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;
use Relay\Exceptions\RelayException;

/**
 * Talks to any provider exposing an OpenAI-compatible /embeddings endpoint.
 *
 * Covers OpenAI (text-embedding-3-small/large), Zhipu (embedding-3),
 * SiliconFlow (BAAI/bge-m3), DashScope text-embedding-v3, Ollama and most
 * self-hosted runtimes. DeepSeek has no embeddings endpoint — pair this with
 * any of the above and keep DeepSeek for generation only.
 */
final class OpenAICompatibleEmbedder implements EmbeddingProvider
{
    /** @var string */
    private string $name;

    /** @var string */
    private string $apiKey;

    /** @var string */
    private string $baseUri;

    /** @var string */
    private string $model;

    /** @var Transport */
    private Transport $transport;

    /** @var int|null optional output dimensions (text-embedding-3, bge-m3) */
    private ?int $dimensions;

    /** @var array<string, string|null> custom headers merged over the defaults */
    private array $customHeaders;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers  custom headers; null removes a default header
     */
    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        string $model,
        $http = null,
        ?int $dimensions = null,
        float $timeout = 30.0,
        array $headers = []
    ) {
        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->model = $model;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->dimensions = $dimensions;
        $this->customHeaders = $headers;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Identifies this embedder's vector space for CachedEmbedder keys:
     * provider name + model + output dimensions.
     */
    public function cacheNamespace(): string
    {
        return sprintf(
            'openai:%s:%s:%s',
            $this->name,
            $this->model,
            $this->dimensions !== null ? (string) $this->dimensions : 'native'
        );
    }

    public function embed(array $texts): EmbeddingResponse
    {
        if ($texts === []) {
            return new EmbeddingResponse([], $this->model, $this->name);
        }

        foreach ($texts as $text) {
            if (! is_string($text)) {
                throw new RelayException(sprintf('[%s] embed() expects an array of strings.', $this->name));
            }
        }

        $json = [
            'model' => $this->model,
            'input' => array_values($texts),
        ];
        if ($this->dimensions !== null) {
            $json['dimensions'] = $this->dimensions;
        }

        try {
            $response = $this->transport->send(HttpRequest::json(
                'POST',
                rtrim($this->baseUri, '/').'/embeddings',
                $json,
                $this->headers()
            ));
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }

        return $this->parseResponse($response);
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return RequestHeaders::merge([
            'Authorization' => 'Bearer '.$this->apiKey,
            'Accept' => 'application/json',
        ], $this->customHeaders);
    }

    private function parseResponse(HttpResponse $response): EmbeddingResponse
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
            throw new \Relay\Exceptions\ProviderException(sprintf('[%s] invalid JSON response', $this->name));
        }

        return EmbeddingResponse::fromOpenAIArray($data, $this->name);
    }
}
