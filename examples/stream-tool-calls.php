<?php

declare(strict_types=1);

/**
 * 流式工具调用（完全离线，无需 API key）。
 *
 *  1. ToolCallAssembler：从散落的 chunk 里拼出完整 ToolCall
 *  2. Relay::streamResponse()：边流边攒，流结束拿到完整 ChatResponse
 *  3. AgentRunner::runStreamed()：工具循环期间文本实时输出
 *
 * 用 Guzzle MockHandler 模拟 SSE，运行：php examples/stream-tool-calls.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\DTO\ChatRequest;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;
use Relay\Streaming\ToolCallAssembler;

echo "== 流式工具调用（离线）==\n\n";

/**
 * 把 OpenAI 风格的 chunk 列表包成一个 SSE 响应。
 *
 * @param list<array<string, mixed>> $chunks
 */
$sse = static function (array $chunks): Response {
    $body = '';
    foreach ($chunks as $chunk) {
        $body .= 'data: '.json_encode($chunk, JSON_THROW_ON_ERROR)."\n\n";
    }
    $body .= "data: [DONE]\n\n";

    return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
};

/** 一次"先说话、再调用工具"的流：id/name 在首块，参数分两块到达。 */
$toolTurn = static function () use ($sse): Response {
    return $sse([
        ['choices' => [['delta' => ['role' => 'assistant', 'content' => '我查一下。']]]],
        ['choices' => [['delta' => ['tool_calls' => [[
            'index' => 0, 'id' => 'call_1', 'type' => 'function',
            'function' => ['name' => 'get_weather', 'arguments' => ''],
        ]]]]]],
        ['choices' => [['delta' => ['tool_calls' => [[
            'index' => 0, 'function' => ['arguments' => '{"city":'],
        ]]]]]],
        ['choices' => [['delta' => ['tool_calls' => [[
            'index' => 0, 'function' => ['arguments' => '"北京"}'],
        ]]]]]],
        ['choices' => [['delta' => [], 'finish_reason' => 'tool_calls']]],
        ['choices' => [], 'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 8, 'total_tokens' => 28]],
    ]);
};

/** 收尾轮：纯文本。 */
$finalTurn = static function () use ($sse): Response {
    return $sse([
        ['choices' => [['delta' => ['role' => 'assistant', 'content' => '']]]],
        ['choices' => [['delta' => ['content' => '北京今天晴，28°C。']]]],
        ['choices' => [['delta' => [], 'finish_reason' => 'stop']]],
        ['choices' => [], 'usage' => ['prompt_tokens' => 40, 'completion_tokens' => 10, 'total_tokens' => 50]],
    ]);
};

$providerWith = static function (MockHandler $mock): OpenAICompatibleProvider {
    return new OpenAICompatibleProvider(
        'mock',
        'sk-x',
        'https://mock.example.com/v1',
        new Client(['handler' => HandlerStack::create($mock)])
    );
};

// ------------------------------------------------ 1. 装配器：碎片 → 完整调用
$relay = (new Relay(0, 0))->addProvider($providerWith(new MockHandler([$toolTurn()])));

$assembler = new ToolCallAssembler();
$text = '';
foreach ($relay->stream(['mock'], new ChatRequest('gpt-4o-mini', [Message::user('北京天气？')])) as $delta) {
    if ($delta->content !== null) {
        $text .= $delta->content;
    }
    $assembler->push($delta->toolCallDeltas);   // 传 null 也安全
}

echo "1) 装配器\n";
echo '   文本增量：'.$text."\n";
echo '   识别到调用：'.$assembler->count()." 个\n";
foreach ($assembler->calls() as $call) {
    echo '   - '.$call->name.'('.json_encode($call->argumentsArray(), JSON_UNESCAPED_UNICODE).")\n";
}

// -------------------------------------------- 2. streamResponse：拿到终态
$relay = (new Relay(0, 0))->addProvider($providerWith(new MockHandler([$toolTurn()])));

$generator = $relay->streamResponse(
    ['mock'],
    new ChatRequest('gpt-4o-mini', [Message::user('北京天气？')], null, null, null, null, [
        new Tool('get_weather', '查天气', ['type' => 'object', 'properties' => ['city' => ['type' => 'string']]]),
    ], 'auto')
);
foreach ($generator as $delta) {
    // 这里本可以直推 SSE；示例只看终态
}

$response = $generator->getReturn();

echo "\n2) streamResponse 的返回值\n";
printf(
    "   content=%s  finish=%s  usage=%d  calls=%d\n",
    $response->content,
    (string) $response->finishReason,
    $response->usage !== null ? $response->usage->totalTokens : 0,
    count($response->toolCalls)
);
foreach ($response->toolCalls as $call) {
    echo '   - '.$call->id.' → '.$call->name.'('.json_encode($call->argumentsArray(), JSON_UNESCAPED_UNICODE).")\n";
}

// --------------------------------------- 3. Agent 流式：工具循环里也能实时看
$relay = (new Relay(0, 0))->addProvider($providerWith(new MockHandler([$toolTurn(), $finalTurn()])));
$runner = new AgentRunner($relay, ['mock'], 'gpt-4o-mini', null, ['max_turns' => 3]);
$runner->register(
    new Tool('get_weather', '查天气', [
        'type' => 'object',
        'properties' => ['city' => ['type' => 'string']],
        'required' => ['city'],
    ]),
    static function (array $args): string {
        return $args['city'].'：晴，28°C';
    }
);

echo "\n3) Agent 流式（每收到一段就打印，模拟打字机）\n   ";
$result = $runner->runStreamed('北京天气怎么样', [], static function (StreamDelta $delta, int $turn): void {
    if ($delta->content !== null && $delta->content !== '') {
        echo '['.$turn.']'.$delta->content;
    }
});
echo "\n   最终答案：".$result->answer."\n";
echo '   轮次：'.$result->turns.'  工具调用：'.count($result->toolCalls)
    .'  工具结果：'.json_encode($result->toolResults, JSON_UNESCAPED_UNICODE)."\n";
echo '   停止原因：'.$result->stopReason."\n";

echo "\n完成。详见 docs/function-calling.md 与 docs/agent.md。\n";
