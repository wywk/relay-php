<?php

declare(strict_types=1);

namespace Relay\Providers;

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\HttpResponse;
use Relay\Http\RequestHeaders;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;

/**
 * Embedding client for a local Ollama runtime.
 *
 * Ollama exposes two embedding shapes:
 *   - native  POST /api/embed       -> {"embeddings": [[...], ...], "model": "..."}
 *   - OpenAI  POST /v1/embeddings   -> {"data": [{"embedding": [...], "index": n}]}
 *
 * This class speaks both, choosing the path from the base URI: a base URI
 * ending in "/v1" uses the OpenAI-compatible endpoint, everything else uses
 * the native endpoint. A key is never required — Ollama runs locally.
 */
final class OllamaEmbedder implements EmbeddingProvider
{
    private string $name;
    private string $baseUri;
    private string $model;
    private bool $openAiPath;
    private Transport $transport;
    /** @var array<string, string|null> custom headers merged over the defaults */
    private array $customHeaders;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers
     */
    public function __construct(
        string $name,
        string $baseUri,
        string $model,
        $http = null,
        ?bool $openAiPath = null,
        float $timeout = 30.0,
        array $headers = []
    ) {
        $this->name = $name;
        $this->baseUri = rtrim($baseUri, '/');
        $this->model = $model;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->openAiPath = $openAiPath ?? (substr($this->baseUri, -3) === '/v1');
        $this->customHeaders = $headers;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * Identifies this embedder's vector space for CachedEmbedder keys:
     * provider name + model + endpoint shape (native /api/embed vs /v1).
     */
    public function cacheNamespace(): string
    {
        return sprintf(
            'ollama:%s:%s:%s',
            $this->name,
            $this->model,
            $this->openAiPath ? 'v1' : 'native'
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

        $path = $this->openAiPath ? '/embeddings' : '/api/embed';
        $json = [
            'model' => $this->model,
            'input' => array_values($texts),
        ];

        try {
            $response = $this->transport->send(HttpRequest::json(
                'POST',
                $this->baseUri.$path,
                $json,
                RequestHeaders::merge(['Accept' => 'application/json'], $this->customHeaders)
            ));
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }

        return $this->parseResponse($response);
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
            throw new ProviderException(sprintf('[%s] invalid JSON response', $this->name));
        }

        $vectors = [];

        // Native Ollama: {"embeddings": [[...], [...]]}
        if (isset($data['embeddings']) && is_array($data['embeddings'])) {
            foreach ($data['embeddings'] as $vector) {
                $vectors[] = $this->castVector($vector);
            }
        // OpenAI-compatible: {"data": [{"embedding": [...], "index": n}]}
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $items = [];
            foreach ($data['data'] as $item) {
                if (! is_array($item) || ! isset($item['embedding']) || ! is_array($item['embedding'])) {
                    throw new ProviderException(sprintf('[%s] embeddings response has an invalid item.', $this->name));
                }
                $index = isset($item['index']) ? (int) $item['index'] : count($items);
                $items[$index] = $this->castVector($item['embedding']);
            }
            ksort($items);
            $vectors = array_values($items);
        } else {
            throw new ProviderException(sprintf('[%s] embeddings response missing "embeddings"/"data".', $this->name));
        }

        return new EmbeddingResponse(
            $vectors,
            (string) ($data['model'] ?? $this->model),
            $this->name
        );
    }

    /**
     * @param mixed $vector
     * @return list<float>
     */
    private function castVector($vector): array
    {
        if (! is_array($vector)) {
            throw new ProviderException(sprintf('[%s] embeddings response has an invalid vector.', $this->name));
        }

        $out = [];
        foreach ($vector as $value) {
            $out[] = (float) $value;
        }

        return $out;
    }
}
