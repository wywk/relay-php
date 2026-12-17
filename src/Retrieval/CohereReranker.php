<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\Reranker;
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
 * Reranker backed by an OpenAI/Cohere-compatible POST /rerank endpoint.
 *
 * Works with Cohere (rerank-v3.5), SiliconFlow (BAAI/bge-reranker-v2-m3),
 * Baidu Qianfan, DashScope and any self-hosted rerank service that accepts
 * {model, query, documents, top_n} and returns {results: [{index,
 * relevance_score}]}. All candidates are sent in one request; the endpoint
 * scores each document jointly with the query and the rows are reordered by
 * the returned relevance. No third-party SDK is used — just Guzzle.
 *
 * Field contract: rows are never dropped or renamed. The vector similarity is
 * preserved as metadata['vector_score'] and `score` is replaced by the
 * reranker's relevance (higher = more relevant). Rows the endpoint omitted
 * are kept at the tail in their original order.
 */
final class CohereReranker implements Reranker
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

    /** @var array<string, string|null> custom headers merged over the defaults */
    private array $customHeaders;

    /**
     * @param  mixed  $http  Transport | GuzzleHttp\ClientInterface | null
     * @param  array<string, string|null>  $headers
     */
    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        string $model,
        $http = null,
        float $timeout = 30.0,
        array $headers = []
    ) {
        foreach (['name', 'apiKey', 'baseUri', 'model'] as $field) {
            if (trim(${$field}) === '') {
                throw new RelayException(sprintf('CohereReranker: "%s" must be non-empty.', $field));
            }
        }

        $this->name = $name;
        $this->apiKey = $apiKey;
        $this->baseUri = $baseUri;
        $this->model = $model;
        $this->transport = TransportResolver::resolve($http, $timeout);
        $this->customHeaders = $headers;
    }

    public function rerank(string $query, array $results): array
    {
        if ($results === []) {
            return [];
        }

        $texts = [];
        foreach ($results as $row) {
            $texts[] = isset($row['text']) && is_string($row['text']) ? $row['text'] : '';
        }

        $json = [
            'model' => $this->model,
            'query' => $query,
            'documents' => $texts,
            'top_n' => count($texts),
        ];

        try {
            $response = $this->transport->send(HttpRequest::json(
                'POST',
                rtrim($this->baseUri, '/').'/rerank',
                $json,
                RequestHeaders::merge([
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Accept' => 'application/json',
                ], $this->customHeaders)
            ));
        } catch (TransportException $e) {
            throw ProviderErrorMapper::fromTransport($this->name, $e);
        }

        return $this->applyScores($response, $results);
    }

    /**
     * Parse the /rerank response and rebuild the result list in relevance
     * order, preserving every original field.
     *
     * @param list<array<string, mixed>> $results
     * @return list<array<string, mixed>>
     */
    private function applyScores(HttpResponse $response, array $results): array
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
        if (! is_array($data) || ! isset($data['results']) || ! is_array($data['results'])) {
            throw new ProviderException(sprintf('[%s] invalid /rerank response: missing "results".', $this->name));
        }

        $scores = [];
        foreach ($data['results'] as $item) {
            if (! is_array($item)) {
                continue;
            }
            $index = isset($item['index']) ? (int) $item['index'] : -1;
            if ($index < 0 || $index >= count($results)) {
                continue;
            }
            $scores[$index] = isset($item['relevance_score']) ? (float) $item['relevance_score'] : 0.0;
        }

        if ($scores === []) {
            throw new ProviderException(sprintf('[%s] /rerank returned no usable scores.', $this->name));
        }

        // Scored rows first, ordered by relevance descending; then any rows
        // the endpoint omitted, in their original order.
        $scoredIndexes = array_keys($scores);
        usort($scoredIndexes, static function ($a, $b) use ($scores): int {
            return $scores[$b] <=> $scores[$a];
        });
        $order = $scoredIndexes;
        foreach (array_keys($results) as $index) {
            if (! isset($scores[$index])) {
                $order[] = $index;
            }
        }

        $out = [];
        foreach ($order as $index) {
            $row = $results[$index];
            if (! is_array($row)) {
                continue;
            }
            $original = isset($row['score']) ? $row['score'] : 0.0;
            $metadata = isset($row['metadata']) && is_array($row['metadata']) ? $row['metadata'] : [];
            $metadata['vector_score'] = $original;
            $row['metadata'] = $metadata;
            if (isset($scores[$index])) {
                $row['score'] = $scores[$index];
            }
            $out[] = $row;
        }

        return $out;
    }
}
