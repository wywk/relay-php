<?php

declare(strict_types=1);

/**
 * Multi-agent orchestration example — fully offline, no API key.
 *
 * Shows:
 *  1. AgentPipeline — sequential handoff between specialist agents with
 *     templated inputs ({{input}} / {{previous}} / {{outputs.<stage>}}) and
 *     aggregated usage;
 *  2. AgentTeam — a supervisor that delegates to named worker agents
 *     registered as sub-agent tools, with captured worker AgentResults;
 *  3. CancellationToken — cooperative cancellation between stages.
 *
 * Run with: php examples/multi-agent.php
 */

require __DIR__.'/../vendor/autoload.php';

use Relay\Agent\AgentPipeline;
use Relay\Agent\AgentRunner;
use Relay\Agent\AgentTeam;
use Relay\Agent\CancellationToken;
use Relay\Contracts\Provider;
use Relay\DTO\AgentResult;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\Message;
use Relay\DTO\StreamDelta;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Relay;

final class MultiDemoProvider implements Provider
{
    /** @var list<ChatResponse> */
    private array $script;

    /** @var list<ChatRequest> */
    public array $requests = [];

    /**
     * @param list<ChatResponse> $script
     */
    public function __construct(array $script)
    {
        $this->script = array_values($script);
    }

    public function name(): string
    {
        return 'demo';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;
        if ($this->script === []) {
            throw new \RuntimeException('script exhausted');
        }

        return array_shift($this->script);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'demo');
    }
}

function text(string $text, int $prompt = 10, int $completion = 5): ChatResponse
{
    return new ChatResponse($text, 'demo-model', 'demo', new Usage($prompt, $completion, $prompt + $completion), null, [], 'stop');
}

function toolCall(string $id, string $name, array $args): ChatResponse
{
    return new ChatResponse('', 'demo-model', 'demo', new Usage(6, 3, 9), null, [
        new ToolCall($id, $name, json_encode($args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
    ], 'tool_calls');
}

function makeRunner(MultiDemoProvider $provider, array $options = []): AgentRunner
{
    $relay = (new Relay(0, 0))->addProvider($provider);

    return new AgentRunner($relay, ['demo'], 'demo-model', null, $options);
}

echo "== 1. AgentPipeline: research → write ==\n";
$researchProvider = new MultiDemoProvider([text('Relay supports PHP 7.4 and 8.2; runtime dependency is psr/log only.')]);
$writerProvider = new MultiDemoProvider([text('Brief: Relay is a PHP LLM gateway for PHP 7.4+, with only psr/log at runtime.')]);

$pipeline = new AgentPipeline([
    'research' => [
        'runner' => makeRunner($researchProvider),
        'input' => 'Research this topic and list concrete facts: {{input}}',
    ],
    'writer' => [
        'runner' => makeRunner($writerProvider),
        'input' => "Write one sentence using the facts:\n{{previous}}\n\nKey fact to keep: {{outputs.research}}",
    ],
], [
    'on_stage' => static function (string $name, AgentResult $result, array $outputs): void {
        echo "  stage {$name} -> {$result->answer} (stop={$result->stopReason})\n";
    },
]);

$pipelineResult = $pipeline->run('What is Relay?');
echo "  final: {$pipelineResult->answer}\n";
echo '  stages: '.implode(', ', array_keys($pipelineResult->stages))."\n";
echo '  usage: '.json_encode($pipelineResult->usage)."\n";
echo '  writer prompt: '.str_replace("\n", ' / ', $writerProvider->requests[0]->messages[0]->content)."\n\n";

echo "== 2. AgentTeam: supervisor delegates to worker tool ==\n";
$researcherProvider = new MultiDemoProvider([text('6 * 7 = 42')]);
$writerProvider2 = new MultiDemoProvider([text('unused')]);
$supervisorProvider = new MultiDemoProvider([
    toolCall('call_1', 'delegate_researcher', ['prompt' => 'What is 6 * 7?']),
    text('The researcher says the answer is 42.'),
]);

$team = new AgentTeam(makeRunner($supervisorProvider, ['max_turns' => 4]), [
    'researcher' => makeRunner($researcherProvider),
    'writer' => ['runner' => makeRunner($writerProvider2), 'description' => 'Turns notes into prose'],
], ['prefix' => 'delegate_']);
$team->register();

$teamResult = $team->run('What is 6 * 7?');
echo "  supervisor final: {$teamResult->answer}\n";
echo '  supervisor turns: '.$teamResult->turns.', tool results: '.json_encode($teamResult->toolResults)."\n";
$toolNames = [];
foreach ($team->tools() as $tool) {
    $toolNames[] = $tool->name;
}
echo '  tools registered: '.implode(', ', $toolNames)."\n";
echo '  worker results: ';
$summaries = [];
foreach ($team->results() as $name => $result) {
    $summaries[] = $name.'='.$result->answer;
}
echo implode('; ', $summaries)."\n\n";

echo "== 3. CancellationToken: cancel pipeline between stages ==\n";
$token = new CancellationToken();
$p1 = new MultiDemoProvider([text('stage one result')]);
$p2 = new MultiDemoProvider([text('should not run')]);
$pipeline2 = new AgentPipeline([
    'one' => makeRunner($p1),
    'two' => makeRunner($p2),
], [
    'cancellation' => $token,
    'on_stage' => static function (string $name) use ($token): void {
        if ($name === 'one') {
            $token->cancel('budget/request cancelled by operator');
        }
    },
]);
$cancelled = $pipeline2->run('start');
echo '  stopReason='.$cancelled->stopReason.', stoppedAt='.$cancelled->stoppedAt
    .', answer='.$cancelled->answer.', stage2 requests='.count($p2->requests)."\n";
echo "  cancellation is cooperative: AgentRunner checks the token before each turn,\n";
echo "  before dispatching tool calls and when resuming pending calls.\n";
