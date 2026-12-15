<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\DTO\AgentResult;
use Relay\DTO\Tool;
use Relay\Exceptions\RelayException;

/**
 * Exposes an inner AgentRunner as a Tool the outer agent can call — the
 * simplest building block for handoff / delegation without a full multi-agent
 * graph engine.
 *
 *     $researcher = $ai->agent(['system' => 'You research facts.']);
 *     $researcher->register($searchTool, $searchHandler);
 *
 *     $planner = $ai->agent(['max_turns' => 8]);
 *     (new SubAgentTool($researcher, 'research', 'Research a question and return facts'))->register($planner);
 *     $result = $planner->run('Compare the 2025 and 2026 release notes');
 *
 * The generated tool takes a single string argument (`prompt` by default),
 * runs the inner agent to completion and returns its final answer string. The
 * inner run has its own tool loop, guards, budget accounting and trace; usage
 * is NOT merged into the outer AgentResult (use the optional `on_result`
 * callback to observe it). A non-answer stop (`max_turns` / `loop`) or a
 * thrown exception surfaces as a tool error payload fed back to the outer
 * model, so one failing sub-agent does not abort the outer loop.
 *
 * A process-wide depth counter guards against a runner being wired (directly
 * or transitively) into itself: default max_depth is 3, beyond which the
 * handler throws instead of recursing forever.
 */
final class SubAgentTool
{
    /** @var int current nested sub-agent call depth (per process) */
    private static int $depth = 0;

    private AgentRunner $runner;

    private string $name;

    private string $description;

    private string $parameter;

    private int $maxDepth;

    /** @var callable|null fn(AgentResult $result): void */
    private $onResult;

    /**
     * @param array<string, mixed> $options parameter (default 'prompt'),
     *        max_depth (default 3), on_result (callable(AgentResult): void)
     */
    public function __construct(AgentRunner $runner, string $name, string $description = '', array $options = [])
    {
        if (trim($name) === '') {
            throw new RelayException('SubAgentTool requires a non-empty tool name.');
        }

        $this->runner = $runner;
        $this->name = $name;
        $this->description = $description !== ''
            ? $description
            : sprintf('Delegate a self-contained task to the "%s" sub-agent and return its final answer.', $name);
        $this->parameter = isset($options['parameter']) && is_string($options['parameter']) && $options['parameter'] !== ''
            ? $options['parameter']
            : 'prompt';
        $this->maxDepth = isset($options['max_depth']) && is_numeric($options['max_depth'])
            ? max(1, (int) $options['max_depth'])
            : 3;
        $this->onResult = isset($options['on_result']) && is_callable($options['on_result'])
            ? $options['on_result']
            : null;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function tool(): Tool
    {
        return new Tool($this->name, $this->description, [
            'type' => 'object',
            'properties' => [
                $this->parameter => [
                    'type' => 'string',
                    'description' => 'Self-contained task or question for the sub-agent',
                ],
            ],
            'required' => [$this->parameter],
        ]);
    }

    public function handler(): callable
    {
        return function (array $arguments): string {
            $prompt = $arguments[$this->parameter] ?? null;
            if (! is_string($prompt) || trim($prompt) === '') {
                throw new RelayException(sprintf(
                    'Sub-agent "%s" requires a non-empty string argument "%s".',
                    $this->name,
                    $this->parameter
                ));
            }
            if (self::$depth >= $this->maxDepth) {
                throw new RelayException(sprintf(
                    'Sub-agent "%s" exceeded max_depth (%d).',
                    $this->name,
                    $this->maxDepth
                ));
            }

            self::$depth++;
            try {
                $result = $this->runner->run($prompt);
            } finally {
                self::$depth--;
            }

            if ($this->onResult !== null) {
                ($this->onResult)($result);
            }

            if ($result->stopReason !== 'answer') {
                throw new RelayException(sprintf(
                    'Sub-agent "%s" stopped without an answer (%s after %d turn(s)).',
                    $this->name,
                    $result->stopReason,
                    $result->turns
                ));
            }

            return $result->answer;
        };
    }

    /**
     * Register the sub-agent tool on an AgentRunner or a ToolRegistry.
     *
     * @param AgentRunner|ToolRegistry $target
     */
    public function register($target): self
    {
        if (! $target instanceof AgentRunner && ! $target instanceof ToolRegistry) {
            throw new RelayException('SubAgentTool::register() expects an AgentRunner or ToolRegistry instance.');
        }
        $target->register($this->tool(), $this->handler());

        return $this;
    }
}
