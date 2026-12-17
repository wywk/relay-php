<?php

declare(strict_types=1);

/**
 * Offline evaluation / regression demo — no API key required.
 *
 * Runs the same EvalSuite twice against a scripted model: the first run is the
 * baseline, the second simulates a prompt/model regression on one FAQ case and
 * compare() pinpoints what broke. In a real project you would run the CLI:
 *
 *   php tools/eval.php my-suite.php --baseline=eval-baseline.json --json=eval-report.json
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
use Relay\Evaluation\EvalOutput;
use Relay\Evaluation\EvalSuite;
use Relay\Evaluation\Evaluator;
use Relay\Relay;
use Relay\Retrieval\ClosureRetriever;

/**
 * Scripted "model". When $broken is true the refund FAQ answer degrades, so
 * the second evaluation run demonstrates a detected regression.
 */
final class DemoEvalProvider implements Provider
{
    /** @var bool */
    private $broken;

    public function __construct(bool $broken)
    {
        $this->broken = $broken;
    }

    public function name(): string
    {
        return 'demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $messages = $request->messages;
        $last = $messages[count($messages) - 1];
        $text = $last->content;

        // Structured-output request (json mode sets response_format).
        if ($request->jsonSchema !== null) {
            return new ChatResponse(
                '{"category":"refund","priority":2}',
                'gpt-4o-mini',
                'demo',
                new Usage(600, 120, 720),
                null,
                [],
                'stop'
            );
        }

        // Agent turn: first call asks for a tool, after the tool result it answers.
        if ($request->tools !== null && $request->tools !== []) {
            if ($last->role === 'user') {
                return new ChatResponse(
                    '',
                    'gpt-4o-mini',
                    'demo',
                    new Usage(300, 40, 340),
                    null,
                    [new ToolCall('call_1', 'lookup_order', '{"order":"A-1001"}')],
                    'tool_calls'
                );
            }

            return new ChatResponse(
                '订单 A-1001 已发货，预计明天送达。',
                'gpt-4o-mini',
                'demo',
                new Usage(400, 60, 460),
                null,
                [],
                'stop'
            );
        }

        if (strpos($text, '退款') !== false) {
            $answer = $this->broken
                ? '请咨询人工客服。'
                : '退款会在 7 个工作日内原路退回。';

            return new ChatResponse($answer, 'gpt-4o-mini', 'demo', new Usage(1200, 180, 1380), null, [], 'stop');
        }

        return new ChatResponse('好的。', 'gpt-4o-mini', 'demo', new Usage(50, 10, 60), null, [], 'stop');
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'demo');
    }
}

function buildAi(bool $broken): AI
{
    $relay = (new Relay(0, 0))->addProvider(new DemoEvalProvider($broken));
    $ai = new AI($relay, ['demo'], 'gpt-4o-mini');

    return $ai->withRetriever(new ClosureRetriever(static function (string $query): array {
        return [[
            'id' => 'faq.md#0',
            'source' => 'faq.md',
            'title' => '售后 FAQ',
            'content' => '退款会在 7 个工作日内原路退回。',
            'score' => 0.92,
        ]];
    }));
}

$suite = new EvalSuite('demo-faq-regression', [
    new EvalCase('refund-1', '退款多久到账？', [
        EvalChecks::contains(['7 个工作日']),
        EvalChecks::notContains(['人工客服']),
    ], ['tags' => ['faq']]),

    new EvalCase('rag-refund-1', '退款多久到账？', [
        EvalChecks::contains('7 个工作日'),
        EvalChecks::sourcesContain('faq.md'),
    ], ['mode' => 'rag', 'tags' => ['rag']]),

    new EvalCase('extract-1', '从这句话抽取消类目和优先级：已申请退款', [
        EvalChecks::schema([
            'type' => 'object',
            'required' => ['category', 'priority'],
            'properties' => [
                'category' => ['type' => 'string'],
                'priority' => ['type' => 'integer'],
            ],
        ]),
        EvalChecks::jsonPath('category', 'refund'),
        EvalChecks::jsonPath('priority', 2),
    ], [
        'mode' => 'json',
        'schema' => [
            'type' => 'object',
            'required' => ['category', 'priority'],
            'properties' => [
                'category' => ['type' => 'string'],
                'priority' => ['type' => 'integer'],
            ],
        ],
        'tags' => ['json'],
    ]),

    new EvalCase('order-agent-1', '帮我查订单 A-1001 的物流', [
        EvalChecks::toolsUsed(['lookup_order']),
        EvalChecks::toolsNotUsed(['refund_order']),
        EvalChecks::contains('已发货'),
    ], [
        'mode' => 'agent',
        'agent' => ['max_turns' => 4],
        'tools' => static function (AgentRunner $runner): void {
            $runner->register(
                new Tool('lookup_order', 'Look up an order by id', [
                    'type' => 'object',
                    'properties' => ['order' => ['type' => 'string']],
                    'required' => ['order'],
                ]),
                static function (array $arguments): string {
                    return '订单 '.($arguments['order'] ?? '?').' 已发货';
                }
            );
        },
        'tags' => ['agent'],
    ]),

    new EvalCase('custom-intent-1', 'refund:7days', [
        EvalChecks::equals('refund/7'),
        EvalChecks::custom('mentions refund', static function (EvalOutput $output): ?string {
            return strpos($output->text(), 'refund') !== false ? null : 'no refund keyword';
        }),
    ], [
        'mode' => 'custom',
        'runner' => static function (string $input): string {
            [$intent, $days] = explode(':', $input, 2);

            return $intent.'/'.str_replace('days', '', $days);
        },
        'tags' => ['custom'],
    ]),
]);

// Deterministic clock: each case reports 150 ms so the output is stable.
$makeClock = static function (): callable {
    $now = 100.0;

    return static function () use (&$now): float {
        $now += 0.15;

        return $now;
    };
};

echo "== Baseline run ==\n";
$baseline = (new Evaluator(buildAi(false), ['clock' => $makeClock()]))->run($suite);
echo $baseline->toMarkdown();

echo "\n== Regressed run (refund FAQ answer degraded) ==\n";
$current = (new Evaluator(buildAi(true), ['clock' => $makeClock()]))->run($suite);
echo $current->toMarkdown();

$diff = $current->compare($baseline);
echo "\n== Baseline comparison ==\n";
echo 'pass rate delta (common cases): '.sprintf('%+.1f%%', $diff['pass_rate_delta'] * 100)."\n";
echo 'avg score delta: '.sprintf('%+.2f', $diff['score_avg_delta'])."\n";
echo 'avg cost delta per case: '.sprintf('%+.6f', $diff['cost_delta']).' USD'."\n";
echo 'regressions: '.($diff['regressions'] === [] ? 'none' : implode(', ', $diff['regressions']))."\n";
foreach ($diff['regressed_checks'] as $row) {
    echo '  - '.$row['case'].': '.$row['check'].($row['detail'] !== null ? ' — '.$row['detail'] : '')."\n";
}
echo 'improvements: '.($diff['improvements'] === [] ? 'none' : implode(', ', $diff['improvements']))."\n";
echo 'has regressions: '.($diff['has_regressions'] ? 'yes' : 'no')."\n";

echo "\n== CLI equivalent ==\n";
echo "php tools/eval.php suite.php --baseline=eval-baseline.json --json=eval-report.json\n";
echo "exit codes: 0 pass · 1 usage error · 2 case failures · 3 regressions\n";
