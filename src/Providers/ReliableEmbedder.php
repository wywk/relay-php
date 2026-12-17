<?php

declare(strict_types=1);

namespace Relay\Providers;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\CircuitBreaker;
use Relay\Contracts\CacheStore;
use Relay\Contracts\EmbeddingProvider;
use Relay\Contracts\RetryStrategy;
use Relay\DTO\EmbeddingResponse;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\InvalidRequestException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Retry\ExponentialRetryStrategy;
use Relay\Retry\LinearRetryStrategy;

/**
 * Retry + fallback + optional circuit-breaking wrapper around one or more
 * EmbeddingProvider instances.
 *
 * Embedding calls power ingestion and semantic caching; without a wrapper a
 * single provider hiccup (429, timeout, 5xx) fails the whole job. ReliableEmbedder
 * gives the same resilience the chat gateway has:
 *
 *  - providers are tried in order; each provider gets max_retries + 1 attempts
 *  - 429 with Retry-After honours the server hint (clamped by max_retry_after_ms)
 *  - AuthenticationException / InvalidRequestException are not retried on the
 *    same provider (401/403/400 will not heal by retrying) — the chain moves on
 *  - optional per-provider circuit breaker (failure_threshold > 0), with
 *    optional cross-process state via circuit_store
 *  - the original inner EmbeddingResponse (with the provider that actually
 *    answered) is returned unchanged
 *
 * Options:
 *   max_retries (int, default 2), retry_delay_ms (int, default 300),
 *   retry_strategy ('linear' | 'exponential' | array | RetryStrategy | callable),
 *   max_retry_after_ms (int, default 0 = unlimited),
 *   failure_threshold (int, default 0 = off), reset_timeout_ms (int, default 30000),
 *   circuit_store (?CacheStore), on_retry (?callable($provider, $attempt, Throwable $e, int $delayMs)),
 *   on_fallback (?callable($from, ?string $to, Throwable $e)),
 *   logger (?LoggerInterface), clock (?callable(): float ms), sleep (?callable(int $ms))
 */
final class ReliableEmbedder implements EmbeddingProvider
{
    /** @var list<EmbeddingProvider> */
    private array $providers;

    /** @var string */
    private string $name;

    /** @var int */
    private int $maxRetries;

    /** @var int */
    private int $maxRetryAfterMs;

    /** @var RetryStrategy */
    private RetryStrategy $retryStrategy;

    /** @var callable|null fn(int $attempt, ?\Throwable $e): int */
    private $retryDelayCallback;

    /** @var int */
    private int $failureThreshold;

    /** @var int */
    private int $resetTimeoutMs;

    /** @var CacheStore|null */
    private ?CacheStore $circuitStore;

    /** @var callable|null fn(): float milliseconds */
    private $clock;

    /** @var callable|null fn(int $ms): void */
    private $sleep;

    /** @var array<string, CircuitBreaker> */
    private array $breakers = [];

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /** @var callable|null */
    private $onRetry;

    /** @var callable|null */
    private $onFallback;

    /**
     * @param list<EmbeddingProvider> $providers
     * @param array<string, mixed> $options
     */
    public function __construct(array $providers, array $options = [])
    {
        if ($providers === []) {
            throw new RelayException('ReliableEmbedder requires at least one embedding provider.');
        }

        $names = [];
        $this->providers = [];
        foreach (array_values($providers) as $index => $provider) {
            if (! $provider instanceof EmbeddingProvider) {
                throw new RelayException(sprintf(
                    'ReliableEmbedder providers[%d] must implement Relay\\Contracts\\EmbeddingProvider.',
                    $index
                ));
            }
            $providerName = trim($provider->name());
            if ($providerName === '') {
                throw new RelayException(sprintf('ReliableEmbedder providers[%d] has an empty name.', $index));
            }
            if (isset($names[$providerName])) {
                throw new RelayException(sprintf('ReliableEmbedder provider names must be unique (duplicate "%s").', $providerName));
            }
            $names[$providerName] = true;
            $this->providers[] = $provider;
        }

        $this->name = 'reliable:'.implode(',', array_keys($names));
        $this->maxRetries = isset($options['max_retries']) ? max(0, (int) $options['max_retries']) : 2;
        $this->maxRetryAfterMs = isset($options['max_retry_after_ms']) ? max(0, (int) $options['max_retry_after_ms']) : 0;
        $this->failureThreshold = isset($options['failure_threshold']) ? max(0, (int) $options['failure_threshold']) : 0;
        $this->resetTimeoutMs = isset($options['reset_timeout_ms']) ? max(1, (int) $options['reset_timeout_ms']) : 30000;

        $retryDelayMs = isset($options['retry_delay_ms']) ? max(0, (int) $options['retry_delay_ms']) : 300;
        $this->retryDelayCallback = null;
        $this->retryStrategy = new LinearRetryStrategy($retryDelayMs);
        $this->resolveRetryStrategy($options['retry_strategy'] ?? null, $retryDelayMs);

        $store = $options['circuit_store'] ?? null;
        if ($store !== null && ! $store instanceof CacheStore) {
            throw new RelayException('ReliableEmbedder option "circuit_store" must be a CacheStore instance or null.');
        }
        $this->circuitStore = $store;
        $this->clock = isset($options['clock']) && is_callable($options['clock']) ? $options['clock'] : null;
        $this->sleep = isset($options['sleep']) && is_callable($options['sleep']) ? $options['sleep'] : null;
        $this->logger = isset($options['logger']) && $options['logger'] instanceof LoggerInterface
            ? $options['logger']
            : new NullLogger();
        $this->onRetry = isset($options['on_retry']) && is_callable($options['on_retry']) ? $options['on_retry'] : null;
        $this->onFallback = isset($options['on_fallback']) && is_callable($options['on_fallback']) ? $options['on_fallback'] : null;
    }

    public function name(): string
    {
        return $this->name;
    }

    /**
     * @param list<string> $texts
     */
    public function embed(array $texts): EmbeddingResponse
    {
        foreach ($texts as $text) {
            if (! is_string($text)) {
                throw new RelayException(sprintf('[%s] embed() expects an array of strings.', $this->name));
            }
        }

        if ($texts === []) {
            return new EmbeddingResponse([], '', $this->name);
        }

        $lastError = null;
        $allSkipped = true;
        $count = count($this->providers);

        foreach ($this->providers as $index => $provider) {
            $providerName = $provider->name();
            $breaker = $this->breakerFor($providerName);

            if ($breaker !== null && ! $breaker->allows()) {
                $this->logger->warning('relay.embedder.circuit.skip', [
                    'provider' => $providerName,
                ]);
                continue;
            }
            $allSkipped = false;

            for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
                try {
                    $response = $provider->embed($texts);
                    if ($breaker !== null) {
                        $breaker->recordSuccess();
                    }

                    return $response;
                } catch (\Throwable $e) {
                    $lastError = $e;

                    if ($breaker !== null) {
                        if ($breaker->recordFailure()) {
                            $this->logger->error('relay.embedder.circuit.open', [
                                'provider' => $providerName,
                                'failures' => $this->failureThreshold,
                                'reset_timeout_ms' => $this->resetTimeoutMs,
                            ]);
                        }
                        if ($breaker->isOpen()) {
                            break;
                        }
                    }

                    if ($this->isNonRetryable($e) || $attempt >= $this->maxRetries) {
                        break;
                    }

                    $delayMs = $this->retryDelayFor($e, $attempt);
                    $this->fireRetryHook($providerName, $attempt + 1, $e, $delayMs);
                    $this->logger->warning('relay.embedder.retry', [
                        'provider' => $providerName,
                        'attempt' => $attempt + 1,
                        'error' => $e->getMessage(),
                        'error_type' => get_class($e),
                        'delay_ms' => $delayMs,
                    ]);

                    if ($this->sleep !== null) {
                        ($this->sleep)($delayMs);
                    }
                }
            }

            $next = $index + 1 < $count ? $this->providers[$index + 1]->name() : null;
            $this->fireFallbackHook($providerName, $next, $lastError);
            $this->logger->warning('relay.embedder.fallback', [
                'provider' => $providerName,
                'next' => $next,
                'error' => $lastError !== null ? $lastError->getMessage() : null,
            ]);
        }

        if ($allSkipped) {
            throw new RelayException('All embedding providers are currently circuit-broken.', 0, $lastError);
        }

        if ($lastError instanceof \Throwable) {
            throw $lastError;
        }

        throw new RelayException('All embedding providers failed.');
    }

    private function isNonRetryable(\Throwable $e): bool
    {
        return $e instanceof AuthenticationException || $e instanceof InvalidRequestException;
    }

    private function retryDelayFor(\Throwable $e, int $attempt): int
    {
        if ($e instanceof RateLimitException && $e->retryAfterMs !== null && $e->retryAfterMs > 0) {
            $delay = (int) ceil($e->retryAfterMs);
            if ($this->maxRetryAfterMs > 0 && $delay > $this->maxRetryAfterMs) {
                $delay = $this->maxRetryAfterMs;
            }

            return max(0, $delay);
        }

        if ($this->retryDelayCallback !== null) {
            return max(0, (int) ($this->retryDelayCallback)($attempt, $e));
        }

        return max(0, $this->retryStrategy->delayMs($attempt, $e));
    }

    /**
     * @param mixed $spec
     */
    private function resolveRetryStrategy($spec, int $retryDelayMs): void
    {
        if ($spec === null) {
            return;
        }
        if ($spec instanceof RetryStrategy) {
            $this->retryStrategy = $spec;

            return;
        }
        if (is_callable($spec)) {
            $this->retryDelayCallback = $spec;

            return;
        }

        $type = 'linear';
        $options = [];
        if (is_string($spec)) {
            $type = $spec;
        } elseif (is_array($spec)) {
            $type = isset($spec['type']) && is_string($spec['type']) ? $spec['type'] : 'linear';
            $options = $spec;
        } else {
            throw new RelayException('Relay config error: reliable embedder "retry_strategy" must be "linear", "exponential", a RetryStrategy instance or a callable.');
        }

        if ($type === 'exponential') {
            $this->retryStrategy = new ExponentialRetryStrategy(
                isset($options['base_delay_ms']) ? (int) $options['base_delay_ms'] : $retryDelayMs,
                isset($options['multiplier']) ? (float) $options['multiplier'] : 2.0,
                isset($options['max_delay_ms']) ? (int) $options['max_delay_ms'] : 30000,
                isset($options['jitter_ratio']) ? (float) $options['jitter_ratio'] : 0.2
            );

            return;
        }

        if ($type === 'linear') {
            $delay = isset($options['delay_ms']) ? (int) $options['delay_ms'] : $retryDelayMs;
            $this->retryStrategy = new LinearRetryStrategy($delay);

            return;
        }

        throw new RelayException(sprintf(
            'Relay config error: unknown reliable embedder retry_strategy "%s" (expected "linear" or "exponential").',
            $type
        ));
    }

    private function breakerFor(string $providerName): ?CircuitBreaker
    {
        if ($this->failureThreshold <= 0) {
            return null;
        }
        if (! isset($this->breakers[$providerName])) {
            $this->breakers[$providerName] = new CircuitBreaker(
                $this->failureThreshold,
                $this->resetTimeoutMs,
                $this->circuitStore,
                'relay:embedder.breaker.'.$providerName,
                $this->clock
            );
        }

        return $this->breakers[$providerName];
    }

    private function fireRetryHook(string $provider, int $attempt, \Throwable $error, int $delayMs): void
    {
        if ($this->onRetry === null) {
            return;
        }
        try {
            ($this->onRetry)($provider, $attempt, $error, $delayMs);
        } catch (\Throwable $e) {
            // hooks must never break the request path
        }
    }

    private function fireFallbackHook(string $from, ?string $to, ?\Throwable $error): void
    {
        if ($this->onFallback === null) {
            return;
        }
        try {
            ($this->onFallback)($from, $to, $error);
        } catch (\Throwable $e) {
            // hooks must never break the request path
        }
    }
}
