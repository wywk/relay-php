<?php

declare(strict_types=1);

namespace Relay\Integrations\Symfony\DependencyInjection;

use Relay\AI;
use Relay\Relay;
use Relay\RelayFactory;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\DependencyInjection\Extension;

/**
 * Registers Relay from config/packages/relay.yaml:
 *
 *   relay:
 *     providers:
 *       - { name: deepseek, api_key: '%env(DEEPSEEK_API_KEY)%', base_uri: 'https://api.deepseek.com/v1' }
 *       - { name: qwen, api_key: '%env(DASHSCOPE_API_KEY)%', base_uri: '...' }
 *     chain: [deepseek, qwen]
 *     max_retries: 2
 *     retry_delay_ms: 300
 *     failure_threshold: 3
 *     reset_timeout_ms: 60000
 *     timeout: 30
 *
 * Note: event hooks (on_retry / on_fallback) and a PSR-3 logger are runtime
 * objects — configure them with a compiler pass or a decorator instead.
 *
 * Requires symfony/http-kernel + symfony/dependency-injection + symfony/config
 * (see composer.json "suggest").
 */
class RelayExtension extends Extension
{
    public function load(array $configs, ContainerBuilder $container): void
    {
        $config = self::mergeConfigs($configs);

        $definition = $container->register(Relay::class, Relay::class);
        $definition->setFactory([RelayFactory::class, 'fromArray']);
        $definition->addArgument($config);
        $definition->setPublic(true);

        $container->setAlias('relay', Relay::class)->setPublic(true);

        // High-level facade: same config, optional 'model' key as default.
        $aiDefinition = $container->register(AI::class, AI::class);
        $aiDefinition->setFactory([AI::class, 'make']);
        $aiDefinition->addArgument($config);
        $aiDefinition->setPublic(true);

        $container->setAlias('relay.ai', AI::class)->setPublic(true);
    }

    public function getConfiguration(array $config, ContainerBuilder $container): ?ConfigurationInterface
    {
        return new RelayConfiguration();
    }

    /**
     * Merge bundle config arrays recursively (mirrors processConfiguration
     * output for the flat schema we support, without a hard symfony/config
     * requirement in the runtime path).
     *
     * @param list<array<string, mixed>> $configs
     * @return array<string, mixed>
     */
    private static function mergeConfigs(array $configs): array
    {
        $merged = [];
        foreach ($configs as $sub) {
            if (! is_array($sub)) {
                continue;
            }
            foreach ($sub as $key => $value) {
                if (isset($merged[$key]) && is_array($merged[$key]) && is_array($value)) {
                    $merged[$key] = array_replace_recursive($merged[$key], $value);
                } else {
                    $merged[$key] = $value;
                }
            }
        }

        return $merged;
    }
}

/**
 * Validates the relay config tree (used when symfony/config is available).
 */
class RelayConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $treeBuilder = new TreeBuilder('relay');

        /** @var ArrayNodeDefinition $root */
        $root = $treeBuilder->getRootNode();
        $root->children()
            ->arrayNode('providers')->isRequired()->requiresAtLeastOneElement()->arrayPrototype()
                ->children()
                    ->scalarNode('name')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('api_key')->isRequired()->cannotBeEmpty()->end()
                    ->scalarNode('base_uri')->isRequired()->cannotBeEmpty()->end()
                ->end()
            ->end()->end()
            ->arrayNode('chain')->scalarPrototype()->end()
            ->end()
            ->scalarNode('model')->end()
            ->integerNode('max_retries')->min(0)->defaultValue(2)->end()
            ->integerNode('retry_delay_ms')->min(0)->defaultValue(300)->end()
            ->integerNode('failure_threshold')->min(0)->defaultValue(0)->end()
            ->integerNode('reset_timeout_ms')->min(0)->defaultValue(30000)->end()
            ->integerNode('timeout')->min(1)->defaultValue(30)->end()
        ->end();

        return $treeBuilder;
    }
}
