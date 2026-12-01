<?php

declare(strict_types=1);

namespace Relay;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\JsonSchema;
use Relay\Exceptions\RelayException;
use Relay\Exceptions\SchemaViolationException;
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

    /** @var int */
    private int $retryDelayMs;

    /** @var int consecutive failures before a provider is skipped; 0 disables */
    private int $failureThreshold;

    /** @var int cooldown (ms) before a tripped breaker allows one probe request */
    private int $resetTimeoutMs;

    /** @var array<string, CircuitBreaker> */
    private array $breakers = [];

    public function __construct(
        int $maxRetries = 2,
        int $retryDelayMs = 300,
        ?LoggerInterface $logger = null,
        int $failureThreshold = 0,
        int $resetTimeoutMs = 30000
    ) {
        $this->maxRetries = $maxRetries;
        $this->retryDelayMs = $retryDelayMs;
        $this->logger = $logger ?? new NullLogger();
        $this->failureThreshold = $failureThreshold;
        $this->resetTimeoutMs = $resetTimeoutMs;
    }

    public function addProvider(Provider $provider): self
    {
        $this->providers[$provider->name()] = $provider;

        return $this;
    }

    /**
     * Try providers in order; on failure retry each with linear backoff, then fall through.
     * When circuit breaking is enabled, tripped providers are skipped entirely.
     *
     * @param  list<string>  $chain  provider names in priority order
     */
    public function chat(array $chain, ChatRequest $request): ChatResponse
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }

        $lastError = null;
        $allSkipped = true;

        foreach ($chain as $name) {
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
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
                    $response = $provider->chat($request);
                    if ($breaker !== null) {
                        $breaker->recordSuccess();
                    }
                    $this->logger->info('relay.chat.ok', [
                        'provider' => $name,
                        'model' => $request->model,
                        'attempt' => $attempt + 1,
                        'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                        'usage' => $response->usage !== null ? $response->usage->totalTokens : null,
                    ]);

                    return $response;
                } catch (\Throwable $e) {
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
                    $this->logger->warning('relay.chat.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                    ]);

                    if ($attempt < $this->maxRetries && $this->retryDelayMs > 0) {
                        usleep($this->retryDelayMs * 1000);
                    }
                }
            }
        }

        if ($allSkipped) {
            throw new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
        }

        throw new RelayException('All providers failed.', 0, $lastError);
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
    public function stream(array $chain, ChatRequest $request): \Generator
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }

        $lastError = null;
        $allSkipped = true;

        foreach ($chain as $name) {
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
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
                    $gen = $provider->stream($request);
                    $first = $gen->current();

                    if ($first === null) {
                        throw new RelayException(sprintf('Provider "%s" ended the stream without any chunks.', $name));
                    }
                } catch (\Throwable $e) {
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
                    $this->logger->warning('relay.stream.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                    ]);

                    if ($attempt < $this->maxRetries && $this->retryDelayMs > 0) {
                        usleep($this->retryDelayMs * 1000);
                    }
                    continue;
                }

                if ($breaker !== null) {
                    $breaker->recordSuccess();
                }
                $this->logger->info('relay.stream.ok', [
                    'provider' => $name,
                    'model' => $request->model,
                    'attempt' => $attempt + 1,
                    'ttfb_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                yield $first;
                $gen->next();

                try {
                    yield from $gen;
                } catch (\Throwable $e) {
                    if ($breaker !== null) {
                        $breaker->recordFailure();
                    }
                    throw $e;
                }

                return;
            }
        }

        if ($allSkipped) {
            throw new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
        }

        throw new RelayException('All providers failed before streaming started.', 0, $lastError);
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
     * @return array<string, mixed> the validated, decoded JSON payload
     */
    public function chatJson(array $chain, ChatRequest $request, array $schema): array
    {
        if ($request->jsonSchema === null) {
            $request = $this->withJsonSchema($request, $schema);
        }

        $lastError = null;
        $attemptedAny = false;

        foreach ($chain as $name) {
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            $breaker = $this->breakerFor($name);
            if ($breaker !== null && ! $breaker->allows()) {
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
                    $data = StructuredOutput::decode($response, $schema);

                    if ($breaker !== null) {
                        $breaker->recordSuccess();
                    }
                    $this->logger->info('relay.chat_json.ok', [
                        'provider' => $name,
                        'model' => $request->model,
                        'attempt' => $attempt + 1,
                        'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                        'usage' => $response->usage !== null ? $response->usage->totalTokens : null,
                    ]);

                    return $data;
                } catch (\Throwable $e) {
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
                    $this->logger->warning('relay.chat_json.retry', [
                        'provider' => $name,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                        'schema_violation' => $e instanceof SchemaViolationException,
                    ]);

                    if ($attempt < $this->maxRetries && $this->retryDelayMs > 0) {
                        usleep($this->retryDelayMs * 1000);
                    }
                }
            }
        }

        if (! $attemptedAny) {
            throw new RelayException('All providers in the chain are currently circuit-broken.', 0, $lastError);
        }

        throw new RelayException(
            'All providers failed to produce schema-valid JSON.',
            0,
            $lastError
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
     * Lazily create the breaker for a provider; null when circuit breaking is disabled.
     */
    private function breakerFor(string $name): ?CircuitBreaker
    {
        if ($this->failureThreshold <= 0) {
            return null;
        }

        if (! isset($this->breakers[$name])) {
            $this->breakers[$name] = new CircuitBreaker($this->failureThreshold, $this->resetTimeoutMs);
        }

        return $this->breakers[$name];
    }
}
