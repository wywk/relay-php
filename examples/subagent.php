<?php

declare(strict_types=1);

/**
 * Sub-agent as a tool example — fully offline, no API key required.
 *
 * The outer "planner" agent calls a `research` tool whose handler is another
 * AgentRunner ("researcher"). The sub-agent runs its own loop with its own
 * system prompt and returns its final answer as the tool result — handoff /
 * delegation without a separate orchestration framework.
 *
 * Run with: php examples/subagent.php
 */

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Relay\Agent\AgentRunner;
use Relay\Agent\SubAgentTool;
use Relay\DTO\AgentResult;
use Relay\Providers\OpenAICompatibleProvider;
use Relay\Relay;

function reply(string $content): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'stop',
            'message' => ['role' => 'assistant', 'content' => $content],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

function toolCalls(array $calls): Response
{
    return new Response(200, [], json_encode([
        'model' => 'deepseek-chat',
        'choices' => [[
            'index' => 0,
            'finish_reason' => 'tool_calls',
            'message' => [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => array_map(static function (array $call): array {
                    return [
                        'id' => $call['id'],
                        'type' => 'function',
                        'function' => [
                            'name' => $call['name'],
                            'arguments' => json_encode($call['args'], JSON_UNESCAPED_UNICODE),
                        ],
                    ];
                }, $calls),
            ],
        ]],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
}

// 1. Inner "researcher" agent: answers directly (a real one could register
//    search / retrieval / MCP tools of its own).
$researcherRelay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client([
        'handler' => HandlerStack::create(new MockHandler([
            reply('调研结论：2026 年 PHP 8.5 引入了 X；Relay 支持 7.4–8.x。'),
        ])),
    ]))
);
$researcher = new AgentRunner($researcherRelay, ['deepseek'], 'deepseek-chat', null, [
    'system' => '你是严谨的技术调研员，只返回事实结论。',
    'max_turns' => 4,
]);

// 2. Outer "planner" agent calls the researcher through a SubAgentTool.
$plannerRelay = (new Relay(0, 0))->addProvider(
    new OpenAICompatibleProvider('deepseek', 'demo-key', 'https://api.deepseek.com/v1', new Client([
        'handler' => HandlerStack::create(new MockHandler([
            toolCalls([[
                'id' => 'sub_1',
                'name' => 'research',
                'args' => ['prompt' => '调研 PHP 8.5 的新特性和 Relay 的 PHP 版本支持'],
            ]]),
            reply('根据调研：Relay 兼容 PHP 7.4–8.x，可继续使用。'),
        ])),
    ]))
);
$planner = new AgentRunner($plannerRelay, ['deepseek'], 'deepseek-chat', null, ['max_turns' => 6]);

$subUsage = null;
$subTool = new SubAgentTool($researcher, 'research', 'Delegate a research question to the researcher sub-agent', [
    'on_result' => static function (AgentResult $result) use (&$subUsage): void {
        $subUsage = $result->usage;
    },
]);
$subTool->register($planner);

echo "tools on planner: ".implode(', ', array_map(static function ($t) {
    return $t->name;
}, $planner->executor()->definitions()))."\n\n";

$result = $planner->run('帮我确认 Relay 对 PHP 8.5 是否还能用。');

echo "=== result ===\n";
echo 'answer: '.$result->answer."\n";
echo 'sub-agent tool result: '.($result->toolResults[0] ?? '(none)')."\n";
echo 'sub-agent tokens: '.(is_array($subUsage) ? $subUsage['total_tokens'] : 'n/a')."\n";
echo "Note: inner runs have their own guards/trace; use on_result to observe their usage.\n";
