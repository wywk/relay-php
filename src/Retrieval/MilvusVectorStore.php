<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Relay\Contracts\VectorStore;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;

/**
 * VectorStore backed by Milvus REST API v2 (no official PHP SDK exists; the
 * HTTP API works with the Guzzle already required by this library).
 *
 * Notes on Milvus specifics that are easy to get wrong:
 *  - Auth header is `Authorization: <token>` — NOT `Bearer <token>`.
 *  - A 200 HTTP status can still carry a business error in the body `code`
 *    field; status alone is not enough to decide success.
 *  - COSINE search returns a distance; it is converted to a similarity
 *    (1 - distance) so this store follows the VectorStore contract.
 *    Override with 'score_mode' if your setup returns similarity directly.
 *  - Payloads are stored as a JSON string in a scalar field, so no custom
 *    schema beyond id / vector / payload is required.
 */
final class MilvusVectorStore implements VectorStore
{
    private string $baseUri;
    private string $token;
    private string $collection;
    private int $dimension;
    private string $metricType;
    private string $scoreMode;
    private ClientInterface $client;

    private bool $ensured = false;

    /**
     * @param array<string, mixed> $options base_uri, token, collection, dimension (required);
     *        metric_type (COSINE default), score_mode ('cosine'|'ip'|'identity'),
     *        auto_create (bool default true), client (?ClientInterface), timeout
     */
    public function __construct(array $options)
    {
        foreach (['base_uri', 'token', 'collection', 'dimension'] as $required) {
            if (! isset($options[$required]) || ($required === 'dimension'
                ? (int) $options[$required] <= 0
                : trim((string) $options[$required]) === '')) {
                throw new RelayException(sprintf(
                    'MilvusVectorStore requires a valid "%s".',
                    $required
                ));
            }
        }

        $this->baseUri = rtrim((string) $options['base_uri'], '/');
        $this->token = (string) $options['token'];
        $this->collection = (string) $options['collection'];
        $this->dimension = (int) $options['dimension'];
        $this->metricType = strtoupper((string) ($options['metric_type'] ?? 'COSINE'));
        $this->scoreMode = (string) ($options['score_mode'] ?? 'cosine');
        $this->client = isset($options['client']) && $options['client'] instanceof ClientInterface
            ? $options['client']
            : new Client(['timeout' => isset($options['timeout']) ? (float) $options['timeout'] : 30.0]);

        if ($options['auto_create'] ?? true) {
            $this->ensureCollection();
        }
    }

    public function upsert(string $id, array $vector, array $payload): void
    {
        $this->ensureCollection();

        $response = $this->request('/v2/vectordb/entities/upsert', [
            'collectionName' => $this->collection,
            'data' => [[
                'id' => $id,
                'vector' => array_values($vector),
                'relay_payload' => json_encode($payload, JSON_UNESCAPED_UNICODE),
            ]],
        ]);

        $this->assertBusinessOk($response, 'upsert');
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        $this->ensureCollection();

        $response = $this->request('/v2/vectordb/entities/search', [
            'collectionName' => $this->collection,
            'data' => [array_values($vector)],
            'annsField' => 'vector',
            'limit' => max(1, $topK),
            'outputFields' => ['id', 'relay_payload'],
        ]);
        $this->assertBusinessOk($response, 'search');

        $rows = isset($response['data']) && is_array($response['data']) ? $response['data'] : [];
        $results = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $distance = isset($row['distance']) ? (float) $row['distance'] : 0.0;
            $similarity = $this->toSimilarity($distance);
            if ($similarity < $minScore) {
                continue;
            }

            $id = isset($row['id']) ? (string) $row['id'] : '';
            $payload = $this->extractPayload($row);

            $results[] = ['id' => $id, 'score' => $similarity, 'payload' => $payload];
        }

        usort($results, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        return array_slice($results, 0, max(0, $topK));
    }

    public function delete(string $id): void
    {
        $this->ensureCollection();

        $response = $this->request('/v2/vectordb/entities/delete', [
            'collectionName' => $this->collection,
            'filter' => 'id in ["'.addslashes($id).'"]',
        ]);

        $this->assertBusinessOk($response, 'delete');
    }

    public function clear(): void
    {
        if (! $this->ensured) {
            return;
        }

        $response = $this->request('/v2/vectordb/entities/delete', [
            'collectionName' => $this->collection,
            'filter' => 'id != ""',
        ]);

        $this->assertBusinessOk($response, 'clear');
    }

    /**
     * Create the collection on first use if it does not exist. Uses Milvus's
     * dynamic-field schema: id / vector / relay_payload only.
     */
    private function ensureCollection(): void
    {
        if ($this->ensured) {
            return;
        }

        $has = $this->request('/v2/vectordb/collections/has', [
            'collectionName' => $this->collection,
        ]);
        $this->assertBusinessOk($has, 'has');

        $exists = isset($has['data']['has']) && (bool) $has['data']['has'];
        if (! $exists) {
            $created = $this->request('/v2/vectordb/collections/create', [
                'collectionName' => $this->collection,
                'schema' => [
                    'autoID' => false,
                    'enableDynamicField' => true,
                    'fields' => [
                        [
                            'fieldName' => 'id',
                            'dataType' => 'VarChar',
                            'isPrimary' => true,
                            'maxLength' => 512,
                        ],
                        [
                            'fieldName' => 'vector',
                            'dataType' => 'FloatVector',
                            'typeParams' => [['key' => 'dim', 'value' => (string) $this->dimension]],
                        ],
                        [
                            'fieldName' => 'relay_payload',
                            'dataType' => 'VarChar',
                            'maxLength' => 65535,
                        ],
                    ],
                ],
            ]);
            $this->assertBusinessOk($created, 'create');
        }

        // The collection must be loaded before search/insert are available.
        $loaded = $this->request('/v2/vectordb/collections/load', [
            'collectionName' => $this->collection,
        ]);
        $this->assertBusinessOk($loaded, 'load');

        $this->ensured = true;
    }

    /**
     * @param array<string, mixed> $json
     * @return array<string, mixed>
     */
    private function request(string $path, array $json): array
    {
        try {
            $response = $this->client->request('POST', $this->baseUri.$path, [
                'json' => $json,
                'headers' => [
                    'Authorization' => $this->token,
                    'Accept' => 'application/json',
                ],
            ]);
        } catch (GuzzleException $e) {
            throw new ProviderException(
                sprintf('[milvus] HTTP request failed (%s): %s', $path, $e->getMessage()),
                0,
                $e
            );
        }

        $status = $response->getStatusCode();
        if ($status < 200 || $status >= 300) {
            throw new ProviderException(sprintf('[milvus] HTTP %d on %s', $status, $path));
        }

        $data = json_decode((string) $response->getBody(), true);
        if (! is_array($data)) {
            throw new ProviderException(sprintf('[milvus] invalid JSON on %s', $path));
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $response
     */
    private function assertBusinessOk(array $response, string $operation): void
    {
        $code = isset($response['code']) ? (int) $response['code'] : 0;
        if ($code !== 0) {
            $message = isset($response['message']) ? (string) $response['message'] : 'unknown error';
            throw new ProviderException(sprintf('[milvus] %s failed (code %d): %s', $operation, $code, $message));
        }
    }

    private function toSimilarity(float $distance): float
    {
        if ($this->scoreMode === 'identity' || $this->scoreMode === 'ip') {
            return $distance;
        }

        return 1.0 - $distance;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function extractPayload(array $row): array
    {
        $raw = null;
        if (isset($row['relay_payload']) && is_string($row['relay_payload'])) {
            $raw = $row['relay_payload'];
        } elseif (isset($row['entity']) && is_array($row['entity'])
            && isset($row['entity']['relay_payload']) && is_string($row['entity']['relay_payload'])) {
            $raw = $row['entity']['relay_payload'];
        }

        if ($raw === null) {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }
}
