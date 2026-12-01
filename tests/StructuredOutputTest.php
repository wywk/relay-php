<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Relay\DTO\ChatRequest;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Exceptions\SchemaViolationException;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\StructuredOutput;

final class StructuredOutputTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $schema = [
        'type' => 'object',
        'properties' => [
            'name' => ['type' => 'string'],
            'age' => ['type' => 'integer'],
            'tags' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
            ],
            'role' => ['type' => 'string', 'enum' => ['admin', 'member']],
        ],
        'required' => ['name', 'age'],
    ];

    public function testJsonSchemaSerializesToResponseFormat(): void
    {
        $jsonSchema = new JsonSchema('user_profile', ['type' => 'object']);

        self::assertSame([
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'user_profile',
                'schema' => ['type' => 'object'],
                'strict' => true,
            ],
        ], $jsonSchema->toResponseFormat());

        self::assertSame([
            'type' => 'json_schema',
            'json_schema' => [
                'name' => 'user_profile',
                'schema' => ['type' => 'object'],
                'strict' => false,
            ],
        ], (new JsonSchema('user_profile', ['type' => 'object'], false))->toResponseFormat());
    }

    public function testRequestIncludesResponseFormatWhenSchemaAttached(): void
    {
        $request = new ChatRequest(
            'deepseek-chat',
            [Message::user('hi')],
            null,
            null,
            null,
            new JsonSchema('user_profile', ['type' => 'object'])
        );

        self::assertArrayHasKey('response_format', $request->toArray());
        self::assertSame('json_schema', $request->toArray()['response_format']['type']);
    }

    public function testValidatorAcceptsValidPayload(): void
    {
        StructuredOutput::validate([
            'name' => 'Alice',
            'age' => 30,
            'tags' => ['a', 'b'],
            'role' => 'admin',
        ], $this->schema);

        // Missing optional properties is fine.
        StructuredOutput::validate(['name' => 'Alice', 'age' => 30], $this->schema);

        self::addToAssertionCount(2);
    }

    public function testValidatorRejectsMissingRequired(): void
    {
        try {
            StructuredOutput::validate(['name' => 'Alice'], $this->schema);
            self::fail('Expected SchemaViolationException.');
        } catch (SchemaViolationException $e) {
            self::assertSame('$.age', $e->path);
            self::assertStringContainsString('missing required property "age"', $e->getMessage());
        }
    }

    public function testValidatorRejectsWrongType(): void
    {
        try {
            StructuredOutput::validate(['name' => 'Alice', 'age' => 'thirty'], $this->schema);
            self::fail('Expected SchemaViolationException.');
        } catch (SchemaViolationException $e) {
            self::assertSame('$.age', $e->path);
            self::assertStringContainsString('expected type integer', $e->getMessage());
        }
    }

    public function testValidatorRejectsEnumViolation(): void
    {
        try {
            StructuredOutput::validate([
                'name' => 'Alice',
                'age' => 30,
                'role' => 'superadmin',
            ], $this->schema);
            self::fail('Expected SchemaViolationException.');
        } catch (SchemaViolationException $e) {
            self::assertStringContainsString('enum', $e->getMessage());
        }
    }

    public function testValidatorRejectsInvalidArrayItems(): void
    {
        try {
            StructuredOutput::validate([
                'name' => 'Alice',
                'age' => 30,
                'tags' => ['ok', 42],
            ], $this->schema);
            self::fail('Expected SchemaViolationException.');
        } catch (SchemaViolationException $e) {
            self::assertSame('$.tags[1]', $e->path);
        }
    }

    public function testValidatorRejectsNonObjectRoot(): void
    {
        try {
            StructuredOutput::validate('just a string', $this->schema);
            self::fail('Expected SchemaViolationException.');
        } catch (SchemaViolationException $e) {
            self::assertSame('$', $e->path);
        }
    }

    public function testDecodeContentHandlesPlainAndFencedJson(): void
    {
        $plain = StructuredOutput::decodeContent('{"a": 1}');
        self::assertSame(['a' => 1], $plain);

        $fenced = StructuredOutput::decodeContent("```json\n{\"a\": 2}\n```");
        self::assertSame(['a' => 2], $fenced);

        try {
            StructuredOutput::decodeContent('not json at all');
            self::fail('Expected SchemaViolationException for invalid JSON.');
        } catch (SchemaViolationException $e) {
            self::assertStringContainsString('not valid JSON', $e->getMessage());
        }
    }

    public function testChatJsonValidatesAndReturnsDecodedData(): void
    {
        $mock = new MockHandler([
            $this->jsonResponse('{"name": "Alice", "age": 30, "role": "admin"}'),
        ]);

        $relay = new Relay();
        $relay->addProvider($this->provider('deepseek', $mock));

        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        self::assertSame('Alice', $data['name']);
        self::assertSame(30, $data['age']);
    }

    public function testChatJsonRetriesOnSchemaViolation(): void
    {
        $mock = new MockHandler([
            // First response violates the schema (missing age), second is valid.
            $this->jsonResponse('{"name": "Alice"}'),
            $this->jsonResponse('{"name": "Alice", "age": 30}'),
        ]);

        $relay = new Relay(1, 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        $data = $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        self::assertSame(30, $data['age']);
        self::assertSame(0, count($mock), 'retry consumed the queued response');
    }

    public function testChatJsonFallsBackToNextProviderOnInvalidJson(): void
    {
        $primary = new MockHandler([
            $this->jsonResponse('this is not json'),
        ]);
        $backup = new MockHandler([
            $this->jsonResponse('{"name": "Bob", "age": 25}'),
        ]);

        $relay = new Relay(0, 0);
        $relay->addProvider($this->provider('primary', $primary));
        $relay->addProvider($this->provider('backup', $backup));

        $data = $relay->chatJson(['primary', 'backup'], $this->request(), $this->schema);

        self::assertSame('Bob', $data['name']);
    }

    public function testChatJsonThrowsWhenAllResponsesViolateSchema(): void
    {
        $mock = new MockHandler([
            $this->jsonResponse('{"name": "Alice"}'),
            $this->jsonResponse('{"name": "Alice"}'),
        ]);

        $relay = new Relay(1, 0);
        $relay->addProvider($this->provider('deepseek', $mock));

        try {
            $relay->chatJson(['deepseek'], $this->request(), $this->schema);
            self::fail('Expected RelayException.');
        } catch (RelayException $e) {
            self::assertSame('All providers failed to produce schema-valid JSON.', $e->getMessage());
        }
    }

    public function testChatJsonSendsResponseFormatPayload(): void
    {
        $requests = [];
        $mock = new MockHandler([
            $this->jsonResponse('{"name": "Alice", "age": 30}'),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));

        $relay = new Relay();
        $relay->addProvider(new OpenAICompatibleProvider(
            'deepseek',
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => $stack])
        ));

        $relay->chatJson(['deepseek'], $this->request(), $this->schema);

        /** @var RequestInterface $sent */
        $sent = $requests[0]['request'];
        $body = json_decode((string) $sent->getBody(), true);

        self::assertArrayHasKey('response_format', $body);
        self::assertSame('json_schema', $body['response_format']['type']);
        self::assertSame($this->schema, $body['response_format']['json_schema']['schema']);
        self::assertTrue($body['response_format']['json_schema']['strict']);
    }

    /**
     * @param string $content raw JSON text used as the model message content
     */
    private function jsonResponse(string $content): Response
    {
        return new Response(200, [], json_encode([
            'model' => 'deepseek-chat',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => 10],
        ], JSON_THROW_ON_ERROR));
    }

    private function request(): ChatRequest
    {
        return new ChatRequest('deepseek-chat', [Message::user('give me a user profile')]);
    }

    private function provider(string $name, MockHandler $mock): OpenAICompatibleProvider
    {
        return new OpenAICompatibleProvider(
            $name,
            'test-key',
            'https://api.example.com/v1',
            new Client(['handler' => HandlerStack::create($mock)])
        );
    }
}
