<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Integrations\Hyperf\AIFactory;
use Relay\Integrations\Hyperf\ConfigProvider;
use Relay\Integrations\Hyperf\RelayFactoryBridge;
use Relay\Relay;

final class HyperfIntegrationTest extends TestCase
{
    public function testBridgeBuildsRelayFromContainerConfig(): void
    {
        $container = $this->container([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
            'chain' => ['deepseek'],
        ]);

        $relay = (new RelayFactoryBridge())($container);

        self::assertInstanceOf(Relay::class, $relay);
    }

    public function testBridgeBuildsAiWithDefaultModel(): void
    {
        $container = $this->container([
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://api.deepseek.com/v1'],
            ],
            'model' => 'deepseek-chat',
        ]);

        $ai = (new AIFactory())($container);

        self::assertInstanceOf(AI::class, $ai);
        self::assertSame('deepseek-chat', $ai->model());
        self::assertSame(['deepseek'], $ai->chainNames());
    }

    public function testConfigProviderDeclaresBindingsAndPublish(): void
    {
        if (! defined('BASE_PATH')) {
            define('BASE_PATH', sys_get_temp_dir());
        }

        $config = (new ConfigProvider())();

        self::assertSame(RelayFactoryBridge::class, $config['dependencies'][Relay::class]);
        self::assertSame(AIFactory::class, $config['dependencies'][AI::class]);
        self::assertSame('relay', $config['publish'][0]['id']);
        self::assertSame(BASE_PATH.'/config/autoload/relay.php', $config['publish'][0]['destination']);
        self::assertFileExists($config['publish'][0]['source']);
    }

    /**
     * @param array<string, mixed> $relayConfig
     * @return object
     */
    private function container(array $relayConfig)
    {
        return new FakeContainer(['relay' => $relayConfig]);
    }
}

/**
 * Minimal stand-in for Hyperf's container/config, so the bridges can be
 * tested without installing Hyperf itself.
 */
final class FakeContainer
{
    /** @var FakeConfig */
    private FakeConfig $config;

    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        $this->config = new FakeConfig($data);
    }

    public function has(string $id): bool
    {
        return $id === 'config';
    }

    public function get(string $id)
    {
        return $id === 'config' ? $this->config : null;
    }
}

final class FakeConfig
{
    /** @var array<string, mixed> */
    private array $data;

    /** @param array<string, mixed> $data */
    public function __construct(array $data)
    {
        $this->data = $data;
    }

    public function get(string $key, $default = null)
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }
}
