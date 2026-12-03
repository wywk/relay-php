<?php

declare(strict_types=1);

namespace Relay\Integrations\Laravel;

use Illuminate\Support\ServiceProvider;
use Relay\AI;
use Relay\Retrieval\LaravelCacheStore;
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
 * Retrieval cache (RAG): configure `relay.retrieval_cache` with at least an
 * `inner` retriever, and the cached retriever is auto-wired:
 *
 *   // config/relay.php
 *   'retrieval_cache' => [
 *       'inner' => function (string $query, array $options): array {
 *           return $knowledgeBase->search($query, $options);
 *       },
 *       'store' => 'redis',           // Laravel cache store name (null = default)
 *       'ttl' => 300,
 *   ],
 *
 *   $cached = app('relay.retrieval_cache');   // or app(Relay\Retrieval\CachedRetriever::class)
 *
 * The `store` value names a Laravel cache store (redis / memcached / file /
 * array...), wrapped in LaravelCacheStore — connection settings are reused,
 * nothing extra to install.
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

        // High-level facade: the same config plus an optional 'model' key.
        // Resolve with app(AI::class), app('relay.ai') or AIFacade::ask().
        $this->app->singleton('relay.ai', function ($app) {
            return AI::make($app->make('config')->get('relay', []));
        });
        $this->app->alias('relay.ai', AI::class);

        // Retrieval cache storage: a Laravel cache store (defaults to the
        // app default store; set relay.retrieval_cache.store to 'redis' etc.).
        $this->app->singleton('relay.retrieval_cache.store', function ($app) {
            $storeName = $app->make('config')->get('relay.retrieval_cache.store');

            return new LaravelCacheStore(
                $storeName === null || $storeName === ''
                    ? $app->make('cache')->store()
                    : $app->make('cache')->store((string) $storeName)
            );
        });

        // The configured CachedRetriever, or null when relay.retrieval_cache
        // does not declare an "inner" retriever.
        $this->app->singleton('relay.retrieval_cache', function ($app) {
            $config = $app->make('config')->get('relay.retrieval_cache', []);
            if (! isset($config['inner'])) {
                return null;
            }
            if (! isset($config['store']) || $config['store'] === null || is_string($config['store'])) {
                $config['store'] = $app->make('relay.retrieval_cache.store');
            }

            return RelayFactory::cachedRetriever($config);
        });
        $this->app->alias('relay.retrieval_cache', \Relay\Retrieval\CachedRetriever::class);
    }

    public function provides(): array
    {
        return ['relay', Relay::class, 'relay.ai', AI::class, 'relay.retrieval_cache.store', 'relay.retrieval_cache'];
    }

    private function defaultConfigPath(): string
    {
        return dirname(__DIR__, 3).'/config/relay.php';
    }
}
