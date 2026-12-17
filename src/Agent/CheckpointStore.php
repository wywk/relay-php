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
 * Extra options (third constructor argument):
 *  - `'compress' => true` gzip-encodes the JSON payload before storing it
 *    (requires zlib; silently falls back to plain arrays when unavailable or
 *    when gzencode fails). Payloads are tagged, so compressed and plain
 *    entries can coexist and load transparently.
 *  - `'lock_ttl' => 90` (seconds) enables the best-effort run lease described
 *    below; `0` disables locking.
 *
 * Run lease: `acquire($runId)` writes `relay.agent.run.<runId>.lock` with a
 * token and an expiry timestamp; `save()`/`delete()` accept the token as an
 * optional last argument and verify + extend the lease before writing. A
 * second worker that calls acquire() while an unexpired lease exists gets a
 * RelayException instead of silently overwriting the first worker's progress.
 * CacheStore has no atomic compare-and-set, so this is best-effort protection
 * (narrow races are still possible on stores without atomic primitives).
 *
 * Pending-approval index: checkpoints in `awaiting_approval` are tracked in
 * `relay.agent.pending` (runId => paused-at timestamp) so a UI/worker can list
 * and purge waiting runs without scanning the key space. Entries whose
 * checkpoint has expired or is no longer awaiting are dropped lazily.
 *
 * Failure semantics:
 *  - a missing entry loads as null;
 *  - an entry that exists but cannot be decoded throws RelayException rather
 *    than silently looking like "no run" (which would let the caller restart
 *    a run and repeat side effects);
 *  - without lock_ttl, one run id must be driven by one request at a time.
 */
final class CheckpointStore
{
    private const KEY_PREFIX = 'relay.agent.run.';

    private const PENDING_INDEX_KEY = 'relay.agent.pending';

    private const COMPRESSED_KEY = '__relay_checkpoint_gz';

    private const LOCK_SUFFIX = '.lock';

    private const DECISIONS_SUFFIX = '.decisions';

    private CacheStore $store;

    private ?int $ttlSeconds;

    private bool $compress;

    private int $lockTtlSeconds;

    /**
     * @param array<string, mixed> $options compress (bool, default false),
     *                                      lock_ttl (int seconds, default 90;
     *                                      0 disables the run lease)
     */
    public function __construct(CacheStore $store, ?int $ttlSeconds = null, array $options = [])
    {
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            throw new RelayException('CheckpointStore TTL must be a positive number of seconds, or null for no expiry.');
        }
        $this->store = $store;
        $this->ttlSeconds = $ttlSeconds;
        $this->compress = (bool) ($options['compress'] ?? false);

        $lockTtl = $options['lock_ttl'] ?? 90;
        if (! is_numeric($lockTtl) || (int) $lockTtl < 0) {
            throw new RelayException('CheckpointStore option "lock_ttl" must be a non-negative number of seconds.');
        }
        $this->lockTtlSeconds = (int) $lockTtl;
    }

    public function key(string $runId): string
    {
        $this->assertRunId($runId);

        return self::KEY_PREFIX.$runId;
    }

    public function lockKey(string $runId): string
    {
        $this->assertRunId($runId);

        return self::KEY_PREFIX.$runId.self::LOCK_SUFFIX;
    }

    public function decisionsKey(string $runId): string
    {
        $this->assertRunId($runId);

        return self::KEY_PREFIX.$runId.self::DECISIONS_SUFFIX;
    }

    /**
     * Pending approval decisions submitted out-of-band (e.g. by an approval
     * queue/UI) keyed by tool call id. They are merged by ApprovalQueue when
     * the run is resumed and are cleared once the run completes.
     *
     * @return array<string, mixed>
     */
    public function loadDecisions(string $runId): array
    {
        $raw = $this->store->get($this->decisionsKey($runId));

        return is_array($raw) ? $raw : [];
    }

    /**
     * @param array<string, mixed> $decisions tool call id => decision
     */
    public function saveDecisions(string $runId, array $decisions): void
    {
        $key = $this->decisionsKey($runId);
        if ($decisions === []) {
            $this->store->delete($key);

            return;
        }
        $this->store->set($key, $decisions, $this->ttlSeconds);
    }

    public function clearDecisions(string $runId): void
    {
        $this->store->delete($this->decisionsKey($runId));
    }

    public function lockingEnabled(): bool
    {
        return $this->lockTtlSeconds > 0;
    }

    /**
     * Acquire the exclusive best-effort lease for a run.
     *
     * Returns the lease token (empty string when locking is disabled). Any
     * non-expired lease held by someone else throws RelayException.
     */
    public function acquire(string $runId, ?string $owner = null): string
    {
        $this->assertRunId($runId);
        if ($this->lockTtlSeconds === 0) {
            return '';
        }

        $current = $this->store->get($this->lockKey($runId));
        $now = microtime(true);
        if (is_array($current)
            && isset($current['token'], $current['expires_at'])
            && is_numeric($current['expires_at'])
            && (float) $current['expires_at'] > $now
        ) {
            throw new RelayException(sprintf(
                'Run "%s" is already being driven by another worker (lease held by "%s").',
                $runId,
                (string) ($current['owner'] ?? 'unknown')
            ));
        }

        $token = bin2hex(random_bytes(8));
        $ttl = max(1, $this->lockTtlSeconds);
        $this->store->set($this->lockKey($runId), [
            'token' => $token,
            'owner' => $owner !== null && $owner !== '' ? $owner : (string) (gethostname() ?: 'worker'),
            'expires_at' => $now + $ttl,
        ], $ttl);

        return $token;
    }

    /**
     * Verify the lease is still ours and extend its expiry.
     */
    public function refresh(string $runId, string $token): void
    {
        if ($token === '' || $this->lockTtlSeconds === 0) {
            return;
        }

        $lockKey = $this->lockKey($runId);
        $current = $this->store->get($lockKey);
        if (! is_array($current) || ($current['token'] ?? null) !== $token) {
            throw new RelayException(sprintf(
                'Checkpoint lease for run "%s" expired or was taken over; refusing to overwrite progress.',
                $runId
            ));
        }

        $ttl = max(1, $this->lockTtlSeconds);
        $this->store->set($lockKey, [
            'token' => $token,
            'owner' => (string) ($current['owner'] ?? 'worker'),
            'expires_at' => microtime(true) + $ttl,
        ], $ttl);
    }

    /**
     * Release the lease if it is still ours. Safe to call repeatedly.
     */
    public function release(string $runId, string $token): void
    {
        if ($token === '' || $this->lockTtlSeconds === 0) {
            return;
        }

        $lockKey = $this->lockKey($runId);
        $current = $this->store->get($lockKey);
        if (is_array($current) && ($current['token'] ?? null) === $token) {
            $this->store->delete($lockKey);
        }
    }

    public function load(string $runId): ?AgentRunCheckpoint
    {
        $raw = $this->store->get($this->key($runId));
        if ($raw === null) {
            return null;
        }

        $payload = $this->decodePayload($raw, $runId);
        try {
            return AgentRunCheckpoint::fromArray($payload);
        } catch (\Throwable $e) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: %s', $runId, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Persist a checkpoint. When a lease token is supplied the lease is
     * verified and extended first, so a worker that lost its lease cannot
     * clobber a newer run's state.
     */
    public function save(string $runId, AgentRunCheckpoint $checkpoint, ?string $token = null): void
    {
        $key = $this->key($runId);
        if ($token !== null && $token !== '') {
            $this->refresh($runId, $token);
        }

        $this->store->set($key, $this->encodePayload($checkpoint), $this->ttlSeconds);
        $this->syncPendingIndex($runId, $checkpoint->isAwaitingApproval());
    }

    public function delete(string $runId, ?string $token = null): void
    {
        $key = $this->key($runId);
        if ($token !== null && $token !== '') {
            $this->refresh($runId, $token);
        }

        $this->store->delete($key);
        $this->store->delete($this->decisionsKey($runId));
        $this->removeFromPendingIndex($runId);
    }

    public function exists(string $runId): bool
    {
        return $this->store->get($this->key($runId)) !== null;
    }

    /**
     * Serialised byte size of a stored checkpoint, or null when absent.
     */
    public function size(string $runId): ?int
    {
        $stats = $this->stats($runId);

        return $stats !== null ? $stats['bytes'] : null;
    }

    /**
     * Storage statistics for one run, or null when the checkpoint is absent.
     *
     * @return array{run_id: string, status: string, completed_turns: int, messages: int, calls: int, bytes: int, compressed: bool}|null
     */
    public function stats(string $runId): ?array
    {
        $raw = $this->store->get($this->key($runId));
        if ($raw === null) {
            return null;
        }

        $checkpoint = $this->load($runId);
        if ($checkpoint === null) {
            return null;
        }

        $encoded = json_encode($raw, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return [
            'run_id' => $runId,
            'status' => $checkpoint->status,
            'completed_turns' => $checkpoint->completedTurns,
            'messages' => count($checkpoint->messages),
            'calls' => count($checkpoint->calls),
            'bytes' => $encoded === false ? 0 : strlen($encoded),
            'compressed' => is_array($raw) && array_key_exists(self::COMPRESSED_KEY, $raw),
        ];
    }

    /**
     * Runs currently paused awaiting approval, oldest first. Stale index entries
     * (checkpoint expired or no longer awaiting) are removed as a side effect.
     *
     * @return list<array{run_id: string, since: int, completed_turns: int, pending_calls: list<\Relay\DTO\ToolCall>}>
     */
    public function pending(): array
    {
        $index = $this->readIndex();
        $dirty = false;
        $pending = [];

        foreach ($index as $runId => $since) {
            try {
                $checkpoint = $this->load($runId);
            } catch (RelayException $e) {
                // Corrupt entries are left in the index for a human to inspect
                // instead of silently disappearing.
                continue;
            }

            if ($checkpoint === null || ! $checkpoint->isAwaitingApproval()) {
                unset($index[$runId]);
                $dirty = true;
                continue;
            }

            $pending[] = [
                'run_id' => $runId,
                'since' => $since,
                'completed_turns' => $checkpoint->completedTurns,
                'pending_calls' => $checkpoint->pendingCalls,
            ];
        }

        if ($dirty) {
            $this->writeIndex($index);
        }

        usort($pending, static function (array $a, array $b): int {
            return $a['since'] <=> $b['since'];
        });

        return $pending;
    }

    /**
     * Drop index entries whose checkpoint is gone or no longer awaiting
     * approval. Returns the number of removed entries.
     */
    public function purgePending(): int
    {
        $index = $this->readIndex();
        $removed = 0;

        foreach (array_keys($index) as $runId) {
            try {
                $checkpoint = $this->load($runId);
            } catch (RelayException $e) {
                continue;
            }

            if ($checkpoint === null || ! $checkpoint->isAwaitingApproval()) {
                unset($index[$runId]);
                $removed++;
            }
        }

        if ($removed > 0) {
            $this->writeIndex($index);
        }

        return $removed;
    }

    /**
     * @return array<string, int>
     */
    private function readIndex(): array
    {
        $raw = $this->store->get(self::PENDING_INDEX_KEY);
        if (! is_array($raw)) {
            return [];
        }

        $index = [];
        foreach ($raw as $runId => $since) {
            if (is_string($runId) && $runId !== '') {
                $index[$runId] = is_numeric($since) ? (int) $since : 0;
            }
        }

        return $index;
    }

    /**
     * @param array<string, int> $index
     */
    private function writeIndex(array $index): void
    {
        if ($index === []) {
            $this->store->delete(self::PENDING_INDEX_KEY);

            return;
        }

        $this->store->set(self::PENDING_INDEX_KEY, $index, $this->ttlSeconds);
    }

    private function syncPendingIndex(string $runId, bool $awaiting): void
    {
        $index = $this->readIndex();
        $exists = array_key_exists($runId, $index);

        if ($awaiting) {
            if (! $exists) {
                $index[$runId] = time();
                $this->writeIndex($index);
            }

            return;
        }

        if ($exists) {
            unset($index[$runId]);
            $this->writeIndex($index);
        }
    }

    private function removeFromPendingIndex(string $runId): void
    {
        $index = $this->readIndex();
        if (! array_key_exists($runId, $index)) {
            return;
        }
        unset($index[$runId]);
        $this->writeIndex($index);
    }

    /**
     * @return array<string, mixed>
     */
    private function encodePayload(AgentRunCheckpoint $checkpoint): array
    {
        $payload = $checkpoint->toArray();
        if (! $this->compress || ! function_exists('gzencode')) {
            return $payload;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return $payload;
        }
        $gz = gzencode($json, 6);
        if ($gz === false) {
            return $payload;
        }

        return [self::COMPRESSED_KEY => base64_encode($gz)];
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>
     */
    private function decodePayload($raw, string $runId): array
    {
        if (! is_array($raw)) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt.', $runId));
        }

        if (! array_key_exists(self::COMPRESSED_KEY, $raw)) {
            return $raw;
        }

        $encoded = $raw[self::COMPRESSED_KEY];
        if (! is_string($encoded) || ! function_exists('gzdecode')) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: compressed payload cannot be decoded.', $runId));
        }
        $binary = base64_decode($encoded, true);
        if ($binary === false) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: invalid base64 payload.', $runId));
        }
        $json = @gzdecode($binary);
        if ($json === false) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: invalid gzip payload.', $runId));
        }
        $decoded = json_decode($json, true);
        if (! is_array($decoded)) {
            throw new RelayException(sprintf('Checkpoint for run "%s" is corrupt: payload is not valid JSON.', $runId));
        }

        return $decoded;
    }

    private function assertRunId(string $runId): void
    {
        if (trim($runId) === '') {
            throw new RelayException('CheckpointStore requires a non-empty run id.');
        }
    }
}
