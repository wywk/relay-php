<?php

declare(strict_types=1);

namespace Relay\Integrations\Hyperf;

use Relay\AI;

/**
 * Builds the high-level AI facade from Hyperf's config component.
 *
 *   $ai = $container->get(AI::class);
 *   echo $ai->ask('你好');
 *
 * The 'model' key in config/autoload/relay.php becomes the default model
 * used by ask() / askStream() / askJson() / askBatch().
 */
class AIFactory
{
    public function __invoke($container): AI
    {
        return AI::make(ConfigReader::read($container));
    }
}
