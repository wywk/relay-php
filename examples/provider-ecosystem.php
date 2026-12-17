<?php

declare(strict_types=1);

/**
 * Provider ecosystem example (v2.9.0) — fully offline, no API key.
 *
 * Shows:
 *  1. custom request headers (gateway signing / tenant routing) + overriding
 *     default headers case-insensitively (null removes a default header);
 *  2. the Azure OpenAI preset (deployment URL, api-version query, api-key
 *     header instead of Authorization);
 *  3. the native Gemini provider (systemInstruction, tools, thought parts,
 *     functionCall → ToolCall, usageMetadata) and streaming.
 *
 * Run with: php examples/provider-ecosystem.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\Tool;
use Relay\Providers\GeminiProvider;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\RelayFactory;

function printRequest(string $label, $request): void
{
    echo "  {$label}: ".$request->getMethod().' '.$request->getUri()."\n";
    foreach (['X-Tenant', 'X-Gateway-Signature', 'api-key', 'Authorization', 'x-goog-api-key'] as $header) {
        if ($request->hasHeader($header)) {
            echo "    {$header}: ".$request->getHeaderLine($header)."\n";
        }
    }
}

echo "== 1. OpenAI-compatible gateway with custom headers ==\n";
$history = new ArrayObject();
$mock = new MockHandler([
    new Response(200, [], json_encode([
        'model' => 'gateway-model',
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'hello from gateway']]],
    ])),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));

$relay = RelayFactory::fromArray([
    'providers' => [[
        'name' => 'gateway',
        'api_key' => 'sk-test',
        'base_uri' => 'https://gateway.example/v1',
        'headers' => [
            'X-Tenant' => 'acme',
            'X-Gateway-Signature' => 'sig-123',
            'authorization' => 'Token rotated-token', // case-insensitive override
        ],
        'client' => new Client(['handler' => $stack]),
    ]],
]);
$reply = $relay->chat(['gateway'], new ChatRequest('gateway-model', [Message::user('hi')]));
printRequest('request', $history[0]['request']);
echo "  reply: {$reply->content}\n\n";

echo "== 2. Azure OpenAI preset ==\n";
$history = new ArrayObject();
$mock = new MockHandler([
    new Response(200, [], json_encode([
        'model' => 'gpt-4o-mini',
        'choices' => [['message' => ['role' => 'assistant', 'content' => 'hello from azure']]],
    ])),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));

$relay = RelayFactory::fromArray([
    'providers' => [[
        'name' => 'azure',
        'type' => 'azure',
        'api_key' => 'azure-key',
        'resource' => 'my-resource',
        'deployment' => 'gpt-4o-mini',
        'api_version' => '2024-10-21',
        'client' => new Client(['handler' => $stack]),
    ]],
]);
$reply = $relay->chat(['azure'], new ChatRequest('gpt-4o-mini', [Message::user('hi')]));
printRequest('request', $history[0]['request']);
echo "  reply: {$reply->content}\n\n";

echo "== 3. Gemini native provider (chat + tools) ==\n";
$history = new ArrayObject();
$mock = new MockHandler([
    new Response(200, [], json_encode([
        'responseId' => 'resp-1',
        'modelVersion' => 'models/gemini-2.5-flash',
        'candidates' => [[
            'content' => [
                'role' => 'model',
                'parts' => [
                    ['thought' => true, 'text' => '用户问北京天气，需要调用工具。'],
                    ['functionCall' => ['name' => 'weather', 'args' => ['city' => '北京']]],
                ],
            ],
            'finishReason' => 'STOP',
        ]],
        'usageMetadata' => [
            'promptTokenCount' => 20,
            'candidatesTokenCount' => 8,
            'totalTokenCount' => 32,
            'thoughtsTokenCount' => 4,
        ],
    ], JSON_UNESCAPED_UNICODE)),
    new Response(200, ['Content-Type' => 'text/event-stream'], GuzzleHttp\Psr7\Utils::streamFor(
        "data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"北京\"}]}}]}\n\n"
        ."data: {\"candidates\":[{\"content\":{\"parts\":[{\"text\":\"晴\"}]},\"finishReason\":\"STOP\"}],\"usageMetadata\":{\"promptTokenCount\":3,\"candidatesTokenCount\":2,\"totalTokenCount\":5}}\n\n"
        ."data: [DONE]\n\n"
    )),
]);
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($history));
$client = new Client(['handler' => $stack]);

$gemini = new GeminiProvider('gemini', 'gm-key', 'https://generativelanguage.googleapis.com', $client, 30.0, ['X-Tenant' => 'acme']);
$tool = new Tool('weather', 'Get weather', [
    'type' => 'object',
    'properties' => ['city' => ['type' => 'string']],
    'required' => ['city'],
]);
$response = $gemini->chat(new ChatRequest(
    'gemini-2.5-flash',
    [Message::system('Be brief.'), Message::user('北京天气？')],
    0.2,
    100,
    null,
    null,
    [$tool],
    'auto'
));
printRequest('request', $history[0]['request']);
echo "  reasoning: {$response->reasoning}\n";
echo '  tool_call: '.$response->toolCalls[0]->name.'('.$response->toolCalls[0]->arguments.")\n";
echo "  finish_reason: {$response->finishReason}, total_tokens: {$response->usage->totalTokens}\n";

$text = '';
foreach ($gemini->stream(new ChatRequest('gemini-2.5-flash', [Message::user('北京天气？')])) as $delta) {
    $text .= (string) $delta->content;
}
echo "  streamed text: {$text}\n";
printRequest('stream request', $history[1]['request']);
