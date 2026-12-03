<?php

declare(strict_types=1);

namespace Relay\Integrations\Hyperf;

/**
 * Shared config lookup for the Hyperf bridges.
 *
 * Tries Hyperf's ConfigInterface first, then the plain "config" container
 * key. Keeping this behind a helper means neither factory declares a hard
 * dependency on hyperf/config at the type level.
 */
final class ConfigReader
{
    /**
     * @param mixed $container
     * @return array<string, mixed>
     */
    public static function read($container): array
    {
        $config = null;

        if (interface_exists(\Hyperf\Contract\ConfigInterface::class)) {
            /** @var mixed $config */
            $config = $container->get(\Hyperf\Contract\ConfigInterface::class);
        }

        if ($config === null && method_exists($container, 'has') && $container->has('config')) {
            /** @var mixed $config */
            $config = $container->get('config');
        }

        if ($config !== null && method_exists($config, 'get')) {
            $value = $config->get('relay', []);

            return is_array($value) ? $value : [];
        }

        return [];
    }
}
