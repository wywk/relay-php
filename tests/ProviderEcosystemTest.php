<?php

declare(strict_types=1);

namespace Relay\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\DTO\ChatRequest;
use Relay\DTO\ImagePart;
use Relay\DTO\JsonSchema;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\Exceptions\AuthenticationException;
use Relay\Exceptions\RateLimitException;
use Relay\Exceptions\RelayException;
use Relay\Providers\AnthropicProvider;
use Relay\Providers\GeminiProvider;
use Relay\Providers\OllamaEmbedder;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\RelayFactory;
use Relay\Retrieval\CohereReranker;

final class ProviderEcosystemTest extends TestCase
{
    public function testOpenAICompatibleCustomHeadersMergeOverrideAndRemoveDefaults(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse(['model' => 'm1', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok']]]]),
            new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor(
                "data: {\"choices\":[{\"delta\":{\"content\":\"hi\"},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n"
            )),
            $this->jsonResponse(['model' => 'm1', 'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok2']]]]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $provider = new OpenAICompatibleProvider(
            'gw',
            'sk-test',
            'https://gateway.example/v1',
            $client,
            30.0,
            ['X-Tenant' => 'acme', 'authorization' => 'Token custom']
        );
        $provider->chat(new ChatRequest('m1', [Message::user('hi')]));

        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame('https://gateway.example/v1/chat/completions', (string) $sent->getUri());
        self::assertSame('acme', $sent->getHeaderLine('X-Tenant'));
        self::assertSame('Token custom', $sent->getHeaderLine('Authorization'), 'case-insensitive override');
        self::assertSame(['Token custom'], $sent->getHeader('Authorization'), 'default Authorization not duplicated');
        self::assertSame('application/json', $sent->getHeaderLine('Accept'));

        foreach ($provider->stream(new ChatRequest('m1', [Message::user('hi')])) as $ignored) {
        }
        /** @var \GuzzleHttp\Psr7\Request $streamReq */
        $streamReq = $history[1]['request'];
        self::assertSame('acme', $streamReq->getHeaderLine('X-Tenant'));
        self::assertSame('text/event-stream', $streamReq->getHeaderLine('Accept'));

        $noAuth = new OpenAICompatibleProvider(
            'gw',
            'sk-test',
            'https://gateway.example/v1',
            $client,
            30.0,
            ['Authorization' => null]
        );
        $noAuth->chat(new ChatRequest('m1', [Message::user('hi')]));
        /** @var \GuzzleHttp\Psr7\Request $last */
        $last = $history[2]['request'];
        self::assertFalse($last->hasHeader('Authorization'), 'null removes the default header');
    }

    public function testAnthropicCustomHeadersAndAnthropicVersionOverride(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'id' => 'msg_1',
                'model' => 'claude-3-5-haiku',
                'content' => [['type' => 'text', 'text' => 'ok']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $provider = new AnthropicProvider(
            'claude',
            'sk-ant',
            'https://gateway.example/anthropic/v1',
            new Client(['handler' => $stack]),
            '2023-06-01',
            30.0,
            ['X-Tenant' => 'acme', 'anthropic-version' => '2024-01-01']
        );
        $provider->chat(new ChatRequest('claude-3-5-haiku', [Message::user('hi')]));

        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame('acme', $sent->getHeaderLine('X-Tenant'));
        self::assertSame('2024-01-01', $sent->getHeaderLine('anthropic-version'));
        self::assertSame('sk-ant', $sent->getHeaderLine('x-api-key'));
        self::assertSame('https://gateway.example/anthropic/v1/messages', (string) $sent->getUri());
    }

    public function testAzurePresetBuildsDeploymentUrlApiKeyHeaderAndStreamingUrl(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'azure ok']]],
            ]),
            new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor(
                "data: {\"choices\":[{\"delta\":{\"content\":\"az\"},\"finish_reason\":\"stop\"}]}\n\ndata: [DONE]\n\n"
            )),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'azure',
                'type' => 'azure',
                'api_key' => 'azure-key',
                'resource' => 'my-res',
                'deployment' => 'gpt-4o-mini',
                'api_version' => '2024-10-21',
                'client' => new Client(['handler' => $stack]),
            ]],
        ]);
        $request = new ChatRequest('gpt-4o-mini', [Message::user('hi')]);

        self::assertSame('azure ok', $relay->chat(['azure'], $request)->content);
        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame(
            'https://my-res.openai.azure.com/openai/deployments/gpt-4o-mini/chat/completions?api-version=2024-10-21',
            (string) $sent->getUri()
        );
        self::assertSame('azure-key', $sent->getHeaderLine('api-key'));
        self::assertFalse($sent->hasHeader('Authorization'), 'Azure uses api-key, not Bearer');

        $payload = json_decode((string) $sent->getBody(), true);
        self::assertSame('gpt-4o-mini', $payload['model']);

        foreach ($relay->stream(['azure'], $request) as $ignored) {
        }
        /** @var \GuzzleHttp\Psr7\Request $streamReq */
        $streamReq = $history[1]['request'];
        self::assertSame(
            'https://my-res.openai.azure.com/openai/deployments/gpt-4o-mini/chat/completions?api-version=2024-10-21',
            (string) $streamReq->getUri()
        );
        self::assertSame('azure-key', $streamReq->getHeaderLine('api-key'));
        self::assertTrue(json_decode((string) $streamReq->getBody(), true)['stream']);
    }

    public function testAzureBaseUriFormCustomHeadersAndValidation(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse(['model' => 'm', 'choices' => [['message' => ['content' => 'ok']]]]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'azure',
                'type' => 'azure',
                'api_key' => 'azure-key',
                'base_uri' => 'https://custom.openai.azure.com/openai/deployments/dep2',
                'api_version' => '2025-01-01-preview',
                'headers' => ['X-Tenant' => 'acme'],
                'client' => new Client(['handler' => $stack]),
            ]],
        ]);
        $relay->chat(['azure'], new ChatRequest('m', [Message::user('hi')]));
        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame(
            'https://custom.openai.azure.com/openai/deployments/dep2/chat/completions?api-version=2025-01-01-preview',
            (string) $sent->getUri()
        );
        self::assertSame('acme', $sent->getHeaderLine('X-Tenant'));

        try {
            RelayFactory::fromArray(['providers' => [[
                'name' => 'azure',
                'type' => 'azure',
                'api_key' => 'k',
                'resource' => 'res',
            ]]]);
            self::fail('missing deployment must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('deployment', $e->getMessage());
        }

        try {
            RelayFactory::fromArray(['providers' => [[
                'name' => 'azure',
                'type' => 'azure',
                'api_key' => 'k',
            ]]]);
            self::fail('missing resource/base_uri must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('base_uri', $e->getMessage());
        }
    }

    public function testGeminiChatPayloadToolsAndResponseMapping(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'responseId' => 'resp-1',
                'modelVersion' => 'models/gemini-2.5-flash',
                'candidates' => [[
                    'content' => [
                        'role' => 'model',
                        'parts' => [
                            ['thought' => true, 'text' => '思考中'],
                            ['text' => '你好'],
                            ['text' => '！'],
                            ['functionCall' => ['name' => 'weather', 'args' => ['city' => '北京']]],
                        ],
                    ],
                    'finishReason' => 'STOP',
                ]],
                'usageMetadata' => [
                    'promptTokenCount' => 12,
                    'candidatesTokenCount' => 4,
                    'totalTokenCount' => 18,
                    'cachedContentTokenCount' => 3,
                    'thoughtsTokenCount' => 2,
                ],
            ]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $provider = new GeminiProvider(
            'gemini',
            'gm-key',
            'https://generativelanguage.googleapis.com',
            new Client(['handler' => $stack])
        );

        $tool = new Tool('weather', 'Get weather', [
            'type' => 'object',
            'properties' => ['city' => ['type' => 'string']],
            'required' => ['city'],
        ]);
        $request = new ChatRequest(
            'gemini-2.5-flash',
            [Message::system('Be brief.'), Message::user('北京天气？')],
            0.3,
            100,
            null,
            null,
            [$tool],
            'auto'
        );

        $response = $provider->chat($request);

        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
            (string) $sent->getUri()
        );
        self::assertSame('gm-key', $sent->getHeaderLine('x-goog-api-key'));
        self::assertSame('application/json', $sent->getHeaderLine('Accept'));

        $payload = json_decode((string) $sent->getBody(), true);
        self::assertSame('Be brief.', $payload['systemInstruction']['parts'][0]['text']);
        self::assertSame([
            ['role' => 'user', 'parts' => [['text' => '北京天气？']]],
        ], $payload['contents']);
        self::assertSame(0.3, $payload['generationConfig']['temperature']);
        self::assertSame(100, $payload['generationConfig']['maxOutputTokens']);
        self::assertSame('weather', $payload['tools'][0]['functionDeclarations'][0]['name']);
        self::assertSame('Get weather', $payload['tools'][0]['functionDeclarations'][0]['description']);
        self::assertSame('string', $payload['tools'][0]['functionDeclarations'][0]['parameters']['properties']['city']['type']);
        self::assertArrayNotHasKey('toolConfig', $payload, 'auto tool choice needs no toolConfig');

        self::assertSame('你好！', $response->content);
        self::assertSame('思考中', $response->reasoning);
        self::assertSame('gemini-2.5-flash', $response->model);
        self::assertSame('gemini', $response->provider);
        self::assertSame('resp-1', $response->requestId);
        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('call_1', $response->toolCalls[0]->id);
        self::assertSame('weather', $response->toolCalls[0]->name);
        self::assertSame('{"city":"北京"}', $response->toolCalls[0]->arguments);
        self::assertNotNull($response->usage);
        self::assertSame(12, $response->usage->promptTokens);
        self::assertSame(4, $response->usage->completionTokens);
        self::assertSame(18, $response->usage->totalTokens);
        self::assertSame(3, $response->usage->cachedTokens);
        self::assertSame(2, $response->usage->reasoningTokens);
    }

    public function testGeminiToolHistoryMultimodalJsonSchemaAndToolChoice(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => 'ok']]],
                    'finishReason' => 'STOP',
                ]],
                'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
            ]),
            $this->jsonResponse([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => 'done']]],
                    'finishReason' => 'MAX_TOKENS',
                ]],
                'usageMetadata' => ['promptTokenCount' => 2, 'candidatesTokenCount' => 3, 'totalTokenCount' => 5],
            ]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $provider = new GeminiProvider(
            'gemini',
            'gm-key',
            'https://gemini-proxy.example/v1beta',
            new Client(['handler' => $stack]),
            30.0,
            ['X-Tenant' => 'acme']
        );

        $schema = new JsonSchema('result', [
            'type' => 'object',
            'properties' => ['answer' => ['type' => 'string']],
            'required' => ['answer'],
        ]);
        $tool = new Tool('weather', 'Get weather', ['type' => 'object', 'properties' => []]);
        $messages = [
            Message::system('be brief'),
            Message::withImages('look', [
                ImagePart::fromBase64('AAAA', 'image/png'),
                ImagePart::fromUrl('https://example.com/a.jpg'),
            ]),
            Message::assistantWithToolCalls([new ToolCall('c1', 'weather', '{"city":"上海"}')], 'let me check'),
            Message::toolResult('c1', '{"temp":22}'),
            Message::toolResult('unknown', 'plain text'),
        ];
        $request = new ChatRequest(
            'gemini-2.5-flash',
            $messages,
            null,
            null,
            null,
            $schema,
            [$tool],
            ['type' => 'function', 'function' => ['name' => 'weather']]
        );

        $response = $provider->chat($request);
        self::assertSame('ok', $response->content);
        self::assertSame('stop', $response->finishReason);

        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame('https://gemini-proxy.example/v1beta/models/gemini-2.5-flash:generateContent', (string) $sent->getUri());
        self::assertSame('acme', $sent->getHeaderLine('X-Tenant'));
        self::assertSame('gm-key', $sent->getHeaderLine('x-goog-api-key'));

        $payload = json_decode((string) $sent->getBody(), true);
        $systemText = $payload['systemInstruction']['parts'][0]['text'];
        self::assertStringContainsString('be brief', $systemText);
        self::assertStringContainsString('JSON schema', $systemText);
        self::assertSame('application/json', $payload['generationConfig']['responseMimeType']);

        $contents = $payload['contents'];
        self::assertCount(4, $contents);
        self::assertSame('user', $contents[0]['role']);
        self::assertSame('look', $contents[0]['parts'][0]['text']);
        self::assertSame(['mimeType' => 'image/png', 'data' => 'AAAA'], $contents[0]['parts'][1]['inlineData']);
        self::assertSame(['fileUri' => 'https://example.com/a.jpg'], $contents[0]['parts'][2]['fileData']);

        self::assertSame('model', $contents[1]['role']);
        self::assertSame('let me check', $contents[1]['parts'][0]['text']);
        self::assertSame(
            ['functionCall' => ['name' => 'weather', 'args' => ['city' => '上海']]],
            $contents[1]['parts'][1]
        );

        self::assertSame('user', $contents[2]['role']);
        self::assertSame(
            ['functionResponse' => ['name' => 'weather', 'response' => ['temp' => 22]]],
            $contents[2]['parts'][0]
        );
        self::assertSame(
            ['functionResponse' => ['name' => 'unknown', 'response' => ['result' => 'plain text']]],
            $contents[3]['parts'][0]
        );

        self::assertSame('ANY', $payload['toolConfig']['functionCallingConfig']['mode']);
        self::assertSame(['weather'], $payload['toolConfig']['functionCallingConfig']['allowedFunctionNames']);

        $request2 = new ChatRequest('gemini-2.5-flash', [Message::user('hi')], null, null, null, null, [$tool], 'none');
        $response2 = $provider->chat($request2);
        self::assertSame('done', $response2->content);
        self::assertSame('length', $response2->finishReason, 'MAX_TOKENS maps to length');
        /** @var \GuzzleHttp\Psr7\Request $sent2 */
        $sent2 = $history[1]['request'];
        $payload2 = json_decode((string) $sent2->getBody(), true);
        self::assertSame('NONE', $payload2['toolConfig']['functionCallingConfig']['mode']);
    }

    public function testGeminiStreamParsesThoughtsToolCallsUsageAndWorksViaStreamResponse(): void
    {
        $sse = ''
            ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"thought\":true,\"text\":\"plan \"}]}}]}\n\n"
            ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"Hel\"}]}}]}\n\n"
            ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"lo\"}]}}]}\n\n"
            ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"functionCall\":{\"name\":\"weather\",\"args\":{\"city\":\"北京\"}}}]},\"finishReason\":\"STOP\"}]}\n\n"
            ."data: {\"candidates\":[{\"content\":{\"parts\":[]},\"finishReason\":\"STOP\"}],\"usageMetadata\":{\"promptTokenCount\":5,\"candidatesTokenCount\":2,\"totalTokenCount\":7}}\n\n"
            ."data: [DONE]\n\n";

        $mock = new MockHandler([new Response(200, ['Content-Type' => 'text/event-stream'], Utils::streamFor($sse))]);
        $provider = new GeminiProvider(
            'gemini',
            'gm-key',
            'https://generativelanguage.googleapis.com',
            new Client(['handler' => HandlerStack::create($mock)])
        );
        $relay = (new Relay(0, 0))->addProvider($provider);
        $request = new ChatRequest('gemini-2.5-flash', [Message::user('hi')], null, 50);

        $gen = $relay->streamResponse(['gemini'], $request);
        $content = '';
        $reasoning = '';
        foreach ($gen as $delta) {
            if ($delta->content !== null) {
                $content .= $delta->content;
            }
            if ($delta->reasoning !== null) {
                $reasoning .= $delta->reasoning;
            }
        }
        $response = $gen->getReturn();

        self::assertSame('Hello', $content);
        self::assertSame('plan ', $reasoning);
        self::assertSame('Hello', $response->content);
        self::assertSame('plan ', $response->reasoning);
        self::assertSame('tool_calls', $response->finishReason);
        self::assertCount(1, $response->toolCalls);
        self::assertSame('weather', $response->toolCalls[0]->name);
        self::assertSame('{"city":"北京"}', $response->toolCalls[0]->arguments);
        self::assertNotNull($response->usage);
        self::assertSame(7, $response->usage->totalTokens);
        self::assertSame('gemini', $response->provider);
    }

    public function testGeminiErrorsAndFactoryWiring(): void
    {
        $mock = new MockHandler([
            new Response(429, ['Retry-After' => '2'], '{"error":{"code":429,"message":"quota"}}'),
            new Response(401, [], '{"error":{"code":401,"message":"bad key"}}'),
        ]);
        $provider = new GeminiProvider(
            'gemini',
            'gm-key',
            'https://generativelanguage.googleapis.com',
            new Client(['handler' => HandlerStack::create($mock)])
        );

        try {
            $provider->chat(new ChatRequest('gemini-2.5-flash', [Message::user('hi')]));
            self::fail('expected RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(2000, $e->retryAfterMs);
            self::assertSame(429, $e->statusCode);
        }

        try {
            $provider->chat(new ChatRequest('gemini-2.5-flash', [Message::user('hi')]));
            self::fail('expected AuthenticationException');
        } catch (AuthenticationException $e) {
            self::assertSame(401, $e->statusCode);
        }

        $history = new \ArrayObject();
        $factoryMock = new MockHandler([
            $this->jsonResponse([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => 'from factory']]],
                    'finishReason' => 'STOP',
                ]],
            ]),
        ]);
        $stack = HandlerStack::create($factoryMock);
        $stack->push(Middleware::history($history));
        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'gemini',
                'type' => 'gemini',
                'api_key' => 'gm-key',
                'client' => new Client(['handler' => $stack]),
            ]],
        ]);
        $reply = $relay->chat(['gemini'], new ChatRequest('gemini-2.5-flash', [Message::user('hi')]));
        self::assertSame('from factory', $reply->content);
        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
            (string) $sent->getUri(),
            'default base_uri is used when omitted'
        );

        $presetMock = new MockHandler([
            $this->jsonResponse([
                'candidates' => [[
                    'content' => ['role' => 'model', 'parts' => [['text' => 'from preset']]],
                    'finishReason' => 'STOP',
                ]],
            ]),
        ]);
        $ai = AI::preset('gemini', 'gm-key', null, [
            'client' => new Client(['handler' => HandlerStack::create($presetMock)]),
        ]);
        self::assertSame('from preset', $ai->ask('hi'));

        try {
            RelayFactory::fromArray(['providers' => [[
                'name' => 'gemini',
                'type' => 'gemini',
            ]]]);
            self::fail('missing api_key must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('api_key', $e->getMessage());
        }

        try {
            RelayFactory::fromArray(['providers' => [[
                'name' => 'x',
                'type' => 'nope',
                'api_key' => 'k',
                'base_uri' => 'https://e.example/v1',
            ]]]);
            self::fail('unknown type must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('gemini', $e->getMessage());
            self::assertStringContainsString('azure', $e->getMessage());
        }
    }

    public function testHeadersFlowThroughEmbeddersAndReranker(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'data' => [['embedding' => [0.1, 0.2], 'index' => 0]],
                'model' => 'bge-m3',
                'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
            ]),
            $this->jsonResponse(['embeddings' => [[0.3, 0.4]], 'model' => 'nomic']),
            $this->jsonResponse(['results' => [['index' => 0, 'relevance_score' => 0.9]]]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));
        $client = new Client(['handler' => $stack]);

        $embedder = RelayFactory::embedder([
            'name' => 'sf',
            'api_key' => 'k',
            'base_uri' => 'https://api.siliconflow.example/v1',
            'model' => 'bge-m3',
            'client' => $client,
            'headers' => ['X-Tenant' => 'acme'],
        ]);
        $embedder->embed(['hi']);
        /** @var \GuzzleHttp\Psr7\Request $embedReq */
        $embedReq = $history[0]['request'];
        self::assertSame('acme', $embedReq->getHeaderLine('X-Tenant'));
        self::assertSame('Bearer k', $embedReq->getHeaderLine('Authorization'));

        $ollama = new OllamaEmbedder(
            'ollama',
            'http://127.0.0.1:11434',
            'nomic',
            $client,
            null,
            30.0,
            ['X-Tenant' => 'acme']
        );
        $ollama->embed(['hi']);
        /** @var \GuzzleHttp\Psr7\Request $ollamaReq */
        $ollamaReq = $history[1]['request'];
        self::assertSame('acme', $ollamaReq->getHeaderLine('X-Tenant'));

        $reranker = new CohereReranker(
            'cohere',
            'rk',
            'https://rerank.example/v2',
            'rerank-v3.5',
            $client,
            30.0,
            ['X-Tenant' => 'acme']
        );
        $reranker->rerank('q', [['text' => 'doc', 'score' => 0.1, 'metadata' => []]]);
        /** @var \GuzzleHttp\Psr7\Request $rerankReq */
        $rerankReq = $history[2]['request'];
        self::assertSame('acme', $rerankReq->getHeaderLine('X-Tenant'));
    }

    public function testAnthropicFactoryWiresVersionAndHeaders(): void
    {
        $history = new \ArrayObject();
        $mock = new MockHandler([
            $this->jsonResponse([
                'id' => 'msg_1',
                'model' => 'claude-3-5-haiku',
                'content' => [['type' => 'text', 'text' => 'ok']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ]),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($history));

        $relay = RelayFactory::fromArray([
            'providers' => [[
                'name' => 'claude',
                'type' => 'anthropic',
                'api_key' => 'sk-ant',
                'base_uri' => 'https://api.anthropic.com/v1',
                'anthropic_version' => '2024-01-01',
                'headers' => ['X-Tenant' => 'acme'],
                'client' => new Client(['handler' => $stack]),
            ]],
        ]);
        $relay->chat(['claude'], new ChatRequest('claude-3-5-haiku', [Message::user('hi')]));
        /** @var \GuzzleHttp\Psr7\Request $sent */
        $sent = $history[0]['request'];
        self::assertSame('2024-01-01', $sent->getHeaderLine('anthropic-version'));
        self::assertSame('acme', $sent->getHeaderLine('X-Tenant'));
    }

    /**
     * @param array<string, mixed> $body
     */
    private function jsonResponse(array $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode($body, JSON_UNESCAPED_UNICODE));
    }
}
