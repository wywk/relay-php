<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;
use Relay\Contracts\Reranker;
use Relay\Exceptions\ProviderErrorMapper;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;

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

    /** @var ClientInterface */
    private ClientInterface $client;

    public function __construct(
        string $name,
        string $apiKey,
        string $baseUri,
        string $model,
        ClientInterface $client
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
        $this->client = $client;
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
            $response = $this->client->request('POST', rtrim($this->baseUri, '/').'/rerank', [
                'json' => $json,
                'headers' => [
                    'Authorization' => 'Bearer '.$this->apiKey,
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (GuzzleException $e) {
            throw ProviderErrorMapper::fromThrowable($this->name, $e);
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
    private function applyScores(ResponseInterface $response, array $results): array
    {
        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw ProviderErrorMapper::fromResponse($this->name, $response);
        }

        $data = json_decode((string) $response->getBody(), true);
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
