<?php

declare(strict_types=1);

/**
 * The checks tools/benchmark.php holds a run to: a budget file whose every
 * limit is a number, and each size's measurements against those limits.
 *
 * The runner cast each limit with `(float)`, so a missing one read as 0 and a
 * quoted one as whatever it started with, and a file with no sizes ran nothing
 * and passed. Peak memory comes from /proc, and a reading of 0 there means the
 * measurement failed, not that the scans used no memory.
 */

require_once __DIR__ . '/budget-numbers.php';

/** The limits every size declares, each a maximum the measurement must not exceed. */
const BENCHMARK_METRICS = ['cold_scan_seconds', 'incremental_scan_seconds', 'query_seconds', 'peak_rss_mb', 'sqlite_mb'];

/**
 * The scenarios a budget file may hold, each with its own corpus and the one
 * limit it declares: the median incremental scan after an edit. Each maps to
 * the language of its corpus, as `generate-test-fidelity-corpus.php` takes it.
 */
const BENCHMARK_SCENARIOS = ['test_fidelity_rescan_one_file' => 'typescript', 'test_fidelity_rescan_one_file_php' => 'php', 'test_fidelity_rescan_one_file_python' => 'python', 'test_fidelity_rescan_one_file_rust' => 'rust'];

/**
 * The on-request scenarios, each with the one limit it declares: the median
 * of one on-request query over a size profile's corpus with what that tool
 * reads added (`generate-on-request-corpus.php`). Each names its profile's
 * file count, the corpus options, the command and its arguments, and how
 * many items, and fixture files checked, a run must report for it to measure
 * the work it is for. The `audit_tests` corpus is committed to git and its
 * first two services edited, so `STALE_SINCE` reads a git-diff too; it gives
 * 14 `OVER_MOCKING` (the first and every fifth TypeScript and Python test),
 * 9 `STALE_SINCE` (the three tests per language doubling an edited service)
 * and one scan-tier `MOCKS_SUBJECT` (PHP's first test doubles its own
 * subject), 24 in all. The fixtures corpus gives one `FIXTURE_DRIFT` per
 * tenth file, 50 in all.
 */
const BENCHMARK_QUERY_SCENARIOS = [
    'audit_tests_on_request_medium' => [
        'files_per_language' => 30,
        'corpus' => ['--tests'],
        'git' => true,
        'command' => 'audit-tests',
        'arguments' => ['--tier=all', '--scope=git-diff', '--base-ref=HEAD', '--limit=200'],
        'least_items' => 24,
        'fixtures_checked' => null,
    ],
    'check_fixtures_medium' => [
        'files_per_language' => 30,
        'corpus' => ['--fixtures=500'],
        'git' => false,
        'command' => 'check-fixtures',
        'arguments' => ['--limit=200'],
        'least_items' => 50,
        'fixtures_checked' => 500,
    ],
];

/**
 * Why the benchmark budgets cannot be enforced as they stand; empty when they can.
 *
 * @return list<string>
 */
function benchmarkBudgetErrors(mixed $budgets): array
{
    if (!is_array($budgets) || ($budgets['schema_version'] ?? null) !== 1 || !is_array($budgets['sizes'] ?? null)) {
        return ['the file must hold schema_version 1 and an object of sizes.'];
    }
    $errors = [];
    foreach ($budgets['sizes'] as $size => $limits) {
        if (!is_string($size) || str_contains($size, '/') || in_array($size, ['.', '..'], true) || !is_array($limits)) {
            $errors[] = sprintf('sizes.%s must be an object of limits.', (string) $size);
            continue;
        }
        $count = $limits['files_per_language'] ?? null;
        if (!is_int($count) || $count < 1) {
            $errors[] = sprintf('sizes.%s.files_per_language must be a whole number at least 1.', $size);
        }
        foreach (BENCHMARK_METRICS as $metric) {
            $error = budgetNumberError(sprintf('sizes.%s.%s', $size, $metric), $limits[$metric] ?? null, 0.0);
            if ($error !== null) {
                $errors[] = $error;
            }
        }
    }

    return [...$errors, ...benchmarkScenarioErrors($budgets['scenarios'] ?? [])];
}

/**
 * Why the optional scenarios cannot be enforced; empty when they can.
 *
 * @return list<string>
 */
function benchmarkScenarioErrors(mixed $scenarios): array
{
    if (!is_array($scenarios) || ($scenarios !== [] && array_is_list($scenarios))) {
        return ['scenarios must be an object of scenarios.'];
    }
    $errors = [];
    foreach ($scenarios as $name => $limits) {
        if (!isset(BENCHMARK_SCENARIOS[$name]) && !isset(BENCHMARK_QUERY_SCENARIOS[$name])) {
            $errors[] = sprintf('scenarios.%s is not a scenario the benchmark runs (%s).', (string) $name, implode(', ', [...array_keys(BENCHMARK_SCENARIOS), ...array_keys(BENCHMARK_QUERY_SCENARIOS)]));
            continue;
        }
        $metric = isset(BENCHMARK_SCENARIOS[$name]) ? 'incremental_scan_seconds' : 'query_seconds';
        $error = budgetNumberError(sprintf('scenarios.%s.%s', $name, $metric), is_array($limits) ? ($limits[$metric] ?? null) : null, 0.0);
        if ($error !== null) {
            $errors[] = $error;
        }
    }

    return $errors;
}

/**
 * Each limit one size's measurements broke.
 *
 * `$memoryMeasurable` says whether /proc was there to read peak memory from;
 * where it was, a peak of 0 is a failed measurement and is refused as one.
 *
 * @param array<string, int|float> $limits @param array<string, mixed> $actual
 * @return list<string>
 */
function benchmarkViolations(string $size, array $limits, array $actual, bool $memoryMeasurable): array
{
    $violations = [];
    foreach (BENCHMARK_METRICS as $metric) {
        if (budgetNumberError($metric, $actual[$metric] ?? null, 0) !== null || ($metric !== 'peak_rss_mb' && $actual[$metric] == 0)) {
            $violations[] = "$size.$metric was not measured";
        } elseif ((float) $actual[$metric] > (float) $limits[$metric]) {
            $violations[] = sprintf('%s.%s %.2f exceeds %.2f', $size, $metric, $actual[$metric], $limits[$metric]);
        }
    }
    if ($memoryMeasurable && in_array($actual['peak_rss_mb'] ?? null, [0.0, 0], true)) {
        $violations[] = sprintf('%s.peak_rss_mb was not measured: /proc reported no resident memory for the scans', $size);
    }

    return $violations;
}

/**
 * The scenario's limit its median incremental scan broke, if it broke it.
 *
 * @return list<string>
 */
function benchmarkScenarioViolations(string $scenario, float $limit, float $seconds, string $metric = 'incremental_scan_seconds'): array
{
    return $seconds > $limit ? [sprintf('scenarios.%s.%s %.2f exceeds %.2f', $scenario, $metric, $seconds, $limit)] : [];
}

/**
 * Why an on-request scenario's query does not measure what it is for, or
 * null when it does: a run that reported fewer items than the scenario's
 * `least_items`, or checked other than the fixture files its corpus holds,
 * would time a cheaper answer and pass for the wrong reason.
 */
function benchmarkQueryScenarioError(string $scenario, int $round, mixed $items, mixed $checked): ?string
{
    $expected = BENCHMARK_QUERY_SCENARIOS[$scenario];
    if (!is_int($items) || $items < $expected['least_items']) {
        return sprintf('scenarios.%s round %d reported %s items, fewer than the %d its corpus gives; it would not measure the query it is for.', $scenario, $round + 1, is_int($items) ? (string) $items : 'an unknown number of', $expected['least_items']);
    }
    if ($expected['fixtures_checked'] !== null && $checked !== $expected['fixtures_checked']) {
        return sprintf('scenarios.%s round %d checked %s fixture files, not the %d its corpus holds; it would not measure the query it is for.', $scenario, $round + 1, is_int($checked) ? (string) $checked : 'an unknown number of', $expected['fixtures_checked']);
    }

    return null;
}

/**
 * Why a scenario's rescan does not measure what it is for, or null when it
 * does: the edit has to make the scan parse the files its corpus says it
 * reaches (the production file, and for TypeScript, Python and Rust every
 * test file again), or the median would time a rescan of fewer files and pass
 * for the wrong reason.
 */
function benchmarkScenarioParseError(string $scenario, int $round, int $expected, mixed $parsed): ?string
{
    return $parsed === $expected ? null : sprintf(
        'scenarios.%s round %d parsed %s files, not the %d its edit reaches; it would not measure the rescan it is for.',
        $scenario,
        $round + 1,
        is_int($parsed) ? (string) $parsed : 'an unknown number of',
        $expected,
    );
}

/** A missing command sample invalidates the peak for the whole run.
 * @param non-empty-list<int> $samples
 */
function benchmarkPeak(array $samples): int
{
    return min($samples) > 0 ? max($samples) : 0;
}

const BENCHMARK_PHASES = ['cold', 'warm', 'incremental'];

/** These caps must apply to every cold, unchanged and edited sample. */
const BENCHMARK_COSTS = [
    'history' => ['refresh_seconds', 'query_seconds', 'peak_rss_bytes', 'sidecar_bytes', 'git_calls'],
    'combined' => ['scan_seconds', 'first_useful_seconds', 'elapsed_seconds', 'query_seconds', 'peak_rss_bytes', 'storage_bytes', 'git_calls', 'overlap_rss_bytes'],
];

/**
 * Reject mismatched corpora, incomplete caps and misspelled metrics before timing.
 *
 * @return list<string>
 */
function benchmarkHistoryErrors(array $history, array $sizes): array
{
    if (($history['schema_version'] ?? null) !== 1) {
        return ['expected history schema_version 1'];
    }
    $errors = [];
    foreach ($sizes as $name => $size) {
        if (($history['sizes'][$name]['source_files'] ?? null) !== 3 * $size['files_per_language']) {
            $errors[] = "sizes.$name.source_files does not match the structural corpus.";
        }
        foreach (BENCHMARK_COSTS as $group => $metrics) {
            $key = "costs.$name.$group";
            $limits = budgetAt($history, $key);
            foreach ($metrics as $metric) {
                $error = budgetNumberError("$key.$metric", $limits[$metric] ?? null, 0);
                if ($error !== null) {
                    $errors[] = $error;
                }
            }
            if (is_array($limits) && array_diff(array_keys($limits), $metrics) !== []) {
                $errors[] = "$key contains unknown metrics.";
            }
        }
    }
    return $errors;
}

/**
 * Check one scheduled comparison, including the uncapped disabled control.
 *
 * @return list<string>
 */
function benchmarkPhaseViolations(string $name, array $caps, array $sample): array
{
    $required = array_fill_keys(BENCHMARK_COSTS['combined'], null);
    $violations = benchmarkCostViolations("disabled.$name", $required, $sample['disabled'] ?? []);
    foreach (array_keys(BENCHMARK_COSTS) as $group) {
        array_push($violations, ...benchmarkCostViolations("$group.$name", $caps[$group], $sample[$group] ?? []));
    }
    return $violations;
}

/**
 * Each required metric represents positive work on this seeded corpus.
 * A null upper bound requires the sample without limiting its magnitude.
 * In particular, a lost RSS sample cannot pass a memory cap as zero.
 *
 * @return list<string>
 */
function benchmarkCostViolations(string $name, array $limits, array $actual): array
{
    if ($actual === []) {
        return ["$name was not measured"];
    }
    $violations = [];
    foreach ($limits as $metric => $limit) {
        $value = $actual[$metric] ?? null;
        if (budgetNumberError($metric, $value, 0) !== null || $value <= 0) {
            $violations[] = "$name.$metric was not measured";
        } elseif ($limit !== null && $value > $limit) {
            $violations[] = "$name.$metric $value exceeds $limit";
        }
    }
    return $violations;
}

/**
 * Run a command under a wall-clock and peak-RSS measurement, killing it past the timeout.
 *
 * @return array{exit_code: int, stdout: string, stderr: string, seconds: float, peak_rss_bytes: int}
 */
function runMeasured(array $command, float $timeoutSeconds): array
{
    return measureCommands(['command' => $command], $timeoutSeconds)['command'];
}

/**
 * Sample simultaneous resident sets. A sum of independent high-water marks
 * can overcharge sequential work, while their maximum hides concurrent work.
 *
 * @param array<string,list<string>> $commands
 * @return array<string,array<string,mixed>>
 */
function measureCommands(array $commands, float $timeoutSeconds): array
{
    $processes = $pipes = $runs = [];
    $peak = $overlap = 0;
    $started = hrtime(true);
    try {
        foreach ($commands as $name => $command) {
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$name], dirname(__DIR__, 2));
            if (!is_resource($process)) {
                throw new RuntimeException('Unable to start benchmark command.');
            }
            $processes[$name] = $process;
            foreach ($pipes[$name] as $pipe) {
                stream_set_blocking($pipe, false);
            }
            $runs[$name] = ['stdout' => '', 'stderr' => '', 'peak_rss_bytes' => 0];
        }
        while ($processes !== []) {
            $rss = [];
            foreach ($processes as $name => $process) {
                $status = proc_get_status($process);
                $rss[$name] = processTreeRss((int) $status['pid']);
                $runs[$name]['peak_rss_bytes'] = max($runs[$name]['peak_rss_bytes'], $rss[$name]);
                $runs[$name]['stdout'] .= stream_get_contents($pipes[$name][1]);
                $runs[$name]['stderr'] .= stream_get_contents($pipes[$name][2]);
                $elapsed = (hrtime(true) - $started) / 1e9;
                if (!$status['running']) {
                    $runs[$name]['exit_code'] = $status['exitcode'];
                    $runs[$name]['seconds'] = round($elapsed, 6);
                    proc_close($process);
                    unset($processes[$name]);
                } elseif ($elapsed > $timeoutSeconds) {
                    throw new RuntimeException(sprintf('Benchmark command exceeded %.1f seconds.', $timeoutSeconds));
                }
            }
            $peak = max($peak, array_sum($rss));
            if (count($rss) > 1 && min($rss) > 0) {
                $overlap = max($overlap, array_sum($rss));
            }
            if ($processes !== []) {
                usleep(5_000);
            }
        }
    } finally {
        foreach ($processes as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
    }
    foreach ($runs as $name => $run) {
        $runs[$name]['group_peak_rss_bytes'] = $peak;
        $runs[$name]['overlap_rss_bytes'] = $overlap;
    }
    return $runs;
}

/** Peak resident memory across a process and its children, since scanners fan out into workers. */
function processTreeRss(int $pid): int
{
    if ($pid <= 0) {
        return 0;
    }
    $rss = 0;
    $status = @file_get_contents(sprintf('/proc/%d/status', $pid));
    if (is_string($status) && preg_match('/^VmRSS:\s+(\d+)\s+kB$/m', $status, $match)) {
        $rss += (int) $match[1] * 1024;
    }
    $children = @file_get_contents(sprintf('/proc/%d/task/%d/children', $pid, $pid));
    if (is_string($children)) {
        foreach (preg_split('/\s+/', trim($children)) ?: [] as $child) {
            if ($child !== '') {
                $rss += processTreeRss((int) $child);
            }
        }
    }

    return $rss;
}

/**
 * Validate the entire schedule before comparing any samples. A baseline-only
 * run establishes variation. Match by iteration even when arm order reverses.
 *
 * @param list<array<string,mixed>> $schedule
 * @param array<string,string> $builds
 * @param list<array<string,mixed>> $samples
 * @return list<array<string,mixed>>
 */
function benchmarkComparison(array $schedule, array $builds, string $environment, array $samples): array
{
    if (!$schedule || !preg_match('/^[a-f0-9]{64}$/D', $environment)
        || !in_array(array_keys($builds), [['baseline'], ['baseline', 'candidate']], true)) {
        throw new InvalidArgumentException('Missing schedule, environment or build.');
    }
    foreach ($builds as $sha) {
        if (!preg_match('/^[a-f0-9]{40}$/D', $sha)) {
            throw new InvalidArgumentException('Invalid analyzer revision.');
        }
    }
    $planned = [];
    foreach ($schedule as $spec) {
        $id = $spec['scenario'] ?? null;
        if (!is_string($id) || $id === '' || isset($planned[$id])
            || !is_string($spec['cache'] ?? null) || $spec['cache'] === ''
            || !is_int($spec['workers'] ?? null) || $spec['workers'] < 1
            || !in_array($spec['unit'] ?? null, ['ms', 'bytes', 'files/s', 'calls'], true)
            || !preg_match('/^[a-f0-9]{64}$/D', $spec['corpus'] ?? '')) {
            throw new InvalidArgumentException('Invalid or duplicate scenario.');
        }
        $planned[$id] = $spec;
    }
    $series = [];
    foreach ($samples as $row) {
        $id = $row['scenario'] ?? '';
        $arm = $row['arm'] ?? '';
        $i = $row['iteration'] ?? null;
        $value = $row['value'] ?? null;
        if (!isset($planned[$id], $builds[$arm]) || ($row['analyzer'] ?? null) !== $builds[$arm]
            || ($row['environment'] ?? null) !== $environment || !in_array($i, [1, 2, 3], true)
            || isset($series[$id][$arm][$i]) || (!is_int($value) && !is_float($value))
            || !is_finite($value) || $value < 0 || ($value == 0 && $planned[$id]['unit'] !== 'bytes')) {
            throw new InvalidArgumentException('Invalid or duplicate sample for ' . $id);
        }
        foreach ($planned[$id] as $key => $expected) {
            if (($row[$key] ?? null) !== $expected) {
                throw new InvalidArgumentException("Incompatible $key for $id");
            }
        }
        $series[$id][$arm][$i] = $value;
    }
    $report = [];
    foreach ($planned as $id => $spec) {
        $values = $series[$id] ?? [];
        foreach ($builds as $arm => $sha) {
            $runs = $values[$arm] ?? [];
            if (count($runs) !== 3) {
                throw new InvalidArgumentException("Missing samples for $arm $id");
            }
            sort($runs);
            $spec[$arm] = ['median' => $runs[1], 'min' => $runs[0], 'max' => $runs[2], 'spread' => $runs[2] - $runs[0]];
        }
        if (isset($builds['candidate'])) {
            $spec += benchmarkDifferences($spec, $values);
        }
        $report[] = $spec;
    }

    return $report;
}

/**
 * Use the median matched difference, with support from two individual pairs.
 * Only elapsed time and storage or memory costs have predeclared thresholds.
 *
 * @param array<string,mixed> $spec
 * @param array<string,array<int,int|float>> $values
 * @return array<string,mixed>
 */
function benchmarkDifferences(array $spec, array $values): array
{
    $floor = ['ms' => 10, 'bytes' => 1_048_576][$spec['unit']] ?? INF;
    $deltas = [];
    $better = $worse = 0;
    foreach ([1, 2, 3] as $i) {
        $before = $values['baseline'][$i];
        $delta = $values['candidate'][$i] - $before;
        $deltas[] = $delta;
        $better += (int) (-$delta >= max($floor, $before * 0.05));
        $worse += (int) ($delta >= max($floor, $before * 0.10));
    }
    $sorted = $deltas;
    sort($sorted);
    $median = $sorted[1];
    $base = $spec['baseline']['median'];
    $spread = max($spec['baseline']['spread'], $spec['candidate']['spread']);

    return [
        'differences' => $deltas,
        'medianDifference' => $median,
        'percent' => $base > 0 ? $median / $base * 100 : null,
        'uncertain' => abs($median) <= $spread,
        'flag' => $better >= 2 && -$median >= $base * 0.05 ? 'improvement'
            : ($worse >= 2 && $median >= $base * 0.10 ? 'regression' : null),
    ];
}
