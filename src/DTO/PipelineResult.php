<?php

declare(strict_types=1);

namespace Relay\DTO;

/**
 * Outcome of an AgentPipeline run: the last stage's answer, every stage's
 * AgentResult, aggregated usage and where/whether the run stopped early.
 */
final class PipelineResult
{
    /** @var string final answer of the last completed stage ('' when none produced one) */
    public string $answer;

    /** @var array<string, AgentResult> stage name => result, in execution order */
    public array $stages;

    /** @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int} */
    public array $usage;

    /** @var string 'answer' | 'cancelled' | 'max_turns' | 'loop' | 'awaiting_approval' */
    public string $stopReason;

    /** @var string|null stage that stopped the pipeline (null when all answered) */
    public ?string $stoppedAt;

    /**
     * @param array<string, AgentResult> $stages
     * @param array{prompt_tokens: int, completion_tokens: int, total_tokens: int} $usage
     */
    public function __construct(
        string $answer,
        array $stages,
        array $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
        string $stopReason = 'answer',
        ?string $stoppedAt = null
    ) {
        $this->answer = $answer;
        $this->stages = $stages;
        $this->usage = $usage;
        $this->stopReason = $stopReason;
        $this->stoppedAt = $stoppedAt;
    }

    public function reachedAnswer(): bool
    {
        return $this->stopReason === 'answer';
    }

    /**
     * Answer produced by one stage, or null when that stage did not run.
     */
    public function output(string $stage): ?string
    {
        return isset($this->stages[$stage]) ? $this->stages[$stage]->answer : null;
    }

    /**
     * @return list<string>
     */
    public function stageNames(): array
    {
        return array_keys($this->stages);
    }
}
