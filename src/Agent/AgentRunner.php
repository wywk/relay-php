<?php

declare(strict_types=1);

namespace Relay\Agent;

use Relay\Async\Promise;
use Relay\Contracts\AsyncToolExecutor;
use Relay\Contracts\ToolExecutor;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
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
     *                                        system, temperature, on_turn,
     *                                        parallel_tools (default true),
     *                                        max_tool_concurrency (default 0 = unlimited),
     *                                        max_result_chars (default 0 = no trimming),
     *                                        result_compressor (fn(string $name, string $output): string),
     *                                        on_approval (fn(Tool $tool, array $args): bool|string|null),
     *                                        on_approval_error (fn(string $name, \Throwable $e): void),
     *                                        session (?Session: load history before the run and
     *                                        save the full trace after it; mutually exclusive
     *                                        with run()'s $history argument)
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
     * When the runner was built with `'session' => $session`, the prior
     * history is loaded from that session and the resulting trace is saved
     * back to it; pass no $history in that mode. Without a session the runner
     * is stateless, exactly as before.
     *
     * @param list<Message> $history optional prior messages (e.g. system prompt
     *                              or earlier turns). The user prompt is appended.
     */
    public function run(string $prompt, array $history = []): AgentResult
    {
        return $this->runLoop($prompt, $history, false, null);
    }

    /**
     * Streaming variant of {@see run()}.
     *
     * Each turn goes through {@see Relay::streamResponse()}, so the model's
     * text reaches $onDelta while it is being generated instead of only after
     * the whole loop finishes. Tool execution still happens between turns —
     * arguments must be complete before a tool can run — and the returned
     * AgentResult is the same one run() would produce.
     *
     * $onDelta is called as `fn(StreamDelta $delta, int $turn): void`; pass
     * null to stream without observing the chunks.
     *
     * @param list<Message>  $history  optional prior messages, as in run()
     * @param callable|null  $onDelta  fn(StreamDelta $delta, int $turn): void
     */
    public function runStreamed(string $prompt, array $history = [], ?callable $onDelta = null): AgentResult
    {
        return $this->runLoop($prompt, $history, true, $onDelta);
    }

    /**
     * Shared loop behind run() and runStreamed().
     *
     * @param list<Message>  $history
     * @param callable|null  $onDelta  fn(StreamDelta $delta, int $turn): void
     */
    private function runLoop(string $prompt, array $history, bool $stream, ?callable $onDelta): AgentResult
    {
        $session = $this->options['session'] ?? null;
        if ($session !== null && ! $session instanceof Session) {
            throw new RelayException('AgentRunner option "session" must be a Relay\\Agent\\Session instance.');
        }
        if ($session !== null && $history !== []) {
            throw new RelayException('AgentRunner: pass either $history or a session, not both.');
        }

        $messages = $session !== null ? $session->messages() : array_values($history);
        $hasSystem = $messages !== [] && $messages[0]->role === 'system';
        if (! $hasSystem && isset($this->options['system']) && is_string($this->options['system']) && $this->options['system'] !== '') {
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
            $response = $stream
                ? $this->streamTurn($request, $turn, $onDelta)
                : $this->relay->chat($this->chain, $request);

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
                $this->persistSession($session, $result);

                return $result;
            }

            // Append the assistant's own tool-call intent so the model sees it.
            $messages[] = Message::assistantWithToolCalls($response->toolCalls, $response->content);

            // Count signatures before dispatch so guard semantics are identical
            // in serial and parallel modes.
            $repeated = false;
            foreach ($response->toolCalls as $call) {
                $signature = self::signature($call);
                $count = ($callCounts[$signature] ?? 0) + 1;
                $callCounts[$signature] = $count;
                if ($count >= $maxRepeats) {
                    $repeated = true;
                }
            }

            $outputs = $this->dispatchToolCalls($response->toolCalls);

            // Feed results back in the ORIGINAL call order, regardless of the
            // order in which parallel handlers completed, so tool_result ids
            // and the AgentResult trace stay aligned.
            foreach ($response->toolCalls as $i => $call) {
                $calls[] = $call;
                $output = $this->compress($call->name, $outputs[$i]);
                $results[] = $output;
                $messages[] = Message::toolResult($call->id, $output);
            }

            if ($repeated) {
                $stopReason = 'loop';
                break;
            }
        }

        $result = new AgentResult('', $messages, $actualTurns, $calls, $results, $stopReason, $usage);
        $this->persistSession($session, $result);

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
     * Save the completed trace when a session is attached. Called on every
     * normal exit of runLoop() — final answer and guard-rail stops alike —
     * and never when a provider exception aborts the loop, so a failed request
     * leaves the previously saved history untouched.
     */
    private function persistSession(?Session $session, AgentResult $result): void
    {
        if ($session !== null) {
            $session->save($result->messages);
        }
    }

    /**
     * One streamed turn: forward chunks to the observer, return the folded
     * ChatResponse (content + assembled tool calls + usage).
     *
     * @param callable|null $onDelta fn(StreamDelta $delta, int $turn): void
     */
    private function streamTurn(ChatRequest $request, int $turn, ?callable $onDelta): ChatResponse
    {
        $generator = $this->relay->streamResponse($this->chain, $request);

        foreach ($generator as $delta) {
            if ($onDelta !== null) {
                $onDelta($delta, $turn);
            }
        }

        return $generator->getReturn();
    }

    /**
     * Execute a turn's tool calls, honouring the optional approval hook.
     *
     * Calls rejected by `on_approval` are never dispatched; their output is a
     * JSON rejection payload so the model can react (ask the user, pick another
     * tool, or explain). Approved calls run serial or parallel exactly as
     * before. Outputs stay aligned with the input order either way.
     *
     * @param  list<ToolCall>  $toolCalls
     * @return list<string> outputs aligned with the input calls
     */
    private function dispatchToolCalls(array $toolCalls): array
    {
        $approval = $this->options['on_approval'] ?? null;
        $hasApproval = is_callable($approval);

        /** @var array<int, string> $outputs */
        $outputs = [];
        /** @var array<int, ToolCall> $approved index => call */
        $approved = [];

        foreach ($toolCalls as $i => $call) {
            if ($hasApproval && ! $this->isApproved($approval, $call)) {
                $outputs[$i] = ToolRegistry::error(sprintf(
                    'Tool "%s" was rejected by the approval policy.',
                    $call->name
                ));
                continue;
            }
            $approved[$i] = $call;
        }

        if ($approved !== []) {
            $calls = array_values($approved);
            $parallel = $this->executor instanceof AsyncToolExecutor
                && ($this->options['parallel_tools'] ?? true);
            $results = $parallel
                ? $this->executeParallel($calls)
                : $this->executeSerial($calls);

            $index = 0;
            foreach (array_keys($approved) as $originalIndex) {
                $outputs[$originalIndex] = $results[$index++];
            }
        }

        ksort($outputs);

        return array_values($outputs);
    }

    /**
     * Ask the approval hook whether a call may run. A hook may return:
     *  - bool (true = allow, false = reject);
     *  - a non-empty string = reject with that reason;
     *  - null/anything else = allow (no opinion).
     *
     * @param  callable  $approval  fn(Tool, array $arguments): bool|string|null
     */
    private function isApproved(callable $approval, ToolCall $call): bool
    {
        $arguments = $call->argumentsArray();
        $tool = $this->toolDefinition($call->name);

        try {
            $decision = $approval($tool, $arguments);
        } catch (\Throwable $e) {
            // A broken approval hook must not silently approve; reject safely.
            $this->logApprovalError($call->name, $e);

            return false;
        }

        if (is_string($decision)) {
            return $decision === '';
        }

        return $decision !== false;
    }

    private function toolDefinition(string $name): Tool
    {
        if ($this->executor instanceof ToolRegistry) {
            foreach ($this->executor->definitions() as $tool) {
                if ($tool->name === $name) {
                    return $tool;
                }
            }
        }

        // Unknown tool: give the hook a minimal definition so it can still decide.
        return new Tool($name, '', ['type' => 'object']);
    }

    private function logApprovalError(string $toolName, \Throwable $e): void
    {
        // No logger is injected into AgentRunner; errors surface via the tool
        // output the caller can inspect. Keep this hook to a no-op by default.
        if (isset($this->options['on_approval_error']) && is_callable($this->options['on_approval_error'])) {
            ($this->options['on_approval_error'])($toolName, $e);
        }
    }

    /**
     * Trim a tool result to the configured budget before it enters the context.
     * Applies a user-supplied compressor when given, else the char budget.
     */
    private function compress(string $toolName, string $output): string
    {
        $compressor = $this->options['result_compressor'] ?? null;
        if (is_callable($compressor)) {
            try {
                return (string) $compressor($toolName, $output);
            } catch (\Throwable $e) {
                return $output;
            }
        }

        $maxChars = $this->optionInt('max_result_chars', 0, 0);
        if ($maxChars > 0) {
            return ResultCompressor::compress($output, $maxChars);
        }

        return $output;
    }

    /**
     * @param  list<ToolCall>  $toolCalls
     * @return list<string> outputs aligned with the input calls
     */
    private function executeSerial(array $toolCalls): array
    {
        $outputs = [];
        foreach ($toolCalls as $call) {
            $outputs[] = $this->executor->execute($call->name, $call->argumentsArray());
        }

        return $outputs;
    }

    /**
     * Dispatch a turn's tool calls concurrently, optionally in bounded chunks.
     *
     * Utils::settle() never throws on a rejected promise: each rejection is
     * converted to an error string, so one failing tool cannot abort the batch
     * or the agent loop. Results are returned at the original call indexes.
     *
     * @param  list<ToolCall>  $toolCalls
     * @return list<string> outputs aligned with the input calls
     */
    private function executeParallel(array $toolCalls): array
    {
        /** @var AsyncToolExecutor $executor */
        $executor = $this->executor;
        $limit = $this->optionInt('max_tool_concurrency', 0, 0);
        $chunks = $limit > 0 ? array_chunk($toolCalls, $limit) : [$toolCalls];

        $outputs = [];
        foreach ($chunks as $chunk) {
            $promises = [];
            foreach ($chunk as $call) {
                try {
                    // Executors written against v1 may return a Guzzle promise;
                    // adapt() normalises those and wraps plain return values.
                    $promises[] = Promise::adapt($executor->executeAsync($call->name, $call->argumentsArray()));
                } catch (\Throwable $e) {
                    // A synchronous throw from executeAsync is treated like a
                    // rejected call: keep the batch alive with an error result.
                    $promises[] = Promise::value(ToolRegistry::error(sprintf(
                        'Tool "%s" failed: %s',
                        $call->name,
                        $e->getMessage()
                    )));
                }
            }

            foreach (Promise::allSettled($promises)->wait() as $state) {
                if ($state['state'] === 'fulfilled') {
                    $outputs[] = (string) $state['value'];
                } else {
                    $reason = $state['reason'];
                    $message = $reason instanceof \Throwable ? $reason->getMessage() : 'unknown error';
                    $outputs[] = ToolRegistry::error($message);
                }
            }
        }

        return $outputs;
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
