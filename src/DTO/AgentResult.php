<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * Outcome of an AgentRunner run: the final answer plus the full trace of
 * what the model asked for, what the tools returned and how many turns it took.
 */
final class AgentResult
{
    /** @var string final natural-language answer (empty when stopped by a guard rail) */
    public string $answer;

    /** @var list<Message> full conversation including tool-call and tool-result messages */
    public array $messages;

    /** @var int number of model calls made */
    public int $turns;

    /** @var list<ToolCall> every tool call the model requested */
    public array $toolCalls;

    /** @var list<string> tool results, positionally aligned with $toolCalls */
    public array $toolResults;

    /** @var string 'answer' | 'loop' | 'max_turns' | 'awaiting_approval' | 'cancelled' */
    public string $stopReason;

    /** @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int} */
    public array $usage;

    /** @var list<ToolCall> tool calls waiting for approval (only when stopReason === 'awaiting_approval') */
    public array $pendingToolCalls;

    /**
     * @param list<Message>    $messages
     * @param list<ToolCall>   $toolCalls
     * @param list<string>     $toolResults
     * @param array{prompt_tokens: int, completion_tokens: int, total_tokens: int} $usage
     * @param list<ToolCall>   $pendingToolCalls
     */
    public function __construct(
        string $answer,
        array $messages,
        int $turns,
        array $toolCalls,
        array $toolResults,
        string $stopReason = 'answer',
        array $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
        array $pendingToolCalls = []
    ) {
        $this->answer = $answer;
        $this->messages = $messages;
        $this->turns = $turns;
        $this->toolCalls = $toolCalls;
        $this->toolResults = $toolResults;
        $this->stopReason = $stopReason;
        $this->usage = $usage;
        $this->pendingToolCalls = array_values($pendingToolCalls);
    }

    public function awaitingApproval(): bool
    {
        return $this->stopReason === 'awaiting_approval';
    }

    public function reachedAnswer(): bool
    {
        return $this->stopReason === 'answer';
    }
}
