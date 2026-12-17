<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\DTO\Message;
use Relay\DTO\ToolCall;
use Relay\Exceptions\RelayException;

/**
 * Serializable snapshot of an in-flight agent run, stored by CheckpointStore.
 *
 * Holds everything needed to resume a run without re-running completed model
 * calls: the conversation messages (including the assistant's tool-call intent
 * for the current turn), the accumulated tool calls/results, the loop-detection
 * signature counts, cumulative usage and — when paused — the tool calls waiting
 * for human approval.
 */
final class AgentRunCheckpoint
{
    public const STATUS_RUNNING = 'running';

    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    /** @var list<Message> */
    public array $messages;

    /** @var int number of model calls already completed */
    public int $completedTurns;

    /** @var list<ToolCall> every tool call already accounted for */
    public array $calls;

    /** @var list<string> tool results, positionally aligned with $calls */
    public array $results;

    /** @var array<string, int> loop-detection signature => count */
    public array $callCounts;

    /** @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int} */
    public array $usage;

    /** @var string self::STATUS_RUNNING | self::STATUS_AWAITING_APPROVAL */
    public string $status;

    /** @var list<ToolCall> tool calls waiting for approval (only when awaiting) */
    public array $pendingCalls;

    /** @var bool whether loop detection already tripped on the pending turn */
    public bool $pendingRepeated;

    /**
     * Compressed tool outputs already produced for the pending turn, aligned
     * with $pendingCalls. A null slot marks a call that has not produced its
     * output yet. Persisting this after every completed tool call lets a
     * resumed run skip tools that already ran (and avoids repeating side
     * effects) instead of restarting the whole turn.
     *
     * @var list<string|null>
     */
    public array $pendingOutputs;

    /**
     * Absolute Unix timestamp (seconds, float) after which the pending
     * approvals expire and are treated as rejected. Null when no timeout was
     * configured or the run is not awaiting approval.
     */
    public ?float $pendingDeadline;

    /**
     * @param list<Message>        $messages
     * @param list<ToolCall>       $calls
     * @param list<string>         $results
     * @param array<string, int>   $callCounts
     * @param array{prompt_tokens: int, completion_tokens: int, total_tokens: int} $usage
     * @param list<ToolCall>       $pendingCalls
     * @param list<string|null>    $pendingOutputs
     * @param float|null           $pendingDeadline
     */
    public function __construct(
        array $messages = [],
        int $completedTurns = 0,
        array $calls = [],
        array $results = [],
        array $callCounts = [],
        array $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
        string $status = self::STATUS_RUNNING,
        array $pendingCalls = [],
        bool $pendingRepeated = false,
        array $pendingOutputs = [],
        ?float $pendingDeadline = null
    ) {
        $this->messages = array_values($messages);
        $this->completedTurns = max(0, $completedTurns);
        $this->calls = array_values($calls);
        $this->results = array_values($results);
        $this->callCounts = $callCounts;
        $this->usage = $usage;
        $this->status = $status;
        $this->pendingCalls = array_values($pendingCalls);
        $this->pendingRepeated = $pendingRepeated;

        $pendingOutputs = array_values($pendingOutputs);
        if ($pendingOutputs === [] && $this->pendingCalls !== []) {
            $pendingOutputs = array_fill(0, count($this->pendingCalls), null);
        }
        $this->pendingOutputs = $pendingOutputs;
        $this->pendingDeadline = $pendingDeadline;
    }

    public function isAwaitingApproval(): bool
    {
        return $this->status === self::STATUS_AWAITING_APPROVAL;
    }

    /**
     * True when the run is awaiting approval and its approval deadline has
     * passed. An expired checkpoint must fail closed: decisions (even
     * explicit approvals) are ignored and every pending call is rejected.
     *
     * @param float|null $now Unix timestamp in seconds; defaults to current time
     */
    public function isApprovalExpired(?float $now = null): bool
    {
        if (! $this->isAwaitingApproval() || $this->pendingDeadline === null) {
            return false;
        }
        $now = $now ?? microtime(true);

        return $now >= $this->pendingDeadline;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema_version' => 2,
            'status' => $this->status,
            'completed_turns' => $this->completedTurns,
            'messages' => array_map(static function (Message $message): array {
                return $message->toStorageArray();
            }, $this->messages),
            'calls' => self::encodeCalls($this->calls),
            'results' => $this->results,
            'call_counts' => $this->callCounts,
            'usage' => $this->usage,
            'pending_calls' => self::encodeCalls($this->pendingCalls),
            'pending_repeated' => $this->pendingRepeated,
            'pending_outputs' => array_values($this->pendingOutputs),
            'pending_deadline' => $this->pendingDeadline,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (! isset($data['messages']) || ! is_array($data['messages'])) {
            throw new RelayException('Agent checkpoint is missing "messages".');
        }

        $messages = [];
        foreach ($data['messages'] as $entry) {
            if (! is_array($entry)) {
                throw new RelayException('Agent checkpoint contains a malformed message.');
            }
            $messages[] = Message::fromStorageArray($entry);
        }

        $status = isset($data['status']) && is_string($data['status'])
            ? $data['status']
            : self::STATUS_RUNNING;
        if ($status !== self::STATUS_RUNNING && $status !== self::STATUS_AWAITING_APPROVAL) {
            throw new RelayException('Agent checkpoint has an unknown status: '.$status);
        }

        $usage = isset($data['usage']) && is_array($data['usage']) ? $data['usage'] : [];
        $usage = [
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
            'total_tokens' => (int) ($usage['total_tokens'] ?? 0),
        ];

        $callCounts = [];
        if (isset($data['call_counts']) && is_array($data['call_counts'])) {
            foreach ($data['call_counts'] as $signature => $count) {
                $callCounts[(string) $signature] = (int) $count;
            }
        }

        $pendingCalls = self::decodeCalls(isset($data['pending_calls']) && is_array($data['pending_calls']) ? $data['pending_calls'] : []);
        $pendingOutputs = [];
        if (isset($data['pending_outputs']) && is_array($data['pending_outputs'])) {
            foreach ($data['pending_outputs'] as $slot) {
                if ($slot !== null && ! is_string($slot)) {
                    throw new RelayException('Agent checkpoint contains a malformed pending tool output.');
                }
                $pendingOutputs[] = $slot;
            }
        }
        if ($pendingOutputs === [] && $pendingCalls !== []) {
            $pendingOutputs = array_fill(0, count($pendingCalls), null);
        }
        if (count($pendingOutputs) !== count($pendingCalls)) {
            throw new RelayException('Agent checkpoint has misaligned pending tool outputs.');
        }

        $pendingDeadline = null;
        if (isset($data['pending_deadline']) && is_numeric($data['pending_deadline'])) {
            $pendingDeadline = (float) $data['pending_deadline'];
        }

        return new self(
            $messages,
            isset($data['completed_turns']) ? (int) $data['completed_turns'] : 0,
            self::decodeCalls(isset($data['calls']) && is_array($data['calls']) ? $data['calls'] : []),
            isset($data['results']) && is_array($data['results']) ? array_map('strval', $data['results']) : [],
            $callCounts,
            $usage,
            $status,
            $pendingCalls,
            (bool) ($data['pending_repeated'] ?? false),
            $pendingOutputs,
            $pendingDeadline
        );
    }

    /**
     * @param list<ToolCall> $calls
     * @return list<array{id: string, name: string, arguments: string}>
     */
    private static function encodeCalls(array $calls): array
    {
        $encoded = [];
        foreach ($calls as $call) {
            $encoded[] = ['id' => $call->id, 'name' => $call->name, 'arguments' => $call->arguments];
        }

        return $encoded;
    }

    /**
     * @param array<int, mixed> $calls
     * @return list<ToolCall>
     */
    private static function decodeCalls(array $calls): array
    {
        $decoded = [];
        foreach ($calls as $call) {
            if (! is_array($call)) {
                throw new RelayException('Agent checkpoint contains a malformed tool call.');
            }
            $decoded[] = new ToolCall(
                (string) ($call['id'] ?? ''),
                (string) ($call['name'] ?? ''),
                (string) ($call['arguments'] ?? '')
            );
        }

        return $decoded;
    }
}
