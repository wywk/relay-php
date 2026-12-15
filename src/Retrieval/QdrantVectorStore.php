<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use Relay\Contracts\VectorStore;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RelayException;
use Relay\Http\HttpRequest;
use Relay\Http\Transport;
use Relay\Http\TransportException;
use Relay\Http\TransportResolver;

/**
 * VectorStore backed by the Qdrant REST API (zero extra dependencies; requests
 * go through Relay's HTTP transport, defaulting to the built-in cURL client).
 *
 * Qdrant specifics handled here:
 *  - point ids must be UUIDs or unsigned integers, while Relay chunk ids are
 *    arbitrary strings (sha1 hex). Each id is deterministically mapped to a
 *    UUID (md5-based) and stored in the payload under the reserved key
 *    `__relay_id`, so search() returns the original id. A payload entry with
 *    that reserved key is overwritten.
 *  - collections are created lazily on first use (default vector size comes
 *    from `vector_size` / `dimensions`, or from the first upsert vector) with
 *    cosine distance; Qdrant returns similarity directly for Cosine.
 *  - delete uses the points/delete endpoint; clear deletes all points via an
 *    empty filter (it does not drop the collection).
 *
 * Options:
 *  ['base_uri' => 'http://127.0.0.1:6333', 'collection' => 'relay_chunks',
 *   'api_key' => null, 'vector_size' => 1536, 'distance' => 'Cosine',
 *   'timeout' => 30.0, 'client' => ?Transport,
 *   'auto_create' / 'create_collection' => true,
 *   'headers' => ['X-Tenant' => '...']]
 */
final class QdrantVectorStore implements VectorStore
{
    private const ID_FIELD = '__relay_id';

    private string $baseUri;

    private string $collection;

    private string $apiKey;

    private int $vectorSize;

    private string $distance;

    private float $timeout;

    /** @var array<string, string> */
    private array $headers;

    private bool $createCollection;

    private Transport $transport;

    private bool $ensured = false;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options)
    {
        $baseUri = trim((string) ($options['base_uri'] ?? $options['url'] ?? ''));
        if ($baseUri === '') {
            throw new RelayException('QdrantVectorStore requires a valid "base_uri".');
        }
        $collection = trim((string) ($options['collection'] ?? ''));
        if ($collection === '') {
            throw new RelayException('QdrantVectorStore requires a valid "collection".');
        }

        $this->baseUri = rtrim($baseUri, '/');
        $this->collection = $collection;
        $this->apiKey = (string) ($options['api_key'] ?? '');
        $this->vectorSize = (int) ($options['vector_size'] ?? $options['dimensions'] ?? 0);
        if ($this->vectorSize < 0) {
            throw new RelayException('QdrantVectorStore: "vector_size" must be a positive integer.');
        }
        $this->distance = (string) ($options['distance'] ?? 'Cosine');
        $this->timeout = isset($options['timeout']) ? (float) $options['timeout'] : 30.0;
        $this->createCollection = (bool) ($options['create_collection'] ?? $options['auto_create'] ?? true);

        $headers = [];
        if (isset($options['headers']) && is_array($options['headers'])) {
            foreach ($options['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[$name] = $value;
                }
            }
        }
        $this->headers = $headers;

        $this->transport = TransportResolver::resolve($options['client'] ?? null, $this->timeout);
    }

    public function upsert(string $id, array $vector, array $payload): void
    {
        $vector = array_values($vector);
        if ($vector === []) {
            throw new RelayException('QdrantVectorStore::upsert() requires a non-empty vector.');
        }
        if ($this->vectorSize > 0 && count($vector) !== $this->vectorSize) {
            throw new RelayException(sprintf(
                'QdrantVectorStore: vector dimension %d does not match configured vector_size %d.',
                count($vector),
                $this->vectorSize
            ));
        }

        $this->ensureCollection(count($vector));

        $storedPayload = $payload;
        $storedPayload[self::ID_FIELD] = $id;

        $this->send('POST', '/collections/'.rawurlencode($this->collection).'/points?wait=true', [
            'points' => [[
                'id' => self::pointId($id),
                'vector' => $vector,
                'payload' => $storedPayload,
            ]],
        ]);
    }

    public function search(array $vector, int $topK, float $minScore): array
    {
        if ($topK <= 0) {
            return [];
        }
        $vector = array_values($vector);
        if ($vector === []) {
            return [];
        }

        $this->ensureCollection(count($vector));

        $response = $this->send('POST', '/collections/'.rawurlencode($this->collection).'/points/search', [
            'vector' => $vector,
            'limit' => $topK,
            'with_payload' => true,
            'score_threshold' => $minScore,
        ]);

        $rows = isset($response['result']) && is_array($response['result']) ? $response['result'] : [];
        $results = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $score = isset($row['score']) && is_numeric($row['score']) ? (float) $row['score'] : 0.0;
            if ($score < $minScore) {
                continue;
            }

            $payload = isset($row['payload']) && is_array($row['payload']) ? $row['payload'] : [];
            $id = isset($payload[self::ID_FIELD]) && is_string($payload[self::ID_FIELD])
                ? $payload[self::ID_FIELD]
                : (isset($row['id']) ? (string) $row['id'] : '');
            unset($payload[self::ID_FIELD]);

            $results[] = ['id' => $id, 'score' => $score, 'payload' => $payload];
        }

        usort($results, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        return array_slice($results, 0, $topK);
    }

    public function delete(string $id): void
    {
        $this->ensureCollection(0);

        $this->send('POST', '/collections/'.rawurlencode($this->collection).'/points/delete?wait=true', [
            'points' => [self::pointId($id)],
        ]);
    }

    public function clear(): void
    {
        if (! $this->ensured) {
            return;
        }

        $this->send('POST', '/collections/'.rawurlencode($this->collection).'/points/delete?wait=true', [
            'filter' => new \stdClass(),
        ]);
    }

    /**
     * Deterministic UUID for an arbitrary string id (Qdrant accepts only UUID
     * or uint64 point ids). Search maps it back through the stored payload.
     */
    public static function pointId(string $id): string
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1) {
            return strtolower($id);
        }
        if (preg_match('/^\d+$/', $id) === 1 && strlen($id) <= 20) {
            return $id;
        }

        $hash = md5($id);

        return substr($hash, 0, 8)
            .'-'.substr($hash, 8, 4)
            .'-4'.substr($hash, 13, 3)
            .'-a'.substr($hash, 17, 3)
            .'-'.substr($hash, 20, 12);
    }

    private function ensureCollection(int $dimension): void
    {
        if ($this->ensured) {
            return;
        }

        $path = '/collections/'.rawurlencode($this->collection);
        $existing = $this->send('GET', $path, null, true);
        if ($existing !== null) {
            $this->ensured = true;

            return;
        }

        if (! $this->createCollection) {
            throw new ProviderException(sprintf('[qdrant] collection "%s" does not exist.', $this->collection));
        }

        $size = $this->vectorSize > 0 ? $this->vectorSize : $dimension;
        if ($size <= 0) {
            throw new RelayException(
                'QdrantVectorStore: cannot create collection without knowing the vector dimension; pass "vector_size" or upsert a vector first.'
            );
        }

        $this->send('PUT', $path, [
            'vectors' => [
                'size' => $size,
                'distance' => $this->distance,
            ],
        ]);
        $this->ensured = true;
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>|null null only when $allowNotFound and the
     *                                   server returned HTTP 404
     */
    private function send(string $method, string $path, ?array $json = null, bool $allowNotFound = false): ?array
    {
        $uri = $this->baseUri.$path;
        $headers = array_merge(['Accept' => 'application/json'], $this->headers);
        if ($this->apiKey !== '') {
            $headers['api-key'] = $this->apiKey;
        }

        try {
            $request = $json === null
                ? new HttpRequest($method, $uri, $headers, null, $this->timeout)
                : HttpRequest::json($method, $uri, $json, $headers, $this->timeout);
            $response = $this->transport->send($request);
        } catch (TransportException $e) {
            if ($allowNotFound && $e->status() === 404) {
                return null;
            }
            throw new ProviderException(
                sprintf('[qdrant] HTTP %s %s failed: %s', $method, $path, $e->getMessage()),
                0,
                $e
            );
        }

        $data = json_decode($response->body(), true);
        if (! is_array($data)) {
            throw new ProviderException(sprintf('[qdrant] invalid JSON response on %s %s', $method, $path));
        }

        return $data;
    }
}
