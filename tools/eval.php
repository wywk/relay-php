<?php

declare(strict_types=1);

/**
 * Regression evaluation runner.
 *
 * Usage:
 *   php tools/eval.php <suite.php> [--baseline=report.json] [--json=out.json]
 *                      [--markdown=out.md] [--tag=faq] [--tag=json,agent] [--quiet]
 *
 * <suite.php> must return an array:
 *   [
 *     'ai'        => Relay\AI,          // required
 *     'suite'     => Relay\Evaluation\EvalSuite, // required
 *     'evaluator' => [...],             // optional Evaluator options
 *   ]
 *
 * Exit codes:
 *   0  every case passed (and no regression when a baseline is supplied)
 *   1  usage / configuration / IO error
 *   2  at least one case failed or errored
 *   3  a baseline was supplied and at least one regression was found
 */

$autoload = __DIR__.'/../vendor/autoload.php';
if (! is_file($autoload)) {
    fwrite(STDERR, "Cannot find vendor/autoload.php — run composer install first.\n");
    exit(1);
}
require $autoload;

use Relay\AI;
use Relay\Evaluation\EvalReport;
use Relay\Evaluation\EvalSuite;
use Relay\Evaluation\Evaluator;
use Relay\Exceptions\RelayException;

$usage = <<<'TXT'
Usage: php tools/eval.php <suite.php> [options]

Options:
  --baseline=<file.json>   Compare the run against a previous JSON report
  --json=<file.json>       Write the full report as JSON
  --markdown=<file.md>     Write the Markdown report to a file
  --tag=<tag>[,<tag>...]   Only run cases carrying one of the tags (repeatable)
  --quiet                  Suppress the report output (files are still written)
  -h, --help               Show this help

Exit codes: 0 pass, 1 usage/config error, 2 case failures/errors, 3 regressions.

TXT;

$baselinePath = null;
$jsonPath = null;
$markdownPath = null;
$tags = [];
$quiet = false;
$suiteFile = null;

for ($i = 1; $i < $argc; $i++) {
    $arg = $argv[$i];
    if ($arg === '-h' || $arg === '--help') {
        echo $usage;
        exit(0);
    }
    if ($arg === '--quiet') {
        $quiet = true;
        continue;
    }
    if (strpos($arg, '--baseline=') === 0) {
        $baselinePath = substr($arg, strlen('--baseline='));
        continue;
    }
    if (strpos($arg, '--json=') === 0) {
        $jsonPath = substr($arg, strlen('--json='));
        continue;
    }
    if (strpos($arg, '--markdown=') === 0) {
        $markdownPath = substr($arg, strlen('--markdown='));
        continue;
    }
    if (strpos($arg, '--tag=') === 0) {
        foreach (explode(',', substr($arg, strlen('--tag='))) as $tag) {
            $tag = trim($tag);
            if ($tag !== '') {
                $tags[] = $tag;
            }
        }
        continue;
    }
    if (strpos($arg, '--') === 0) {
        fwrite(STDERR, "Unknown option: {$arg}\n\n{$usage}");
        exit(1);
    }
    if ($suiteFile !== null) {
        fwrite(STDERR, "Unexpected argument: {$arg}\n\n{$usage}");
        exit(1);
    }
    $suiteFile = $arg;
}

if ($suiteFile === null) {
    fwrite(STDERR, "Missing suite file.\n\n{$usage}");
    exit(1);
}
if (! is_file($suiteFile)) {
    fwrite(STDERR, "Suite file not found: {$suiteFile}\n");
    exit(1);
}

try {
    $definition = (static function (string $path) {
        return require $path;
    })($suiteFile);
} catch (\Throwable $e) {
    fwrite(STDERR, "Failed to load suite file: {$e->getMessage()}\n");
    exit(1);
}

if (! is_array($definition) || ! isset($definition['ai'], $definition['suite'])) {
    fwrite(STDERR, "Suite file must return ['ai' => AI, 'suite' => EvalSuite, 'evaluator' => ?array].\n");
    exit(1);
}
if (! $definition['ai'] instanceof AI) {
    fwrite(STDERR, "Suite file key 'ai' must be a Relay\\AI instance.\n");
    exit(1);
}
if (! $definition['suite'] instanceof EvalSuite) {
    fwrite(STDERR, "Suite file key 'suite' must be a Relay\\Eval\\EvalSuite instance.\n");
    exit(1);
}
$evaluatorOptions = isset($definition['evaluator']) && is_array($definition['evaluator'])
    ? $definition['evaluator']
    : [];

/** @var AI $ai */
$ai = $definition['ai'];
/** @var EvalSuite $suite */
$suite = $definition['suite'];
if ($tags !== []) {
    $suite = $suite->filterByTags($tags);
}

$baseline = null;
if ($baselinePath !== null) {
    if (! is_file($baselinePath)) {
        fwrite(STDERR, "Baseline report not found: {$baselinePath}\n");
        exit(1);
    }
    try {
        $baseline = EvalReport::fromJson((string) file_get_contents($baselinePath));
    } catch (RelayException $e) {
        fwrite(STDERR, "Invalid baseline report: {$e->getMessage()}\n");
        exit(1);
    }
}

try {
    $evaluator = new Evaluator($ai, $evaluatorOptions);
    $report = $evaluator->run($suite);
} catch (\Throwable $e) {
    fwrite(STDERR, 'Evaluation aborted: '.get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}

$diff = $baseline !== null ? $report->compare($baseline) : null;

if ($jsonPath !== null) {
    if (@file_put_contents($jsonPath, $report->toJson()."\n") === false) {
        fwrite(STDERR, "Cannot write JSON report to {$jsonPath}\n");
        exit(1);
    }
}
if ($markdownPath !== null) {
    $md = $report->toMarkdown();
    if ($diff !== null) {
        $md .= "\n".renderComparison($diff);
    }
    if (@file_put_contents($markdownPath, $md) === false) {
        fwrite(STDERR, "Cannot write Markdown report to {$markdownPath}\n");
        exit(1);
    }
}

if (! $quiet) {
    if ($jsonPath === null && $markdownPath === null) {
        echo $report->toMarkdown();
        if ($diff !== null) {
            echo "\n".renderComparison($diff);
        }
    } else {
        $summary = $report->summary();
        echo sprintf(
            "suite: %s — %d/%d passed (%s), avg score %s, cost %s USD, p95 %s ms\n",
            $report->suite,
            $summary['passed'],
            $summary['total'],
            number_format($summary['pass_rate'] * 100.0, 1).'%',
            number_format($summary['score_avg'], 2),
            number_format($summary['cost']['total'], 6, '.', ''),
            number_format($summary['latency']['p95'], 0)
        );
        if ($diff !== null) {
            echo renderComparison($diff);
        }
    }
}

if ($diff !== null && $diff['has_regressions']) {
    exit(3);
}
if ($report->failed() > 0) {
    exit(2);
}
exit(0);

/**
 * @param array<string, mixed> $diff
 */
function renderComparison(array $diff): string
{
    $lines = [];
    $lines[] = '## Baseline comparison';
    $lines[] = '';
    $lines[] = sprintf('- pass rate (common cases): %+.1f%%', $diff['pass_rate_delta'] * 100.0);
    $lines[] = sprintf('- avg score (common cases): %+.2f', $diff['score_avg_delta']);
    $lines[] = sprintf('- avg cost per case (common cases): %+.6f USD', $diff['cost_delta']);
    $lines[] = sprintf('- p95 latency (common cases): %+.0f ms', $diff['p95_latency_delta']);
    $lines[] = sprintf('- regressions: %s', $diff['regressions'] === [] ? 'none' : implode(', ', $diff['regressions']));
    foreach ($diff['regressed_checks'] as $row) {
        $lines[] = sprintf(
            '  - %s: %s%s',
            $row['case'],
            $row['check'],
            $row['detail'] !== null && $row['detail'] !== '' ? ' — '.$row['detail'] : ''
        );
    }
    if ($diff['improvements'] !== []) {
        $lines[] = '- improvements: '.implode(', ', $diff['improvements']);
    }
    if ($diff['fixed_checks'] !== []) {
        $fixed = [];
        foreach ($diff['fixed_checks'] as $row) {
            $fixed[] = $row['case'].': '.$row['check'];
        }
        $lines[] = '- fixed checks: '.implode(', ', $fixed);
    }
    if ($diff['new_cases'] !== []) {
        $lines[] = '- new cases: '.implode(', ', $diff['new_cases']);
    }
    if ($diff['removed_cases'] !== []) {
        $lines[] = '- removed cases: '.implode(', ', $diff['removed_cases']);
    }

    return implode("\n", $lines)."\n";
}
