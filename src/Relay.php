<?php

declare(strict_types=1);

namespace Relay;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\Exceptions\RelayException;

/**
 * Framework-agnostic LLM gateway with retries, fallback chains and structured logs.
 */
final class Relay
{
    /** @var array<string, Provider> */
    private array $providers = [];

    private readonly LoggerInterface $logger;

    private readonly int $maxRetries;

    private readonly int $retryDelayMs;

    public function __construct(
        int $maxRetries = 2,
        int $retryDelayMs = 300,
        ?LoggerInterface $logger = null,
    ) {
        $this->maxRetries = $maxRetries;
        $this->retryDelayMs = $retryDelayMs;
        $this->logger = $logger ?? new NullLogger();
    }

    public function addProvider(Provider $provider): self
    {
        $this->providers[$provider->name()] = $provider;

        return $this;
    }

    /**
     * Try providers in order; on failure retry each with linear backoff, then fall through.
     *
     * @param  list<string>  $chain  provider names in priority order
     */
    public function chat(array $chain, ChatRequest $request): ChatResponse
    {
        if ($chain === []) {
            throw new RelayException('Provider chain must not be empty.');
        }

        $lastError = null;

        foreach ($chain as $name) {
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

            for ($attempt = 0; $attempt <= $this->maxRetries; $attempt++) {
                $startedAt = microtime(true);

                try {
                    $response = $provider->chat($request);
                    $this->logger->info('relay.chat.ok', [
                        'provider' => $name,
                        'model' => $request->model,
                        'attempt' => $attempt + 1,
                        'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                        'usage' => $response->usage?->totalTokens,
                    ]);

                    return $response;
                } catch (\Throwable $e) {
                    $lastError = $e;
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

        throw new RelayException('All providers failed.', previous: $lastError);
    }

    /**
     * Streaming variant of {@see chat()} with the same retry and fallback chain.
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

        foreach ($chain as $name) {
            $provider = $this->providers[$name] ?? null;
            if ($provider === null) {
                throw new RelayException(sprintf('Provider "%s" is not registered.', $name));
            }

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

                $this->logger->info('relay.stream.ok', [
                    'provider' => $name,
                    'model' => $request->model,
                    'attempt' => $attempt + 1,
                    'ttfb_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                ]);

                yield $first;
                $gen->next();
                yield from $gen;

                return;
            }
        }

        throw new RelayException('All providers failed before streaming started.', previous: $lastError);
    }
}
