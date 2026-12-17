<?php

declare(strict_types=1);

namespace Relay\Tests;

use PHPUnit\Framework\TestCase;
use Relay\AI;
use Relay\Contracts\Provider;
use Relay\Contracts\Retriever;
use Relay\DTO\ChatRequest;
use Relay\DTO\ChatResponse;
use Relay\Agent\AgentRunner;
use Relay\DTO\StreamDelta;
use Relay\DTO\Tool;
use Relay\DTO\ToolCall;
use Relay\DTO\Usage;
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalCaseResult;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalOutput;
use Relay\Evaluation\EvalReport;
use Relay\Evaluation\EvalSuite;
use Relay\Evaluation\Evaluator;
use Relay\Exceptions\RelayException;
use Relay\Observability\CallTrace;
use Relay\Relay;

final class EvalTest extends TestCase
{
    public function testTextModeComputesMetricsAndTrace(): void
    {
        $provider = new EvalFakeProvider(static function (ChatRequest $request): ChatResponse {
            return new ChatResponse(
                '退款会在 7 个工作日内到账。',
                'gpt-4o-mini',
                'primary',
                new Usage(1000, 500, 1500),
                null,
                [],
                'stop'
            );
        });
        $suite = new EvalSuite('faq', [
            new EvalCase('refund-1', '退款多久到账？', [
                EvalChecks::contains('7 个工作日'),
                EvalChecks::notContains('无法回答'),
                EvalChecks::regex('/\d+/'),
            ], ['tags' => ['faq']]),
        ], ['system' => '你是客服']);

        $evaluator = new Evaluator($this->ai($provider), [
            'clock' => $this->clock([100.0, 100.25]),
        ]);
        $report = $evaluator->run($suite);

        self::assertSame('faq', $report->suite);
        self::assertSame(1, $report->total());
        self::assertSame(1, $report->passed());
        self::assertSame(1.0, $report->passRate());
        self::assertSame(0, $report->errors());

        $result = $report->find('refund-1');
        self::assertNotNull($result);
        self::assertSame('text', $result->mode);
        self::assertTrue($result->passed);
        self::assertSame(1.0, $result->score);
        self::assertSame(250.0, $result->latencyMs);
        self::assertEqualsWithDelta(0.00045, $result->costUsd, 1e-9);
        self::assertSame(['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500], $result->usage);
        self::assertSame('primary', $result->trace['provider']);
        self::assertSame('gpt-4o-mini', $result->trace['model']);
        self::assertSame('stop', $result->trace['finish_reason']);
        self::assertSame(['faq'], $result->tags);

        self::assertCount(1, $provider->requests);
        self::assertSame('gpt-4o-mini', $provider->requests[0]->model);
        self::assertSame(0.0, $provider->requests[0]->temperature);
        self::assertSame('system', $provider->requests[0]->messages[0]->role);
        self::assertSame('你是客服', $provider->requests[0]->messages[0]->content);
        self::assertSame('退款多久到账？', $provider->requests[0]->messages[1]->content);

        $summary = $report->summary();
        self::assertSame(1, $summary['total']);
        self::assertSame(1, $summary['passed']);
        self::assertSame(0, $summary['failed']);
        self::assertEqualsWithDelta(0.00045, $summary['cost']['total'], 1e-9);
        self::assertSame(1500, $summary['tokens']['total']);
        self::assertSame(250.0, $summary['latency']['p50']);
        self::assertSame(1, $summary['checks']['contains("7 个工作日")']['passed']);
        self::assertSame(['total' => 1, 'passed' => 1, 'pass_rate' => 1.0], $summary['tags']['faq']);
    }

    public function testCheckFactoriesProducePreciseFailureDetails(): void
    {
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('无法回答，请联系人工', 'gpt-4o-mini', 'primary', new Usage(10, 5, 15), null, [], 'stop');
        });
        $suite = new EvalSuite('details', [
            new EvalCase('c1', 'q', [
                EvalChecks::contains(['7 个工作日']),
                EvalChecks::containsAny(['工作日', '7 天']),
                EvalChecks::notContains(['无法']),
                EvalChecks::regex('/^\d+$/'),
                EvalChecks::equals('退款'),
                EvalChecks::custom('short enough', static function (EvalOutput $output): string {
                    return strlen($output->text()) < 5 ?: 'too long';
                }),
            ]),
        ]);

        $report = (new Evaluator($this->ai($provider)))->run($suite);
        $result = $report->find('c1');
        self::assertNotNull($result);
        self::assertFalse($result->passed);
        self::assertSame(0.0, $result->score);

        $byName = [];
        foreach ($result->checks as $check) {
            $byName[$check['name']] = $check;
        }

        self::assertSame('missing "7 个工作日"', $byName['contains("7 个工作日")']['detail']);
        self::assertSame('none of "工作日", "7 天" found', $byName['containsAny("工作日", "7 天")']['detail']);
        self::assertSame('unexpected "无法"', $byName['notContains("无法")']['detail']);
        self::assertSame('pattern did not match', $byName['regex("/^\\\\d+$/")']['detail']);
        self::assertStringContainsString('expected "退款", got "无法回答，请联系人工"', (string) $byName['equals("退款")']['detail']);
        self::assertSame('too long', $byName['short enough']['detail']);
        self::assertFalse($byName['short enough']['passed']);
    }

    public function testPartialScoreAndThrowingCheck(): void
    {
        $suite = new EvalSuite('partial', [
            new EvalCase('c1', 'q', [
                EvalChecks::contains('hello'),
                EvalChecks::custom('boom', static function (): bool {
                    throw new \RuntimeException('nope');
                }),
            ], ['mode' => 'custom', 'runner' => static function (): string {
                return 'hello world';
            }]),
        ]);

        $report = (new Evaluator($this->ai(new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('unused', 'gpt-4o-mini');
        }))))->run($suite);
        $result = $report->find('c1');
        self::assertNotNull($result);
        self::assertFalse($result->passed);
        self::assertSame(0.5, $result->score);
        self::assertTrue($result->checks[0]['passed']);
        self::assertFalse($result->checks[1]['passed']);
        self::assertSame('check threw: nope', $result->checks[1]['detail']);
    }

    public function testJsonModeValidatesSchemaAndJsonPaths(): void
    {
        $payload = '{"category":"refund","priority":2,"items":[{"id":"A1"}]}';
        $provider = new EvalFakeProvider(static function () use ($payload): ChatResponse {
            return new ChatResponse($payload, 'gpt-4o-mini', 'primary', new Usage(600, 200, 800), null, [], 'stop');
        });
        $schema = [
            'type' => 'object',
            'required' => ['category', 'priority'],
            'properties' => [
                'category' => ['type' => 'string'],
                'priority' => ['type' => 'integer'],
                'items' => ['type' => 'array'],
            ],
        ];
        $suite = new EvalSuite('extract', [
            new EvalCase('extract-1', '抽取消信息', [
                EvalChecks::schema($schema),
                EvalChecks::jsonPath('category', 'refund'),
                EvalChecks::jsonPath('priority', 2.0),
                EvalChecks::jsonPath('items.0.id', 'A1'),
                EvalChecks::jsonPath('category'),
                EvalChecks::contains('"category":"refund"'),
            ], ['mode' => 'json', 'schema' => $schema]),
        ]);

        $report = (new Evaluator($this->ai($provider)))->run($suite);
        $result = $report->find('extract-1');
        self::assertNotNull($result);
        self::assertSame('json', $result->mode);
        self::assertTrue($result->passed, 'failed checks: '.json_encode($result->checks));
        self::assertSame(1.0, $result->score);
        self::assertSame(['prompt_tokens' => 600, 'completion_tokens' => 200, 'total_tokens' => 800], $result->usage);
        self::assertNotNull($provider->requests[0]->jsonSchema);
        self::assertSame('response', $provider->requests[0]->jsonSchema->name);
        // 600/1e6*0.15 + 200/1e6*0.60 = 0.00021
        self::assertEqualsWithDelta(0.00021, $result->costUsd, 1e-9);
    }

    public function testJsonModeRecordsSchemaViolationAsCaseError(): void
    {
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('not json at all', 'gpt-4o-mini', 'primary', new Usage(50, 10, 60), null, [], 'stop');
        });
        $schema = [
            'type' => 'object',
            'required' => ['category'],
            'properties' => ['category' => ['type' => 'string']],
        ];
        $suite = new EvalSuite('bad-json', [
            new EvalCase('bad-1', 'q', [EvalChecks::jsonPath('category', 'refund')], [
                'mode' => 'json',
                'schema' => $schema,
            ]),
        ]);

        $report = (new Evaluator($this->ai($provider)))->run($suite);
        $result = $report->find('bad-1');
        self::assertNotNull($result);
        self::assertFalse($result->passed);
        self::assertSame(0.0, $result->score);
        self::assertNotNull($result->error);
        self::assertStringContainsString('schema-valid JSON', (string) $result->error);
        self::assertSame(1, $report->errors());
        self::assertFalse($result->checks[0]['passed']);
        self::assertStringContainsString('not evaluated:', (string) $result->checks[0]['detail']);
    }

    public function testJsonPathFailuresOnCustomData(): void
    {
        $suite = new EvalSuite('paths', [
            new EvalCase('c1', 'q', [
                EvalChecks::jsonPath('a.b', 2),
                EvalChecks::jsonPath('a.c'),
            ], [
                'mode' => 'custom',
                'runner' => static function (): array {
                    return ['data' => ['a' => ['b' => 1]], 'answer' => '{"a":{"b":1}}'];
                },
            ]),
        ]);
        $report = (new Evaluator($this->ai(new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('unused', 'gpt-4o-mini');
        }))))->run($suite);
        $result = $report->find('c1');
        self::assertNotNull($result);
        self::assertFalse($result->passed);
        self::assertSame('path a.b expected 2, got 1', $result->checks[0]['detail']);
        self::assertSame('path a.c not found', $result->checks[1]['detail']);
    }

    public function testRagModeCapturesSourcesUsageAndTrace(): void
    {
        $provider = new EvalFakeProvider(static function (ChatRequest $request): ChatResponse {
            return new ChatResponse('根据资料，退款 7 个工作日到账 [1]。', 'gpt-4o-mini', 'primary', new Usage(1000, 500, 1500), null, [], 'stop');
        });
        $retriever = new EvalFakeRetriever([
            ['id' => 'faq.md#0', 'source' => 'faq.md', 'title' => 'FAQ', 'content' => '退款 7 个工作日到账', 'score' => 0.9],
        ]);
        $ai = $this->ai($provider)->withRetriever($retriever);

        $suite = new EvalSuite('rag', [
            new EvalCase('rag-1', '退款多久到账？', [
                EvalChecks::contains('7 个工作日'),
                EvalChecks::sourcesContain('faq.md'),
                EvalChecks::sourcesContain('FAQ'),
            ], ['mode' => 'rag', 'tags' => ['rag']]),
            new EvalCase('rag-missing-source', '退款多久到账？', [
                EvalChecks::sourcesContain('other.md'),
            ], ['mode' => 'rag']),
        ]);

        $report = (new Evaluator($ai))->run($suite);
        $result = $report->find('rag-1');
        self::assertNotNull($result);
        self::assertSame('rag', $result->mode);
        self::assertTrue($result->passed, 'failed checks: '.json_encode($result->checks));
        self::assertSame('primary', $result->trace['provider']);
        self::assertSame(['prompt_tokens' => 1000, 'completion_tokens' => 500, 'total_tokens' => 1500], $result->usage);
        self::assertEqualsWithDelta(0.00045, $result->costUsd, 1e-9);
        self::assertCount(2, $retriever->queries);

        $missing = $report->find('rag-missing-source');
        self::assertNotNull($missing);
        self::assertFalse($missing->passed);
        self::assertSame('sources do not mention "other.md"', $missing->checks[0]['detail']);
    }

    public function testAgentModeCapturesToolCallsAndUsage(): void
    {
        $turn = 0;
        $sawToolResult = false;
        $provider = new EvalFakeProvider(static function (ChatRequest $request) use (&$turn, &$sawToolResult): ChatResponse {
            $turn++;
            if ($turn === 1) {
                return new ChatResponse('', 'gpt-4o-mini', 'primary', new Usage(100, 20, 120), null, [
                    new ToolCall('call_1', 'lookup_order', '{"order":"A1"}'),
                ], 'tool_calls');
            }
            foreach ($request->messages as $message) {
                if ($message->role === 'tool' && strpos($message->content, '订单已发货') !== false) {
                    $sawToolResult = true;
                }
            }

            return new ChatResponse('订单已发货。', 'gpt-4o-mini', 'primary', new Usage(200, 50, 250), null, [], 'stop');
        });

        $suite = new EvalSuite('agent', [
            new EvalCase('agent-1', '查订单 A1', [
                EvalChecks::toolsUsed(['lookup_order']),
                EvalChecks::toolsNotUsed(['delete_order']),
                EvalChecks::contains('已发货'),
            ], [
                'mode' => 'agent',
                'agent' => ['max_turns' => 4],
                'tools' => static function (AgentRunner $runner): void {
                    $runner->register(
                        new Tool('lookup_order', 'Look up an order', [
                            'type' => 'object',
                            'properties' => ['order' => ['type' => 'string']],
                        ]),
                        static function (array $args): string {
                            return '订单已发货';
                        }
                    );
                },
            ]),
        ]);

        $report = (new Evaluator($this->ai($provider)))->run($suite);
        $result = $report->find('agent-1');
        self::assertNotNull($result);
        self::assertSame('agent', $result->mode);
        self::assertTrue($result->passed, 'failed checks: '.json_encode($result->checks));
        self::assertSame(['prompt_tokens' => 300, 'completion_tokens' => 70, 'total_tokens' => 370], $result->usage);
        self::assertGreaterThan(0.0, $result->costUsd);
        self::assertSame('gpt-4o-mini', $result->trace['model']);
        self::assertTrue($sawToolResult, 'the tools hook must register real tools on the agent');
    }

    public function testCustomModeAcceptsStringOrArrayAndTrace(): void
    {
        $trace = new CallTrace();
        $trace->recordAttemptFailed('a', 1, new \RuntimeException('x'), 10);
        $trace->recordFallback('a', 'b', new \RuntimeException('x'));
        $trace->recordAttemptOk('b', 1, 12, new Usage(1000, 500, 1500), 'gpt-4o-mini');

        $suite = new EvalSuite('custom', [
            new EvalCase('s', 'in', [EvalChecks::equals('plain')], [
                'mode' => 'custom',
                'runner' => static function (string $input): string {
                    return $input === 'in' ? 'plain' : 'wrong';
                },
            ]),
            new EvalCase('a', 'in', [
                EvalChecks::contains('found'),
                EvalChecks::sourcesContain('doc-1'),
            ], [
                'mode' => 'custom',
                'runner' => static function (string $input, EvalCase $case) use ($trace): array {
                    return [
                        'answer' => 'found: '.$case->id,
                        'sources' => [['id' => 'doc-1', 'content' => 'x']],
                        'usage' => new Usage(1000, 500, 1500),
                        'provider' => 'custom',
                        'trace' => $trace,
                    ];
                },
            ]),
        ]);

        $report = (new Evaluator($this->ai(new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('unused', 'gpt-4o-mini');
        }))))->run($suite);

        $plain = $report->find('s');
        self::assertNotNull($plain);
        self::assertTrue($plain->passed);
        self::assertSame('custom', $plain->mode);

        $array = $report->find('a');
        self::assertNotNull($array);
        self::assertTrue($array->passed, 'failed checks: '.json_encode($array->checks));
        self::assertSame(1, $array->trace['retries']);
        self::assertSame(1, $array->trace['fallbacks']);
        self::assertSame('custom', $array->trace['provider']);
        self::assertEqualsWithDelta(0.00045, $array->costUsd, 1e-9);

        $summary = $report->summary();
        self::assertSame(1, $summary['trace']['retries']);
        self::assertSame(1, $summary['trace']['fallbacks']);
        self::assertSame(0, $summary['trace']['cache_hits']);
    }

    public function testProviderErrorsAreRecordedOrRethrown(): void
    {
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            throw new \RuntimeException('boom');
        });
        $suite = new EvalSuite('errors', [
            new EvalCase('e1', 'q', [EvalChecks::contains('x')], ['tags' => ['fail']]),
        ]);

        $report = (new Evaluator($this->ai($provider), ['continue_on_error' => true]))->run($suite);
        $result = $report->find('e1');
        self::assertNotNull($result);
        self::assertFalse($result->passed);
        self::assertSame('All providers failed. (caused by: boom)', $result->error);
        self::assertSame(0.0, $result->score);
        self::assertSame('not evaluated: All providers failed. (caused by: boom)', $result->checks[0]['detail']);
        self::assertSame(1, $report->errors());
        self::assertStringContainsString('## Failures', $report->toMarkdown());
        self::assertStringContainsString('Error: All providers failed. (caused by: boom)', $report->toMarkdown());

        $this->expectException(RelayException::class);
        $this->expectExceptionMessage('All providers failed.');
        (new Evaluator($this->ai($provider), ['continue_on_error' => false]))->run($suite);
    }

    public function testErrorMessageIncludesRootCauseChain(): void
    {
        $suite = new EvalSuite('errors-chain', [
            new EvalCase('chain', 'q', [EvalChecks::contains('x')], [
                'mode' => 'custom',
                'runner' => static function (): string {
                    throw new \RuntimeException(
                        'outer',
                        0,
                        new \RuntimeException('inner', 0, new \LogicException('root'))
                    );
                },
            ]),
            new EvalCase('dup', 'q', [], [
                'mode' => 'custom',
                'runner' => static function (): string {
                    throw new \RuntimeException('same', 0, new \RuntimeException('same'));
                },
            ]),
            new EvalCase('empty', 'q', [], [
                'mode' => 'custom',
                'runner' => static function (): string {
                    throw new \RuntimeException('', 0, new \RuntimeException('real cause'));
                },
            ]),
            new EvalCase('long', 'q', [], [
                'mode' => 'custom',
                'runner' => static function (): string {
                    throw new \RuntimeException(str_repeat('x', 500));
                },
            ]),
        ]);

        $report = (new Evaluator($this->ai(new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('unused', 'gpt-4o-mini');
        }))))->run($suite);

        self::assertSame('outer (caused by: inner; root)', $report->find('chain')->error);
        self::assertSame('same', $report->find('dup')->error);
        self::assertSame('real cause', $report->find('empty')->error);
        $long = (string) $report->find('long')->error;
        self::assertSame(400, strlen($long));
        self::assertStringEndsWith('...', $long);

        // Relay wraps provider exceptions; the chain must still surface the
        // provider's real message (e.g. chatJson hiding a 400 schema error).
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            throw new \RuntimeException('Invalid schema for response_format');
        });
        $wrapped = (new Evaluator($this->ai($provider)))->run(new EvalSuite('wrapped', [
            new EvalCase('w', 'q', [EvalChecks::contains('x')]),
        ]));
        $result = $wrapped->find('w');
        self::assertNotNull($result);
        self::assertSame(
            'All providers failed. (caused by: Invalid schema for response_format)',
            $result->error
        );
        self::assertSame(
            'not evaluated: All providers failed. (caused by: Invalid schema for response_format)',
            $result->checks[0]['detail']
        );
    }

    public function testSuiteDefaultsAreOverriddenByCaseOptions(): void
    {
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('ok', 'gpt-4o-mini', 'primary', new Usage(10, 5, 15), null, [], 'stop');
        });
        $suite = new EvalSuite('defaults', [
            new EvalCase('uses-suite', 'q1', [EvalChecks::contains('ok')]),
            new EvalCase('uses-case', 'q2', [EvalChecks::contains('ok')], [
                'system' => 'CASE-SYS',
                'model' => 'other-model',
                'temperature' => 0.5,
            ]),
        ], ['system' => 'SUITE-SYS', 'mode' => 'text']);

        $report = (new Evaluator($this->ai($provider), ['temperature' => 0.0]))->run($suite);
        self::assertSame(2, $report->passed());
        self::assertSame('SUITE-SYS', $provider->requests[0]->messages[0]->content);
        self::assertSame('gpt-4o-mini', $provider->requests[0]->model);
        self::assertSame(0.0, $provider->requests[0]->temperature);
        self::assertSame('CASE-SYS', $provider->requests[1]->messages[0]->content);
        self::assertSame('other-model', $provider->requests[1]->model);
        self::assertSame(0.5, $provider->requests[1]->temperature);
    }

    public function testTagsFilteringAndSummary(): void
    {
        $suite = new EvalSuite('tags', [
            new EvalCase('a', 'q', [EvalChecks::contains('x')], ['tags' => ['faq', 'zh']]),
            new EvalCase('b', 'q', [EvalChecks::contains('x')], ['tags' => ['json']]),
            new EvalCase('c', 'q', [EvalChecks::contains('x')]),
        ]);

        $faq = $suite->filterByTags('faq');
        self::assertSame(['a'], array_map(static function (EvalCase $c): string {
            return $c->id;
        }, $faq->cases));

        $faqZh = $suite->filterByTags(['faq', 'zh'], true);
        self::assertSame(['a'], array_map(static function (EvalCase $c): string {
            return $c->id;
        }, $faqZh->cases));

        $none = $suite->filterByTags(['missing']);
        self::assertSame([], $none->cases);

        $provider = new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('x', 'gpt-4o-mini', 'primary', new Usage(1, 1, 2), null, [], 'stop');
        });
        $report = (new Evaluator($this->ai($provider)))->run($suite);
        $tags = $report->summary()['tags'];
        self::assertSame(1, $tags['faq']['total']);
        self::assertSame(1, $tags['faq']['passed']);
        self::assertSame(1, $tags['json']['total']);
        self::assertArrayNotHasKey('', $tags);
    }

    public function testReportSerializationRoundTripAndMarkdown(): void
    {
        $provider = new EvalFakeProvider(static function (ChatRequest $request): ChatResponse {
            $messages = $request->messages;
            $last = $messages[count($messages) - 1]->content;
            $text = $last === 'good' ? '7 个工作日' : '不知道';
            return new ChatResponse($text, 'gpt-4o-mini', 'primary', new Usage(1000, 500, 1500), null, [], 'stop');
        });
        $suite = new EvalSuite('roundtrip', [
            new EvalCase('good', 'good', [EvalChecks::contains('7 个工作日')], ['tags' => ['faq']]),
            new EvalCase('bad', 'bad', [EvalChecks::contains('7 个工作日')], ['tags' => ['faq']]),
        ]);
        $report = (new Evaluator($this->ai($provider)))->run($suite);

        $json = $report->toJson();
        $decoded = json_decode($json, true);
        self::assertIsArray($decoded);
        self::assertSame('roundtrip', $decoded['suite']);
        self::assertSame(2, $decoded['summary']['total']);
        self::assertSame(1, $decoded['summary']['passed']);

        $restored = EvalReport::fromJson($json);
        self::assertSame('roundtrip', $restored->suite);
        self::assertSame(2, $restored->total());
        self::assertSame(1, $restored->passed());
        self::assertSame('good', $restored->results[0]->id);
        self::assertTrue($restored->results[0]->passed);
        self::assertFalse($restored->results[1]->passed);
        self::assertSame($report->scoreAvg(), $restored->scoreAvg());
        self::assertSame($report->summary()['checks'], $restored->summary()['checks']);

        $markdown = $report->toMarkdown();
        self::assertStringContainsString('# Eval report: roundtrip', $markdown);
        self::assertStringContainsString('| Passed | 1 (50.0%) |', $markdown);
        self::assertStringContainsString('## Checks', $markdown);
        self::assertStringContainsString('## Tags', $markdown);
        self::assertStringContainsString('## Cases', $markdown);
        self::assertStringContainsString('## Failures', $markdown);
        self::assertStringContainsString('### bad (failed)', $markdown);
        self::assertStringContainsString('missing "7 个工作日"', $markdown);
        self::assertStringContainsString('| bad | fail |', $markdown);

        $this->expectException(RelayException::class);
        EvalReport::fromJson('{not json');
    }

    public function testCompareDetectsRegressionsImprovementsAndCaseChanges(): void
    {
        $baseline = new EvalReport('s', [
            new EvalCaseResult('a', 'text', true, 1.0, [['name' => 'contains("x")', 'passed' => true, 'detail' => null]], 'x', null, 100.0, 0.001),
            new EvalCaseResult('b', 'text', false, 0.5, [['name' => 'contains("y")', 'passed' => false, 'detail' => 'missing "y"']], 'no', null, 200.0, 0.002),
            new EvalCaseResult('c', 'text', true, 1.0, [['name' => 'contains("x")', 'passed' => true, 'detail' => null]], 'x', null, 300.0, 0.003),
        ]);

        $current = new EvalReport('s', [
            new EvalCaseResult('a', 'text', false, 0.0, [['name' => 'contains("x")', 'passed' => false, 'detail' => 'missing "x"']], 'nope', null, 150.0, 0.004),
            new EvalCaseResult('b', 'text', true, 1.0, [['name' => 'contains("y")', 'passed' => true, 'detail' => null]], 'y', null, 120.0, 0.001),
            new EvalCaseResult('d', 'text', true, 1.0, [['name' => 'contains("z")', 'passed' => true, 'detail' => null]], 'z', null, 50.0, 0.0005),
        ]);

        $diff = $current->compare($baseline);

        self::assertSame(['a'], $diff['regressions']);
        self::assertSame(['b'], $diff['improvements']);
        self::assertSame(['d'], $diff['new_cases']);
        self::assertSame(['c'], $diff['removed_cases']);
        self::assertTrue($diff['has_regressions']);
        self::assertCount(1, $diff['regressed_checks']);
        self::assertSame('a', $diff['regressed_checks'][0]['case']);
        self::assertSame('contains("x")', $diff['regressed_checks'][0]['check']);
        self::assertSame('missing "x"', $diff['regressed_checks'][0]['detail']);
        self::assertCount(1, $diff['fixed_checks']);
        self::assertSame('b', $diff['fixed_checks'][0]['case']);

        // Common cases a + b: current 1/2 passed, baseline 1/2 passed.
        self::assertEqualsWithDelta(0.0, $diff['pass_rate_delta'], 1e-9);
        // Scores: current (0.0 + 1.0)/2 = 0.5, baseline (1.0 + 0.5)/2 = 0.75.
        self::assertEqualsWithDelta(-0.25, $diff['score_avg_delta'], 1e-9);
        // Avg cost per common case: (0.004+0.001)/2 - (0.001+0.002)/2 = +0.001
        self::assertEqualsWithDelta(0.001, $diff['cost_delta'], 1e-9);
        // p95 nearest-rank over 2 values = max: 150 - 200 = -50
        self::assertEqualsWithDelta(-50.0, $diff['p95_latency_delta'], 1e-9);
    }

    public function testCompareWithoutChangesHasNoRegressions(): void
    {
        $report = new EvalReport('s', [
            new EvalCaseResult('a', 'text', true, 1.0, [['name' => 'c', 'passed' => true, 'detail' => null]], 'ok', null, 100.0, 0.001),
        ]);
        $diff = $report->compare($report);
        self::assertFalse($diff['has_regressions']);
        self::assertSame(['a'], $diff['unchanged']);
        self::assertSame([], $diff['regressions']);
        self::assertEqualsWithDelta(0.0, $diff['pass_rate_delta'], 1e-9);
        self::assertEqualsWithDelta(0.0, $diff['cost_delta'], 1e-9);
        self::assertEqualsWithDelta(0.0, $diff['p95_latency_delta'], 1e-9);
    }

    public function testPercentileNearestRank(): void
    {
        self::assertSame(0.0, EvalReport::percentile([], 95.0));
        self::assertSame(10.0, EvalReport::percentile([10.0], 95.0));
        self::assertSame(3.0, EvalReport::percentile([5.0, 1.0, 3.0, 2.0, 4.0], 50.0));
        self::assertSame(5.0, EvalReport::percentile([5.0, 1.0, 3.0, 2.0, 4.0], 95.0));
        self::assertSame(3.0, EvalReport::percentile([1.0, 2.0, 3.0, 4.0], 75.0));
        self::assertSame(4.0, EvalReport::percentile([1.0, 2.0, 3.0, 4.0], 80.0));
    }

    public function testEvaluationValidationErrors(): void
    {
        $provider = new EvalFakeProvider(static function (): ChatResponse {
            return new ChatResponse('x', 'gpt-4o-mini');
        });
        $ai = $this->ai($provider);

        try {
            new EvalCase('', 'q');
            self::fail('empty case id must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('id must not be empty', $e->getMessage());
        }

        try {
            new EvalCase('c', 'q', ['not-a-check']);
            self::fail('non-check item must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('must be an EvalCheck', $e->getMessage());
        }

        try {
            new EvalSuite('s', [new EvalCase('dup', 'q'), new EvalCase('dup', 'q')]);
            self::fail('duplicate ids must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('duplicate case id', $e->getMessage());
        }

        try {
            new EvalSuite('', []);
            self::fail('empty suite name must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('name must not be empty', $e->getMessage());
        }

        try {
            new Evaluator($ai, ['mode' => 'nope']);
            self::fail('unknown evaluator mode must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('unknown mode', $e->getMessage());
        }

        try {
            new Evaluator($ai, ['temperature' => 'hot']);
            self::fail('invalid temperature must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('temperature', $e->getMessage());
        }

        try {
            new Evaluator($ai, ['pricing' => 'cheap']);
            self::fail('invalid pricing must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('pricing', $e->getMessage());
        }

        try {
            EvalChecks::contains([]);
            self::fail('empty needles must throw');
        } catch (\InvalidArgumentException $e) {
            self::assertStringContainsString('at least one needle', $e->getMessage());
        }

        $report = (new Evaluator($ai))->run(new EvalSuite('custom-missing', [
            new EvalCase('m', 'q', [], ['mode' => 'custom']),
            new EvalCase('j', 'q', [], ['mode' => 'json']),
        ]));
        self::assertStringContainsString('requires a callable "runner"', (string) $report->find('m')->error);
        self::assertStringContainsString('requires a non-empty "schema"', (string) $report->find('j')->error);

        // Unknown mode in a case is a configuration error, not a provider failure.
        try {
            (new Evaluator($ai, ['continue_on_error' => true]))->run(new EvalSuite('x', [
                new EvalCase('c', 'q', [], ['mode' => 'weird']),
            ]));
            self::fail('unknown case mode must throw');
        } catch (RelayException $e) {
            self::assertStringContainsString('unknown mode "weird"', $e->getMessage());
        }
    }

    public function testCliRunsSuiteReportsAndExitCodes(): void
    {
        $root = dirname(__DIR__);
        $tool = $root.'/tools/eval.php';
        $fixture = __DIR__.'/fixtures/eval-suite.php';
        $tmp = sys_get_temp_dir().'/relay_eval_'.getmypid().'_'.mt_rand(1000, 9999);
        $okJson = $tmp.'_ok.json';
        $badJson = $tmp.'_bad.json';
        $badMd = $tmp.'_bad.md';

        try {
            // 1. All cases pass -> exit 0, JSON report written, markdown on stdout.
            $run = $this->runCli([$tool, $fixture, '--json='.$okJson], ['EVAL_FIXTURE_MODE' => 'ok']);
            self::assertSame(0, $run['exit'], 'stderr: '.$run['stderr']);
            self::assertFileExists($okJson);
            $ok = json_decode((string) file_get_contents($okJson), true);
            self::assertSame('cli-fixture', $ok['suite']);
            self::assertSame(1, $ok['summary']['total']);
            self::assertSame(1, $ok['summary']['passed']);
            self::assertSame(1.0, $ok['summary']['pass_rate']);
            self::assertTrue($ok['results'][0]['passed']);
            self::assertStringContainsString('suite: cli-fixture — 1/1 passed (100.0%)', $run['stdout']);

            // 2. Failing case -> exit 2.
            $run = $this->runCli([$tool, $fixture, '--json='.$badJson, '--markdown='.$badMd], ['EVAL_FIXTURE_MODE' => 'bad']);
            self::assertSame(2, $run['exit'], 'stderr: '.$run['stderr']);
            $bad = json_decode((string) file_get_contents($badJson), true);
            self::assertSame(0.0, $bad['summary']['pass_rate']);
            self::assertFalse($bad['results'][0]['passed']);
            self::assertStringContainsString('missing "7 个工作日"', $bad['results'][0]['checks'][0]['detail']);
            self::assertStringContainsString('suite: cli-fixture — 0/1 passed (0.0%)', $run['stdout']);
            self::assertFileExists($badMd);
            self::assertStringContainsString('# Eval report: cli-fixture', (string) file_get_contents($badMd));

            // 3. Baseline regression -> exit 3.
            $run = $this->runCli(
                [$tool, $fixture, '--baseline='.$okJson, '--json='.$badJson],
                ['EVAL_FIXTURE_MODE' => 'bad']
            );
            self::assertSame(3, $run['exit'], 'stderr: '.$run['stderr']);
            self::assertStringContainsString('## Baseline comparison', $run['stdout']);
            self::assertStringContainsString('regressions: refund-1', $run['stdout']);

            // 4. --tag filters cases out (empty suite -> exit 0).
            $run = $this->runCli([$tool, $fixture, '--tag=other', '--quiet'], ['EVAL_FIXTURE_MODE' => 'bad']);
            self::assertSame(0, $run['exit']);
            self::assertSame('', $run['stdout']);

            // 5. --help and usage errors.
            $run = $this->runCli([$tool, '--help']);
            self::assertSame(0, $run['exit']);
            self::assertStringContainsString('Usage: php tools/eval.php', $run['stdout']);

            $run = $this->runCli([$tool]);
            self::assertSame(1, $run['exit']);
            self::assertStringContainsString('Missing suite file', $run['stderr']);

            $run = $this->runCli([$tool, $root.'/no-such-suite.php']);
            self::assertSame(1, $run['exit']);
            self::assertStringContainsString('Suite file not found', $run['stderr']);

            $run = $this->runCli([$tool, $fixture, '--baseline='.$root.'/no-such-report.json'], ['EVAL_FIXTURE_MODE' => 'ok']);
            self::assertSame(1, $run['exit']);
            self::assertStringContainsString('Baseline report not found', $run['stderr']);

            // 6. Without --json/--markdown the Markdown report goes to stdout.
            $run = $this->runCli([$tool, $fixture], ['EVAL_FIXTURE_MODE' => 'ok']);
            self::assertSame(0, $run['exit']);
            self::assertStringContainsString('# Eval report: cli-fixture', $run['stdout']);
            self::assertStringContainsString('| Passed | 1 (100.0%) |', $run['stdout']);
        } finally {
            foreach ([$okJson, $badJson, $badMd] as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
        }
    }

    private function ai(EvalFakeProvider $provider): AI
    {
        return new AI((new Relay(0, 0))->addProvider($provider), ['primary'], 'gpt-4o-mini');
    }

    /**
     * @param list<float> $times
     */
    private function clock(array $times): callable
    {
        $index = 0;

        return static function () use (&$index, $times): float {
            $value = $times[min($index, count($times) - 1)];
            $index++;

            return (float) $value;
        };
    }

    /**
     * @param list<string>          $args
     * @param array<string, string> $env
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runCli(array $args, array $env = []): array
    {
        $command = array_merge([PHP_BINARY], $args);
        $process = proc_open(
            $command,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            array_merge(['PATH' => (string) getenv('PATH')], $env)
        );
        if (! is_resource($process)) {
            self::fail('Unable to start CLI process.');
        }
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [
            'exit' => (int) $exit,
            'stdout' => (string) $stdout,
            'stderr' => (string) $stderr,
        ];
    }
}

final class EvalFakeProvider implements Provider
{
    /** @var list<ChatRequest> */
    public array $requests = [];

    /** @var callable fn(ChatRequest): ChatResponse */
    private $handler;

    public function __construct(callable $handler)
    {
        $this->handler = $handler;
    }

    public function name(): string
    {
        return 'primary';
    }

    public function chat(ChatRequest $request): ChatResponse
    {
        $this->requests[] = $request;

        return ($this->handler)($request);
    }

    public function stream(ChatRequest $request): \Generator
    {
        $response = $this->chat($request);
        yield new StreamDelta($response->content, 'assistant', $response->finishReason ?? 'stop', $response->usage, 'primary');
    }
}

final class EvalFakeRetriever implements Retriever
{
    /** @var list<array<string, mixed>> */
    private array $rows;

    /** @var list<string> */
    public array $queries = [];

    /**
     * @param list<array<string, mixed>> $rows
     */
    public function __construct(array $rows)
    {
        $this->rows = $rows;
    }

    public function retrieve(string $query, array $options = []): array
    {
        $this->queries[] = $query;

        return $this->rows;
    }
}
