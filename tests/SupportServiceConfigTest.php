<?php

declare(strict_types=1);

namespace Relay\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/../examples/support-service/app.php';

/**
 * Tests for the support-service example's real-model configuration builder
 * (.env loading, provider type mapping and validation). No network calls.
 */
final class SupportServiceConfigTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /** @var list<string> */
    private array $envNames = [
        'LLM_TYPE',
        'LLM_API_KEY',
        'DEEPSEEK_API_KEY',
        'LLM_BASE_URI',
        'LLM_MODEL',
        'LLM_TIMEOUT',
        'LLM_MAX_RETRIES',
        'LLM_HEADERS',
        'LLM_AZURE_RESOURCE',
        'LLM_AZURE_DEPLOYMENT',
        'LLM_AZURE_API_VERSION',
        'SUPPORT_OFFLINE',
        'SUPPORT_ENV_FILE',
    ];

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        foreach ($this->envNames as $name) {
            $value = getenv($name);
            $this->savedEnv[$name] = $value;
            putenv($name);
        }
        // Point .env at a path that does not exist by default so a developer's
        // local examples/support-service/.env can never affect the tests.
        putenv('SUPPORT_ENV_FILE='.__DIR__.'/.nonexistent-'.bin2hex(random_bytes(4)).'.env');
    }

    protected function tearDown(): void
    {
        foreach ($this->envNames as $name) {
            $original = $this->savedEnv[$name] ?? false;
            if ($original === false) {
                putenv($name);
            } else {
                putenv($name.'='.$original);
            }
        }
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        $this->tempFiles = [];
    }

    private function writeEnvFile(string $contents): string
    {
        $path = sys_get_temp_dir().'/relay-support-env-'.bin2hex(random_bytes(5)).'.env';
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function testDemoModeWhenNoKeyIsConfigured(): void
    {
        $config = support_llm_config();
        self::assertSame('demo', $config['mode']);
        self::assertNull($config['ai_config']);
        self::assertSame('support-demo', $config['model']);

        putenv('SUPPORT_OFFLINE=1');
        putenv('LLM_API_KEY=sk-live');
        $offline = support_llm_config();
        self::assertSame('demo', $offline['mode'], 'SUPPORT_OFFLINE=1 forces demo even with a key');
    }

    public function testEnvFileParsingAndProcessEnvPrecedence(): void
    {
        $file = $this->writeEnvFile(<<<'ENV'
# comment line
LLM_TYPE=openai
LLM_API_KEY="sk-file-key"
export LLM_BASE_URI=https://api.example.test/v1
LLM_MODEL=file-model # inline comment
LLM_TIMEOUT=45
LLM_HEADERS={"X-Tenant":"acme","X-Remove":null}
ENV
        );
        putenv('SUPPORT_ENV_FILE='.$file);

        $config = support_llm_config();
        self::assertSame('live', $config['mode']);
        self::assertSame('openai', $config['protocol']);
        self::assertSame('sk-file-key', $config['api_key']);
        self::assertSame('https://api.example.test/v1', $config['base_uri']);
        self::assertSame('file-model', $config['model']);
        self::assertEquals(45.0, $config['timeout']);
        self::assertSame(2, $config['max_retries']);

        $provider = $config['ai_config']['providers'][0];
        self::assertSame('https://api.example.test/v1', $provider['base_uri']);
        self::assertSame(['X-Tenant' => 'acme', 'X-Remove' => null], $provider['headers']);

        // A process environment variable always wins over .env values.
        foreach (['LLM_TYPE', 'LLM_API_KEY', 'LLM_BASE_URI', 'LLM_MODEL', 'LLM_HEADERS', 'LLM_TIMEOUT'] as $name) {
            putenv($name);
        }
        $file2 = $this->writeEnvFile("LLM_API_KEY=sk-file-2\nLLM_MODEL=from-file\n");
        putenv('SUPPORT_ENV_FILE='.$file2);
        putenv('LLM_MODEL=from-process');
        putenv('LLM_API_KEY=sk-process');

        $override = support_llm_config();
        self::assertSame('from-process', $override['model']);
        self::assertSame('sk-process', $override['api_key']);
        self::assertSame('https://api.deepseek.com/v1', $override['base_uri']);
    }

    public function testProviderTypeMapping(): void
    {
        // OpenAI-compatible defaults to DeepSeek.
        putenv('LLM_API_KEY=sk-test');
        $openai = support_llm_config();
        self::assertSame('openai', $openai['protocol']);
        self::assertSame('https://api.deepseek.com/v1', $openai['base_uri']);
        self::assertSame('deepseek-chat', $openai['model']);
        self::assertSame('openai', $openai['ai_config']['providers'][0]['type']);
        self::assertEquals(60.0, $openai['timeout']);
        self::assertSame(2, $openai['max_retries']);

        // Anthropic defaults.
        putenv('LLM_TYPE=anthropic');
        $anthropic = support_llm_config();
        self::assertSame('anthropic', $anthropic['protocol']);
        self::assertSame('https://api.anthropic.com/v1', $anthropic['base_uri']);
        self::assertSame('anthropic', $anthropic['ai_config']['providers'][0]['type']);

        // Gemini defaults + "google" alias.
        putenv('LLM_TYPE=google');
        $gemini = support_llm_config();
        self::assertSame('gemini', $gemini['protocol']);
        self::assertSame('https://generativelanguage.googleapis.com', $gemini['base_uri']);
        self::assertSame('gemini-2.5-flash', $gemini['model']);

        // Azure: resource + deployment -> endpoint derived, model defaults to deployment.
        putenv('LLM_TYPE=azure');
        putenv('LLM_AZURE_RESOURCE=my-resource');
        putenv('LLM_AZURE_DEPLOYMENT=gpt-4o-mini');
        putenv('LLM_AZURE_API_VERSION=2024-10-21');
        $azure = support_llm_config();
        self::assertSame('azure', $azure['protocol']);
        self::assertSame('https://my-resource.openai.azure.com', $azure['base_uri']);
        self::assertSame('gpt-4o-mini', $azure['model']);
        $azureProvider = $azure['ai_config']['providers'][0];
        self::assertSame('azure', $azureProvider['type']);
        self::assertSame('my-resource', $azureProvider['resource']);
        self::assertSame('gpt-4o-mini', $azureProvider['deployment']);
        self::assertSame('2024-10-21', $azureProvider['api_version']);

        // Ollama works without a key.
        foreach (['LLM_TYPE', 'LLM_API_KEY', 'LLM_AZURE_RESOURCE', 'LLM_AZURE_DEPLOYMENT', 'LLM_AZURE_API_VERSION'] as $name) {
            putenv($name);
        }
        putenv('LLM_TYPE=ollama');
        $ollama = support_llm_config();
        self::assertSame('live', $ollama['mode']);
        self::assertSame('ollama', $ollama['protocol']);
        self::assertSame('http://127.0.0.1:11434/v1', $ollama['base_uri']);
        self::assertSame('qwen2.5', $ollama['model']);
        self::assertSame('ollama', $ollama['ai_config']['providers'][0]['api_key']);
    }

    public function testInvalidConfigurationThrowsClearErrors(): void
    {
        putenv('LLM_API_KEY=sk-test');
        putenv('LLM_TYPE=nope');
        $this->assertConfigError('/不支持的 LLM_TYPE/');

        putenv('LLM_TYPE=azure');
        $this->assertConfigError('/LLM_AZURE_RESOURCE/');

        putenv('LLM_AZURE_RESOURCE=res');
        $this->assertConfigError('/LLM_AZURE_DEPLOYMENT/');

        putenv('LLM_TYPE=openai');
        putenv('LLM_HEADERS=not-json');
        $this->assertConfigError('/LLM_HEADERS/');

        putenv('LLM_HEADERS');
        putenv('LLM_TIMEOUT=0');
        putenv('LLM_MAX_RETRIES=-3');
        $config = support_llm_config();
        self::assertEquals(60.0, $config['timeout'], 'non-positive timeout falls back to 60s');
        self::assertSame(0, $config['max_retries'], 'negative retries clamp to 0');
    }

    /**
     * @param string $pattern regex matched against the exception message
     */
    private function assertConfigError(string $pattern): void
    {
        try {
            support_llm_config();
            self::fail('Expected InvalidArgumentException for '.$pattern);
        } catch (InvalidArgumentException $e) {
            self::assertMatchesRegularExpression($pattern, $e->getMessage());
        }
    }

    public function testCheckLlmScriptReportsDemoModeWithExitCodeOne(): void
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }
        $env['SUPPORT_ENV_FILE'] = __DIR__.'/nonexistent-check-llm.env';
        $env['LLM_API_KEY'] = '';
        $env['DEEPSEEK_API_KEY'] = '';
        $env['SUPPORT_OFFLINE'] = '1';

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            [PHP_BINARY, __DIR__.'/../examples/support-service/check-llm.php', '--json'],
            $descriptors,
            $pipes,
            null,
            $env
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame(1, $exitCode, 'offline configuration makes the check exit 1: '.$stderr);
        $decoded = json_decode((string) $stdout, true);
        self::assertIsArray($decoded, 'stdout should be JSON: '.$stdout.' '.$stderr);
        self::assertFalse($decoded['ok']);
        self::assertSame('demo', $decoded['mode']);
        self::assertStringContainsString('env.example', implode(' ', $decoded['hints']));
    }
}
