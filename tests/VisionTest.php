<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\ImagePart;
use Relay\DTO\Message;
use Relay\Exceptions\RelayException;
use Relay\Prompt;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\OpenAICompatibleProvider;

final class VisionTest extends TestCase
{
    // ---------- ImagePart sources ----------

    public function testFromBase64RendersBothProtocols(): void
    {
        $part = ImagePart::fromBase64('aGVsbG8=', 'image/png');
        self::assertSame('base64', $part->kind());
        self::assertSame('image/png', $part->mediaType());
        self::assertSame(
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,aGVsbG8=']],
            $part->toOpenAIArray()
        );
        self::assertSame(
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/png', 'data' => 'aGVsbG8=']],
            $part->toAnthropicArray()
        );
    }

    public function testFromUrlRendersUrlSource(): void
    {
        $part = ImagePart::fromUrl('https://example.com/a.jpg');
        self::assertSame('url', $part->kind());
        self::assertSame('', $part->mediaType());
        self::assertSame(
            ['type' => 'image_url', 'image_url' => ['url' => 'https://example.com/a.jpg']],
            $part->toOpenAIArray()
        );
        self::assertSame(
            ['type' => 'image', 'source' => ['type' => 'url', 'url' => 'https://example.com/a.jpg']],
            $part->toAnthropicArray()
        );
    }

    public function testFromDataUriParsesTypeAndPayload(): void
    {
        $part = ImagePart::fromDataUri('data:image/webp;base64,AAAA');
        self::assertSame('image/webp', $part->mediaType());
        self::assertSame('AAAA', $part->toAnthropicArray()['source']['data']);
    }

    public function testFromPathInfersMediaTypeFromExtension(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'relayimg').'.png';
        file_put_contents($path, 'PNGDATA');
        try {
            $part = ImagePart::fromPath($path);
            self::assertSame('image/png', $part->mediaType());
            self::assertSame(base64_encode('PNGDATA'), $part->toAnthropicArray()['source']['data']);
        } finally {
            @unlink($path);
        }
    }

    public function testFromPathAllowsExplicitMediaTypeOverride(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'relayimg').'.bin';
        file_put_contents($path, 'X');
        try {
            $part = ImagePart::fromPath($path, 'image/jpeg');
            self::assertSame('image/jpeg', $part->mediaType());
        } finally {
            @unlink($path);
        }
    }

    public function testFromPathRejectsUnknownExtensionWithoutOverride(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'relayimg').'.xyz';
        file_put_contents($path, 'X');
        try {
            $this->expectException(RelayException::class);
            ImagePart::fromPath($path);
        } finally {
            @unlink($path);
        }
    }

    public function testFromPathRejectsMissingFile(): void
    {
        $this->expectException(RelayException::class);
        ImagePart::fromPath('/no/such/file.png');
    }

    public function testInvalidSourcesAreRejected(): void
    {
        foreach (['fromBase64', 'fromUrl', 'fromDataUri'] as $method) {
            try {
                if ($method === 'fromBase64') {
                    ImagePart::fromBase64('', 'image/png');
                } elseif ($method === 'fromUrl') {
                    ImagePart::fromUrl('ftp://example.com/a.png');
                } else {
                    ImagePart::fromDataUri('not-a-data-uri');
                }
                self::fail($method.' should have thrown');
            } catch (RelayException $e) {
                self::assertNotEmpty($e->getMessage());
            }
        }
    }

    // ---------- Message rendering ----------

    public function testMessageWithImagesUsesOpenAIContentBlocks(): void
    {
        $msg = Message::withImages('describe', [ImagePart::fromBase64('QQ==', 'image/png')]);
        self::assertSame([
            'role' => 'user',
            'content' => [
                ['type' => 'text', 'text' => 'describe'],
                ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,QQ==']],
            ],
        ], $msg->toArray());
    }

    public function testPlainMessageStillUsesStringContent(): void
    {
        self::assertSame(['role' => 'user', 'content' => 'hello'], Message::user('hello')->toArray());
    }

    public function testPromptImageBuildsRequest(): void
    {
        $req = Prompt::image(
            'gpt-4o',
            'what is this?',
            [ImagePart::fromUrl('https://example.com/a.png')],
            'Be brief.',
            0.3
        );
        self::assertInstanceOf(ChatRequest::class, $req);
        self::assertSame('gpt-4o', $req->model);
        self::assertCount(2, $req->messages);
        self::assertSame('system', $req->messages[0]->role);
        self::assertCount(2, $req->messages[1]->toArray()['content']);
        self::assertSame(0.3, $req->temperature);
    }

    // ---------- Provider payloads ----------

    public function testAnthropicProviderBuildsImageBlocks(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'msg_x',
                'model' => 'claude-3-5-sonnet',
                'content' => [['type' => 'text', 'text' => 'ok']],
                'usage' => ['input_tokens' => 5, 'output_tokens' => 2],
            ])),
        ]));
        $stack->push(Middleware::history($history));
        $provider = new AnthropicProvider(
            'anthropic',
            'sk-ant-test',
            'https://api.anthropic.com/v1',
            new Client(['handler' => $stack])
        );

        $provider->chat(Prompt::image(
            'claude-3-5-sonnet',
            'what is this?',
            [ImagePart::fromBase64('QQ==', 'image/jpeg')],
            'Be brief.'
        ));

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame([
            ['type' => 'text', 'text' => 'what is this?'],
            ['type' => 'image', 'source' => ['type' => 'base64', 'media_type' => 'image/jpeg', 'data' => 'QQ==']],
        ], $body['messages'][0]['content']);
        self::assertSame('Be brief.', $body['system']);
    }

    public function testOpenAIProviderBuildsImageUrlBlocks(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'chatcmpl-x',
                'object' => 'chat.completion',
                'model' => 'gpt-4o',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => 'ok'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
            ])),
        ]));
        $stack->push(Middleware::history($history));
        $provider = new OpenAICompatibleProvider(
            'openai',
            'sk-test',
            'https://api.openai.com/v1',
            new Client(['handler' => $stack])
        );

        $provider->chat(Prompt::image(
            'gpt-4o',
            'what is this?',
            [ImagePart::fromBase64('QQ==', 'image/png')]
        ));

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('image_url', $body['messages'][0]['content'][1]['type']);
        self::assertSame(
            'data:image/png;base64,QQ==',
            $body['messages'][0]['content'][1]['image_url']['url']
        );
    }

    // ---------- AI facade ----------

    public function testAskVisionUsesDefaultChainAndReturnsText(): void
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler([
            new Response(200, [], json_encode([
                'id' => 'chatcmpl-v',
                'object' => 'chat.completion',
                'model' => 'gpt-4o',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => 'a cat'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 2],
            ])),
        ]));
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $ai = AI::make([
            'providers' => [
                ['name' => 'openai', 'api_key' => 'sk-test', 'base_uri' => 'https://api.openai.com/v1', 'client' => $client],
            ],
            'model' => 'gpt-4o',
        ]);

        $answer = $ai->askVision('what animal?', [ImagePart::fromBase64('QQ==', 'image/png')]);
        self::assertSame('a cat', $answer);

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        self::assertSame('image_url', $body['messages'][0]['content'][1]['type']);
    }

    public function testAskVisionWithoutModelThrows(): void
    {
        $ai = AI::make([
            'providers' => [
                ['name' => 'openai', 'api_key' => 'sk-test', 'base_uri' => 'https://api.openai.com/v1', 'client' => new Client()],
            ],
        ]);
        $this->expectException(RelayException::class);
        $ai->askVision('q', [ImagePart::fromBase64('QQ==', 'image/png')]);
    }
}
