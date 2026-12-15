<?php

declare(strict_types=1);

namespace Relay\Retrieval;

use PDO;
use Relay\Contracts\VectorStore;
use Relay\Exceptions\RelayException;

/**
 * VectorStore backed by PostgreSQL + pgvector (via PDO; requires ext-pdo_pgsql
 * and the `vector` extension enabled in the database: CREATE EXTENSION vector).
 *
 * Table layout: id TEXT PRIMARY KEY, embedding vector(N), payload JSONB.
 * Table name and identity columns are fixed and validated; the table is
 * created lazily (CREATE TABLE IF NOT EXISTS) once a dimension is known —
 * from the `dimensions` option or the first upsert vector. The pgvector
 * extension itself is NOT created automatically (managed databases often
 * disallow it); enable it once in the database.
 *
 * Similarity follows the VectorStore contract: cosine similarity = 1 - cosine
 * distance (pgvector `<=>`), results ordered by descending similarity.
 *
 * Options:
 *  ['table' => 'relay_vectors', 'dimensions' => 1536, 'auto_create' => true]
 */
final class PgVectorStore implements VectorStore
{
    private PDO $pdo;

    private string $table;

    private int $dimensions;

    private bool $autoCreate;

    private bool $ensured = false;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(PDO $pdo, array $options = [])
    {
        $table = isset($options['table']) && is_string($options['table']) && $options['table'] !== ''
            ? $options['table']
            : 'relay_vectors';
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $table) !== 1) {
            throw new RelayException('PgVectorStore: "table" must be a simple SQL identifier (letters, digits, underscores).');
        }

        $dimensions = isset($options['dimensions']) ? (int) $options['dimensions'] : 0;
        if ($dimensions < 0) {
            throw new RelayException('PgVectorStore: "dimensions" must be a positive integer.');
        }

        $this->pdo = $pdo;
        $this->table = $table;
        $this->dimensions = $dimensions;
        $this->autoCreate = (bool) ($options['auto_create'] ?? true);
    }

    public function upsert(string $id, array $vector, array $payload): void
    {
        $vector = array_values($vector);
        if ($vector === []) {
            throw new RelayException('PgVectorStore::upsert() requires a non-empty vector.');
        }
        if ($this->dimensions > 0 && count($vector) !== $this->dimensions) {
            throw new RelayException(sprintf(
                'PgVectorStore: vector dimension %d does not match configured dimensions %d.',
                count($vector),
                $this->dimensions
            ));
        }

        $this->ensureSchema(count($vector));

        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($encoded === false) {
            throw new RelayException('PgVectorStore: payload is not JSON-encodable.');
        }

        $sql = sprintf(
            'INSERT INTO "%s" (id, embedding, payload) VALUES (:id, CAST(:embedding AS vector), CAST(:payload AS jsonb)) '
            .'ON CONFLICT (id) DO UPDATE SET embedding = EXCLUDED.embedding, payload = EXCLUDED.payload',
            $this->table
        );

        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RelayException('PgVectorStore: failed to prepare upsert statement.');
        }
        $statement->execute([
            ':id' => $id,
            ':embedding' => self::vectorLiteral($vector),
            ':payload' => $encoded,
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
        if ($this->dimensions > 0 && count($vector) !== $this->dimensions) {
            throw new RelayException(sprintf(
                'PgVectorStore: vector dimension %d does not match configured dimensions %d.',
                count($vector),
                $this->dimensions
            ));
        }

        if ($this->dimensions > 0) {
            $this->ensureSchema($this->dimensions);
        }

        $sql = sprintf(
            'SELECT id, payload, (1 - (embedding <=> CAST(:embedding AS vector))) AS score '
            .'FROM "%s" '
            .'WHERE (1 - (embedding <=> CAST(:embedding AS vector))) >= CAST(:min_score AS double precision) '
            .'ORDER BY embedding <=> CAST(:embedding AS vector) ASC '
            .'LIMIT %d',
            $this->table,
            max(0, $topK)
        );

        $statement = $this->pdo->prepare($sql);
        if ($statement === false) {
            throw new RelayException('PgVectorStore: failed to prepare search statement.');
        }
        $statement->execute([
            ':embedding' => self::vectorLiteral($vector),
            ':min_score' => sprintf('%.9F', $minScore),
        ]);

        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        if (! is_array($rows)) {
            return [];
        }

        $results = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }
            $id = isset($row['id']) ? (string) $row['id'] : '';
            $rawPayload = $row['payload'] ?? '{}';
            $payload = [];
            if (is_string($rawPayload)) {
                $decoded = json_decode($rawPayload, true);
                if (is_array($decoded)) {
                    $payload = $decoded;
                }
            } elseif (is_array($rawPayload)) {
                $payload = $rawPayload;
            }
            $score = isset($row['score']) && is_numeric($row['score']) ? (float) $row['score'] : 0.0;
            if ($score < $minScore) {
                continue;
            }

            $results[] = ['id' => $id, 'score' => $score, 'payload' => $payload];
        }

        usort($results, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'];
        });

        return array_slice($results, 0, $topK);
    }

    public function delete(string $id): void
    {
        if ($this->dimensions > 0) {
            $this->ensureSchema($this->dimensions);
        }

        $statement = $this->pdo->prepare(sprintf('DELETE FROM "%s" WHERE id = :id', $this->table));
        if ($statement === false) {
            throw new RelayException('PgVectorStore: failed to prepare delete statement.');
        }
        $statement->execute([':id' => $id]);
    }

    public function clear(): void
    {
        if ($this->dimensions > 0) {
            $this->ensureSchema($this->dimensions);
        }

        $this->pdo->exec(sprintf('DELETE FROM "%s"', $this->table));
    }

    /**
     * Format a float vector as a pgvector literal: [0.1,0.2,...].
     *
     * @param list<float|int> $vector
     */
    public static function vectorLiteral(array $vector): string
    {
        $parts = [];
        foreach ($vector as $value) {
            if (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value))) {
                throw new RelayException('PgVectorStore: vector values must be numeric.');
            }
            $formatted = rtrim(rtrim(sprintf('%.9F', (float) $value), '0'), '.');
            if ($formatted === '' || $formatted === '-0') {
                $formatted = '0';
            }
            $parts[] = $formatted;
        }

        return '['.implode(',', $parts).']';
    }

    private function ensureSchema(int $dimension): void
    {
        if ($this->ensured) {
            return;
        }
        if (! $this->autoCreate) {
            $this->ensured = true;

            return;
        }

        $size = $this->dimensions > 0 ? $this->dimensions : $dimension;
        if ($size <= 0) {
            throw new RelayException(
                'PgVectorStore: cannot create table without knowing the vector dimension; pass "dimensions" or upsert a vector first.'
            );
        }

        $sql = sprintf(
            'CREATE TABLE IF NOT EXISTS "%s" ('
            .'id TEXT PRIMARY KEY, '
            .'embedding vector(%d) NOT NULL, '
            .'payload JSONB NOT NULL DEFAULT \'{}\'::jsonb'
            .')',
            $this->table,
            $size
        );

        $this->pdo->exec($sql);
        $this->ensured = true;
    }
}
