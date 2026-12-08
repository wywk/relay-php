<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Repair\JsonRepairer;

final class JsonRepairTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $schema = [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'age' => ['type' => 'integer'],
        ],
        'required' => ['name', 'age'],
    ];

    // ---- JsonRepairer unit ----------------------------------------------------

    public function testCleanStripsProseBeforeAndAfterJson(): void
    {
        $cleaned = JsonRepairer::clean('Sure! Here is the result: {"a": 1} hope it helps');
        self::assertSame('{"a": 1}', $cleaned);
    }

    public function testCleanStripsMarkdownFence(): void
    {
        $cleaned = JsonRepairer::clean("```json\n{\"a\": 1}\n```");
        self::assertSame('{"a": 1}', $cleaned);
    }

    public function testCleanRemovesTrailingCommasOutsideStrings(): void
    {
        $cleaned = JsonRepairer::clean('{"a": 1, "b": [1, 2,], }');
        self::assertSame('{"a": 1, "b": [1, 2] }', $cleaned);
        // Trailing comma must have been dropped: re-decoding works.
        self::assertIsArray(json_decode($cleaned, true));
    }

    public function testCleanPreservesCommasInsideStrings(): void
    {
        $cleaned = JsonRepairer::clean('{"note": "a, b,", "n": 1}');
        self::assertSame('{"note": "a, b,", "n": 1}', $cleaned);
        self::assertSame(['note' => 'a, b,', 'n' => 1], json_decode($cleaned, true));
    }

    public function testCleanStripsCommentsWhenEnabled(): void
    {
        $input = "{\n  // explanation\n  \"a\": 1 /* trailing */\n}";
        $cleaned = JsonRepairer::clean($input, ['strip_comments' => true]);
        self::assertSame(['a' => 1], json_decode($cleaned, true));
    }

    public function testNormalizeHandlesBoolAndArrayAndNull(): void
    {
        self::assertNull(JsonRepairer::normalize(false));
        self::assertNull(JsonRepairer::normalize(null));
        self::assertIsArray(JsonRepairer::normalize(true));

        $opts = JsonRepairer::normalize(['max_repair_attempts' => 3, 'trailing_commas' => false]);
        self::assertSame(3, $opts['max_repair_attempts']);
        self::assertFalse($opts['trailing_commas']);
        self::assertTrue($opts['repair_prompt']);
    }

    // ---- Relay integration ----------------------------------------------------

    public function testRepairDisabledPreservesLegacyFailure(): void
    {
        $mock = new MockHandler([
            $this->response('not json at all'),
            $this->response('not json at all'),
        ]);
        $relay = new Relay(1, 0);
        $relay->addProvider($this->provider($mock));

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('All providers failed to produce schema-valid JSON.');
        $relay->chatJson(['deepseek'], $this->request(), $this->schema);
    }

    public function testLocalCleanSalvagesWithoutModelCall(): void
    {
        // Single response with a fence + trailing comma; repair must fix it
        // locally without a second model call (mock has only one entry).
        $mock = new MockHandler([
            $this->response("```json\n{\"name\": \"Alice\", \"age\": 30,}\n```"),
        ]);
        $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, true);
        $relay->addProvider($this->provider($mock));

        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        self::assertSame('Alice', $data['name']);
        self::assertSame(30, $data['age']);
        self::assertCount(0, $mock, 'no extra model call was made');
    }

    public function testRepairPromptReasksModelWhenLocalCleanFails(): void
    {
        // First output is valid JSON but violates the schema (missing age);
        // the second (repair) response is valid.
        $mock = new MockHandler([
            $this->response('{"name": "Alice"}'),
            $this->response('{"name": "Alice", "age": 30}'),
        ]);
        $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, [
            'repair_prompt' => true,
            'max_repair_attempts' => 2,
        ]);
        $relay->addProvider($this->provider($mock));

        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        self::assertSame(30, $data['age']);
        self::assertCount(0, $mock, 'one repair round-trip consumed the second response');
    }

    public function testRepairPromptIncludesErrorAndSchema(): void
    {
        $requests = [];
        $mock = new MockHandler([
            $this->response('{"name": "Alice"}'),          // violates schema
            $this->response('{"name": "Bob", "age": 25}'), // valid
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(\GuzzleHttp\Middleware::history($requests));

        $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, true);
        $relay->addProvider(new OpenAICompatibleProvider(
            'deepseek',
            'k',
            'https://a.example.com/v1',
            new Client(['handler' => $stack])
        ));

        $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        self::assertCount(2, $requests, 'initial call + one repair call');
        $body = json_decode((string) $requests[1]['request']->getBody(), true);
        $text = json_encode($body['messages'], JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('not valid JSON', $text);
        self::assertStringContainsString('missing required property', $text);
    }

    public function testRepairExhaustionFallsThroughToNextProvider(): void
    {
        $primary = new MockHandler([
            $this->response('{"name": "Alice"}'), // invalid, repair fails
        ]);
        $backup = new MockHandler([
            $this->response('{"name": "Bob", "age": 25}'),
        ]);
        $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, [
            'repair_prompt' => true,
            'max_repair_attempts' => 1,
        ]);
        $relay->addProvider($this->provider($primary, 'primary'));
        $relay->addProvider($this->provider($backup, 'backup'));

        $data = $relay->chatJson(['primary', 'backup'], $this->request(), $this->schema);
        self::assertSame('Bob', $data['name']);
    }

    public function testPerCallOverrideEnablesRepair(): void
    {
        $mock = new MockHandler([
            $this->response("```json\n{\"name\": \"Alice\", \"age\": 30,}\n```"),
        ]);
        // Repair disabled on the instance...
        $relay = new Relay(0, 0);
        $relay->addProvider($this->provider($mock));

        // ...but enabled for this call.
        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema, null, true);
        self::assertSame('Alice', $data['name']);
    }

    public function testRepairIsRecordedInTrace(): void
    {
        $mock = new MockHandler([
            $this->response("```json\n{\"name\": \"Alice\", \"age\": 30,}\n```"),
        ]);
        $relay = new Relay(0, 0, null, 0, 30000, null, null, 0, true);
        $relay->addProvider($this->provider($mock));

        $trace = new CallTrace();
        $relay->chatJson(['deepseek'], $this->request(), $this->schema, $trace);

        $repairs = array_values(array_filter($trace->events, static function (array $e): bool {
            return ($e['type'] ?? '') === 'repair';
        }));
        self::assertNotEmpty($repairs);
        self::assertTrue($repairs[0]['local_clean']);
    }

    public function testFactoryWiresJsonRepair(): void
    {
        $mock = new MockHandler([
            $this->response("Sure: {\"name\": \"Alice\", \"age\": 30,}"),
        ]);
        $config = [
            'providers' => [
                ['name' => 'deepseek', 'api_key' => 'k', 'base_uri' => 'https://a.example.com/v1', 'client' => new Client(['handler' => HandlerStack::create($mock)])],
            ],
            'max_retries' => 0,
            'json_repair' => true,
        ];
        $relay = RelayFactory::fromArray($config);

        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema);
        self::assertSame(30, $data['age']);
    }

    // ---- helpers --------------------------------------------------------------

    private function response(string $content): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10],
        ], JSON_THROW_ON_ERROR));
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('give me a profile')]);
    }

    private function provider(MockHandler $mock, string $name = 'deepseek'): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'k',
            'https://a.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
