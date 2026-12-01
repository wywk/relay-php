<?php

declare(strict_types=1);

namespace Relay\Integrations\Laravel;

use Illuminate\Support\Facades\Facade;

/**
 * Laravel facade over the "relay" container binding.
 *
 *   RelayFacade::chat(['deepseek'], $request);
 *
 * Requires illuminate/support (see composer.json "suggest").
 */
class RelayFacade extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'relay';
    }
}
