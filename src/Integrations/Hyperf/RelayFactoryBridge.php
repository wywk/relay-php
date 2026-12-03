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
        return RelayFactory::fromArray(ConfigReader::read($container));
    }
}
