<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Contracts\CacheStore;
use Relay\Exceptions\RelayException;

/**
 * Durable storage for in-flight agent run checkpoints.
 *
 * Thin typed view over any CacheStore (same key namespace convention as
 * Session): entries live under `relay.agent.run.<runId>`, TTL is applied on
 * every save (sliding expiry) or null for no expiry.
 *
 * Failure semantics:
 *  - a missing entry loads as null;
 *  - an entry that exists but cannot be decoded throws RelayException rather
 *    than silently looking like "no run" (which would let the caller restart
 *    a run and repeat side effects);
 *  - no locking: one run id must be driven by one request at a time.
 */
final class CheckpointStore
{
    private const KEY_PREFIX = 'relay.agent.run.';

    private CacheStore $store;

    private ?int $ttlSeconds;

    public function __construct(CacheStore $store, ?int $ttlSeconds = null)
    {
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            throw new RelayException('CheckpointStore TTL must be a positive number of seconds, or null for no expiry.');
        }
        $this->store = $store;
        $this->ttlSeconds = $ttlSeconds;
    }

    public function key(string $runId): string
    {
        $this->assertRunId($runId);

        return self::KEY_PREFIX.$runId;
    }

    public function load(string $runId): ?AgentRunCheckpoint
    {
        $raw = $this->store->get($this->key($runId));
        if ($raw === null) {
            return null;
        }
        if (! is_array($raw)) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt.', $runId));
        }

        try {
            return AgentRunCheckpoint::fromArray($raw);
        } catch (\Throwable $e) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: %s', $runId, $e->getMessage()), 0, $e);
        }
    }

    public function save(string $runId, AgentRunCheckpoint $checkpoint): void
    {
        $this->store->set($this->key($runId), $checkpoint->toArray(), $this->ttlSeconds);
    }

    public function delete(string $runId): void
    {
        $this->store->delete($this->key($runId));
    }

    public function exists(string $runId): bool
    {
        return $this->store->get($this->key($runId)) !== null;
    }

    private function assertRunId(string $runId): void
    {
        if (trim($runId) === '') {
            throw new RelayException('CheckpointStore requires a non-empty run id.');
        }
    }
}
