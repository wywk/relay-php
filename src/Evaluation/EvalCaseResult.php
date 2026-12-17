<?php

declare(strict_types=1);

namespace Relay\Evaluation;

/**
 * The scored outcome of one EvalCase inside an EvalReport.
 */
final class EvalCaseResult
{
    /** @var string */
    public string $id;

    /** @var string */
    public string $mode;

    /** @var bool */
    public bool $passed;

    /** @var float 0..1 — passed checks divided by total checks */
    public float $score;

    /** @var list<array{name: string, passed: bool, detail: string|null}> */
    public array $checks;

    /** @var string|null */
    public ?string $answer;

    /** @var string|null */
    public ?string $error;

    /** @var float */
    public float $latencyMs;

    /** @var float USD */
    public float $costUsd;

    /** @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int}|null */
    public ?array $usage;

    /** @var array<string, mixed> trace-derived counters (see EvalOutput::traceSummary()) */
    public array $trace;

    /** @var list<string> */
    public array $tags;

    /**
     * @param list<array{name: string, passed: bool, detail: string|null}> $checks
     * @param array{prompt_tokens: int, completion_tokens: int, total_tokens: int}|null $usage
     * @param array<string, mixed> $trace
     * @param list<string>         $tags
     */
    public function __construct(
        string $id,
        string $mode,
        bool $passed,
        float $score,
        array $checks,
        ?string $answer = null,
        ?string $error = null,
        float $latencyMs = 0.0,
        float $costUsd = 0.0,
        ?array $usage = null,
        array $trace = [],
        array $tags = []
    ) {
        $this->id = $id;
        $this->mode = $mode;
        $this->passed = $passed;
        $this->score = $score;
        $this->checks = array_values($checks);
        $this->answer = $answer;
        $this->error = $error;
        $this->latencyMs = $latencyMs;
        $this->costUsd = $costUsd;
        $this->usage = $usage;
        $this->trace = $trace;
        $this->tags = array_values($tags);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'mode' => $this->mode,
            'passed' => $this->passed,
            'score' => $this->score,
            'checks' => $this->checks,
            'answer' => $this->answer,
            'error' => $this->error,
            'latency_ms' => $this->latencyMs,
            'cost_usd' => $this->costUsd,
            'usage' => $this->usage,
            'trace' => $this->trace,
            'tags' => $this->tags,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $checks = [];
        if (isset($data['checks']) && is_array($data['checks'])) {
            foreach ($data['checks'] as $check) {
                if (! is_array($check)) {
                    continue;
                }
                $checks[] = [
                    'name' => isset($check['name']) && is_string($check['name']) ? $check['name'] : 'unknown',
                    'passed' => (bool) ($check['passed'] ?? false),
                    'detail' => isset($check['detail']) && is_string($check['detail']) ? $check['detail'] : null,
                ];
            }
        }

        $usage = null;
        if (isset($data['usage']) && is_array($data['usage'])) {
            $usage = [
                'prompt_tokens' => isset($data['usage']['prompt_tokens']) ? (int) $data['usage']['prompt_tokens'] : 0,
                'completion_tokens' => isset($data['usage']['completion_tokens']) ? (int) $data['usage']['completion_tokens'] : 0,
                'total_tokens' => isset($data['usage']['total_tokens']) ? (int) $data['usage']['total_tokens'] : 0,
            ];
        }

        $tags = [];
        if (isset($data['tags']) && is_array($data['tags'])) {
            foreach ($data['tags'] as $tag) {
                if (is_string($tag)) {
                    $tags[] = $tag;
                }
            }
        }

        return new self(
            isset($data['id']) && is_string($data['id']) ? $data['id'] : 'unknown',
            isset($data['mode']) && is_string($data['mode']) ? $data['mode'] : 'text',
            (bool) ($data['passed'] ?? false),
            isset($data['score']) && is_numeric($data['score']) ? (float) $data['score'] : 0.0,
            $checks,
            isset($data['answer']) && is_string($data['answer']) ? $data['answer'] : null,
            isset($data['error']) && is_string($data['error']) ? $data['error'] : null,
            isset($data['latency_ms']) && is_numeric($data['latency_ms']) ? (float) $data['latency_ms'] : 0.0,
            isset($data['cost_usd']) && is_numeric($data['cost_usd']) ? (float) $data['cost_usd'] : 0.0,
            $usage,
            isset($data['trace']) && is_array($data['trace']) ? $data['trace'] : [],
            $tags
        );
    }
}
