<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\Exceptions\RelayException;

/**
 * One evaluation case: an input, the checks it must satisfy and per-case
 * options that override the suite / evaluator defaults.
 *
 * Recognised options:
 *   - mode               'text' | 'json' | 'rag' | 'agent' | 'custom'
 *   - system             system prompt passed to the model
 *   - model              model override for this case
 *   - temperature        float | null (null = provider default)
 *   - tags               list<string> used for grouping and filtering
 *   - schema             JSON Schema array (required for mode = json)
 *   - json_repair        forwarded to Relay::chatJson() (json mode)
 *   - retrieval_options  forwarded to AI::answerWithContext() (rag mode)
 *   - context_options    forwarded to AI::answerWithContext() (rag mode)
 *   - agent              AgentRunner option array (agent mode)
 *   - tools              callable(AgentRunner $runner): void; register tools
 *                        on the runner before the agent loop starts
 *   - runner             callable(string $input, EvalCase $case): string|array
 *                        (required for mode = custom)
 */
final class EvalCase
{
    /** @var string */
    public string $id;

    /** @var string */
    public string $input;

    /** @var list<EvalCheck> */
    public array $checks;

    /** @var array<string, mixed> */
    public array $options;

    /**
     * @param list<EvalCheck>      $checks
     * @param array<string, mixed> $options
     */
    public function __construct(string $id, string $input, array $checks = [], array $options = [])
    {
        if (trim($id) === '') {
            throw new RelayException('EvalCase id must not be empty.');
        }
        $validated = [];
        foreach (array_values($checks) as $i => $check) {
            if (! $check instanceof EvalCheck) {
                throw new RelayException(sprintf('EvalCase "%s" check #%d must be an EvalCheck instance.', $id, $i));
            }
            $validated[] = $check;
        }

        $this->id = $id;
        $this->input = $input;
        $this->checks = $validated;
        $this->options = $options;
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        if (! isset($this->options['tags']) || ! is_array($this->options['tags'])) {
            return [];
        }
        $tags = [];
        foreach ($this->options['tags'] as $tag) {
            if (is_string($tag) && $tag !== '') {
                $tags[] = $tag;
            }
        }

        return array_values(array_unique($tags));
    }
}
