<?php

declare(strict_types=1);

/**
 * ReliableEmbedder example — fully offline, no API key.
 *
 * Demonstrates:
 *  1. retry on the same provider (429 with Retry-After clamped by max_retry_after_ms);
 *  2. fallback to a second provider when the first keeps failing;
 *  3. the circuit breaker opening after a threshold and skipping the primary.
 *
 * Run with: php examples/reliable-embedder.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Contracts\EmbeddingProvider;
use Relay\DTO\EmbeddingResponse;
use Relay\DTO\Usage;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\ServerException;
use Relay\Providers\ReliableEmbedder;

final class DemoEmbedder implements EmbeddingProvider
{
    /** @var list<EmbeddingResponse|\Throwable> */
    private array $script;

    private string $providerName;

    public int $calls = 0;

    /**
     * @param list<EmbeddingResponse|\Throwable> $script
     */
    public function __construct(string $name, array $script)
    {
        $this->providerName = $name;
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function embed(array $texts): EmbeddingResponse
    {
        $this->calls++;
        if ($this->script === []) {
            throw new \RuntimeException('script exhausted');
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}

function vector(string $provider): EmbeddingResponse
{
    return new EmbeddingResponse([[0.12, 0.34, 0.56]], 'demo-embed', $provider, new Usage(1, 0, 1));
}

echo "== 1. retry with Retry-After (clamped to 50ms) ==\n";
$primary = new DemoEmbedder('primary', [
    new RateLimitException('slow down', 429, null, null, '', 500),
    vector('primary'),
]);
$embedder = new ReliableEmbedder([$primary], [
    'max_retries' => 1,
    'retry_delay_ms' => 10,
    'max_retry_after_ms' => 50,
    'sleep' => static function (int $ms): void {
        echo "  sleep {$ms}ms\n";
    },
    'on_retry' => static function (string $provider, int $attempt, \Throwable $e, int $delayMs): void {
        echo "  retry {$provider} attempt={$attempt} error={$e->getMessage()} delay={$delayMs}ms\n";
    },
]);
$result = $embedder->embed(['hello']);
echo "  provider_used={$result->provider}, calls={$primary->calls}, vector=".json_encode($result->first())."\n\n";

echo "== 2. fallback to backup provider ==\n";
$primary = new DemoEmbedder('primary', [new ServerException('down', 500), new ServerException('down', 500)]);
$backup = new DemoEmbedder('backup', [vector('backup')]);
$embedder = new ReliableEmbedder([$primary, $backup], [
    'max_retries' => 1,
    'retry_delay_ms' => 0,
    'on_fallback' => static function (string $from, ?string $to, \Throwable $e): void {
        echo "  fallback {$from} -> {$to} ({$e->getMessage()})\n";
    },
]);
$result = $embedder->embed(['hello']);
echo "  provider_used={$result->provider}, primary_calls={$primary->calls}, backup_calls={$backup->calls}\n\n";

echo "== 3. circuit breaker opens and skips the primary ==\n";
$primary = new DemoEmbedder('primary', [new ServerException('down', 500), vector('primary')]);
$backup = new DemoEmbedder('backup', [vector('backup'), vector('backup')]);
$embedder = new ReliableEmbedder([$primary, $backup], [
    'max_retries' => 0,
    'failure_threshold' => 1,
    'reset_timeout_ms' => 30000,
]);
echo '  call 1 provider='.$embedder->embed(['a'])->provider."\n";
echo '  call 2 provider='.$embedder->embed(['a'])->provider."\n";
echo "  primary_calls={$primary->calls} (open breaker skipped it), backup_calls={$backup->calls}\n";

echo "\nProduction wiring:\n";
echo "  RelayFactory::embedder([\n";
echo "      'type' => 'reliable',\n";
echo "      'providers' => [['name' => 'primary', ...], ['name' => 'backup', ...]],\n";
echo "      'max_retries' => 2,\n";
echo "      'failure_threshold' => 5,\n";
echo "      'circuit_store' => 'redis',\n";
echo "  ]);\n";
