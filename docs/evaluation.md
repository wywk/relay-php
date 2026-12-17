# 评测回归工具（`Relay\Evaluation`）

> v2.11.0 新增 · 零新增依赖（纯规则判定，可自定义回调扩展）
> 相关：[observability.md](./observability.md)（成本估算 / trace）、[guardrails.md](./guardrails.md)、[response-cache.md](./response-cache.md)

改了 prompt、换了模型、调了 splitter 或加了 rerank 之后，怎么知道「比以前更好还是更差」？`Relay\Evaluation` 用一份固定用例集跑 `text` / `json` / `rag` / `agent` 四条链路，算出通过率、逐断言通过率、引用、结构化合法性、工具调用、成本与延迟，并能和上一次的报告做基线对比。

- **确定性**：规则断言 + 默认 `temperature = 0.0`，结果可复现，不依赖外部 judge 服务。
- **可扩展**：`EvalChecks::custom()` 可接 LLM-as-judge、embedding 相似度或任何业务规则。
- **可入 CI**：`tools/eval.php` 支持 JSON 报告落盘、`--baseline` 对比；回归或失败时返回非零退出码。

## 1. 快速上手

```php
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalSuite;
use Relay\Evaluation\Evaluator;

$suite = new EvalSuite('faq-regression', [
    new EvalCase('refund-1', '退款多久到账？', [
        EvalChecks::contains(['7 个工作日']),
        EvalChecks::notContains(['人工客服']),
    ], ['tags' => ['faq']]),

    new EvalCase('rag-refund-1', '退款多久到账？', [
        EvalChecks::contains('7 个工作日'),
        EvalChecks::sourcesContain('faq.md'),
    ], ['mode' => 'rag', 'tags' => ['rag']]),

    new EvalCase('extract-1', '从这句话抽取消类目和优先级：已申请退款', [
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
    ]),

    new EvalCase('order-agent-1', '帮我查订单 A-1001 的物流', [
        EvalChecks::toolsUsed(['lookup_order']),
        EvalChecks::contains('已发货'),
    ], [
        'mode' => 'agent',
        'agent' => ['max_turns' => 4],
        'tools' => function ($runner): void {
            // 注册真实工具，评测完整的工具循环
            $runner->register($lookupOrderTool, $lookupOrderHandler);
        },
    ]),
], ['system' => '你是售后客服助手，只依据资料回答。']);

$report = (new Evaluator($ai))->run($suite);

echo $report->toMarkdown();
$baseline = EvalReport::fromJson(file_get_contents('eval-baseline.json'));
$diff = $report->compare($baseline);
if ($diff['has_regressions']) {
    // 有回归：refund-1 从 pass 变 fail
}
```

离线可运行示例：[`examples/eval-regression.php`](../examples/eval-regression.php)（脚本化模型 + 4 种模式 + 模拟回归对比）。

## 2. `Evaluator` 选项

```php
new Evaluator($ai, [
    'mode'                => 'text',   // 默认模式：text | json | rag | agent | custom
    'system'              => null,     // 默认 system prompt
    'model'               => null,     // 默认模型覆盖（否则用 AI 的默认模型）
    'temperature'         => 0.0,      // 默认 0.0 保确定性；传 null 用 provider 默认
    'pricing'             => null,     // CostEstimator 实例或价格表数组（默认内置示意价格）
    'clock'               => null,     // callable(): float Unix 秒；测试可注入固定时钟
    'continue_on_error'   => true,     // true：provider 异常记为失败用例继续跑；false：直接抛出
]);
```

合并顺序：`Evaluator` 默认值 ← `EvalSuite` 的 `$options` ← `EvalCase` 的 `$options`（后者覆盖前者）。

## 3. 执行模式

| `mode` | 调用路径 | 采集/可断言字段 |
|---|---|---|
| `text`（默认） | `AI::askWithTrace()` | `answer`、`usage`、`provider`、`model`、`finishReason`、完整 `CallTrace` |
| `json` | `Relay::chatJson()`（复用同一 `CallTrace`） | 校验后的 `data`、`answer`（JSON 文本）、`trace`；`schema` 违规记为用例错误而不是中断 |
| `rag` | `AI::answerWithContext(..., $trace)` | `answer`、`sources`、`trace`、`usage` |
| `agent` | `AI::agent($options['agent'])->run()` | `answer`、`toolCalls`、`toolResults`、`stopReason`、`usage` |
| `custom` | `$options['runner'](string $input, EvalCase $case)` | 返回字符串（当 `answer`）或数组（`answer` / `data` / `sources` / `toolCalls` / `toolResults` / `stopReason` / `usage` / `provider` / `model` / `trace`） |

`EvalCase` 常用选项：

| 键 | 说明 |
|---|---|
| `mode` | 覆盖默认模式 |
| `system` / `model` / `temperature` | 覆盖默认值（`temperature => null` 表示不发送温度） |
| `tags` | `list<string>`，用于分组汇总与 `filterByTags()` / CLI `--tag` |
| `schema` | `json` 模式必填：JSON Schema 数组 |
| `json_repair` | 透传给 `Relay::chatJson()` 的修复选项 |
| `retrieval_options` / `context_options` | `rag` 模式透传给 `AI::answerWithContext()` |
| `agent` | `AgentRunner` 选项数组（`max_turns`、`system`、`parallel_tools` 等） |
| `tools` | `agent` 模式：`callable(AgentRunner $runner): void`，循环开始前注册工具 |
| `runner` | `custom` 模式必填 |

## 4. 断言清单（`EvalChecks`）

| 工厂 | 通过条件 | 例 |
|---|---|---|
| `contains($needles)` | 文本包含**全部**子串 | `EvalChecks::contains(['7 个工作日', '原路'])` |
| `containsAny($needles)` | 文本包含任一子串 | `EvalChecks::containsAny(['工作日', '7 天'])` |
| `notContains($needles)` | 文本不包含任何给定子串 | `EvalChecks::notContains(['人工客服'])` |
| `regex($pattern)` | PCRE 匹配（含分隔符） | `EvalChecks::regex('/\d+\s*元/')` |
| `equals($expected)` | trim 后全文相等 | `EvalChecks::equals('refund')` |
| `schema($schema)` | `data`（或 JSON 化的 `answer`）通过 `StructuredOutput::validate()` | `EvalChecks::schema($jsonSchema)` |
| `jsonPath($path, $expected = ?)` | 点号路径存在（单参）或值相等（双参，数值宽松比较） | `EvalChecks::jsonPath('items.0.id', 'A1')` |
| `sourcesContain($needles)` | 每个子串都出现在某个 source 的 `source`/`id`/`title`/`name`/`uri` 里（大小写不敏感） | `EvalChecks::sourcesContain('faq.md')` |
| `toolsUsed($names)` | 每个列出的工具名都被调用过（顺序无关） | `EvalChecks::toolsUsed(['lookup_order'])` |
| `toolsNotUsed($names)` | 没有任何列出的工具被调用 | `EvalChecks::toolsNotUsed(['refund_order'])` |
| `custom($name, $fn)` | `$fn(EvalOutput $output)` 返回 `true`/`null` 通过，返回字符串为失败原因，返回 `false` 为通用失败 | 见第 8 节 |

- 断言名由参数自动生成（如 `contains("7 个工作日")`），同一约束在多次运行间按名字聚合。
- 断言内部抛异常不会中断评测，记为失败并附 `check threw: ...`。
- `EvalOutput` 提供 `text()`（answer 或 JSON 化的 data）、`decoded()`（结构化数组）、`toolNames()`、`traceSummary()`；其余字段为公开属性（`answer` / `data` / `sources` / `toolCalls` / `toolResults` / `usage` / `provider` / `model` / `trace` / `error` / `extra`）。

**判定规则**：用例通过 = 无错误且所有断言通过；`score` = 通过断言数 / 断言总数（无断言且无错误时为 `1.0`）。错误用例（provider 抛错、json 校验失败等）`score = 0`，其断言记为 `not evaluated: <错误>`。

**错误信息带根因链**：用例 `error` 会把异常的 `getPrevious()` 链展开成 `<顶层消息> (caused by: <根因>; ...)`（最多 4 层、单条截断 400 字符、重复消息去重）。Relay 会把 provider 失败包装成 `All providers failed...`——有了根因链，报告中能直接看到真实原因，例如 strict JSON Schema 缺少 `additionalProperties: false` 导致的 400 `Invalid schema for response_format ...`。

## 5. 报告结构与指标

`EvalReport` 提供 `total()` / `passed()` / `failed()` / `errors()` / `passRate()` / `scoreAvg()` / `find($id)`，以及：

```php
$report->summary();
// total / passed / failed / errors / pass_rate / score_avg
// latency: avg, p50, p95, total_ms          （最近秩百分位）
// cost: total, avg, currency               （CostEstimator，USD）
// tokens: prompt, completion, total
// trace: retries, fallbacks, cache_hits, context_trims, circuit_skips
// checks: "断言名" => {passed, total, rate}
// tags:   "标签" => {total, passed, pass_rate}
```

- **成本口径**：`usage` × `CostEstimator` 价格表（默认价格仅为示意，生产请传 `pricing` 自己的价格表；未匹配到模型时成本记 0）。
- **trace 统计**：来自每条用例的 `CallTrace` 事件——`attempt_failed` 计重试、`fallback` 计降级、`cache_hit` 标记缓存命中、`context_trim` 计超长裁剪、`circuit_skip` 计熔断跳过。`agent` 与 `custom` 模式没有 `trace` 时这些值记 0。
- 序列化：`toArray()`（数组）、`toJson()`（JSON，浮点保留小数位）、`toMarkdown()`（Markdown 报告）、`EvalReport::fromJson()` / `fromArray()` 读回基线（字段缺失时容错）。

## 6. 基线与回归对比

```php
$diff = $report->compare($baseline);
```

| 键 | 含义 |
|---|---|
| `pass_rate_delta` / `score_avg_delta` | 通过率 / 平均分变化，**只按两份报告共同的用例计算**（新增/删除用例不会伪装成退化） |
| `cost_delta` | 共同用例的**单例平均成本**变化 |
| `p95_latency_delta` | 共同用例的 p95 延迟变化（ms） |
| `regressions` | 基线 pass、本次 fail 的用例 id |
| `improvements` | 基线 fail、本次 pass 的用例 id |
| `unchanged` | 两边结果相同的用例 |
| `new_cases` / `removed_cases` | 本次新增 / 基线有而本次没有的用例 |
| `regressed_checks` | 断言级退化：`case` / `check` / `detail` |
| `fixed_checks` | 断言级修复：`case` / `check` |
| `has_regressions` | 存在用例退化或断言退化 |

用例仍是 pass 但某个断言从通过变失败（例如通过率从 2/3 掉到 1/2）也能被 `regressed_checks` 抓到。

## 7. CLI 与 CI

```
php tools/eval.php <suite.php> \
    [--baseline=eval-baseline.json] [--json=eval-report.json] [--markdown=eval-report.md] \
    [--tag=faq] [--tag=json,agent] [--quiet]
```

`<suite.php>` 返回：

```php
<?php
use Relay\AI;
use Relay\Evaluation\EvalCase;
use Relay\Evaluation\EvalChecks;
use Relay\Evaluation\EvalSuite;

$ai = AI::make([...]);   // 任意方式构建

return [
    'ai'        => $ai,
    'suite'     => new EvalSuite('faq-regression', [
        new EvalCase('refund-1', '退款多久到账？', [EvalChecks::contains('7 个工作日')]),
    ]),
    'evaluator' => ['temperature' => 0.0],   // 可选
];
```

- 默认把 Markdown 报告打印到 stdout；指定 `--json` / `--markdown` 时写入文件，stdout 只打印一行摘要（加 `--quiet` 全部静默）；有 `--baseline` 时附带 `## Baseline comparison`。
- 退出码：`0` 全部通过且无回归；`1` 用法/配置/文件错误；`2` 有用例失败或出错；`3` 相对基线存在回归（`regressions` 或 `regressed_checks` 非空）。
- `--tag` 可重复或逗号分隔；过滤后为空套件视为通过（退出码 0）。

CI 用法示例：

```yaml
- name: Eval regression
  run: |
    php tools/eval.php evals/faq.php --baseline=evals/baseline.json --json=eval-report.json
  env:
    DEEPSEEK_API_KEY: ${{ secrets.DEEPSEEK_API_KEY }}
```

基线文件提交到仓库（或从上一个成功的 CI run 取回），有回归就非零退出、挡在合并前。

## 8. 扩展：LLM-as-judge 与语义相似度

内置断言刻意保持**确定、零额外调用**。开放式答案的质量判定用 `custom()` 自己接：

```php
// LLM as judge（额外产生一次模型调用，费用不在报告成本里，需自行计入）
EvalChecks::custom('judge: grounded', function (EvalOutput $out) use ($ai, $question): ?string {
    $verdict = trim($ai->ask(
        "回答是否只基于给定资料、没有编造？只回答 PASS 或 FAIL。\n问题：{$question}\n回答：{$out->answer}",
        null,
        null,
        0.0
    ));
    return strtoupper($verdict) === 'PASS' ? null : 'judge: '.$verdict;
});

// 语义相似度（向量余弦）
EvalChecks::custom('similar expects', function (EvalOutput $out) use ($embedder, $expected): ?string {
    $response = $embedder->embed([$out->text(), $expected]);
    [$a, $b] = $response->vectors;
    $dot = 0.0;
    foreach ($a as $i => $v) {
        $dot += $v * ($b[$i] ?? 0.0);
    }
    $sim = $dot / ((sqrt(array_sum(array_map(fn($v) => $v * $v, $a))) ?: 1.0)
                 * (sqrt(array_sum(array_map(fn($v) => $v * $v, $b))) ?: 1.0));
    return $sim >= 0.85 ? null : sprintf('cosine %.3f < 0.85', $sim);
});
```

## 9. 边界与未做的事（v2.11.0）

- **不内置** LLM-as-judge / 语义相似度断言（见第 8 节自行接）。
- **串行、单次采样**：每个用例跑 1 次，不支持并发、重复采样、pass@k 或置信区间；评测任务本身耗时就是串行总时长。
- **不做** HTML 报表、历史数据库、自动用例生成、prompt 版本管理；对比依赖你自己保存的 JSON 基线文件。
- **不计入 judge/自定义断言里的额外调用成本**：报告只统计被测链路的 `usage`。
- **响应缓存**：如果被测 `Relay` 开了 `ResponseCache`，重复用例可能命中缓存（`trace.cache_hit` 会体现，usage 与成本会变低）——做稳定的成本基线时请用独立、关闭缓存的环境或不同前缀。
- **`agent` / `custom` 模式无 `CallTrace`**：`retries` / `fallbacks` 等 trace 计数为 0；token 与成本仍按 `usage` 计算（`agent` 使用 `AgentResult->usage`，模型取用例/`AI` 默认模型）。
- 并发调用同一 `AI`/`Relay` 的线程安全不在本工具的承诺内（评测器本身单线程）。

## 相关文档

- [离线示例](../examples/eval-regression.php) — 脚本化模型跑 4 种模式 + 模拟回归对比
- [可观测性](./observability.md) — `CallTrace`、`CostEstimator`、`UsageMeter`
- [结构化输出](./getting-started.md#结构化输出) — `chatJson()` 与 `json_repair`
- [知识库问答](./rag/knowledge-base.md) — `rag` 模式的被评测链路
