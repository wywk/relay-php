<?php

declare(strict_types=1);

/**
 * Offline eval suite fixture for tools/eval.php CLI tests.
 *
 * Set EVAL_FIXTURE_MODE=bad to make the scripted model fail the assertions
 * (used to exercise exit code 2 and baseline regression exit code 3).
 */

use Relay\AI;
use Relay\Contracts\Provider;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\DTO\StreamDelta;
use Relay\DTO\Usage;
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalSuite;
use Relay\Relay;

$bad = getenv('EVAL_FIXTURE_MODE') === 'bad';

$provider = new class($bad) implements Provider {
    /** @var bool */
    private $bad;

    public function __construct(bool $bad)
    {
        $this->bad = $bad;
    }

    public function name(): string
    {
        return 'primary';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $answer = $this->bad ? '无法回答，请联系人工' : '退款会在 7 个工作日内到账。';

        return new ChatResponse(
            $answer,
            'gpt-4o-mini',
            'primary',
            new Usage(20, 10, 30),
            null,
            [],
            'stop'
        );
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', 'stop', $response->usage, 'primary');
    }
};

$ai = new AI((new Relay(0, 0))->addProvider($provider), ['primary'], 'gpt-4o-mini');

$suite = new EvalSuite('cli-fixture', [
    new EvalCase('refund-1', '退款多久到账？', [
        EvalChecks::contains(['7 个工作日']),
        EvalChecks::notContains(['无法回答']),
    ], ['tags' => ['faq']]),
]);

return [
    'ai' => $ai,
    'suite' => $suite,
    'evaluator' => [
        'temperature' => 0.0,
    ],
];
