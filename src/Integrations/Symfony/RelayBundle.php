<?php

declare(strict_types=1);

namespace Relay\Integrations\Symfony;

use Symfony\Component\HttpKernel\Bundle\Bundle;

/**
 * Symfony bridge. Register in config/bundles.php:
 *
 *   Relay\Integrations\Symfony\RelayBundle::class => ['all' => true],
 *
 * Then configure in config/packages/relay.yaml (see config/relay.php for the
 * shape). The Relay service is exposed as `Relay\Relay` / alias `relay`.
 *
 * The bundle requires symfony/http-kernel + symfony/dependency-injection
 * (^5.4 || ^6.0 || ^7.0), listed in composer.json "suggest" — the class is
 * only loaded when present.
 */
class RelayBundle extends Bundle
{
}
