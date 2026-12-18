<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;

/**
 * Tests for the support-service setup launcher (examples/support-service/setup.php):
 * listing the 12 provider blocks parsed from env.example, generating .env in
 * non-interactive and interactive (piped stdin) modes, validation and --force.
 */
final class SupportSetupScriptTest extends TestCase
{
    /** @var list<string> */
    private array $tempFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
            @unlink($file.'.bak');
        }
        $this->tempFiles = [];
    }

    private function tempEnvPath(): string
    {
        $path = sys_get_temp_dir().'/relay-setup-test-'.bin2hex(random_bytes(5)).'.env';
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * @param list<string> $args
     * @return array{0: int, 1: string, 2: string} exit code, stdout, stderr
     */
    private function runSetup(array $args, ?string $stdin = null): array
    {
        $env = getenv();
        if (! is_array($env)) {
            $env = [];
        }
        $env['SUPPORT_ENV_FILE'] = __DIR__.'/nonexistent-setup-test.env';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open(
            array_merge([PHP_BINARY, __DIR__.'/../examples/support-service/setup.php'], $args),
            $descriptors,
            $pipes,
            null,
            $env
        );
        self::assertIsResource($process);
        if ($stdin !== null) {
            fwrite($pipes[0], $stdin);
        }
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);

        return [$code, (string) $stdout, (string) $stderr];
    }

    public function testListPrintsAllTwelveProvidersFromEnvExample(): void
    {
        [$code, $stdout, $stderr] = $this->runSetup(['--list']);

        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('env.example 中的 12 家厂商配置', $stdout);
        foreach ([
            'deepseek', 'qwen', 'kimi', 'zhipu', 'siliconflow', 'openai',
            'openrouter', 'ark', 'ollama', 'anthropic', 'gemini', 'azure',
        ] as $id) {
            self::assertStringContainsString('['.$id.']', $stdout, 'missing provider id '.$id);
        }
        self::assertStringContainsString('https://api.deepseek.com/v1', $stdout);
        self::assertStringContainsString('https://dashscope.aliyuncs.com/compatible-mode/v1', $stdout);
        self::assertStringContainsString('Key: 可留空', $stdout, 'ollama needs no key');
        self::assertStringContainsString('Key: 必填', $stdout);
    }

    public function testGenerateDeepSeekEnvNonInteractive(): void
    {
        $path = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=deepseek',
            '--key=sk-unit-test-key',
            '--env-file='.$path,
        ]);

        self::assertSame(0, $code, $stderr);
        self::assertFileExists($path);
        self::assertSame(0600, fileperms($path) & 0777, '.env should be owner-read/write only');
        $content = (string) file_get_contents($path);
        self::assertStringContainsString("LLM_TYPE=openai\n", $content);
        self::assertStringContainsString("LLM_API_KEY=sk-unit-test-key\n", $content);
        self::assertStringContainsString("LLM_BASE_URI=https://api.deepseek.com/v1\n", $content);
        self::assertStringContainsString("LLM_MODEL=deepseek-chat\n", $content);
        self::assertStringContainsString('setup.php 生成', $content);
        self::assertStringContainsString('厂商: DeepSeek', $content);
        self::assertStringNotContainsString('LLM_AZURE', $content);

        self::assertStringContainsString('已生成 .env', $stdout);
        self::assertStringContainsString('sk-***-key', $stdout, 'key is masked in console output');
        self::assertStringNotContainsString('sk-unit-test-key', $stdout, 'raw key must not be echoed');
    }

    public function testOllamaNeedsNoKeyAndAzureUsesResourceAndDeployment(): void
    {
        $ollamaPath = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=ollama',
            '--env-file='.$ollamaPath,
        ]);
        self::assertSame(0, $code, $stderr);
        $ollama = (string) file_get_contents($ollamaPath);
        self::assertStringContainsString("LLM_TYPE=ollama\n", $ollama);
        self::assertStringContainsString("LLM_API_KEY=ollama\n", $ollama);
        self::assertStringContainsString("LLM_BASE_URI=http://127.0.0.1:11434/v1\n", $ollama);
        self::assertStringContainsString("LLM_MODEL=qwen2.5\n", $ollama);

        $azurePath = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=azure',
            '--key=az-unit-key',
            '--azure-resource=unit-resource',
            '--azure-deployment=gpt-4o-unit',
            '--env-file='.$azurePath,
        ]);
        self::assertSame(0, $code, $stderr);
        $azure = (string) file_get_contents($azurePath);
        self::assertStringContainsString("LLM_TYPE=azure\n", $azure);
        self::assertStringContainsString("LLM_AZURE_RESOURCE=unit-resource\n", $azure);
        self::assertStringContainsString("LLM_AZURE_DEPLOYMENT=gpt-4o-unit\n", $azure);
        self::assertStringContainsString("LLM_AZURE_API_VERSION=2024-10-21\n", $azure);
        self::assertStringContainsString("LLM_MODEL=gpt-4o-unit\n", $azure, 'model defaults to the deployment');
        self::assertStringNotContainsString("LLM_BASE_URI=", $azure);
        self::assertStringNotContainsString('my-resource', $azure, 'template placeholder must be replaced');
    }

    public function testPlaceholderModelRequiresModelOverrideForArk(): void
    {
        $path = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=ark',
            '--key=ark-unit-key',
            '--env-file='.$path,
        ]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--model', $stderr);
        self::assertFileDoesNotExist($path);

        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=ark',
            '--key=ark-unit-key',
            '--model=ep-2025-unit',
            '--env-file='.$path,
        ]);
        self::assertSame(0, $code, $stderr);
        $ark = (string) file_get_contents($path);
        self::assertStringContainsString("LLM_BASE_URI=https://ark.cn-beijing.volces.com/api/v3\n", $ark);
        self::assertStringContainsString("LLM_MODEL=ep-2025-unit\n", $ark);
    }

    public function testMissingKeyAndExistingFileRequiresForce(): void
    {
        $path = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=qwen',
            '--env-file='.$path,
        ]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--key', $stderr);
        self::assertFileDoesNotExist($path);

        // Placeholder keys are rejected too.
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=qwen',
            '--key=sk-xxx',
            '--env-file='.$path,
        ]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--key', $stderr);

        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=deepseek',
            '--key=sk-first-unit-key',
            '--env-file='.$path,
        ]);
        self::assertSame(0, $code, $stderr);
        $first = (string) file_get_contents($path);
        self::assertStringContainsString('LLM_MODEL=deepseek-chat', $first);

        // Existing file is not overwritten without --force.
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=qwen',
            '--key=sk-second-unit-key',
            '--env-file='.$path,
        ]);
        self::assertSame(1, $code);
        self::assertStringContainsString('--force', $stderr);
        self::assertSame($first, (string) file_get_contents($path), 'existing .env must stay untouched');

        // --force overwrites.
        [$code, $stdout, $stderr] = $this->runSetup([
            '--provider=qwen',
            '--key=sk-second-unit-key',
            '--force',
            '--env-file='.$path,
        ]);
        self::assertSame(0, $code, $stderr);
        $second = (string) file_get_contents($path);
        self::assertStringContainsString('LLM_MODEL=qwen-plus', $second);
        self::assertStringContainsString('https://dashscope.aliyuncs.com/compatible-mode/v1', $second);
    }

    public function testInteractivePipedInputGeneratesEnv(): void
    {
        $path = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup(
            ['--env-file='.$path, '--no-start'],
            "1\nsk-interactive-unit-key\n"
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('env.example 中的 12 家厂商配置', $stdout);
        self::assertStringContainsString('请选择厂商编号或 id', $stdout);
        self::assertStringContainsString('已选择 [1]', $stdout);
        $content = (string) file_get_contents($path);
        self::assertStringContainsString("LLM_API_KEY=sk-interactive-unit-key\n", $content);
        self::assertStringContainsString("LLM_MODEL=deepseek-chat\n", $content);

        // Azure flow prompts for key, resource name and deployment.
        $azurePath = $this->tempEnvPath();
        [$code, $stdout, $stderr] = $this->runSetup(
            ['--env-file='.$azurePath, '--no-start'],
            "12\naz-interactive-key\nunit-resource\nunit-deploy\n"
        );
        self::assertSame(0, $code, $stderr);
        self::assertStringContainsString('Azure 资源名', $stdout);
        self::assertStringContainsString('Azure 部署名', $stdout);
        $azure = (string) file_get_contents($azurePath);
        self::assertStringContainsString("LLM_API_KEY=az-interactive-key\n", $azure);
        self::assertStringContainsString("LLM_AZURE_RESOURCE=unit-resource\n", $azure);
        self::assertStringContainsString("LLM_AZURE_DEPLOYMENT=unit-deploy\n", $azure);
        self::assertStringContainsString("LLM_MODEL=unit-deploy\n", $azure);
    }
}
