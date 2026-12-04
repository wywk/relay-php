<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Contracts\ToolExecutor;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Exceptions\AgentLoopException;
use Relay\Exceptions\RelayException;
use Relay\Relay;

/**
 * Runs the tool-use loop that the low-level gateway deliberately leaves to
 * application code: model asks for tools -> framework executes them -> results
 * are appended to the conversation -> model is called again -> repeat until
 * the model produces a final answer or a guard rail stops the run.
 *
 *        user prompt
 *            |
 *            v
 *    +---> model.chat  ---- no tool calls ----> final answer
 *    |          |
 *    |     tool calls
 *    |          v
 *    +--- execute + append results
 *
 * All reliability features of Relay (retry, fallback, circuit breaker,
 * middleware, hooks) apply to every turn because each turn is a normal
 * Relay::chat() call.
 *
 * Guard rails:
 *  - max_turns: hard cap on model calls (default 10).
 *  - loop detection: identical tool calls (same name + canonical arguments)
 *    repeated max_repeats times (default 3) stop the run.
 *  - throw_on_stop: instead of returning a partial AgentResult, throw
 *    AgentLoopException carrying that result (default false).
 */
final class AgentRunner
{
    private Relay $relay;

    /** @var list<string> */
    private array $chain;

    private ?string $model;

    private ToolExecutor $executor;

    /** @var array<string, mixed> */
    private array $options;

    /**
     * @param list<string>          $chain
     * @param array<string, mixed>  $options  max_turns, max_repeats, throw_on_stop,
     *                                        system, temperature, on_turn
     */
    public function __construct(
        Relay $relay,
        array $chain,
        ?string $model,
        ?ToolExecutor $executor = null,
        array $options = []
    ) {
        if ($chain === []) {
            throw new RelayException('AgentRunner requires a non-empty provider chain.');
        }
        if ($model === null || trim($model) === '') {
            throw new RelayException('AgentRunner requires a model name.');
        }

        $this->relay = $relay;
        $this->chain = array_values($chain);
        $this->model = $model;
        $this->executor = $executor ?? new ToolRegistry();
        $this->options = $options;
    }

    /**
     * Register a tool in one step (only when using the default ToolRegistry).
     */
    public function register(Tool $tool, callable $handler): self
    {
        if (! $this->executor instanceof ToolRegistry) {
            throw new RelayException('register() is only available with the default ToolRegistry; pass a ToolExecutor to the constructor instead.');
        }
        $this->executor->register($tool, $handler);

        return $this;
    }

    public function executor(): ToolExecutor
    {
        return $this->executor;
    }

    /**
     * Run a conversation to completion.
     *
     * @param list<Message> $history optional prior messages (e.g. system prompt
     *                              or earlier turns). The user prompt is appended.
     */
    public function run(string $prompt, array $history = []): AgentResult
    {
        $messages = array_values($history);
        if (isset($this->options['system']) && is_string($this->options['system']) && $this->options['system'] !== '') {
            array_unshift($messages, Message::system($this->options['system']));
        }
        $messages[] = Message::user($prompt);

        $maxTurns = $this->optionInt('max_turns', 10, 1);
        $maxRepeats = $this->optionInt('max_repeats', 3, 1);
        $throwOnStop = (bool) ($this->options['throw_on_stop'] ?? false);
        $temperature = isset($this->options['temperature']) && is_numeric($this->options['temperature'])
            ? (float) $this->options['temperature']
            : null;

        $tools = $this->executor instanceof ToolRegistry ? $this->executor->definitions() : null;
        $calls = [];
        $results = [];
        $callCounts = [];
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        $stopReason = 'max_turns';
        $actualTurns = $maxTurns;

        for ($turn = 1; $turn <= $maxTurns; $turn++) {
            $actualTurns = $turn;
            $request = new ChatRequest(
                $this->model,
                $messages,
                $temperature,
                null,
                null,
                null,
                $tools,
                $tools !== null && $tools !== [] ? 'auto' : null
            );
            $response = $this->relay->chat($this->chain, $request);

            if ($response->usage !== null) {
                $usage['prompt_tokens'] += $response->usage->promptTokens;
                $usage['completion_tokens'] += $response->usage->completionTokens;
                $usage['total_tokens'] += $response->usage->totalTokens;
            }

            if (isset($this->options['on_turn']) && is_callable($this->options['on_turn'])) {
                ($this->options['on_turn'])($turn, $response);
            }

            if ($response->toolCalls === []) {
                $stopReason = 'answer';
                $messages[] = Message::assistant($response->content);
                $result = new AgentResult(
                    $response->content,
                    $messages,
                    $turn,
                    $calls,
                    $results,
                    $stopReason,
                    $usage
                );

                return $result;
            }

            // Append the assistant's own tool-call intent so the model sees it.
            $messages[] = Message::assistantWithToolCalls($response->toolCalls, $response->content);

            $repeated = false;
            foreach ($response->toolCalls as $call) {
                $signature = self::signature($call);
                $count = ($callCounts[$signature] ?? 0) + 1;
                $callCounts[$signature] = $count;
                if ($count >= $maxRepeats) {
                    $repeated = true;
                }

                $calls[] = $call;
                $output = $this->executor->execute($call->name, $call->argumentsArray());
                $results[] = $output;
                $messages[] = Message::toolResult($call->id, $output);
            }

            if ($repeated) {
                $stopReason = 'loop';
                break;
            }
        }

        $result = new AgentResult('', $messages, $actualTurns, $calls, $results, $stopReason, $usage);

        if ($throwOnStop) {
            throw new AgentLoopException(
                sprintf('Agent stopped: %s after %d turn(s).', $stopReason, $actualTurns),
                $result,
                $stopReason
            );
        }

        return $result;
    }

    /**
     * Canonical fingerprint of a tool call: name + recursively sorted arguments.
     * Different key order in JSON does not create a false "new" call.
     */
    private static function signature(ToolCall $call): string
    {
        $args = $call->argumentsArray();
        self::sortRecursive($args);
        $encoded = json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return sha1($call->name.'|'.($encoded === false ? $call->arguments : $encoded));
    }

    /**
     * @param array<mixed> $value
     */
    private static function sortRecursive(array &$value): void
    {
        foreach ($value as &$item) {
            if (is_array($item)) {
                self::sortRecursive($item);
            }
        }
        unset($item);
        ksort($value);
    }

    private function optionInt(string $key, int $default, int $min): int
    {
        if (! isset($this->options[$key]) || ! is_numeric($this->options[$key])) {
            return $default;
        }

        return max($min, (int) $this->options[$key]);
    }
}
