<?php

declare(strict_types=1);

namespace Relay;

use Relay\Async\Promise;
use Relay\Async\PromiseInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\Contracts\ResponseCacheInterface;
use Relay\Context\MessageWindow;
use Relay\Contracts\AsyncProvider;
use Relay\Contracts\CacheStore;
use Relay\Contracts\Guard;
use Relay\Contracts\Middleware;
use Relay\Contracts\Provider;
use Relay\Contracts\RetryStrategy;
use Relay\DTO\BatchResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Usage;
use Relay\Exceptions\ContextLengthException;
use Relay\Exceptions\GuardException;
use Relay\Exceptions\ProviderException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Exceptions\SchemaViolationException;
use Relay\Observability\CallTrace;
use Relay\Repair\JsonRepairer;
use Relay\Retry\LinearRetryStrategy;
use Relay\Streaming\ToolCallAssembler;
use Relay\StructuredOutput;

/**
 * Framework-agnostic LLM gateway with retries, fallback chains,
 * optional circuit breaking and structured logs.
 */
final class Relay
{
    /** @var array<string, Provider> */
    private array $providers = [];

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /** @var int */
    private int $maxRetries;

    /** @var RetryStrategy */
    private RetryStrategy $retryStrategy;

    /** @var int consecutive failures before a provider is skipped; 0 disables */
    private int $failureThreshold;

    /** @var int cooldown (ms) before a tripped breaker allows one probe request */
    private int $resetTimeoutMs;

    /** @var array<string, CircuitBreaker> */
    private array $breakers = [];

    /** @var CacheStore|null durable store for breaker state (cross-request) */
    private ?CacheStore $breakerStore;

    /** @var int upper bound on server-supplied Retry-After, in ms; 0 = unlimited */
    private int $maxRetryAfterMs;

    /** @var array<string, mixed>|null normalized JSON repair options; null = disabled */
    private ?array $jsonRepair;

    /** @var list<callable> notified before each retry: fn(string $provider, int $attempt, \Throwable $error, int $delayMs) */
    private array $retryHooks = [];

    /** @var list<callable> notified when falling through: fn(string $from, ?string $to, \Throwable $error) */
    private array $fallbackHooks = [];

    /** @var list<callable> notified when a CallTrace reaches a terminal state: fn(CallTrace $trace) */
    private array $traceHooks = [];

    /** @var list<Guard> rate-limit / budget guards, run around every attempt */
    private array $guards = [];

    /** @var Pipeline|null lazily built request middleware pipeline */
    private ?Pipeline $pipeline = null;

    /** @var array{max_attempts: int, trimmer: callable|null}|null auto-trim policy; null = disabled */
    private ?array $autoTrim = null;

    /** @var ResponseCacheInterface|null exact or semantic response cache for chat() responses */
    private ?ResponseCacheInterface $responseCache = null;

    public function __construct(
        int $maxRetries = 2,
        int $retryDelayMs = 300,
        ?LoggerInterface $logger = null,
        int $failureThreshold = 0,
        int $resetTimeoutMs = 30000,
        ?RetryStrategy $retryStrategy = null,
        ?CacheStore $breakerStore = null,
        int $maxRetryAfterMs = 0,
        $jsonRepair = null
    ) {
        $this->maxRetries = $maxRetries;
        $this->logger = $logger ?? new NullLogger();
        $this->failureThreshold = $failureThreshold;
        $this->resetTimeoutMs = $resetTimeoutMs;
        $this->breakerStore = $breakerStore;
        $this->maxRetryAfterMs = max(0, $maxRetryAfterMs);
        $this->jsonRepair = JsonRepairer::normalize($jsonRepair);
        // Default preserves the historical fixed-delay behaviour exactly.
        $this->retryStrategy = $retryStrategy ?? new LinearRetryStrategy($retryDelayMs);
    }

    public function addProvider(Provider $provider): self
    {
        $this->providers[$provider->name()] = $provider;

        return $this;
    }

    /**
     * Register a retry listener, invoked before each retry attempt.
     *
     * Signature: fn(string $provider, int $attempt, \Throwable $error, int $delayMs): void
     * Multiple listeners are allowed; exceptions thrown by listeners are
     * swallowed and logged, they never break the request flow.
     */
    public function onRetry(callable $hook): self
    {
        $this->retryHooks[] = $hook;

        return $this;
    }

    /**
     * Register a fallback listener, invoked when the chain falls through from
     * one provider to the next. $to is null when the chain is exhausted.
     *
     * Signature: fn(string $from, ?string $to, \Throwable $error): void
     * Multiple listeners are allowed; exceptions thrown by listeners are
     * swallowed and logged, they never break the request flow.
     */
    public function onFallback(callable $hook): self
    {
        $this->fallbackHooks[] = $hook;

        return $this;
    }

    /**
     * Register a listener invoked once a per-call CallTrace reaches a terminal
     * state (ok or failed), for chat / stream / chatJson calls that were given
     * a trace. Signature: fn(CallTrace $trace): void
     *
     * Sinks (TraceSink instances, e.g. JsonlTraceSink / UsageMeter) can be
     * passed directly — they are callables via their write() method when
     * wrapped, or you can pass fn($t) => $sink->write($t). Listener exceptions
     * are swallowed and logged, so observability never breaks a request.
     * batch() / async paths are intentionally not covered.
     */
    public function onTrace($hook): self
    {
        // Accept a plain callable or a TraceSink (write() method). Normalize
        // sinks to a closure here so the rest of the class deals only in
        // callables (PHP 7.4 has no union types).
        if ($hook instanceof \Relay\Contracts\TraceSink) {
            $sink = $hook;
            $hook = static function (CallTrace $trace) use ($sink): void {
                $sink->write($trace);
            };
        }
        if (! is_callable($hook)) {
            throw new RelayException('onTrace() expects a callable or a Relay\\Contracts\\TraceSink.');
        }
        $this->traceHooks[] = $hook;

        return $this;
    }

    /**
     * Register a request-level middleware. Middlewares run in registration
     * order on every call (chat / stream / chatJson / batch), outermost first.
     * Use them for redaction, header injection or message rewriting — never
     * for tool execution or business logic.
     */
    public function addMiddleware(Middleware $middleware): self
    {
        if ($this->pipeline === null) {
            $this->pipeline = new Pipeline();
        }
        $this->pipeline->add($middleware);

        return $this;
    }

    /**
     * Apply the middleware pipeline to a request, if any middlewares exist.
     */
    private function applyMiddlewares(ChatRequest $request): ChatRequest
    {
        if ($this->pipeline === null) {
            return $request;
        }

        return $this->pipeline->transform($request);
    }

    /**
     * Enable automatic history trimming when a provider rejects a request as
     * too long ({@see ContextLengthException}).
     *
     * On overflow Relay drops older history (keeping every system message and
     * tool call/result pairs) and retries the same provider without consuming
     * the retry budget. The same oversized request is never retried blindly
     * and the overflow does not count toward the circuit breaker. When
     * trimming cannot shrink the request further, Relay moves on to the next
     * provider in the chain.
     *
     * $config: true (defaults), false (disable) or an array:
     *  - 'max_attempts' => int (default 2): trim-and-retry rounds per call
     *  - 'trimmer' => callable(list<Message> $messages, int $round): list<Message>
     *    custom shrinker; the default keeps system + roughly half of the
     *    non-system history via MessageWindow::keepLast()
     *
     * Applies to chat(), stream() (before the first chunk) and chatJson();
     * the async batch() path is not covered.
     *
     * @param bool|array<string, mixed> $config
     */
    public function autoTrim($config = true): self
    {
        $this->autoTrim = self::normalizeAutoTrim($config);

        return $this;
    }

    /**
     * Serve eligible {@see chat()} calls from a response cache instead of
     * calling a provider: an exact-match {@see ResponseCache} or a
     * {@see \Relay\Cache\SemanticResponseCache} wrapper (exact hit first,
     * then embedding similarity). A cache hit skips guards and upstream calls
     * entirely (zero spend) and records a `cache_hit` trace event (with
     * source=exact|semantic and similarity when available).
     *
     * Cache store failures are fail-open: they are logged as
     * `relay.cache.error` and the request proceeds to the providers.
     */
    public function responseCache(ResponseCacheInterface $cache): self
    {
        $this->responseCache = $cache;

        return $this;
    }

    /**
     * @param mixed $config
     * @return array{max_attempts: int, trimmer: callable|null}|null
     */
    private static function normalizeAutoTrim($config): ?array
    {
        if ($config === null || $config === false) {
            return null;
        }
        if ($config === true) {
            $config = [];
        }
        if (! is_array($config)) {
            throw new RelayException('autoTrim() expects a boolean or an options array.');
        }

        $attempts = array_key_exists('max_attempts', $config) ? (int) $config['max_attempts'] : 2;
        if ($attempts < 1) {
            throw new RelayException('autoTrim() max_attempts must be at least 1.');
        }

        $trimmer = null;
        if (isset($config['trimmer'])) {
            if (! is_callable($config['trimmer'])) {
                throw new RelayException('autoTrim() trimmer must be callable.');
            }
            $trimmer = $config['trimmer'];
        }

        return ['max_attempts' => $attempts, 'trimmer' => $trimmer];
    }

    /**
     * Build a trimmed copy of the request after a ContextLengthException.
     * Returns null when auto-trim is disabled, the round budget is used up, or
     * no safe reduction is possible (e.g. only the current prompt is left).
     */
    private function trimAfterOverflow(ChatRequest $request, int $round): ?ChatRequest
    {
        if ($this->autoTrim === null || $round >= $this->autoTrim['max_attempts']) {
            return null;
        }

        $messages = $request->messages;

        if ($this->autoTrim['trimmer'] !== null) {
            $trimmer = $this->autoTrim['trimmer'];
            $trimmed = $trimmer($messages, $round + 1);
            if (! is_array($trimmed)) {
                throw new RelayException('autoTrim trimmer must return a list of Relay\\DTO\\Message instances.');
            }
            $trimmed = array_values($trimmed);
            foreach ($trimmed as $message) {
                if (! $message instanceof Message) {
                    throw new RelayException('autoTrim trimmer must return a list of Relay\\DTO\\Message instances.');
                }
            }
        } else {
            $nonSystem = 0;
            foreach ($messages as $message) {
                if ($message->role !== 'system') {
                    $nonSystem++;
                }
            }
            // Only the current turn (plus system prompts) is left: dropping it
            // would change what the user asked, so give up instead.
            if ($nonSystem <= 1) {
                return null;
            }
            // Keep every system message and roughly half of the remaining
            // history; MessageWindow keeps tool call/result groups intact.
            $trimmed = MessageWindow::keepLast($messages, max(1, (int) floor($nonSystem / 2)));
            if (count($trimmed) >= count($messages)) {
                $trimmed = MessageWindow::keepLast($messages, 1);
            }
            $trimmed = array_values($trimmed);
        }

        if (self::sameMessages($messages, $trimmed)) {
            return null;
        }

        return $request->withMessages($trimmed);
    }

    /**
     * @param list<Message> $a
     * @param list<Message> $b
     */
    private static function sameMessages(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach (array_values($a) as $index => $message) {
            if (! isset($b[$index]) || $message->toStorageArray() !== $b[$index]->toStorageArray()) {
                return false;
            }
        }

        return true;
    }

    /**
     * Metadata of the cache hit that just resolved (exact vs semantic and
     * similarity when available), forwarded to trace events and logs.
     *
     * @return array<string, mixed>
     */
    private function cacheHitMeta(): array
    {
        if ($this->responseCache === null) {
            return [];
        }
        $info = $this->responseCache->lastHitInfo();
        $meta = [];
        if (isset($info['source']) && is_string($info['source']) && $info['source'] !== '') {
            $meta['source'] = $info['source'];
        }
        if (isset($info['similarity']) && is_numeric($info['similarity'])) {
            $meta['similarity'] = (float) $info['similarity'];
        }

        return $meta;
    }

    /**
     * @param list<string> $chain
     */
    private function readCachedResponse(array $chain, ChatRequest $request): ?ChatResponse
    {
        if ($this->responseCache === null) {
            return null;
        }
        try {
            return $this->responseCache->get($chain, $request);
        } catch (\Throwable $e) {
            $this->logger->warning('relay.cache.error', [
                'op' => 'get',
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param list<string> $chain
     */
    private function writeCachedResponse(array $chain, ChatRequest $request, ChatResponse $response): void
    {
        if ($this->responseCache === null || ! $this->responseCache->isCacheable($request)) {
            return;
        }
        try {
            $this->responseCache->put($chain, $request, $response);
        } catch (\Throwable $e) {
            $this->logger->warning('relay.cache.error', [
                'op' => 'put',
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param list<string> $chain
     * @return array{data: array<string, mixed>, response: ChatResponse}|null
     */
    private function readCachedJson(array $chain, ChatRequest $request): ?array
    {
        if ($this->responseCache === null) {
            return null;
        }
        try {
            return $this->responseCache->getJson($chain, $request);
        } catch (\Throwable $e) {
            $this->logger->warning('relay.cache.error', [
                'op' => 'get_json',
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * @param list<string> $chain
     * @param array<string, mixed> $data
     */
    private function writeCachedJson(array $chain, ChatRequest $request, array $data, ChatResponse $response): void
    {
        if ($this->responseCache === null || ! $this->responseCache->isCacheable($request)) {
            return;
        }
        try {
            $this->responseCache->putJson($chain, $request, $data, $response);
        } catch (\Throwable $e) {
            $this->logger->warning('relay.cache.error', [
                'op' => 'put_json',
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Synthesize the delta sequence for a cached ChatResponse so stream()
     * consumers (AI::askStream, streamResponse, AgentRunner::runStreamed) see
     * the same incremental shape they would get from a live provider.
     *
     * @return \Generator<int, StreamDelta>
     */
    private function replayCachedDeltas(ChatResponse $cached): \Generator
    {
        $provider = $cached->provider;
        $size = $this->responseCache !== null ? $this->responseCache->streamReplayChunkSize() : 200;

        if ($cached->reasoning !== null && $cached->reasoning !== '') {
            foreach (self::splitCachedText($cached->reasoning, $size) as $chunk) {
                yield new StreamDelta(null, null, null, null, $provider, null, $chunk);
            }
        }

        if ($cached->content !== '') {
            $first = true;
            foreach (self::splitCachedText($cached->content, $size) as $chunk) {
                yield new StreamDelta($chunk, $first ? 'assistant' : null, null, null, $provider);
                $first = false;
            }
        }

        if ($cached->toolCalls !== []) {
            $deltas = [];
            foreach ($cached->toolCalls as $index => $call) {
                $deltas[] = [
                    'index' => $index,
                    'id' => $call->id,
                    'type' => 'function',
                    'function' => [
                        'name' => $call->name,
                        'arguments' => $call->arguments,
                    ],
                ];
            }
            yield new StreamDelta(null, null, null, null, $provider, $deltas);
        }

        yield new StreamDelta(null, null, $cached->finishReason, $cached->usage, $provider);
    }

    /**
     * @return list<string>
     */
    private static function splitCachedText(string $text, int $size): array
    {
        $size = max(1, $size);
        $chunks = [];

        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            $length = mb_strlen($text, 'UTF-8');
            for ($offset = 0; $offset < $length; $offset += $size) {
                $chunks[] = (string) mb_substr($text, $offset, $size, 'UTF-8');
            }
        } else {
            $length = strlen($text);
            for ($offset = 0; $offset < $length; $offset += $size) {
                $chunks[] = substr($text, $offset, $size);
            }
        }

        return $chunks;
    }

    /**
     * Register a call-level guard: rate limiting, spend caps, tenant quotas.
     *
     * Guards run around every provider attempt — before the request is sent
     * and after usage is known — so they see retries and fallbacks exactly as
     * they happen. A guard may throw {@see GuardException} to veto a call;
     * whether the chain continues depends on
     * {@see GuardException::allowsFallback()}.
     *
     * Registration order is significant: the first guard to refuse wins.
     */
    public function addGuard(Guard $guard): self
    {
        $this->guards[] = $guard;

        return $this;
    }

    /**
     * Ask every guard for permission, in registration order.
     *
     * @throws GuardException when a guard refuses the attempt
     */
    private function guardBefore(string $provider, ChatRequest $request): void
    {
        foreach ($this->guards as $guard) {
            $guard->beforeCall($provider, $request);
        }
    }

    /**
     * Report actual usage to every guard. Never throws: the call already
     * succeeded and its tokens were already paid for, so a bookkeeping bug in
     * a guard must not turn a good response into an exception.
     */
    private function guardAfter(string $provider, string $model, ?Usage $usage): void
    {
        foreach ($this->guards as $guard) {
            try {
                $guard->afterCall($provider, $model, $usage);
            } catch (\Throwable $e) {
                $this->logger->warning('relay.guard.after_error', [
                    'guard' => get_class($guard),
                    'provider' => $provider,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function fireRetryHooks(string $provider, int $attempt, \Throwable $error, int $delayMs): void
    {
        foreach ($this->retryHooks as $hook) {
            try {
                $hook($provider, $attempt, $error, $delayMs);
            } catch (\Throwable $e) {
                $this->logger->warning('relay.hook.error', [
                    'hook' => 'onRetry',
                    'provider' => $provider,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function fireFallbackHooks(string $from, ?string $to, ?\Throwable $error): void
    {
        foreach ($this->fallbackHooks as $hook) {
            try {
                $hook($from, $to, $error);
            } catch (\Throwable $e) {
                $this->logger->warning('relay.hook.error', [
                    'hook' => 'onFallback',
                    'provider' => $from,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * When sinks are registered but the caller passed no trace, provision one
     * automatically so "one-line" trace_sinks config actually captures calls.
     * An explicitly passed trace is always left untouched.
     */
    private function provisionTrace(?CallTrace $trace): ?CallTrace
    {
        if ($trace === null && $this->traceHooks !== []) {
            return new CallTrace();
        }

        return $trace;
    }

    /**
     * Notify trace sinks once a trace is terminal. Called after finishOk /
     * finishError in chat / stream / chatJson. Never throws into the request.
     */
    private function fireTraceHooks(?CallTrace $trace): void
    {
        if ($trace === null || $this->traceHooks === []) {
            return;
        }
        foreach ($this->traceHooks as $hook) {
            try {
                $hook($trace);
            } catch (\Throwable $e) {
                $this->logger->warning('relay.hook.error', [
                    'hook' => 'onTrace',
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Compute the delay before the next attempt.
     *
     * A 429 response with a Retry-After hint always wins — the server knows
     * best when it can serve us again. Everything else is delegated to the
     * configured RetryStrategy (linear by default, exponential optional).
     * No delay is applied on the final attempt.
     */
    private function retryDelayFor(\Throwable $e, int $attempt): int
    {
        if ($attempt >= $this->maxRetries) {
            return 0;
        }

        if ($e instanceof RateLimitException && $e->retryAfterMs !== null) {
            $delay = max(0, $e->retryAfterMs);

            return $this->maxRetryAfterMs > 0 ? min($delay, $this->maxRetryAfterMs) : $delay;
        }

        return max(0, $this->retryStrategy->delayMs($attempt, $e));
    }

    /**
     * Try providers in order; on failure retry each with linear backoff, then fall through.
     * When circuit breaking is enabled, tripped providers are skipped entirely.
     *
     * @param  list<string>  $chain  provider names in priority order
     * @param  CallTrace|null  $trace  optional per-call collector; pass a fresh
     *                                  CallTrace to get a full timeline (skips,
     *                                  attempts, fallback, outcome) afterwards.
     */
    public function chat(array $chain, ChatRequest $request, ?CallTrace $trace = null): ChatResponse
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }

        $request = $this->applyMiddlewares($request);

        $lastError = null;
        $allSkipped = true;
        $attempted = false;
        $chainNames = array_values($chain);
        $chainCount = count($chainNames);

        $trace = $this->provisionTrace($trace);
        if ($trace !== null) {
            $trace->start('chat', $chainNames);
        }

        if ($this->responseCache !== null && $this->responseCache->isCacheable($request)) {
            $cached = $this->readCachedResponse($chainNames, $request);
            if ($cached !== null) {
                $model = $cached->model !== '' ? $cached->model : $request->model;
                $hitMeta = $this->cacheHitMeta();
                if ($trace !== null) {
                    $trace->recordCacheHit($cached->provider, $model, $hitMeta);
                    $trace->finishOk('cache', $cached->finishReason, null, $model);
                }
                $this->fireTraceHooks($trace);
                $this->logger->info('relay.cache.hit', array_merge([
                    'model' => $model,
                    'provider' => $cached->provider,
                ], $hitMeta));

                return $cached;
            }
        }

        $trimRounds = 0;

        for ($chainIdx = 0; $chainIdx < $chainCount; $chainIdx++) {
            $name = $chainNames[$chainIdx];
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
                if ($trace !== null) {
                    $trace->recordCircuitSkip($name);
                }
                $this->logger->warning('relay.circuit.skip', [
                    'provider' => $name,
                    'model' => $request->model,
                ]);
                continue;
            }
            $allSkipped = false;

            for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
                $startedAt = microtime(true);

                // Guard veto: no retry (the condition is not transient) and no
                // breaker failure (the provider was never asked).
                try {
                    $this->guardBefore($name, $request);
                } catch (GuardException $e) {
                    $lastError = $e;
                    if ($trace !== null) {
                        $trace->recordGuardBlock($name, $e);
                    }
                    $this->logger->warning('relay.guard.block', [
                        'provider' => $name,
                        'model' => $request->model,
                        'guard' => get_class($e),
                        'reason' => $e->getMessage(),
                        'fallback' => $e->allowsFallback(),
                    ]);

                    if (! $e->allowsFallback()) {
                        if ($trace !== null) {
                            $trace->finishError($e);
                        }
                        $this->fireTraceHooks($trace);
                        throw $e;
                    }

                    break;
                }

                try {
                    $attempted = true;
                    $response = $provider->chat($request);
                    if ($breaker !== null) {
                        $breaker->recordSuccess();
                    }
                    $this->guardAfter($name, $response->model !== '' ? $response->model : $request->model, $response->usage);
                    $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                    if ($trace !== null) {
                        $trace->recordAttemptOk($name, $attempt + 1, $durationMs, $response->usage, $response->model);
                        $trace->finishOk($name, $response->finishReason, $response->usage, $response->model);
                    }
                    $this->fireTraceHooks($trace);
                    $this->logger->info('relay.chat.ok', [
                        'provider' => $name,
                        'model' => $request->model,
                        'attempt' => $attempt + 1,
                        'duration_ms' => $durationMs,
                        'usage' => $response->usage !== null ? $response->usage->totalTokens : null,
                    ]);

                    $this->writeCachedResponse($chainNames, $request, $response);

                    return $response;
                } catch (\Throwable $e) {
                    if ($e instanceof ContextLengthException) {
                        $trimmedRequest = $this->trimAfterOverflow($request, $trimRounds);
                        if ($trimmedRequest !== null) {
                            $messagesBefore = count($request->messages);
                            $request = $trimmedRequest;
                            $trimRounds++;
                            $messagesAfter = count($request->messages);
                            if ($trace !== null) {
                                $trace->recordContextTrim($name, $attempt + 1, $messagesBefore, $messagesAfter, $trimRounds);
                            }
                            $this->logger->warning('relay.context.trim', [
                                'provider' => $name,
                                'attempt' => $attempt + 1,
                                'round' => $trimRounds,
                                'messages_before' => $messagesBefore,
                                'messages_after' => $messagesAfter,
                            ]);
                            // Retry the same provider without spending retry budget or backoff delay.
                            $attempt--;
                            continue;
                        }

                        // Oversized prompt is a client-side problem: never retry it
                        // blindly, never trip the breaker, just move down the chain.
                        $lastError = $e;
                        if ($trace !== null) {
                            $trace->recordAttemptFailed($name, $attempt + 1, $e, 0);
                        }
                        $this->logger->warning('relay.context.overflow', [
                            'provider' => $name,
                            'attempt' => $attempt + 1,
                            'error' => $e->getMessage(),
                            'auto_trim' => $this->autoTrim !== null,
                        ]);
                        break;
                    }

                    $lastError = $e;
                    if ($breaker !== null) {
                        if ($breaker->recordFailure()) {
                            $this->logger->error('relay.circuit.open', [
                                'provider' => $name,
                                'failures' => $this->failureThreshold,
                                'reset_timeout_ms' => $this->resetTimeoutMs,
                            ]);
                        }
                        if ($breaker->isOpen()) {
                            break;
                        }
                    }
                    $delayMs = $this->retryDelayFor($e, $attempt);
                    if ($trace !== null) {
                        $trace->recordAttemptFailed($name, $attempt + 1, $e, $delayMs);
                    }
                    $this->fireRetryHooks($name, $attempt + 1, $e, $delayMs);
                    $this->logger->warning('relay.chat.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                        'error_type' => get_class($e),
                        'retry_after_ms' => $e instanceof RateLimitException ? $e->retryAfterMs : null,
                        'request_id' => $e instanceof ProviderException ? $e->requestId : null,
                    ]);

                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                }
            }

            if ($trace !== null) {
                $trace->recordFallback(
                    $name,
                    $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                    $lastError
                );
            }
            $this->fireFallbackHooks(
                $name,
                $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                $lastError
            );
        }

        if ($allSkipped) {
            $ex = new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
            if ($trace !== null) {
                $trace->finishError($ex);
            }
            $this->fireTraceHooks($trace);
            throw $ex;
        }

        // Nothing was actually sent: every provider was vetoed by a guard.
        // Surface the real reason instead of a generic "all failed" — the
        // caller needs to know whether to wait or to top up the budget.
        if (! $attempted && $lastError instanceof GuardException && $lastError->allowsFallback()) {
            if ($trace !== null) {
                $trace->finishError($lastError);
            }
            $this->fireTraceHooks($trace);
            throw $lastError;
        }

        $ex = new RelayException('All providers failed.', 0, $lastError);
        if ($trace !== null) {
            $trace->finishError($ex);
        }
        $this->fireTraceHooks($trace);
        throw $ex;
    }

    /**
     * Streaming variant of {@see chat()} with the same retry, fallback and
     * circuit-breaking behavior.
     *
     * Semantics: failures are retried / fall through to the next provider only
     * until the first chunk is produced. Once streaming has started, the lock
     * is committed — a mid-stream failure surfaces to the caller instead of
     * replaying content, so consumers never receive duplicated output.
     *
     * Note: this is a generator; the chain executes only while iterated.
     *
     * @param  list<string>  $chain  provider names in priority order
     * @return \Generator<\Relay\DTO\StreamDelta>
     */
    public function stream(array $chain, ChatRequest $request, ?CallTrace $trace = null): \Generator
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }

        $request = $this->applyMiddlewares($request);

        $lastError = null;
        $allSkipped = true;
        $attempted = false;
        $chainNames = array_values($chain);
        $chainCount = count($chainNames);

        $trace = $this->provisionTrace($trace);
        if ($trace !== null) {
            $trace->start('stream', $chainNames);
        }

        $streamCacheable = $this->responseCache !== null
            && $this->responseCache->streamEnabled()
            && $this->responseCache->isCacheable($request);

        if ($streamCacheable) {
            $cached = $this->readCachedResponse($chainNames, $request);
            if ($cached !== null) {
                $model = $cached->model !== '' ? $cached->model : $request->model;
                $hitMeta = $this->cacheHitMeta();
                $this->logger->info('relay.cache.hit', array_merge([
                    'model' => $model,
                    'provider' => $cached->provider,
                    'operation' => 'stream',
                ], $hitMeta));
                foreach ($this->replayCachedDeltas($cached) as $delta) {
                    yield $delta;
                }
                if ($trace !== null) {
                    $trace->recordCacheHit($cached->provider, $model, $hitMeta);
                    $trace->finishOk('cache', $cached->finishReason, null, $model);
                }
                $this->fireTraceHooks($trace);

                return;
            }
        }

        $trimRounds = 0;

        for ($chainIdx = 0; $chainIdx < $chainCount; $chainIdx++) {
            $name = $chainNames[$chainIdx];
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
                if ($trace !== null) {
                    $trace->recordCircuitSkip($name);
                }
                $this->logger->warning('relay.circuit.skip', [
                    'provider' => $name,
                    'model' => $request->model,
                ]);
                continue;
            }
            $allSkipped = false;

            for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
                $startedAt = microtime(true);

                try {
                    $this->guardBefore($name, $request);
                } catch (GuardException $e) {
                    $lastError = $e;
                    if ($trace !== null) {
                        $trace->recordGuardBlock($name, $e);
                    }
                    $this->logger->warning('relay.guard.block', [
                        'provider' => $name,
                        'model' => $request->model,
                        'guard' => get_class($e),
                        'reason' => $e->getMessage(),
                        'fallback' => $e->allowsFallback(),
                    ]);

                    if (! $e->allowsFallback()) {
                        if ($trace !== null) {
                            $trace->finishError($e);
                        }
                        $this->fireTraceHooks($trace);
                        throw $e;
                    }

                    break;
                }

                try {
                    $attempted = true;
                    $gen = $provider->stream($request);
                    $first = $gen->current();

                    if ($first === null) {
                        throw new RelayException(sprintf('Provider "%s" ended the stream without any chunks.', $name));
                    }
                } catch (\Throwable $e) {
                    if ($e instanceof ContextLengthException) {
                        $trimmedRequest = $this->trimAfterOverflow($request, $trimRounds);
                        if ($trimmedRequest !== null) {
                            $messagesBefore = count($request->messages);
                            $request = $trimmedRequest;
                            $trimRounds++;
                            $messagesAfter = count($request->messages);
                            if ($trace !== null) {
                                $trace->recordContextTrim($name, $attempt + 1, $messagesBefore, $messagesAfter, $trimRounds);
                            }
                            $this->logger->warning('relay.context.trim', [
                                'provider' => $name,
                                'attempt' => $attempt + 1,
                                'round' => $trimRounds,
                                'messages_before' => $messagesBefore,
                                'messages_after' => $messagesAfter,
                            ]);
                            $attempt--;
                            continue;
                        }

                        $lastError = $e;
                        if ($trace !== null) {
                            $trace->recordAttemptFailed($name, $attempt + 1, $e, 0);
                        }
                        $this->logger->warning('relay.context.overflow', [
                            'provider' => $name,
                            'attempt' => $attempt + 1,
                            'error' => $e->getMessage(),
                            'auto_trim' => $this->autoTrim !== null,
                        ]);
                        break;
                    }

                    $lastError = $e;
                    if ($breaker !== null) {
                        if ($breaker->recordFailure()) {
                            $this->logger->error('relay.circuit.open', [
                                'provider' => $name,
                                'failures' => $this->failureThreshold,
                                'reset_timeout_ms' => $this->resetTimeoutMs,
                            ]);
                        }
                        if ($breaker->isOpen()) {
                            break;
                        }
                    }
                    $delayMs = $this->retryDelayFor($e, $attempt);
                    if ($trace !== null) {
                        $trace->recordAttemptFailed($name, $attempt + 1, $e, $delayMs);
                    }
                    $this->fireRetryHooks($name, $attempt + 1, $e, $delayMs);
                    $this->logger->warning('relay.stream.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                        'error_type' => get_class($e),
                        'retry_after_ms' => $e instanceof RateLimitException ? $e->retryAfterMs : null,
                        'request_id' => $e instanceof ProviderException ? $e->requestId : null,
                    ]);

                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                    continue;
                }

                if ($breaker !== null) {
                    $breaker->recordSuccess();
                }
                $ttfbMs = (int) round((microtime(true) - $startedAt) * 1000);
                if ($trace !== null) {
                    $trace->recordAttemptOkStream($name, $attempt + 1, $ttfbMs);
                }
                $this->logger->info('relay.stream.ok', [
                    'provider' => $name,
                    'model' => $request->model,
                    'attempt' => $attempt + 1,
                    'ttfb_ms' => $ttfbMs,
                ]);

                $accContent = '';
                $accReasoning = '';
                $accFinish = null;
                $accProvider = $first->provider !== null ? $first->provider : $name;
                $accCalls = new ToolCallAssembler();
                $accumulate = static function (StreamDelta $delta) use (
                    &$accContent,
                    &$accReasoning,
                    &$accFinish,
                    &$accProvider,
                    $accCalls
                ): void {
                    if ($delta->content !== null && $delta->content !== '') {
                        $accContent .= $delta->content;
                    }
                    if ($delta->reasoning !== null && $delta->reasoning !== '') {
                        $accReasoning .= $delta->reasoning;
                    }
                    $accCalls->push($delta->toolCallDeltas);
                    if ($delta->finishReason !== null) {
                        $accFinish = $delta->finishReason;
                    }
                    if ($delta->provider !== null) {
                        $accProvider = $delta->provider;
                    }
                };

                $accumulate($first);
                yield $first;
                $streamUsage = $first->usage;

                try {
                    // Delegate the rest of the stream. valid()-loop instead of
                    // yield from: a single-chunk stream ends right after next(),
                    // and yield from on a finished generator is an error.
                    $gen->next();
                    while ($gen->valid()) {
                        $delta = $gen->current();
                        $accumulate($delta);
                        if ($delta->usage !== null) {
                            $streamUsage = $delta->usage;
                        }
                        if ($trace !== null) {
                            if ($delta->usage !== null) {
                                $trace->usage = $delta->usage;
                            }
                            if ($delta->finishReason !== null) {
                                $trace->finishReason = $delta->finishReason;
                            }
                        }
                        yield $delta;
                        $gen->next();
                    }
                } catch (\Throwable $e) {
                    if ($breaker !== null) {
                        $breaker->recordFailure();
                    }
                    if ($trace !== null) {
                        $trace->finishError($e);
                    }
                    $this->fireTraceHooks($trace);
                    throw $e;
                }

                if ($trace !== null) {
                    $trace->finishOk($name, $trace->finishReason, $trace->usage, $request->model);
                }
                // Access usage via the trace only when one is attached; without
                // a trace we still saw the deltas, so carry a local copy.
                $this->guardAfter($name, $request->model, $streamUsage);
                $this->fireTraceHooks($trace);

                if ($streamCacheable) {
                    $this->writeCachedResponse($chainNames, $request, new ChatResponse(
                        $accContent,
                        $request->model,
                        $accProvider,
                        $streamUsage,
                        null,
                        $accCalls->calls(),
                        $accFinish,
                        $accReasoning === '' ? null : $accReasoning
                    ));
                }

                return;
            }

            if ($trace !== null) {
                $trace->recordFallback(
                    $name,
                    $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                    $lastError
                );
            }
            $this->fireFallbackHooks(
                $name,
                $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                $lastError
            );
        }

        if ($allSkipped) {
            $ex = new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
            if ($trace !== null) {
                $trace->finishError($ex);
            }
            $this->fireTraceHooks($trace);
            throw $ex;
        }

        if (! $attempted && $lastError instanceof GuardException && $lastError->allowsFallback()) {
            if ($trace !== null) {
                $trace->finishError($lastError);
            }
            $this->fireTraceHooks($trace);
            throw $lastError;
        }

        $ex = new RelayException('All providers failed before streaming started.', 0, $lastError);
        if ($trace !== null) {
            $trace->finishError($ex);
        }
        $this->fireTraceHooks($trace);
        throw $ex;
    }

    /**
     * Stream and keep the terminal response.
     *
     * Wraps {@see stream()} — retries, fallback, circuit breaking and trace
     * behave exactly the same — while folding the chunks into a single
     * {@see ChatResponse}. When iteration ends, tool calls (assembled across
     * chunks), the full text, reasoning, usage and finish reason are all
     * available from the generator's return value:
     *
     *     $gen = $relay->streamResponse(['deepseek'], $request);
     *     foreach ($gen as $delta) {
     *         echo $delta->content;
     *     }
     *     $response = $gen->getReturn();   // ChatResponse
     *
     * Iterate to completion before calling getReturn(): a generator that is
     * abandoned early (break) never produces a return value.
     *
     * @param  list<string>  $chain  provider names in priority order
     * @param  CallTrace|null  $trace  optional per-call collector, same as stream()
     * @return \Generator<int, DTO\StreamDelta, mixed, ChatResponse>
     */
    public function streamResponse(array $chain, ChatRequest $request, ?CallTrace $trace = null): \Generator
    {
        $content = '';
        $reasoning = '';
        $usage = null;
        $finishReason = null;
        $provider = null;
        $assembler = new ToolCallAssembler();

        foreach ($this->stream($chain, $request, $trace) as $delta) {
            if ($delta->content !== null && $delta->content !== '') {
                $content .= $delta->content;
            }
            if ($delta->reasoning !== null && $delta->reasoning !== '') {
                $reasoning .= $delta->reasoning;
            }
            $assembler->push($delta->toolCallDeltas);
            if ($delta->usage !== null) {
                $usage = $delta->usage;
            }
            if ($delta->finishReason !== null) {
                $finishReason = $delta->finishReason;
            }
            if ($delta->provider !== null) {
                $provider = $delta->provider;
            }

            yield $delta;
        }

        return new ChatResponse(
            $content,
            $request->model,
            $provider,
            $usage,
            null,
            $assembler->calls(),
            $finishReason,
            $reasoning === '' ? null : $reasoning
        );
    }

    /**
     * Structured-output variant of {@see chat()}.
     *
     * Sends the request with `response_format: json_schema`, then decodes and
     * validates the response against the schema. A schema violation or invalid
     * JSON counts as a normal failure: the model is retried / the chain falls
     * through to the next provider, exactly like a network error.
     *
     * @param  list<string>  $chain  provider names in priority order
     * @param  array<string, mixed>  $schema  raw JSON Schema (object form)
     * @param  CallTrace|null  $trace  optional per-call collector, same as chat()
     * @param  mixed  $jsonRepair  per-call repair override: true | options array | null (inherit instance setting)
     * @return array<string, mixed> the validated, decoded JSON payload
     */
    public function chatJson(array $chain, ChatRequest $request, array $schema, ?CallTrace $trace = null, $jsonRepair = null): array
    {
        $request = $this->applyMiddlewares($request);

        if ($request->jsonSchema === null) {
            $request = $this->withJsonSchema($request, $schema);
        }

        $repairOptions = $jsonRepair !== null ? JsonRepairer::normalize($jsonRepair) : $this->jsonRepair;

        $lastError = null;
        $attemptedAny = false;
        $chainNames = array_values($chain);
        $chainCount = count($chainNames);

        $trace = $this->provisionTrace($trace);
        if ($trace !== null) {
            $trace->start('chat_json', $chainNames);
        }

        $cacheChatJson = $this->responseCache !== null
            && $this->responseCache->chatJsonEnabled()
            && $this->responseCache->isCacheable($request);

        if ($cacheChatJson) {
            $cached = $this->readCachedJson($chainNames, $request);
            if ($cached !== null) {
                $cachedResponse = $cached['response'];
                $model = $cachedResponse->model !== '' ? $cachedResponse->model : $request->model;
                $hitMeta = $this->cacheHitMeta();
                if ($trace !== null) {
                    $trace->recordCacheHit($cachedResponse->provider, $model, $hitMeta);
                    $trace->finishOk('cache', $cachedResponse->finishReason, null, $model);
                }
                $this->fireTraceHooks($trace);
                $this->logger->info('relay.cache.hit', array_merge([
                    'model' => $model,
                    'provider' => $cachedResponse->provider,
                    'operation' => 'chat_json',
                ], $hitMeta));

                return $cached['data'];
            }
        }

        $trimRounds = 0;

        for ($chainIdx = 0; $chainIdx < $chainCount; $chainIdx++) {
            $name = $chainNames[$chainIdx];
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
                if ($trace !== null) {
                    $trace->recordCircuitSkip($name);
                }
                $this->logger->warning('relay.circuit.skip', [
                    'provider' => $name,
                    'model' => $request->model,
                ]);
                continue;
            }
            $attemptedAny = true;

            for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
                $startedAt = microtime(true);

                try {
                    $response = $provider->chat($request);
                    $decoded = $this->decodeJsonWithRepair($provider, $request, $response, $schema, $repairOptions, $trace, $name, $attempt + 1);
                    $data = $decoded['data'];
                    $response = $decoded['response']; // carries merged usage from any repair calls

                    if ($breaker !== null) {
                        $breaker->recordSuccess();
                    }
                    $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                    if ($trace !== null) {
                        $trace->recordAttemptOk($name, $attempt + 1, $durationMs, $response->usage, $response->model);
                        $trace->finishOk($name, $response->finishReason, $response->usage, $response->model);
                    }
                    $this->fireTraceHooks($trace);
                    $this->logger->info('relay.chat_json.ok', [
                        'provider' => $name,
                        'model' => $request->model,
                        'attempt' => $attempt + 1,
                        'duration_ms' => $durationMs,
                        'usage' => $response->usage !== null ? $response->usage->totalTokens : null,
                    ]);

                    if ($cacheChatJson) {
                        $this->writeCachedJson($chainNames, $request, $data, $response);
                    }

                    return $data;
                } catch (\Throwable $e) {
                    if ($e instanceof ContextLengthException) {
                        $trimmedRequest = $this->trimAfterOverflow($request, $trimRounds);
                        if ($trimmedRequest !== null) {
                            $messagesBefore = count($request->messages);
                            $request = $trimmedRequest;
                            $trimRounds++;
                            $messagesAfter = count($request->messages);
                            if ($trace !== null) {
                                $trace->recordContextTrim($name, $attempt + 1, $messagesBefore, $messagesAfter, $trimRounds);
                            }
                            $this->logger->warning('relay.context.trim', [
                                'provider' => $name,
                                'attempt' => $attempt + 1,
                                'round' => $trimRounds,
                                'messages_before' => $messagesBefore,
                                'messages_after' => $messagesAfter,
                            ]);
                            $attempt--;
                            continue;
                        }

                        $lastError = $e;
                        if ($trace !== null) {
                            $trace->recordAttemptFailed($name, $attempt + 1, $e, 0);
                        }
                        $this->logger->warning('relay.context.overflow', [
                            'provider' => $name,
                            'attempt' => $attempt + 1,
                            'error' => $e->getMessage(),
                            'auto_trim' => $this->autoTrim !== null,
                        ]);
                        break;
                    }

                    $lastError = $e;
                    if ($breaker !== null) {
                        if ($breaker->recordFailure()) {
                            $this->logger->error('relay.circuit.open', [
                                'provider' => $name,
                                'failures' => $this->failureThreshold,
                                'reset_timeout_ms' => $this->resetTimeoutMs,
                            ]);
                        }
                        if ($breaker->isOpen()) {
                            break;
                        }
                    }
                    $delayMs = $this->retryDelayFor($e, $attempt);
                    if ($trace !== null) {
                        $trace->recordAttemptFailed($name, $attempt + 1, $e, $delayMs);
                    }
                    $this->fireRetryHooks($name, $attempt + 1, $e, $delayMs);
                    $this->logger->warning('relay.chat_json.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                        'error_type' => get_class($e),
                        'retry_after_ms' => $e instanceof RateLimitException ? $e->retryAfterMs : null,
                        'request_id' => $e instanceof ProviderException ? $e->requestId : null,
                        'schema_violation' => $e instanceof SchemaViolationException,
                    ]);

                    if ($delayMs > 0) {
                        usleep($delayMs * 1000);
                    }
                }
            }

            if ($trace !== null) {
                $trace->recordFallback(
                    $name,
                    $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                    $lastError
                );
            }
            $this->fireFallbackHooks(
                $name,
                $chainIdx + 1 < $chainCount ? $chainNames[$chainIdx + 1] : null,
                $lastError
            );
        }

        if (! $attemptedAny) {
            $ex = new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
            if ($trace !== null) {
                $trace->finishError($ex);
            }
            $this->fireTraceHooks($trace);
            throw $ex;
        }

        $ex = new RelayException(
            'All providers failed to produce schema-valid JSON.',
            0,
            $lastError
        );
        if ($trace !== null) {
            $trace->finishError($ex);
        }
        $this->fireTraceHooks($trace);
        throw $ex;
    }

    /**
     * Fan out several chat requests concurrently and collect one result per
     * input. One failed request never aborts the others: each item resolves to
     * a BatchResult carrying either the response or the error.
     *
     * Requests may be a list or a keyed array; result keys match input keys.
     * Middlewares are applied to each request before dispatch. Circuit
     * breaking, retries and fallback are honored per item.
     *
     * Note: retries in the async path do not sleep (a blocking usleep would
     * stall the whole batch). The computed delay is still reported via logs,
     * onRetry hooks and RateLimitException::$retryAfterMs so callers can act
     * on it. Use a low maxRetries for latency-sensitive batches.
     *
     * @param  list<string>  $chain  provider names in priority order
     * @param  array<array-key, ChatRequest>  $requests
     * @return array<array-key, BatchResult>
     */
    public function batch(array $chain, array $requests, int $concurrency = 0): array
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }
        if ($requests === []) {
            return [];
        }

        $chainNames = array_values($chain);
        $keys = array_keys($requests);
        $chunks = $concurrency > 0 ? array_chunk($keys, $concurrency, true) : [$keys];
        $results = [];

        foreach ($chunks as $chunk) {
            $promises = [];
            foreach ($chunk as $key) {
                $request = $this->applyMiddlewares($requests[$key]);
                $promises[$key] = $this->dispatchAsync($chainNames, $request)
                    ->then(
                        static function (ChatResponse $response) use ($key): BatchResult {
                            return BatchResult::success($response, $key);
                        },
                        static function (\Throwable $e) use ($key): BatchResult {
                            return BatchResult::failure($e, $key);
                        }
                    );
            }

            foreach (Promise::all($promises)->wait() as $key => $result) {
                $results[$key] = $result;
            }
        }

        return $results;
    }

    /**
     * Normalise any thenable into Relay's promise type.
     *
     * Custom providers written against v1 return a Guzzle promise; adapting it
     * keeps them working without asking every user to rewrite their provider.
     *
     * @param  mixed  $candidate
     */
    private function toPromise($candidate): PromiseInterface
    {
        return Promise::adapt($candidate);
    }

    /**
     * Build a promise for one request over the provider chain (async mirror of
     * chat()). Rejects with a RelayException when the chain is exhausted.
     *
     * @param  list<string>  $chainNames
     */
    private function dispatchAsync(array $chainNames, ChatRequest $request): PromiseInterface
    {
        return $this->tryChainAsync($chainNames, 0, $request);
    }

    /**
     * @param  list<string>  $chainNames
     */
    private function tryChainAsync(array $chainNames, int $index, ChatRequest $request): PromiseInterface
    {
        $count = count($chainNames);
        if ($index >= $count) {
            return Promise::error(new RelayException('All providers failed.'));
        }

        $name = $chainNames[$index];
        $provider = $this->providers[$name] ?? null;
        if ($provider === null) {
            return Promise::error(new RelayException(sprintf('Provider "%s" is not registered.', $name)));
        }

        $breaker = $this->breakerFor($name);
        if ($breaker !== null && ! $breaker->allows()) {
            return $this->tryChainAsync($chainNames, $index + 1, $request);
        }

        return $this->tryAttemptAsync($chainNames, $index, $provider, $breaker, $request, 0);
    }

    /**
     * @param  list<string>  $chainNames
     */
    private function tryAttemptAsync(
        array $chainNames,
        int $index,
        Provider $provider,
        ?CircuitBreaker $breaker,
        ChatRequest $request,
        int $attempt
    ): PromiseInterface {
        $name = $chainNames[$index];
        $startedAt = microtime(true);

        if ($provider instanceof AsyncProvider) {
            // A third-party provider may still return an older promise type;
            // normalise it so the rest of the chain only deals with ours.
            $promise = $this->toPromise($provider->chatAsync($request));
        } else {
            try {
                $promise = Promise::value($provider->chat($request));
            } catch (\Throwable $e) {
                $promise = Promise::error($e);
            }
        }

        $nextProvider = $index + 1 < count($chainNames) ? $chainNames[$index + 1] : null;

        return $promise->then(
            function (ChatResponse $response) use ($breaker, $name, $request, $startedAt): ChatResponse {
                if ($breaker !== null) {
                    $breaker->recordSuccess();
                }
                $this->logger->info('relay.batch.ok', [
                    'provider' => $name,
                    'model' => $request->model,
                    'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                return $response;
            },
            function (\Throwable $e) use ($chainNames, $index, $name, $provider, $breaker, $request, $attempt, $nextProvider): PromiseInterface {
                if ($breaker !== null) {
                    $breaker->recordFailure();
                }

                $delayMs = $this->retryDelayFor($e, $attempt);
                $this->fireRetryHooks($name, $attempt + 1, $e, $delayMs);
                $this->logger->warning('relay.batch.retry', [
                    'provider' => $name,
                    'attempt' => $attempt + 1,
                    'error' => $e->getMessage(),
                    'error_type' => get_class($e),
                    'delay_ms' => $delayMs,
                    'request_id' => $e instanceof ProviderException ? $e->requestId : null,
                ]);

                $breakerOpen = $breaker !== null && $breaker->isOpen();
                if (! $breakerOpen && $attempt < $this->maxRetries) {
                    // No blocking sleep here: it would stall the whole batch.
                    return $this->tryAttemptAsync($chainNames, $index, $provider, $breaker, $request, $attempt + 1);
                }

                $this->fireFallbackHooks($name, $nextProvider, $e);

                return $this->tryChainAsync($chainNames, $index + 1, $request);
            }
        );
    }

    /**
     * Return a copy of the request with the JSON Schema attached (requests are treated as immutable).
     *
     * @param  array<string, mixed>  $schema
     */
    private function withJsonSchema(ChatRequest $request, array $schema): ChatRequest
    {
        return new ChatRequest(
            $request->model,
            $request->messages,
            $request->temperature,
            $request->maxTokens,
            $request->extra,
            new JsonSchema('response', $schema)
        );
    }

    /**
     * Decode structured output, optionally repairing the model's text first.
     *
     * When repair is enabled the order is cheapest-first:
     *   1. decode the raw content (historical behaviour);
     *   2. textually clean + decode again (no model call);
     *   3. if a `repair_prompt` is configured, re-ask the same provider with the
     *      validation error, up to max_repair_attempts times.
     *
     * All of this happens inside a single retry attempt, so the caller's
     * retry/fallback semantics are unchanged. Usage from repair calls is merged
     * into the returned response so tokens are still accounted for.
     *
     * @param  array<string, mixed>  $schema
     * @param  array<string, mixed>|null  $options  normalized repair options
     * @return array{data: array<string, mixed>, response: ChatResponse}
     *
     * @throws SchemaViolationException when repair is disabled/exhausted
     */
    private function decodeJsonWithRepair(
        Provider $provider,
        ChatRequest $request,
        ChatResponse $response,
        array $schema,
        ?array $options,
        ?CallTrace $trace = null,
        string $name = '',
        int $attemptNo = 1
    ): array {
        // 1. Strict decode — identical to the old path.
        try {
            return ['data' => StructuredOutput::decode($response, $schema), 'response' => $response];
        } catch (SchemaViolationException $e) {
            $firstError = $e;
            if ($options === null) {
                throw $e;
            }
        }

        // 2. Local textual cleanup (fences / prose / trailing commas / comments).
        $cleaned = JsonRepairer::clean($response->content, $options);
        if ($cleaned !== $response->content) {
            $candidate = $this->withContent($response, $cleaned);
            try {
                $decoded = StructuredOutput::decode($candidate, $schema);
                if ($trace !== null) {
                    $trace->recordRepair($name, $attemptNo, true, 0);
                }

                return ['data' => $decoded, 'response' => $candidate];
            } catch (SchemaViolationException $e) {
                if ($trace !== null) {
                    $trace->recordRepair($name, $attemptNo, true, 0);
                }
                $lastError = $e;
            }
        } else {
            $lastError = $firstError;
        }

        // 3. Repair prompt: feed the error back and ask again.
        $maxRepairs = (int) ($options['max_repair_attempts'] ?? 0);
        if (! ($options['repair_prompt'] ?? true) || $maxRepairs < 1) {
            throw $lastError;
        }

        $messages = $request->messages;
        $mergedUsage = $response->usage;

        for ($i = 0; $i < $maxRepairs; $i++) {
            $messages[] = Message::assistant($response->content);
            $messages[] = Message::user(JsonRepairer::repairPrompt(
                $response->content,
                $lastError->getMessage(),
                $schema
            ));

            $repairRequest = $this->withMessages($request, $messages);

            // Repair rounds are real, billable provider calls — they must pass
            // the same guards, otherwise a budget cap would leak here.
            $this->guardBefore($name, $repairRequest);
            $response = $provider->chat($repairRequest);
            $this->guardAfter($name, $response->model !== '' ? $response->model : $request->model, $response->usage);

            $mergedUsage = self::mergeUsage($mergedUsage, $response->usage);
            if ($trace !== null) {
                $trace->recordRepair($name, $attemptNo, false, $i + 1);
            }

            try {
                $decoded = StructuredOutput::decode($response, $schema);

                return ['data' => $decoded, 'response' => $this->withUsage($response, $mergedUsage)];
            } catch (SchemaViolationException $e) {
                $lastError = $e;
                // Try a cheap local cleanup of the repair response too.
                $cleanedRepair = JsonRepairer::clean($response->content, $options);
                if ($cleanedRepair !== $response->content) {
                    try {
                        $decoded = StructuredOutput::decode($this->withContent($response, $cleanedRepair), $schema);

                        return ['data' => $decoded, 'response' => $this->withUsage($response, $mergedUsage)];
                    } catch (SchemaViolationException $ignored) {
                        // fall through to the next repair round
                    }
                }
            }
        }

        throw $lastError;
    }

    /**
     * @param  list<Message>  $messages
     */
    private function withMessages(ChatRequest $request, array $messages): ChatRequest
    {
        return new ChatRequest(
            $request->model,
            $messages,
            $request->temperature,
            $request->maxTokens,
            $request->extra,
            $request->jsonSchema,
            $request->tools,
            $request->toolChoice
        );
    }

    private function withContent(ChatResponse $response, string $content): ChatResponse
    {
        return new ChatResponse(
            $content,
            $response->model,
            $response->provider,
            $response->usage,
            $response->requestId,
            $response->toolCalls,
            $response->finishReason,
            $response->reasoning
        );
    }

    private function withUsage(ChatResponse $response, ?Usage $usage): ChatResponse
    {
        return new ChatResponse(
            $response->content,
            $response->model,
            $response->provider,
            $usage,
            $response->requestId,
            $response->toolCalls,
            $response->finishReason,
            $response->reasoning
        );
    }

    private static function mergeUsage(?Usage $a, ?Usage $b): ?Usage
    {
        if ($a === null) {
            return $b;
        }
        if ($b === null) {
            return $a;
        }

        return new Usage(
            $a->promptTokens + $b->promptTokens,
            $a->completionTokens + $b->completionTokens,
            $a->totalTokens + $b->totalTokens,
            $a->cachedTokens + $b->cachedTokens,
            $a->cacheWriteTokens + $b->cacheWriteTokens,
            $a->reasoningTokens + $b->reasoningTokens
        );
    }

    /**
     * Lazily create the breaker for a provider; null when circuit breaking is disabled.
     */
    private function breakerFor(string $name): ?CircuitBreaker
    {
        if ($this->failureThreshold <= 0) {
            return null;
        }

        if (! isset($this->breakers[$name])) {
            $stateKey = $this->breakerStore !== null
                ? 'relay:breaker:'.$name
                : '';
            $this->breakers[$name] = new CircuitBreaker(
                $this->failureThreshold,
                $this->resetTimeoutMs,
                $this->breakerStore,
                $stateKey
            );
        }

        return $this->breakers[$name];
    }
}
