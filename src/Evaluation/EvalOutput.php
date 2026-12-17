<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\DTO\Usage;
use Relay\Observability\CallTrace;

/**
 * The raw outcome of running one EvalCase, regardless of which mode produced
 * it. Checks read from this object; the Evaluator fills it in for the built-in
 * modes and custom runners return a plain array that is mapped onto the same
 * fields.
 */
final class EvalOutput
{
    /** @var string */
    public string $input;

    /** @var string */
    public string $mode;

    /** @var string|null */
    public ?string $answer = null;

    /** @var array<string, mixed>|null decoded structured output (json mode) */
    public ?array $data = null;

    /** @var list<array<string, mixed>> retrieved sources (rag mode) */
    public array $sources = [];

    /** @var list<\Relay\DTO\ToolCall> */
    public array $toolCalls = [];

    /** @var list<string> */
    public array $toolResults = [];

    /** @var string|null */
    public ?string $stopReason = null;

    /** @var Usage|null */
    public ?Usage $usage = null;

    /** @var string|null */
    public ?string $provider = null;

    /** @var string|null */
    public ?string $model = null;

    /** @var CallTrace|null */
    public ?CallTrace $trace = null;

    /** @var string|null */
    public ?string $error = null;

    /** @var float */
    public float $latencyMs = 0.0;

    /** @var array<string, mixed> */
    public array $extra = [];

    /**
     * @param array<string, mixed> $fields answer, data, sources, toolCalls,
     *        toolResults, stopReason, usage, provider, model, trace, error,
     *        latencyMs, extra
     */
    public function __construct(string $input, string $mode, array $fields = [])
    {
        $this->input = $input;
        $this->mode = $mode;

        if (isset($fields['answer']) && is_string($fields['answer'])) {
            $this->answer = $fields['answer'];
        }
        if (isset($fields['data']) && is_array($fields['data'])) {
            $this->data = $fields['data'];
        }
        if (isset($fields['sources']) && is_array($fields['sources'])) {
            $this->sources = array_values($fields['sources']);
        }
        if (isset($fields['toolCalls']) && is_array($fields['toolCalls'])) {
            $this->toolCalls = array_values($fields['toolCalls']);
        }
        if (isset($fields['toolResults']) && is_array($fields['toolResults'])) {
            $this->toolResults = array_values($fields['toolResults']);
        }
        if (isset($fields['stopReason']) && is_string($fields['stopReason'])) {
            $this->stopReason = $fields['stopReason'];
        }
        if (isset($fields['usage'])) {
            if ($fields['usage'] instanceof Usage) {
                $this->usage = $fields['usage'];
            } elseif (is_array($fields['usage'])) {
                $this->usage = self::usageFromArray($fields['usage']);
            }
        }
        if (isset($fields['provider']) && is_string($fields['provider'])) {
            $this->provider = $fields['provider'];
        }
        if (isset($fields['model']) && is_string($fields['model'])) {
            $this->model = $fields['model'];
        }
        if (isset($fields['trace']) && $fields['trace'] instanceof CallTrace) {
            $this->trace = $fields['trace'];
        }
        if (isset($fields['error']) && is_string($fields['error'])) {
            $this->error = $fields['error'];
        }
        if (isset($fields['latencyMs']) && is_numeric($fields['latencyMs'])) {
            $this->latencyMs = (float) $fields['latencyMs'];
        }
        if (isset($fields['extra']) && is_array($fields['extra'])) {
            $this->extra = $fields['extra'];
        }
    }

    /**
     * The text checks operate on; empty when the case produced nothing.
     */
    public function text(): string
    {
        if ($this->answer !== null) {
            return $this->answer;
        }
        if ($this->data !== null) {
            return (string) json_encode($this->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return '';
    }

    /**
     * Structured output as an array: the decoded `data` when present, else the
     * answer decoded as JSON (null when it is not a JSON object/array).
     *
     * @return array<string, mixed>|null
     */
    public function decoded(): ?array
    {
        if ($this->data !== null) {
            return $this->data;
        }
        if ($this->answer === null || trim($this->answer) === '') {
            return null;
        }
        $parsed = json_decode($this->answer, true);

        return is_array($parsed) ? $parsed : null;
    }

    /**
     * @return list<string> names of the tools invoked, in call order
     */
    public function toolNames(): array
    {
        $names = [];
        foreach ($this->toolCalls as $call) {
            if (is_object($call) && isset($call->name) && is_string($call->name)) {
                $names[] = $call->name;
            } elseif (is_array($call) && isset($call['name']) && is_string($call['name'])) {
                $names[] = $call['name'];
            } elseif (is_string($call)) {
                $names[] = $call;
            }
        }

        return $names;
    }

    /**
     * Trace-derived counters used in reports: retries, fallbacks, cache hit,
     * context trims and circuit skips (all zero when no trace was captured).
     *
     * @return array{provider: string|null, model: string|null, finish_reason: string|null,
     *               retries: int, fallbacks: int, cache_hit: bool, context_trims: int,
     *               circuit_skips: int}
     */
    public function traceSummary(): array
    {
        $summary = [
            'provider' => $this->provider,
            'model' => $this->model,
            'finish_reason' => $this->stopReason,
            'retries' => 0,
            'fallbacks' => 0,
            'cache_hit' => false,
            'context_trims' => 0,
            'circuit_skips' => 0,
        ];

        if ($this->trace === null) {
            return $summary;
        }

        $data = $this->trace->toArray();
        if ($summary['provider'] === null && isset($data['provider_used']) && is_string($data['provider_used'])) {
            $summary['provider'] = $data['provider_used'];
        }
        if ($summary['model'] === null && isset($data['model']) && is_string($data['model'])) {
            $summary['model'] = $data['model'];
        }
        if ($summary['finish_reason'] === null && isset($data['finish_reason']) && is_string($data['finish_reason'])) {
            $summary['finish_reason'] = $data['finish_reason'];
        }

        $events = isset($data['events']) && is_array($data['events']) ? $data['events'] : [];
        foreach ($events as $event) {
            $type = is_array($event) && isset($event['type']) ? (string) $event['type'] : '';
            if ($type === 'attempt_failed') {
                $summary['retries']++;
            } elseif ($type === 'fallback') {
                $summary['fallbacks']++;
            } elseif ($type === 'cache_hit') {
                $summary['cache_hit'] = true;
            } elseif ($type === 'context_trim') {
                $summary['context_trims']++;
            } elseif ($type === 'circuit_skip') {
                $summary['circuit_skips']++;
            }
        }

        return $summary;
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function usageFromArray(array $data): ?Usage
    {
        if (! isset($data['prompt_tokens'], $data['completion_tokens'])) {
            return null;
        }
        $prompt = (int) $data['prompt_tokens'];
        $completion = (int) $data['completion_tokens'];
        $total = isset($data['total_tokens']) ? (int) $data['total_tokens'] : $prompt + $completion;

        return new Usage(
            $prompt,
            $completion,
            $total,
            isset($data['cached_tokens']) ? (int) $data['cached_tokens'] : 0,
            isset($data['cache_write_tokens']) ? (int) $data['cache_write_tokens'] : 0,
            isset($data['reasoning_tokens']) ? (int) $data['reasoning_tokens'] : 0
        );
    }
}
