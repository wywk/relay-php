<?php

declare(strict_types=1);

namespace Relay\Evaluation;

use Relay\AI;
use Relay\DTO\Usage;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Observability\CostEstimator;

/**
 * Runs an EvalSuite against an AI instance and returns an EvalReport.
 *
 * Built-in modes:
 *   - text    AI::askWithTrace()
 *   - json    Relay::chatJson() with a traced request (requires 'schema')
 *   - rag     AI::answerWithContext() with a traced model call
 *   - agent   AI::agent()->run() (answer, tool calls, usage)
 *   - custom  callable(string $input, EvalCase $case): string|array
 *
 * Options (constructor):
 *   - mode              default mode for every case (default 'text')
 *   - system            default system prompt
 *   - model             default model override (AI's own default otherwise)
 *   - temperature       default temperature (default 0.0 for determinism;
 *                       pass null to leave the provider default alone)
 *   - pricing           CostEstimator instance or a price table array
 *                       (defaults to CostEstimator::defaultPrices())
 *   - clock             callable(): float Unix seconds, for latency (tests)
 *   - continue_on_error bool, default true: record provider exceptions as
 *                       failed cases; false rethrows immediately
 */
final class Evaluator
{
    public const MODES = ['text', 'json', 'rag', 'agent', 'custom'];

    /** @var AI */
    private AI $ai;

    /** @var array<string, mixed> */
    private array $defaults;

    /** @var CostEstimator */
    private CostEstimator $pricing;

    /** @var callable */
    private $clock;

    /** @var bool */
    private bool $continueOnError;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(AI $ai, array $options = [])
    {
        $mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : 'text';
        if (! in_array($mode, self::MODES, true)) {
            throw new RelayException(sprintf(
                'Evaluator: unknown mode "%s" (expected one of: %s).',
                $mode,
                implode(', ', self::MODES)
            ));
        }

        $temperature = 0.0;
        if (array_key_exists('temperature', $options)) {
            if ($options['temperature'] === null) {
                $temperature = null;
            } elseif (is_numeric($options['temperature'])) {
                $temperature = (float) $options['temperature'];
            } else {
                throw new RelayException('Evaluator: "temperature" must be a number or null.');
            }
        }

        if (isset($options['clock']) && ! is_callable($options['clock'])) {
            throw new RelayException('Evaluator: "clock" must be callable.');
        }

        $pricing = $options['pricing'] ?? null;
        if ($pricing instanceof CostEstimator) {
            $this->pricing = $pricing;
        } elseif (is_array($pricing)) {
            $this->pricing = new CostEstimator($pricing);
        } elseif ($pricing === null) {
            $this->pricing = new CostEstimator();
        } else {
            throw new RelayException('Evaluator: "pricing" must be a CostEstimator instance or an array.');
        }

        $this->ai = $ai;
        $this->clock = isset($options['clock']) && is_callable($options['clock'])
            ? $options['clock']
            : static function (): float {
                return microtime(true);
            };
        $this->continueOnError = (bool) ($options['continue_on_error'] ?? true);
        $this->defaults = [
            'mode' => $mode,
            'system' => isset($options['system']) && is_string($options['system']) ? $options['system'] : null,
            'model' => isset($options['model']) && is_string($options['model']) ? $options['model'] : null,
            'temperature' => $temperature,
        ];
    }

    public function run(EvalSuite $suite): EvalReport
    {
        $results = [];
        foreach ($suite->cases as $case) {
            $results[] = $this->evaluateCase($case, $suite->options);
        }

        return new EvalReport($suite->name, $results);
    }

    /**
     * Run one case with suite-level defaults merged under the case options.
     *
     * @param array<string, mixed> $defaults
     */
    public function evaluateCase(EvalCase $case, array $defaults = []): EvalCaseResult
    {
        $options = array_merge($this->defaults, $defaults, $case->options);
        $mode = isset($options['mode']) && is_string($options['mode']) ? $options['mode'] : 'text';
        if (! in_array($mode, self::MODES, true)) {
            throw new RelayException(sprintf(
                'EvalCase "%s": unknown mode "%s" (expected one of: %s).',
                $case->id,
                $mode,
                implode(', ', self::MODES)
            ));
        }

        $startedAt = (float) ($this->clock)();
        try {
            $output = $this->execute($case, $mode, $options);
        } catch (\Throwable $e) {
            if (! $this->continueOnError) {
                throw $e;
            }
            $output = new EvalOutput($case->input, $mode, [
                'error' => self::describeError($e),
                'model' => isset($options['model']) && is_string($options['model']) ? $options['model'] : null,
            ]);
        }
        $latencyMs = max(0.0, ((float) ($this->clock)() - $startedAt) * 1000.0);

        $checkResults = [];
        $passedChecks = 0;
        if ($output->error !== null) {
            foreach ($case->checks as $check) {
                $checkResults[] = [
                    'name' => $check->name,
                    'passed' => false,
                    'detail' => 'not evaluated: '.$output->error,
                ];
            }
        } else {
            foreach ($case->checks as $check) {
                $result = $check->evaluate($output);
                if ($result['passed']) {
                    $passedChecks++;
                }
                $checkResults[] = $result;
            }
        }

        $totalChecks = count($case->checks);
        if ($output->error !== null) {
            $passed = false;
            $score = 0.0;
        } else {
            $passed = $passedChecks === $totalChecks;
            $score = $totalChecks > 0 ? $passedChecks / $totalChecks : 1.0;
        }

        $usage = null;
        $costUsd = 0.0;
        if ($output->usage !== null) {
            $usage = [
                'prompt_tokens' => $output->usage->promptTokens,
                'completion_tokens' => $output->usage->completionTokens,
                'total_tokens' => $output->usage->totalTokens,
            ];
            $modelForCost = $output->model
                ?? (isset($options['model']) && is_string($options['model']) ? $options['model'] : null)
                ?? $this->ai->model()
                ?? '';
            if ($modelForCost !== '') {
                $estimate = $this->pricing->estimate($modelForCost, $output->usage, $output->provider);
                $costUsd = (float) ($estimate['total'] ?? 0.0);
            }
        }

        $trace = $output->traceSummary();
        if (! isset($trace['model']) || $trace['model'] === null) {
            $trace['model'] = $output->model
                ?? (isset($options['model']) && is_string($options['model']) ? $options['model'] : null)
                ?? $this->ai->model();
        }

        return new EvalCaseResult(
            $case->id,
            $mode,
            $passed,
            $score,
            $checkResults,
            $output->answer,
            $output->error,
            $latencyMs,
            $costUsd,
            $usage,
            $trace,
            $case->tags()
        );
    }

    /**
     * @param array<string, mixed> $options
     */
    private function execute(EvalCase $case, string $mode, array $options): EvalOutput
    {
        $system = isset($options['system']) && is_string($options['system']) ? $options['system'] : null;
        $model = isset($options['model']) && is_string($options['model']) ? $options['model'] : null;
        $temperature = null;
        if (array_key_exists('temperature', $options) && $options['temperature'] !== null) {
            $temperature = (float) $options['temperature'];
        }

        if ($mode === 'text') {
            return $this->runText($case, $system, $model, $temperature);
        }
        if ($mode === 'json') {
            return $this->runJson($case, $system, $model, $temperature, $options);
        }
        if ($mode === 'rag') {
            return $this->runRag($case, $system, $model, $options);
        }
        if ($mode === 'agent') {
            return $this->runAgent($case, $system, $model, $temperature, $options);
        }

        return $this->runCustom($case, $model, $options);
    }

    private function runText(EvalCase $case, ?string $system, ?string $model, ?float $temperature): EvalOutput
    {
        $result = $this->ai->askWithTrace($case->input, $system, $model, $temperature);
        $response = $result['response'];

        return new EvalOutput($case->input, 'text', [
            'answer' => $response->content,
            'provider' => $response->provider,
            'model' => $response->model,
            'usage' => $response->usage,
            'trace' => $result['trace'],
            'stopReason' => $response->finishReason,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runJson(EvalCase $case, ?string $system, ?string $model, ?float $temperature, array $options): EvalOutput
    {
        if (! isset($options['schema']) || ! is_array($options['schema']) || $options['schema'] === []) {
            throw new RelayException(sprintf(
                'EvalCase "%s" uses mode "json" and requires a non-empty "schema" option.',
                $case->id
            ));
        }

        $trace = new CallTrace();
        $request = $this->ai->request($case->input, $system, $model, $temperature);
        $data = $this->ai->relay()->chatJson(
            $this->ai->chainNames(),
            $request,
            $options['schema'],
            $trace,
            $options['json_repair'] ?? null
        );

        $encoded = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $traceData = $trace->toArray();

        return new EvalOutput($case->input, 'json', [
            'answer' => $encoded === false ? '' : $encoded,
            'data' => $data,
            'provider' => isset($traceData['provider_used']) && is_string($traceData['provider_used']) ? $traceData['provider_used'] : null,
            'model' => isset($traceData['model']) && is_string($traceData['model'])
                ? $traceData['model']
                : ($model ?? $this->ai->model()),
            'usage' => isset($traceData['usage']) && is_array($traceData['usage']) ? $traceData['usage'] : null,
            'trace' => $trace,
            'stopReason' => isset($traceData['finish_reason']) && is_string($traceData['finish_reason']) ? $traceData['finish_reason'] : null,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runRag(EvalCase $case, ?string $system, ?string $model, array $options): EvalOutput
    {
        $trace = new CallTrace();
        $retrievalOptions = isset($options['retrieval_options']) && is_array($options['retrieval_options'])
            ? $options['retrieval_options']
            : [];
        $contextOptions = isset($options['context_options']) && is_array($options['context_options'])
            ? $options['context_options']
            : [];

        $result = $this->ai->answerWithContext(
            $case->input,
            $system,
            $model,
            $retrievalOptions,
            $contextOptions,
            $trace
        );
        $traceData = $trace->toArray();

        return new EvalOutput($case->input, 'rag', [
            'answer' => $result['answer'],
            'sources' => $result['sources'],
            'provider' => isset($traceData['provider_used']) && is_string($traceData['provider_used']) ? $traceData['provider_used'] : null,
            'model' => isset($traceData['model']) && is_string($traceData['model'])
                ? $traceData['model']
                : ($model ?? $this->ai->model()),
            'usage' => isset($traceData['usage']) && is_array($traceData['usage']) ? $traceData['usage'] : null,
            'trace' => $trace,
            'stopReason' => isset($traceData['finish_reason']) && is_string($traceData['finish_reason']) ? $traceData['finish_reason'] : null,
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runAgent(EvalCase $case, ?string $system, ?string $model, ?float $temperature, array $options): EvalOutput
    {
        $agentOptions = isset($options['agent']) && is_array($options['agent']) ? $options['agent'] : [];
        if ($system !== null && ! array_key_exists('system', $agentOptions)) {
            $agentOptions['system'] = $system;
        }
        if ($temperature !== null && ! array_key_exists('temperature', $agentOptions)) {
            $agentOptions['temperature'] = $temperature;
        }

        $runner = $this->ai->agent($agentOptions);
        if (isset($options['tools']) && $options['tools'] !== null) {
            if (! is_callable($options['tools'])) {
                throw new RelayException(sprintf(
                    'EvalCase "%s": the "tools" option must be callable(AgentRunner $runner): void.',
                    $case->id
                ));
            }
            ($options['tools'])($runner);
        }
        $result = $runner->run($case->input);

        $usage = null;
        if (isset($result->usage['total_tokens']) && (int) $result->usage['total_tokens'] > 0) {
            $usage = new Usage(
                (int) ($result->usage['prompt_tokens'] ?? 0),
                (int) ($result->usage['completion_tokens'] ?? 0),
                (int) $result->usage['total_tokens']
            );
        }

        return new EvalOutput($case->input, 'agent', [
            'answer' => $result->answer,
            'toolCalls' => $result->toolCalls,
            'toolResults' => $result->toolResults,
            'stopReason' => $result->stopReason,
            'usage' => $usage,
            'model' => $model ?? $this->ai->model(),
        ]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runCustom(EvalCase $case, ?string $model, array $options): EvalOutput
    {
        $runner = $options['runner'] ?? null;
        if (! is_callable($runner)) {
            throw new RelayException(sprintf(
                'EvalCase "%s" uses mode "custom" and requires a callable "runner" option.',
                $case->id
            ));
        }

        $value = $runner($case->input, $case);
        if (is_string($value)) {
            return new EvalOutput($case->input, 'custom', [
                'answer' => $value,
                'model' => $model ?? $this->ai->model(),
            ]);
        }
        if (! is_array($value)) {
            throw new RelayException(sprintf(
                'EvalCase "%s" custom runner must return a string or an array of output fields.',
                $case->id
            ));
        }

        if (! isset($value['model']) && $model !== null) {
            $value['model'] = $model;
        }

        return new EvalOutput($case->input, 'custom', $value);
    }

    /**
     * Flatten an exception and its previous chain into the string stored on
     * the case result. Relay wraps provider failures (e.g. chatJson turns a
     * 400 "invalid schema" into "All providers failed to produce
     * schema-valid JSON"), so without the chain the root cause is invisible
     * in the report. Duplicate and empty messages are skipped; each cause is
     * capped at 400 chars and the chain at four levels.
     */
    private static function describeError(\Throwable $e): string
    {
        $messages = [];
        $seen = [];
        $current = $e;
        $depth = 0;

        while ($current !== null && $depth < 5) {
            $message = trim($current->getMessage());
            if ($message !== '' && ! isset($seen[$message])) {
                if (strlen($message) > 400) {
                    $message = substr($message, 0, 397).'...';
                }
                $messages[] = $message;
                $seen[$message] = true;
            }
            $current = $current->getPrevious();
            $depth++;
        }

        if ($messages === []) {
            return get_class($e);
        }

        $head = array_shift($messages);

        return $messages === [] ? $head : $head.' (caused by: '.implode('; ', $messages).')';
    }
}
