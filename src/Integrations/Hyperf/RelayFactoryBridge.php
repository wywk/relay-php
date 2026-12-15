<?php

declare(strict_types=1);

namespace Relay\Integrations\Hyperf;

use Relay\Relay;
use Relay\RelayFactory;

/**
 * Builds the low-level Relay gateway from Hyperf's config component.
 *
 * Bound automatically by ConfigProvider — resolve it with:
 *
 *   $relay = $container->get(Relay::class);
 *
 * The container type is intentionally untyped so this package keeps working
 * without hyperf/di installed (the class is simply never loaded outside a
 * Hyperf runtime).
 */
class RelayFactoryBridge
{
    public function __invoke($container): Relay
    {
        $config = ConfigReader::read($container);

        return RelayFactory::fromArray($this->withCoroutineHttpClient($config, $container));
    }

    /**
     * In a Hyperf (Swoole coroutine) runtime, inject hyperf/guzzle's
     * coroutine-aware Guzzle client as each provider's HTTP client unless the
     * config explicitly supplies one. GuzzleTransport then drives requests
     * (including streaming) through Swoole's coroutine HTTP handler instead of
     * blocking the worker in CurlTransport.
     *
     * hyperf/guzzle is optional: when it is not installed the config is
     * returned unchanged and providers keep using the built-in cURL transport.
     *
     * @param array<string, mixed> $config
     * @param mixed                $container
     * @return array<string, mixed>
     */
    private function withCoroutineHttpClient(array $config, $container): array
    {
        if (! class_exists('Hyperf\\Guzzle\\ClientFactory') || ! is_object($container) || ! method_exists($container, 'get')) {
            return $config;
        }
        if (! isset($config['providers']) || ! is_array($config['providers'])) {
            return $config;
        }

        try {
            $factory = $container->get('Hyperf\\Guzzle\\ClientFactory');
        } catch (\Throwable $e) {
            return $config;
        }
        if (! is_object($factory) || ! method_exists($factory, 'create')) {
            return $config;
        }

        foreach ($config['providers'] as $index => $provider) {
            if (is_array($provider) && ! isset($provider['client'])) {
                try {
                    $config['providers'][$index]['client'] = $factory->create();
                } catch (\Throwable $e) {
                    // Keep the default transport for this provider.
                }
            }
        }

        return $config;
    }
}
