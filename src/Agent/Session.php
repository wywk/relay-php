<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Contracts\CacheStore;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;

/**
 * Persistent, resumable message history for AgentRunner.
 *
 * A Session is a thin, typed view over any {@see CacheStore}: it stores the
 * conversation as plain arrays (so Redis / database / PSR-16 backends work
 * without knowing about Message objects) and decodes it back into Message
 * instances on read. Attach it to a runner via the `'session'` option and the
 * runner loads the history before the loop and saves the full trace after it:
 *
 *     $session = new Session(CacheStoreFactory::create('redis'), 'chat:user-42', 86400);
 *     $agent   = $ai->agent(['session' => $session]);
 *     $agent->run('我叫汤焙');            // system + user + assistant persisted
 *     $agent->run('我叫什么？');          // prior turns loaded, prompt appended
 *
 * What the session stores is exactly {@see AgentResult::$messages}: system
 * prompt, user prompts, assistant answers, assistant tool-call intents and
 * tool results. Tool-call / tool-result pairs therefore replay to the provider
 * as a valid sequence on the next run.
 *
 * Semantics worth knowing:
 *  - save() replaces the whole history; it is not an append. The runner always
 *    hands over the complete message list, so there is one writer per run.
 *  - A failed run (provider throws before the loop finishes) never calls
 *    save(), so a broken request leaves the previous history untouched.
 *  - $ttlSeconds is applied on every save (sliding expiry); null = no expiry.
 *  - The optional $trimmer receives the list of Message instances before
 *    encoding and must return a list of Message. Pair it with MessageWindow
 *    to bound growth: `fn(array $m) => MessageWindow::fitTokens($m, 6000)`.
 *  - No locking: the load → run → save sequence is read-modify-write, so drive
 *    one session id from one request at a time (last writer wins). Use
 *    distinct ids per user/conversation if requests can overlap.
 *  - Malformed entries already in the store (hand-edited or from an older
 *    schema) are skipped on read instead of failing the request.
 */
final class Session
{
    private const KEY_PREFIX = 'relay.session.';

    private CacheStore $store;

    private string $id;

    private ?int $ttlSeconds;

    /** @var callable|null */
    private $trimmer;

    /**
     * @param callable|null $trimmer fn(list<Message>): list<Message>
     */
    public function __construct(CacheStore $store, string $id, ?int $ttlSeconds = null, ?callable $trimmer = null)
    {
        if (trim($id) === '') {
            throw new RelayException('Session requires a non-empty id.');
        }
        if ($ttlSeconds !== null && $ttlSeconds <= 0) {
            throw new RelayException('Session TTL must be a positive number of seconds, or null for no expiry.');
        }

        $this->store = $store;
        $this->id = $id;
        $this->ttlSeconds = $ttlSeconds;
        $this->trimmer = $trimmer;
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * The key this session occupies in its CacheStore. Exposed for inspection
     * and for deleting the entry with store tooling directly.
     */
    public function key(): string
    {
        return self::KEY_PREFIX.$this->id;
    }

    /**
     * Load the persisted history. Returns an empty list when nothing is stored
     * yet (or the entry expired).
     *
     * @return list<Message>
     */
    public function messages(): array
    {
        $raw = $this->store->get($this->key());
        if (! is_array($raw)) {
            return [];
        }

        $messages = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            try {
                $messages[] = Message::fromStorageArray($entry);
            } catch (\Throwable $e) {
                // A single corrupt record must not break a live conversation.
                continue;
            }
        }

        return $messages;
    }

    /**
     * Replace the stored history with $messages (optionally trimmed first).
     * Saving an empty list clears the session.
     *
     * @param list<Message> $messages
     */
    public function save(array $messages): void
    {
        $messages = array_values($messages);
        foreach ($messages as $message) {
            if (! $message instanceof Message) {
                throw new RelayException('Session::save() expects a list of Relay\\DTO\\Message instances.');
            }
        }

        if ($this->trimmer !== null) {
            $trimmed = ($this->trimmer)($messages);
            if (! is_array($trimmed)) {
                throw new RelayException('Session trimmer must return a list of Relay\\DTO\\Message instances.');
            }
            $messages = array_values($trimmed);
            foreach ($messages as $message) {
                if (! $message instanceof Message) {
                    throw new RelayException('Session trimmer must return a list of Relay\\DTO\\Message instances.');
                }
            }
        }

        if ($messages === []) {
            $this->store->delete($this->key());

            return;
        }

        $encoded = [];
        foreach ($messages as $message) {
            $encoded[] = $message->toStorageArray();
        }

        $this->store->set($this->key(), $encoded, $this->ttlSeconds);
    }

    public function clear(): void
    {
        $this->store->delete($this->key());
    }
}
