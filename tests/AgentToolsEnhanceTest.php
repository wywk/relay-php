<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\Agent\AgentRunner;
use Relay\Agent\ResultCompressor;
use Relay\Agent\SchemaGenerator;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

final class AgentToolsEnhanceTest extends TestCase
{
    // ---- ResultCompressor -----------------------------------------------------

    public function testCompressLeavesShortOutputUntouched(): void
    {
        self::assertSame('short', ResultCompressor::compress('short', 100));
    }

    public function testCompressCutsPlainTextWithMarker(): void
    {
        $long = str_repeat('a', 500);
        $out = ResultCompressor::compress($long, 100);

        self::assertLessThanOrEqual(100, mb_strlen($out, 'UTF-8'));
        self::assertStringContainsString('[truncated]', $out);
    }

    public function testCompressPreservesJsonStructureAndMarksTruncation(): void
    {
        $json = json_encode(['a' => 1, 'b' => str_repeat('x', 200), 'c' => 3], JSON_THROW_ON_ERROR);
        $out = ResultCompressor::compress($json, 80);
        $decoded = json_decode($out, true);

        self::assertIsArray($decoded);
        // structured fields survive; the oversized value is replaced by a marker
        self::assertSame(1, $decoded['a']);
        self::assertArrayHasKey('b', $decoded);
        self::assertArrayHasKey('__truncated__', $decoded);
    }

    public function testCompressMultibyteDoesNotSplitCharacter(): void
    {
        $text = str_repeat('中', 200); // 200 multibyte chars
        $out = ResultCompressor::compress($text, 30);

        self::assertStringContainsString('[truncated]', $out);
        // valid UTF-8 (no broken byte sequence)
        self::assertTrue(mb_check_encoding($out, 'UTF-8'));
    }

    public function testTruncateFactoryProducesCallable(): void
    {
        $fn = ResultCompressor::truncate(10);
        self::assertSame('hi', $fn('tool', 'hi'));
        self::assertLessThanOrEqual(10, mb_strlen($fn('tool', str_repeat('z', 50)), 'UTF-8'));
    }

    // ---- AgentRunner: result compression -------------------------------------

    public function testMaxResultCharsTrimsToolOutputInLoop(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echoer', 'arguments' => '{}']]),
            $this->chatResponse('done'),
        ]);
        $runner = $this->runner($mock, $history, ['max_result_chars' => 20]);
        $runner->register($this->simpleTool('echoer'), static function (): string {
            return str_repeat('A', 200);
        });

        $result = $runner->run('go');

        self::assertLessThanOrEqual(20, mb_strlen($result->toolResults[0], 'UTF-8'));
        // the trimmed result is what got fed back to the model
        $secondBody = json_decode((string) $history[1]['request']->getBody(), true);
        self::assertLessThanOrEqual(20, mb_strlen($secondBody['messages'][2]['content'], 'UTF-8'));
    }

    public function testCustomResultCompressorOverridesBudget(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'echoer', 'arguments' => '{}']]),
            $this->chatResponse('done'),
        ]);
        $runner = $this->runner($mock, null, [
            'result_compressor' => static function (string $name, string $output): string {
                return 'COMPRESSED('.$name.')';
            },
        ]);
        $runner->register($this->simpleTool('echoer'), static function (): string {
            return 'raw output';
        });

        $result = $runner->run('go');

        self::assertSame(['COMPRESSED(echoer)'], $result->toolResults);
    }

    // ---- AgentRunner: approval hook ------------------------------------------

    public function testApprovalRejectsToolAndFillsRejection(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'danger', 'arguments' => '{"cmd":"rm -rf /"}']]),
            $this->chatResponse('I will not run that.'),
        ]);
        $executed = false;
        $runner = $this->runner($mock, null, [
            'on_approval' => static function (Tool $tool, array $args): bool {
                return false;
            },
        ]);
        $runner->register($this->simpleTool('danger'), static function () use (&$executed): string {
            $executed = true;

            return 'ran';
        });

        $result = $runner->run('删除所有文件');

        self::assertFalse($executed, 'rejected tool must not run');
        self::assertStringContainsString('rejected by the approval policy', $result->toolResults[0]);
        self::assertTrue($result->reachedAnswer());
    }

    public function testApprovalAllowsWhenHookReturnsTrue(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'safe', 'arguments' => '{}']]),
            $this->chatResponse('ok'),
        ]);
        $runner = $this->runner($mock, null, [
            'on_approval' => static function (Tool $tool, array $args): bool {
                return true;
            },
        ]);
        $runner->register($this->simpleTool('safe'), static function (): string {
            return 'ran';
        });

        $result = $runner->run('go');

        self::assertSame(['ran'], $result->toolResults);
    }

    public function testApprovalStringMeansRejectWithReason(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'safe', 'arguments' => '{}']]),
            $this->chatResponse('ok'),
        ]);
        $runner = $this->runner($mock, null, [
            'on_approval' => static function (Tool $tool, array $args): string {
                return 'needs admin approval';
            },
        ]);
        $runner->register($this->simpleTool('safe'), static function (): string {
            return 'ran';
        });

        $result = $runner->run('go');
        self::assertStringContainsString('rejected by the approval policy', $result->toolResults[0]);
    }

    public function testApprovalHookExceptionRejectsSafely(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([['id' => 'c1', 'name' => 'safe', 'arguments' => '{}']]),
            $this->chatResponse('ok'),
        ]);
        $errors = [];
        $runner = $this->runner($mock, null, [
            'on_approval' => static function (Tool $tool, array $args): bool {
                throw new \RuntimeException('policy engine down');
            },
            'on_approval_error' => static function (string $name, \Throwable $e) use (&$errors): void {
                $errors[] = $name;
            },
        ]);
        $runner->register($this->simpleTool('safe'), static function (): string {
            return 'ran';
        });

        $result = $runner->run('go');

        self::assertSame(['safe'], $errors, 'approval error surfaced to the error hook');
        self::assertStringContainsString('rejected by the approval policy', $result->toolResults[0]);
    }

    public function testApprovalAppliesInMixedBatchKeepingOrder(): void
    {
        $mock = new MockHandler([
            $this->toolCallResponse([
                ['id' => 'c1', 'name' => 'safe', 'arguments' => '{}'],
                ['id' => 'c2', 'name' => 'danger', 'arguments' => '{}'],
                ['id' => 'c3', 'name' => 'safe', 'arguments' => '{}'],
            ]),
            $this->chatResponse('done'),
        ]);
        $runner = $this->runner($mock, null, [
            'on_approval' => static function (Tool $tool, array $args): bool {
                return $tool->name !== 'danger';
            },
        ]);
        $runner->register($this->simpleTool('safe'), static function (): string {
            return 'safe-ran';
        });
        $runner->register($this->simpleTool('danger'), static function (): string {
            return 'danger-ran';
        });

        $result = $runner->run('go');

        self::assertCount(3, $result->toolResults);
        self::assertSame('safe-ran', $result->toolResults[0]);
        self::assertStringContainsString('rejected by the approval policy', $result->toolResults[1]);
        self::assertSame('safe-ran', $result->toolResults[2]);
    }

    // ---- SchemaGenerator / Tool::fromCallable --------------------------------

    public function testSchemaGeneratorMapsScalarTypesAndRequired(): void
    {
        $schema = SchemaGenerator::fromCallable(function (string $city, int $days, float $ratio, bool $flag): void {
        });

        self::assertSame('object', $schema['type']);
        self::assertSame('string', $schema['properties']['city']['type']);
        self::assertSame('integer', $schema['properties']['days']['type']);
        self::assertSame('number', $schema['properties']['ratio']['type']);
        self::assertSame('boolean', $schema['properties']['flag']['type']);
        self::assertSame(['city', 'days', 'ratio', 'flag'], $schema['required']);
    }

    public function testSchemaGeneratorMarksOptionalParamsWithDefault(): void
    {
        $schema = SchemaGenerator::fromCallable(function (string $city, int $days = 3): void {
        });

        self::assertSame(['city'], $schema['required']);
        self::assertSame(3, $schema['properties']['days']['default']);
    }

    public function testToolFromCallableBuildsTool(): void
    {
        $tool = Tool::fromCallable('weather', 'Get weather', static function (string $city, int $days = 1): void {
        });

        self::assertSame('weather', $tool->name);
        self::assertSame('object', $tool->parameters['type']);
        self::assertSame(['city'], $tool->parameters['required']);
        self::assertSame(1, $tool->parameters['properties']['days']['default']);
    }

    public function testToolFromCallableExplicitSchemaOverrides(): void
    {
        $explicit = ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']];
        $tool = Tool::fromCallable('t', 'd', static function (): void {
        }, $explicit);

        self::assertSame($explicit, $tool->parameters);
    }

    // ---- helpers --------------------------------------------------------------

    private function simpleTool(string $name): Tool
    {
        return new Tool($name, 'test tool', ['type' => 'object', 'properties' => new \stdClass()]);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function runner(MockHandler $mock, ?\ArrayObject $history = null, array $options = []): AgentRunner
    {
        $stack = HandlerStack::create($mock);
        if ($history !== null) {
            $stack->push(\GuzzleHttp\Middleware::history($history));
        }
        $relay = (new Relay(1, 0))->addProvider(
            new OpenAICompatibleProvider('deepseek', 'sk-test', 'https://api.example.com/v1', new Client(['handler' => $stack]))
        );

        return new AgentRunner($relay, ['deepseek'], 'deepseek-chat', null, $options);
    }

    /**
     * @param list<array<string, string>> $calls
     */
    private function toolCallResponse(array $calls): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [[
                'finish_reason' => 'tool_calls',
                'message' => [
                    'role' => 'assistant',
                    'content' => '',
                    'tool_calls' => array_map(static function (array $c): array {
                        return [
                            'id' => $c['id'],
                            'type' => 'function',
                            'function' => ['name' => $c['name'], 'arguments' => $c['arguments']],
                        ];
                    }, $calls),
                ],
            ]],
        ], JSON_THROW_ON_ERROR));
    }

    private function chatResponse(string $content): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [[
                'finish_reason' => 'stop',
                'message' => ['role' => 'assistant', 'content' => $content],
            ]],
        ], JSON_THROW_ON_ERROR));
    }
}
