<?php

declare(strict_types=1);

namespace Relay\Integrations\Hyperf;

/**
 * Hyperf auto-discovery entry point.
 *
 * Listed under composer.json "extra.hyperf.config", so a plain
 * `composer require relay-php/relay` is enough: Hyperf picks up the
 * container bindings below and exposes `php bin/hyperf.php vendor:publish
 * --id=relay` for the config file. No manual factory classes in the app.
 */
class ConfigProvider
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                \Relay\Relay::class => RelayFactoryBridge::class,
                \Relay\AI::class => AIFactory::class,
            ],
            'publish' => [
                [
                    'id' => 'relay',
                    'description' => 'Relay LLM gateway configuration.',
                    'source' => dirname(__DIR__, 3).'/config/relay.php',
                    'destination' => BASE_PATH.'/config/autoload/relay.php',
                ],
            ],
        ];
    }
}
