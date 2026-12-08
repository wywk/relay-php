<?php

declare(strict_types=1);

namespace Relay\Providers;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;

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
    private ClientInterface $client;

    public function __construct(
        string $name,
        string $baseUri,
        string $model,
        ClientInterface $client,
        ?bool $openAiPath = null
    ) {
        $this->name = $name;
        $this->baseUri = rtrim($baseUri, '/');
        $this->model = $model;
        $this->client = $client;
        $this->openAiPath = $openAiPath ?? (substr($this->baseUri, -3) === '/v1');
    }

    public function name(): string
    {
        return $this->name;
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
            $response = $this->client->request('POST', $this->baseUri.$path, [
                'json' => $json,
                'headers' => ['Accept' => 'application/json'],
            ]);
        } catch (GuzzleException $e) {
            throw ProviderErrorMapper::fromThrowable($this->name, $e);
        }

        return $this->parseResponse($response);
    }

    private function parseResponse(ResponseInterface $response): EmbeddingResponse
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
