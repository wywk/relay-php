<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\DTO\AgentResult;
use Relay\DTO\PipelineResult;
use Relay\Exceptions\RelayException;

/**
 * Sequential multi-agent pipeline (explicit handoff between specialist
 * agents). Each stage is an AgentRunner; the previous stage's answer (and all
 * earlier answers via placeholders) is passed into the next stage's prompt:
 *
 *     $pipeline = new AgentPipeline([
 *         'researcher' => ['runner' => $researcher, 'input' => 'Research: {{input}}'],
 *         'writer'     => ['runner' => $writer, 'input' => "Draft:\n{{previous}}"],
 *         'reviewer'   => ['runner' => $reviewer,
 *                          'input' => "Review this draft:\n{{previous}}\n\nFacts: {{outputs.researcher}}"],
 *     ]);
 *     $result = $pipeline->run('Compare Release A and B');
 *
 * Stage input:
 *  - default: stage 1 gets {{input}}, later stages get {{previous}}
 *  - string template: {{input}}, {{previous}}, {{outputs.<stage-name>}}
 *  - callable: fn(string $input, string $previous, array<string, string> $outputs): string
 *
 * The pipeline stops early when a stage does not end with stopReason "answer"
 * (max_turns, loop, cancelled, awaiting_approval); PipelineResult carries the
 * stopReason and stoppedAt stage. Usage is aggregated across executed stages.
 * Each stage runner keeps its own tools, system prompt, session and
 * checkpoints; history is passed only to the first stage. A shared
 * CancellationToken can be given in options or per run and is checked between
 * stages (and injected into stage runners so their loops observe it too).
 */
final class AgentPipeline
{
    /** @var array<string, array{runner: AgentRunner, input: string|callable|null}> */
    private array $stages = [];

    private ?CancellationToken $cancellation;

    /** @var callable|null fn(string $name, AgentResult $result, array<string, string> $outputs): void */
    private $onStage;

    /**
     * @param array<string, AgentRunner|array{runner: AgentRunner, input?: string|callable}> $stages
     * @param array<string, mixed> $options cancellation (?CancellationToken),
     *        on_stage (?callable(string $name, AgentResult $result, array<string, string> $outputs): void)
     */
    public function __construct(array $stages, array $options = [])
    {
        if ($stages === []) {
            throw new RelayException('AgentPipeline requires at least one stage.');
        }

        foreach ($stages as $name => $spec) {
            if (! is_string($name) || trim($name) === '') {
                throw new RelayException('AgentPipeline stage names must be non-empty strings.');
            }
            if ($spec instanceof AgentRunner) {
                $this->stages[$name] = ['runner' => $spec, 'input' => null];
                continue;
            }
            if (is_array($spec) && isset($spec['runner']) && $spec['runner'] instanceof AgentRunner) {
                $input = $spec['input'] ?? null;
                if ($input !== null && ! is_string($input) && ! is_callable($input)) {
                    throw new RelayException(sprintf(
                        'AgentPipeline stage "%s" input must be a string template, callable or null.',
                        $name
                    ));
                }
                $this->stages[$name] = ['runner' => $spec['runner'], 'input' => $input];
                continue;
            }

            throw new RelayException(sprintf(
                'AgentPipeline stage "%s" must be an AgentRunner or ["runner" => AgentRunner, "input" => ...].',
                $name
            ));
        }

        $cancellation = $options['cancellation'] ?? null;
        if ($cancellation !== null && ! $cancellation instanceof CancellationToken) {
            throw new RelayException('AgentPipeline option "cancellation" must be a CancellationToken instance or null.');
        }
        $this->cancellation = $cancellation;

        $onStage = $options['on_stage'] ?? null;
        if ($onStage !== null && ! is_callable($onStage)) {
            throw new RelayException('AgentPipeline option "on_stage" must be callable or null.');
        }
        $this->onStage = $onStage;
    }

    /**
     * @return list<string>
     */
    public function stageNames(): array
    {
        return array_keys($this->stages);
    }

    /**
     * Run every stage in order.
     *
     * @param list<\Relay\DTO\Message> $history passed to the first stage only
     */
    public function run(string $input, array $history = [], ?CancellationToken $cancellation = null): PipelineResult
    {
        $token = $cancellation ?? $this->cancellation;

        $outputs = [];
        $stageResults = [];
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        $previous = '';
        $answer = '';
        $stopReason = 'answer';
        $stoppedAt = null;
        $index = 0;

        foreach ($this->stages as $name => $stage) {
            if ($token !== null && $token->isCancelled()) {
                $stopReason = 'cancelled';
                $stoppedAt = $name;
                break;
            }

            $prompt = $this->renderInput($stage['input'], $index === 0, $input, $previous, $outputs);
            $runner = $token !== null ? $stage['runner']->withCancellation($token) : $stage['runner'];

            $result = $runner->run($prompt, $index === 0 ? $history : []);
            $stageResults[$name] = $result;
            $outputs[$name] = $result->answer;

            $usage['prompt_tokens'] += (int) ($result->usage['prompt_tokens'] ?? 0);
            $usage['completion_tokens'] += (int) ($result->usage['completion_tokens'] ?? 0);
            $usage['total_tokens'] += (int) ($result->usage['total_tokens'] ?? 0);

            if ($this->onStage !== null) {
                ($this->onStage)($name, $result, $outputs);
            }

            $answer = $result->answer;
            $index++;

            if ($result->stopReason !== 'answer') {
                $stopReason = $result->stopReason;
                $stoppedAt = $name;
                break;
            }

            $previous = $result->answer;
        }

        return new PipelineResult($answer, $stageResults, $usage, $stopReason, $stoppedAt);
    }

    /**
     * @param string|callable|null $input
     * @param array<string, string> $outputs
     */
    private function renderInput($input, bool $isFirst, string $originalInput, string $previous, array $outputs): string
    {
        if (is_callable($input)) {
            return (string) $input($originalInput, $previous, $outputs);
        }

        $template = $input === null
            ? ($isFirst ? '{{input}}' : '{{previous}}')
            : (string) $input;

        if (strpos($template, '{{') === false) {
            return $template;
        }

        $rendered = preg_replace_callback(
            '/\{\{\s*(input|previous|outputs\.([A-Za-z0-9_.\-]+))\s*\}\}/',
            static function (array $matches) use ($originalInput, $previous, $outputs): string {
                if ($matches[1] === 'input') {
                    return $originalInput;
                }
                if ($matches[1] === 'previous') {
                    return $previous;
                }
                $key = $matches[2];

                return array_key_exists($key, $outputs) ? $outputs[$key] : '';
            },
            $template
        );

        return $rendered === null ? $template : $rendered;
    }
}
