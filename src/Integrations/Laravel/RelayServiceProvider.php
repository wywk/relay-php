<?php

declare(strict_types=1);

namespace Relay\Integrations\Laravel;

use Illuminate\Support\ServiceProvider;
use Relay\Relay;
use Relay\RelayFactory;

/**
 * Laravel bridge. Auto-discovered via composer.json "extra.laravel.providers".
 *
 * Publish the config with `php artisan vendor:publish --tag=relay-config`,
 * then resolve the gateway from the container:
 *
 *   $relay = app('relay');            // or app(Relay::class)
 *   RelayFacade::chat(['deepseek'], $request);
 *
 * The Laravel bridge requires illuminate/support (^7 || ^8 || ^9 || ^10 || ^11),
 * listed in composer.json "suggest" — the class is only loaded when present.
 */
class RelayServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        if (method_exists($this, 'publishes')) {
            $this->publishes([$this->defaultConfigPath() => config_path('relay.php')], 'relay-config');
        }
    }

    public function register(): void
    {
        if (method_exists($this, 'mergeConfigFrom')) {
            $this->mergeConfigFrom($this->defaultConfigPath(), 'relay');
        }

        $this->app->singleton('relay', function ($app) {
            return RelayFactory::fromArray($app->make('config')->get('relay', []));
        });

        $this->app->alias('relay', Relay::class);
    }

    public function provides(): array
    {
        return ['relay', Relay::class];
    }

    private function defaultConfigPath(): string
    {
        return dirname(__DIR__, 3).'/config/relay.php';
    }
}
