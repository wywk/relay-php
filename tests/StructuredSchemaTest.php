<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\Relay;
use Relay\StructuredOutput;

final class StructuredSchemaTest extends TestCase
{
    public function testStrictSchemaAddsAdditionalPropertiesRecursively(): void
    {
        $source = $this->nestedSchema();
        $strict = StructuredOutput::strictSchema($source);

        self::assertFalse($strict['additionalProperties']);
        self::assertFalse($strict['properties']['customer']['additionalProperties']);
        self::assertFalse($strict['properties']['items']['items']['additionalProperties']);
        self::assertFalse($strict['properties']['payment']['anyOf'][0]['additionalProperties']);
        self::assertSame(['type' => 'null'], $strict['properties']['payment']['anyOf'][1]);
        self::assertTrue($strict['properties']['meta']['additionalProperties'], 'explicit additionalProperties is preserved');
        self::assertFalse($strict['definitions']['tag']['additionalProperties']);

        // required is untouched unless $requireAllProperties is true.
        self::assertSame(['order_id'], $strict['required']);
        self::assertArrayNotHasKey('required', $strict['properties']['customer']);

        // Non-object schemas pass through unchanged.
        $primitive = ['type' => 'string', 'enum' => ['a', 'b']];
        self::assertSame($primitive, StructuredOutput::strictSchema($primitive));
    }

    public function testRequireAllPropertiesSetsRequiredEverywhere(): void
    {
        $strict = StructuredOutput::strictSchema($this->nestedSchema(), true);

        self::assertSame(['order_id', 'customer', 'items', 'payment', 'meta'], $strict['required']);
        self::assertSame(['name', 'vip'], $strict['properties']['customer']['required']);
        self::assertSame(['sku'], $strict['properties']['items']['items']['required']);
        self::assertSame(['card'], $strict['properties']['payment']['anyOf'][0]['required']);
        self::assertSame(['key'], $strict['definitions']['tag']['required']);
        self::assertSame(['note'], $strict['properties']['meta']['required']);
    }

    public function testStrictSchemaIsIdempotent(): void
    {
        $once = StructuredOutput::strictSchema($this->nestedSchema(), true);
        $twice = StructuredOutput::strictSchema($once, true);
        self::assertSame($once, $twice);
    }

    public function testStrictSchemaWorksEndToEndWithChatJson(): void
    {
        $provider = new StrictSchemaFakeProvider(
            '{"order_id":"A-1001","note":"fragile"}',
            'mock-model'
        );
        $relay = (new Relay(0, 0))->addProvider($provider);

        $schema = StructuredOutput::strictSchema([
            'type' => 'object',
            'properties' => [
                'order_id' => ['type' => 'string'],
                'note' => ['type' => 'string'],
            ],
            'required' => ['order_id'],
        ], true);

        $data = $relay->chatJson(
            ['primary'],
            new ChatRequest('mock-model', [Message::user('提取订单')]),
            $schema
        );

        self::assertSame(['order_id' => 'A-1001', 'note' => 'fragile'], $data);

        $sent = $provider->requests[0]->jsonSchema;
        self::assertNotNull($sent);
        self::assertTrue($sent->strict);
        self::assertFalse($sent->schema['additionalProperties']);
        self::assertSame(['order_id', 'note'], $sent->schema['required']);
    }

    /**
     * @return array<string, mixed>
     */
    private function nestedSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'order_id' => ['type' => 'string'],
                'customer' => [
                    'type' => 'object',
                    'properties' => [
                        'name' => ['type' => 'string'],
                        'vip' => ['type' => 'boolean'],
                    ],
                ],
                'items' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => ['sku' => ['type' => 'string']],
                    ],
                ],
                'payment' => [
                    'anyOf' => [
                        ['type' => 'object', 'properties' => ['card' => ['type' => 'string']]],
                        ['type' => 'null'],
                    ],
                ],
                'meta' => [
                    'type' => 'object',
                    'additionalProperties' => true,
                    'properties' => ['note' => ['type' => 'string']],
                ],
            ],
            'required' => ['order_id'],
            'definitions' => [
                'tag' => [
                    'type' => 'object',
                    'properties' => ['key' => ['type' => 'string']],
                ],
            ],
        ];
    }
}

final class StrictSchemaFakeProvider implements Provider
{
    /** @var list<ChatRequest> */
    public array $requests = [];

    /** @var string */
    private string $content;

    /** @var string */
    private string $model;

    public function __construct(string $content, string $model)
    {
        $this->content = $content;
        $this->model = $model;
    }

    public function name(): string
    {
        return 'primary';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;

        return new ChatResponse($this->content, $this->model, 'primary', null, null, [], 'stop');
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', 'stop', null, 'primary');
    }
}
