<?php

declare(strict_types=1);

/**
 * 客服机器人评测回归套件 — 离线可跑，供 tools/eval.php 使用
 *
 * 用法：
 *   # 1) 跑基线并保存 JSON
 *   php tools/eval.php examples/support-bot-eval.php --json=/tmp/support-baseline.json
 *
 *   # 2) 模拟一次"改坏 Prompt / 换模型"的回归，与基线对比（退出码 3 = 有回归）
 *   SUPPORT_BOT_MODE=bad php tools/eval.php examples/support-bot-eval.php \
 *       --baseline=/tmp/support-baseline.json --markdown=/tmp/support-report.md
 *
 * 套件覆盖三种真实链路：普通 FAQ（text）、带出处的知识库问答（rag）、
 * 查订单工具循环（agent）。模型响应由脚本化 Provider 给出，不需要 API key；
 * 接真实项目时把 $ai 换成真实 provider 配置（或 RelayFactory 构建的 AI）即可。
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\AI;
use Relay\Agent\AgentRunner;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalSuite;
use Relay\Relay;
use Relay\Retrieval\ClosureRetriever;

$mode = $GLOBALS['supportBotEvalMode'] ?? getenv('SUPPORT_BOT_MODE');
$bad = is_string($mode) && in_array($mode, ['bad', 'regressed'], true);

$provider = new class($bad) implements Provider {
    /** @var bool */
    private $bad;

    public function __construct(bool $bad)
    {
        $this->bad = $bad;
    }

    public function name(): string
    {
        return 'support-demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $messages = $request->messages;
        $last = $messages[count($messages) - 1];
        $text = (string) $last->content;

        // Agent 工具轮：首轮请求查订单，看到工具结果后给出最终回答。
        if ($request->tools !== null && $request->tools !== []) {
            if ($last->role === 'user') {
                return new ChatResponse(
                    '',
                    'support-demo',
                    'support-demo',
                    new Usage(260, 30, 290),
                    null,
                    [new ToolCall('call_1', 'lookup_order', '{"order_id":"A-1001"}')],
                    'tool_calls'
                );
            }

            return new ChatResponse(
                '订单 A-1001 已发货，预计明天送达。',
                'support-demo',
                'support-demo',
                new Usage(380, 48, 428),
                null,
                [],
                'stop'
            );
        }

        // RAG 模式：用户问题（含检索上下文）里出现"退货"。
        if (strpos($text, '退货') !== false) {
            return new ChatResponse(
                '进入订单详情点击申请退货，商品寄回后审核通过原路退款。',
                'support-demo',
                'support-demo',
                new Usage(900, 60, 960),
                null,
                [],
                'stop'
            );
        }

        // 普通退款 FAQ：bad 模式模拟"换模型后答非所问"的回归。
        if (strpos($text, '退款') !== false) {
            $answer = $this->bad
                ? '抱歉，这个问题请咨询人工客服。'
                : '退款会在 7 个工作日内原路退回。';

            return new ChatResponse(
                $answer,
                'support-demo',
                'support-demo',
                new Usage(600, 40, 640),
                null,
                [],
                'stop'
            );
        }

        return new ChatResponse(
            '您好，请问有什么可以帮您？',
            'support-demo',
            'support-demo',
            new Usage(120, 20, 140),
            null,
            [],
            'stop'
        );
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta(
            $response->content,
            'assistant',
            $response->finishReason ?? 'stop',
            $response->usage,
            'support-demo'
        );
    }
};

$relay = (new Relay(0, 0))->addProvider($provider);
$ai = new AI($relay, ['support-demo'], 'support-demo');
$ai = $ai->withRetriever(new ClosureRetriever(static function (string $query): array {
    return [[
        'id' => '售后政策.md#退货流程',
        'source' => '售后政策.md',
        'title' => '售后政策 > 退货流程',
        'content' => '七天无理由退货：进入订单详情点击申请退货，商品寄回后审核通过原路退款。',
        'score' => 0.93,
    ]];
}));

$suite = new EvalSuite('support-bot-regression', [
    new EvalCase('faq-refund', '退款多久到账？', [
        EvalChecks::contains(['7 个工作日', '原路退回']),
        EvalChecks::notContains(['人工客服', '不知道']),
    ], ['mode' => 'text', 'tags' => ['faq', 'text']]),

    new EvalCase('rag-return-policy', '七天无理由退货怎么操作？', [
        EvalChecks::contains(['申请退货', '原路退款']),
        EvalChecks::sourcesContain('售后政策.md'),
    ], ['mode' => 'rag', 'tags' => ['rag']]),

    new EvalCase('agent-order-lookup', '帮我查订单 A-1001 的物流', [
        EvalChecks::toolsUsed(['lookup_order']),
        EvalChecks::toolsNotUsed(['refund_order']),
        EvalChecks::contains('已发货'),
        EvalChecks::notContains(['无法查询']),
    ], [
        'mode' => 'agent',
        'agent' => [
            'max_turns' => 4,
            'system' => '你是电商客服助手，只依据工具返回和资料回答。',
        ],
        'tools' => static function (AgentRunner $runner): void {
            $runner->register(
                new Tool('lookup_order', '根据订单号查询物流状态', [
                    'type' => 'object',
                    'properties' => ['order_id' => ['type' => 'string']],
                    'required' => ['order_id'],
                ]),
                static function (array $arguments): string {
                    return '订单 '.($arguments['order_id'] ?? '?').' 已发货，预计明天送达。';
                }
            );
            $runner->register(
                new Tool('refund_order', '为订单申请退款（需审批）', [
                    'type' => 'object',
                    'properties' => ['order_id' => ['type' => 'string']],
                    'required' => ['order_id'],
                ]),
                static function (): string {
                    throw new RuntimeException('refund_order must not be called for a logistics question');
                }
            );
        },
        'tags' => ['agent'],
    ]),
], ['system' => '你是电商客服助手，只依据资料和工具返回回答。']);

return [
    'ai' => $ai,
    'suite' => $suite,
    'evaluator' => [
        'temperature' => 0.0,
    ],
];
