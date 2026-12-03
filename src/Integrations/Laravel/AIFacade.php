<?php

declare(strict_types=1);

namespace Relay\Integrations\Laravel;

use Illuminate\Support\Facades\Facade;

/**
 * Laravel facade over the high-level "relay.ai" container binding.
 *
 *   AIFacade::ask('你好');
 *   AIFacade::chain(['deepseek' => config('services.deepseek.key')]);
 *
 * Requires illuminate/support (see composer.json "suggest").
 */
class AIFacade extends Facade
{
    protected static function getFacadeAccessor()
    {
        return 'relay.ai';
    }
}
