<?php

declare(strict_types=1);

/*
 *   tools/benchmark [--budgets=FILE] [--history-budgets=FILE] [--report=FILE] [--analyzer=DIR]
 *   tools/benchmark [BUDGETS [REPORT]]
 *   tools/benchmark --profile /absolute/trusted/analyzer [ARG ...]
 *   tools/benchmark --compare < samples.json
 *
 * Runs each size of the budget file, then each of its scenarios.
 *
 * Exit 0 passes, 1 means a limit was exceeded or nothing was measured, 2 or
 * higher that the budget file is invalid or a run failed.
 */
require_once __DIR__ . '/lib/benchmark-budgets.php';

// The scans measured here start no detached metrics warmer: it would outlive the run and skew the timings.
putenv('KNOSSOS_NO_WARM=1');

const BENCHMARK_ROOT = __DIR__ . '/..';

/**
 * Shape one run's measurements for the machine-readable report.
 *
 * @param array<string, mixed> $run @return array<string, mixed>
 */
function jsonObject(array $run): array
{
    if ($run['exit_code'] !== 0) {
        throw new RuntimeException(trim($run['stderr']) ?: 'Benchmark command failed.');
    }
    $decoded = json_decode($run['stdout'], true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new RuntimeException('Benchmark command returned invalid JSON.');
    }

    return $decoded;
}

/** Delete a directory tree, used to reset a corpus between runs. */
function removeTree(string $path): void
{
    if (!str_starts_with($path, sys_get_temp_dir() . '/knossos-benchmark-') || !is_dir($path)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($iterator as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($path);
}

/** How many edit-and-rescan rounds a scenario's median is taken over. */
const SCENARIO_ROUNDS = 5;

/**
 * Run a test-fidelity scenario under `$directory`: a cold scan of its corpus,
 * then rounds of editing the one production file and scanning again. Each
 * round judges every one of the twenty doubles again; the TypeScript, Python
 * and Rust corpora read their five test files again, the PHP one reuses them.
 * A round that parsed any other number of files than the corpus says fails
 * the run; the median round is the measurement.
 *
 * @return array<string, mixed>
 */
function runTestFidelityScenario(string $analyzer, string $scenario, string $directory, float $limit): array
{
    $corpus = $directory . '/corpus';
    $database = $directory . '/knossos.sqlite';
    $generation = jsonObject(runMeasured([PHP_BINARY, __DIR__ . '/generate-test-fidelity-corpus.php', $corpus, BENCHMARK_SCENARIOS[$scenario]], 30));
    $scan = static fn(string $mode, float $timeout): array => runMeasured([
        PHP_BINARY, $analyzer . '/bin/knossos', 'scan', $corpus,
        '--mode=' . $mode, '--snapshot-retention=2', '--db=' . $database, '--json',
    ], $timeout);
    $cold = $scan('full', $limit * 3 + 30);
    jsonObject($cold);
    $rounds = [];
    $stages = [];
    // The files the edit reaches: the production file, and for TypeScript, Python and Rust every test file of its doubles.
    $reached = (int) $generation['parsed_files'];
    for ($round = 0; $round < SCENARIO_ROUNDS; ++$round) {
        $production = $corpus . '/' . $generation['production_file'];
        file_put_contents($production, (string) file_get_contents($production) . sprintf((string) $generation['edit'], $round));
        $incremental = $scan('incremental', $limit * 1.5 + 30);
        $result = jsonObject($incremental);
        $error = benchmarkScenarioParseError($scenario, $round, $reached, $result['data']['parsed_files'] ?? null);
        if ($error !== null) {
            throw new RuntimeException($error);
        }
        $stages[] = $result['data']['metrics']['stages_ms'] ?? [];
        $rounds[] = $incremental['seconds'];
    }
    $sorted = $rounds;
    sort($sorted);
    $median = $sorted[intdiv(count($sorted), 2)];

    return [
        'corpus_sha256' => $generation['corpus_sha256'],
        'cold_scan_seconds' => $cold['seconds'],
        'incremental_scan_seconds' => $median,
        'incremental_parsed_files' => $reached,
        'incremental_rounds_seconds' => $rounds,
        'incremental_stages_ms' => $stages[array_search($median, $rounds, true)],
    ];
}

/**
 * Run an on-request scenario under `$directory`: generate its corpus (and,
 * for `audit_tests`, commit it to git and edit its first two services in
 * every language), scan it cold, then time the scenario's query five times.
 * A round whose answer holds fewer items than the scenario's `least_items`,
 * or checked other fixture files than the corpus holds, fails the run; the
 * median round is the measurement.
 *
 * @return array<string, mixed>
 */
function runQueryScenario(string $analyzer, string $scenario, string $directory, float $limit): array
{
    $spec = BENCHMARK_QUERY_SCENARIOS[$scenario];
    $corpus = $directory . '/corpus';
    $database = $directory . '/knossos.sqlite';
    $generation = jsonObject(runMeasured([PHP_BINARY, __DIR__ . '/generate-on-request-corpus.php', $corpus, (string) $spec['files_per_language'], ...$spec['corpus']], 60));
    if ($spec['git']) {
        $git = static fn(string ...$arguments): array => runMeasured(['git', '-C', $corpus, '-c', 'user.name=benchmark', '-c', 'user.email=benchmark@example.invalid', '-c', 'commit.gpgsign=false', ...$arguments], 30);
        foreach ([['init', '--quiet'], ['add', '--all'], ['commit', '--quiet', '-m', 'benchmark corpus']] as $arguments) {
            if ($git(...$arguments)['exit_code'] !== 0) {
                throw new RuntimeException('Unable to commit the on-request benchmark corpus to git.');
            }
        }
        foreach (['php/src/Service%04d.php', 'typescript/src/service-%04d.ts', 'python/app/service_%04d.py'] as $pattern) {
            foreach ([0, 1] as $index) {
                $file = $corpus . '/' . sprintf($pattern, $index);
                file_put_contents($file, (string) file_get_contents($file) . (str_ends_with($file, '.py') ? "\n\nBENCHMARK_CHANGE = True\n" : "\n// benchmark change\n"));
            }
        }
    }
    $cold = runMeasured([
        PHP_BINARY, $analyzer . '/bin/knossos', 'scan', $corpus,
        '--mode=full', '--snapshot-retention=2', '--db=' . $database, '--json',
    ], 120);
    $scan = jsonObject($cold);
    $rounds = [];
    $answer = [];
    for ($round = 0; $round < SCENARIO_ROUNDS; ++$round) {
        $query = runMeasured([
            PHP_BINARY, $analyzer . '/bin/knossos', $spec['command'], (string) $scan['project_id'],
            ...$spec['arguments'], '--db=' . $database, '--json',
        ], $limit * 1.5 + 30);
        $answer = jsonObject($query)['data'] ?? [];
        $error = benchmarkQueryScenarioError($scenario, $round, $answer['total'] ?? null, $answer['scanned'] ?? null);
        if ($error !== null) {
            throw new RuntimeException($error);
        }
        $rounds[] = $query['seconds'];
    }
    $sorted = $rounds;
    sort($sorted);

    return [
        'corpus_sha256' => $generation['corpus_sha256'],
        'cold_scan_seconds' => $cold['seconds'],
        'query_seconds' => $sorted[intdiv(count($sorted), 2)],
        'query_rounds_seconds' => $rounds,
        'items' => $answer['total'],
        'partial' => $answer['partial'] ?? null,
        'categories' => array_count_values(array_column($answer['items'] ?? [], 'category')),
    ];
}

/** Commit deterministic changes only in the temporary fixture. */
function benchmarkCommit(string $corpus, string $message): void
{
    $steps = [['add', '--all', '--', '.', ':(exclude)knossos.jsonc'], ['commit', '-qm', $message]];
    if (!is_dir($corpus . '/.git')) {
        array_unshift($steps, ['init', '-q']);
    }
    foreach ($steps as $args) {
        $run = runMeasured(['git', '-C', $corpus, '-c', 'user.name=benchmark', '-c', 'user.email=benchmark@example.invalid', '-c', 'core.hooksPath=/dev/null', ...$args], 10);
        if ($run['exit_code'] !== 0) {
            throw new RuntimeException('Benchmark Git setup failed: ' . $run['stderr']);
        }
    }
}

/**
 * Count all Git invocations including hardening probes. Record one byte per
 * call, with separate counters for the graph and history commands.
 */
function benchmarkGitCounter(string $directory): string
{
    mkdir($directory, 0700, true);
    $script = "#!/bin/sh\nprintf x >> " . escapeshellarg($directory . '/count') . " || exit 1\n"
        . 'for arg do if [ "$arg" = log ]; then printf x >> ' . escapeshellarg($directory . '/logs') . ' || exit 1; fi; done' . "\n"
        . 'PATH=' . escapeshellarg((string) getenv('PATH')) . ' exec git "$@"' . "\n";
    file_put_contents($directory . '/git', $script);
    chmod($directory . '/git', 0700);
    return 'PATH=' . $directory . ':' . getenv('PATH');
}

/** Sum persistent files after all workers close, including any remaining SQLite journals. */
function benchmarkBytes(string $pattern): int
{
    clearstatcache();
    $total = 0;
    foreach (glob($pattern, GLOB_NOSORT) ?: [] as $path) {
        if (is_file($path)) {
            $total += filesize($path);
        }
    }
    return $total;
}

/**
 * Hold HEAD and the source tree fixed across both modes, changing only
 * history.enabled. The two independent databases persist across phases.
 *
 * @return array<string,array<string,array<string,mixed>>>
 */
function benchmarkHistory(string $analyzer, string $directory, int $count, string $hash): array
{
    $corpus = $directory . '/corpus';
    $generation = jsonObject(runMeasured([PHP_BINARY, __DIR__ . '/generate-benchmark-corpus.php', $corpus, (string) $count], 30));
    if ($generation['corpus_sha256'] !== $hash) {
        throw new RuntimeException('History corpus differs from the structural corpus.');
    }
    $file = 'typescript/src/service-0000.ts';
    $source = (string) file_get_contents("$corpus/$file");
    // Add and retire 51 eligible paths so even the smallest profile has bulk commits.
    for ($i = 0; $i < 51; ++$i) {
        file_put_contents("$corpus/Bulk$i.php", "<?php // $i\n");
    }
    benchmarkCommit($corpus, 'bulk');
    for ($i = 0; $i < 51; ++$i) {
        unlink("$corpus/Bulk$i.php");
    }
    for ($i = 1; $i <= 30; ++$i) {
        file_put_contents("$corpus/$file", $i === 30 ? $source : $source . "\nexport const version = $i;\n");
        benchmarkCommit($corpus, "revision $i");
    }
    $samples = [];
    foreach (BENCHMARK_PHASES as $phase) {
        $samples[$phase] = [];
        if ($phase === 'incremental') {
            file_put_contents("$corpus/$file", $source . "\nexport const benchmarkChange = true;\n");
            benchmarkCommit($corpus, 'incremental');
        }
        foreach (['disabled', 'combined'] as $mode) {
            $enabled = $mode === 'combined';
            file_put_contents("$corpus/knossos.jsonc", json_encode(['version' => 1, 'history' => ['enabled' => $enabled]], JSON_THROW_ON_ERROR));
            $samples[$phase] += benchmarkPhase($analyzer, "$directory/$mode.sqlite", $corpus, $file, $phase, $enabled);
        }
    }
    return $samples;
}

/**
 * Start the foreground equivalent of the post-publication job concurrently
 * with the first graph query. A history-only query then checks the publication.
 *
 * @return array<string,array<string,mixed>>
 */
function benchmarkPhase(string $analyzer, string $db, string $corpus, string $file, string $phase, bool $enabled): array
{
    $counter = "$db-$phase";
    $graph = benchmarkGitCounter("$counter/graph");
    $worker = benchmarkGitCounter("$counter/worker");
    $cli = static fn(string $path, string $command, string ...$args): array => [
        'env', $path, 'KNOSSOS_ALLOWED_ROOTS=' . $corpus, PHP_BINARY, $analyzer . '/bin/knossos',
        $command, $corpus, ...$args, '--json', '--db=' . $db,
    ];
    $mode = $phase === 'cold' ? 'full' : 'incremental';
    $start = hrtime(true);
    $scan = runMeasured($cli($graph, 'scan', '--mode=' . $mode, '--snapshot-retention=2'), 60);
    $data = jsonObject($scan)['data'];
    $beforeQuery = hrtime(true);
    $jobs = measureCommands([
        'refresh' => $cli($worker, 'history-refresh', '--foreground'),
        'impact' => $cli($graph, 'change-impact', $file),
    ], 15);
    $first = ($beforeQuery - $start) / 1e9 + $jobs['impact']['seconds'];
    $answer = jsonObject($jobs['impact']);
    $refresh = jsonObject($jobs['refresh']);
    $query = runMeasured($cli($worker, 'file-history', $file), 15);
    $elapsed = (hrtime(true) - $start) / 1e9;
    $result = jsonObject($query)['data'];
    $history = $result['history'];
    $sidecar = benchmarkBytes("$db.history/*");
    $cache = benchmarkBytes("$db.pages.sqlite*");
    $graphBytes = benchmarkBytes($db) + benchmarkBytes("$db-*");
    $logReads = benchmarkBytes("$counter/worker/logs");
    $workerCalls = benchmarkBytes("$counter/worker/count");
    $graphCalls = benchmarkBytes("$counter/graph/count");
    if (empty($answer['data']['risk_ranking']) || !isset($data['metrics']['replayed_files']) || $graphBytes <= 0
        || ($phase === 'warm' && $data['metrics']['replayed_files'] !== $data['files'])
        || ($phase === 'incremental' && $data['parsed_files'] < 1)) {
        throw new RuntimeException("Missing graph result for $phase.");
    }
    $total = [
        'scan_seconds' => $scan['seconds'],
        'first_useful_seconds' => $first,
        'elapsed_seconds' => $elapsed,
        'query_seconds' => $jobs['impact']['seconds'],
        'peak_rss_bytes' => benchmarkPeak([$scan['peak_rss_bytes'], $jobs['impact']['group_peak_rss_bytes'], $query['peak_rss_bytes']]),
        'overlap_rss_bytes' => $jobs['impact']['overlap_rss_bytes'],
        'graph_bytes' => $graphBytes,
        'sidecar_bytes' => $sidecar,
        'cache_bytes' => $cache,
        'storage_bytes' => $graphBytes + $sidecar + $cache,
        'git_log_calls' => $logReads + benchmarkBytes("$counter/graph/logs"),
        'git_calls' => $graphCalls + $workerCalls,
        'parsed_files' => $data['parsed_files'],
        'replayed_files' => $data['metrics']['replayed_files'],
        'fallback_count' => (int) isset($answer['data']['recovery']),
        'static_only_count' => (int) !$answer['data']['git']['available'],
        'impact_history_state' => $answer['data']['git']['state'],
        'answer_bytes' => strlen($jobs['impact']['stdout']),
        'answer_state' => $answer['answer']['state'],
    ];
    if (!$enabled) {
        if ($refresh['status'] !== 'disabled' || $history['state'] !== 'disabled' || $sidecar !== 0 || $total['git_log_calls'] !== 0) {
            throw new RuntimeException("History disable control failed for $phase.");
        }
        return ['disabled' => $total];
    }
    if ($refresh['status'] !== 'current' || $history['state'] !== 'current' || $refresh['generation'] !== $history['generation']
        || $history['commits_examined'] !== ($phase === 'incremental' ? 32 : 31) || $history['exclusions']['bulk_commits'] !== 2) {
        throw new RuntimeException("Incomplete history for $phase: " . json_encode([$refresh, $history]));
    }
    return ['combined' => $total, 'history' => [
        'refresh_seconds' => $jobs['refresh']['seconds'],
        'query_seconds' => $query['seconds'],
        'peak_rss_bytes' => benchmarkPeak([$jobs['refresh']['peak_rss_bytes'], $query['peak_rss_bytes']]),
        'sidecar_bytes' => $sidecar,
        'git_calls' => $workerCalls,
        'git_log_calls' => $logReads,
        'commits_examined' => $history['commits_examined'],
        'bulk_commits' => $history['exclusions']['bulk_commits'],
        'answer_bytes' => strlen($query['stdout']),
    ]];
}

$budgetPath = BENCHMARK_ROOT . '/benchmarks/budgets.json';
$reportPath = BENCHMARK_ROOT . '/coverage/benchmarks/report.json';
$historyPath = null;
$positional = [];
require_once __DIR__ . '/lib/cli-arguments.php';
// $argv is only a global where register_argc_argv is on (see tools/lib/cli-arguments.php).
$argv = cliArguments();
if (($argv[1] ?? null) === '--profile' && isset($argv[2])) {
    require_once __DIR__ . '/lib/benchmark-profile.php';
    exit(benchmarkProfile(array_slice($argv, 2)));
}
if (array_slice($argv, 1) === ['--compare']) {
    $request = json_decode((string) stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $summary = benchmarkComparison($request['schedule'], $request['builds'], $request['environment'], $request['samples']);
    echo json_encode($summary, JSON_THROW_ON_ERROR), "\n";
    exit(0);
}
$analyzer = BENCHMARK_ROOT;
foreach (array_slice($argv, 1) as $argument) {
    if (str_starts_with($argument, '--budgets=') && $argument !== '--budgets=') {
        $budgetPath = substr($argument, strlen('--budgets='));
    } elseif (str_starts_with($argument, '--history-budgets=') && $argument !== '--history-budgets=') {
        $historyPath = substr($argument, strlen('--history-budgets='));
    } elseif (str_starts_with($argument, '--analyzer=') && $argument !== '--analyzer=') {
        $analyzer = substr($argument, strlen('--analyzer='));
    } elseif (str_starts_with($argument, '--report=') && $argument !== '--report=') {
        $reportPath = substr($argument, strlen('--report='));
    } elseif (!str_starts_with($argument, '--') && count($positional) < 2) {
        $positional[] = $argument;
    } else {
        fwrite(STDERR, "usage: tools/benchmark [--budgets=FILE] [--history-budgets=FILE] [--report=FILE] [--analyzer=DIR]\n");
        exit(2);
    }
}
$budgetPath = $positional[0] ?? $budgetPath;
$reportPath = $positional[1] ?? $reportPath;
[$budgets, $budgetErrors] = readBudgetFile($budgetPath);
if ($budgets !== null) {
    $budgetErrors = benchmarkBudgetErrors($budgets);
}
if ($budgetErrors !== []) {
    fwrite(STDERR, "Invalid benchmark budget file.\n");
    foreach ($budgetErrors as $error) {
        fwrite(STDERR, sprintf("benchmark budgets %s: %s\n", $budgetPath, $error));
    }
    exit(2);
}
// A file with no sizes runs no scan, and a run that measured nothing proves nothing.
if ($budgets['sizes'] === []) {
    fwrite(STDERR, sprintf("benchmark budgets %s: no sizes measured; the file must declare at least one.\n", $budgetPath));
    exit(1);
}
// Custom structural fixtures remain usable without a matching history corpus.
if (realpath($budgetPath) === realpath(BENCHMARK_ROOT . '/benchmarks/budgets.json')) {
    $historyPath ??= BENCHMARK_ROOT . '/benchmarks/history-budgets.json';
}
$history = null;
if ($historyPath !== null) {
    [$history, $errors] = readBudgetFile($historyPath);
    if ($history !== null) {
        $errors = benchmarkHistoryErrors($history, $budgets['sizes']);
    }
    if ($errors !== []) {
        fwrite(STDERR, "Invalid history budgets $historyPath: " . implode("\n", $errors) . "\n");
        exit(2);
    }
}
$memoryMeasurable = is_dir('/proc/self');
if (!$memoryMeasurable) {
    fwrite(STDERR, "peak_rss_mb NOT measured: there is no /proc to read resident memory from.\n");
}

$temporaryRoot = sys_get_temp_dir() . '/knossos-benchmark-' . bin2hex(random_bytes(8));
mkdir($temporaryRoot, 0700);
putenv('KNOSSOS_DATA_DIR=' . $temporaryRoot . '/data');
// Keep Git's repository, index, hooks and author settings local to the fixtures.
foreach (array_keys(getenv()) as $variable) {
    if (str_starts_with($variable, 'GIT_')) {
        putenv($variable);
    }
}
putenv('GIT_CONFIG_GLOBAL=/dev/null');
putenv('GIT_CONFIG_NOSYSTEM=1');
$results = [];
$violations = [];
try {
    foreach ($budgets['sizes'] as $size => $limits) {
        $corpus = $temporaryRoot . '/' . $size . '/corpus';
        $database = $temporaryRoot . '/' . $size . '/knossos.sqlite';
        $count = $limits['files_per_language'];
        $generated = runMeasured([PHP_BINARY, __DIR__ . '/generate-benchmark-corpus.php', $corpus, (string) $count], 30);
        $generation = jsonObject($generated);

        $cold = runMeasured([
            PHP_BINARY, $analyzer . '/bin/knossos', 'scan', $corpus,
            '--mode=full', '--snapshot-retention=2', '--db=' . $database, '--json',
        ], (float) $limits['cold_scan_seconds'] * 1.5 + 5);
        $scan = jsonObject($cold);

        $changedFile = $corpus . '/typescript/src/service-0000.ts';
        file_put_contents($changedFile, (string) file_get_contents($changedFile) . "\nexport const benchmarkChange = true;\n");
        $incremental = runMeasured([
            PHP_BINARY, $analyzer . '/bin/knossos', 'scan', $corpus,
            '--mode=incremental', '--snapshot-retention=2', '--db=' . $database, '--json',
        ], (float) $limits['incremental_scan_seconds'] * 1.5 + 5);
        $incrementalScan = jsonObject($incremental);

        $query = runMeasured([
            PHP_BINARY, $analyzer . '/bin/knossos', 'architecture-summary', (string) $scan['project_id'],
            '--limit=100', '--db=' . $database, '--json',
        ], (float) $limits['query_seconds'] * 1.5 + 2);
        jsonObject($query);

        clearstatcache(true, $database);
        $sqliteBytes = is_file($database) ? (int) filesize($database) : 0;
        $peakRss = benchmarkPeak([$cold['peak_rss_bytes'], $incremental['peak_rss_bytes'], $query['peak_rss_bytes']]);
        $actual = [
            'source_files' => $generation['generated_source_files'],
            'corpus_sha256' => $generation['corpus_sha256'],
            'cold_scan_seconds' => $cold['seconds'],
            'incremental_scan_seconds' => $incremental['seconds'],
            'query_seconds' => $query['seconds'],
            'peak_rss_mb' => round($peakRss / 1_048_576, 2),
            'sqlite_mb' => round($sqliteBytes / 1_048_576, 2),
            'cold_stages_ms' => $scan['data']['metrics']['stages_ms'] ?? [],
            'incremental_stages_ms' => $incrementalScan['data']['metrics']['stages_ms'] ?? [],
        ];
        $results[$size] = ['limits' => $limits, 'actual' => $actual];
        $violations = [...$violations, ...benchmarkViolations((string) $size, $limits, $actual, $memoryMeasurable)];
        fwrite(STDOUT, sprintf(
            "%s: cold=%.2fs incremental=%.2fs query=%.2fs rss=%.2fMiB sqlite=%.2fMiB\n",
            $size,
            $actual['cold_scan_seconds'],
            $actual['incremental_scan_seconds'],
            $actual['query_seconds'],
            $actual['peak_rss_mb'],
            $actual['sqlite_mb'],
        ));
    }

    $scenarios = [];
    foreach ($budgets['scenarios'] ?? [] as $scenario => $limits) {
        if (isset(BENCHMARK_QUERY_SCENARIOS[$scenario])) {
            $limit = (float) $limits['query_seconds'];
            $actual = runQueryScenario($analyzer, (string) $scenario, $temporaryRoot . '/scenario-' . $scenario, $limit);
            $scenarios[$scenario] = ['limits' => $limits, 'actual' => $actual];
            $violations = [...$violations, ...benchmarkScenarioViolations((string) $scenario, $limit, $actual['query_seconds'], 'query_seconds')];
            fwrite(STDOUT, sprintf("%s: cold=%.2fs query=%.2fs (median of %d, %d items)\n", $scenario, $actual['cold_scan_seconds'], $actual['query_seconds'], SCENARIO_ROUNDS, $actual['items']));
            continue;
        }
        $limit = (float) $limits['incremental_scan_seconds'];
        $actual = runTestFidelityScenario($analyzer, (string) $scenario, $temporaryRoot . '/scenario-' . $scenario, $limit);
        $scenarios[$scenario] = ['limits' => $limits, 'actual' => $actual];
        $violations = [...$violations, ...benchmarkScenarioViolations((string) $scenario, $limit, $actual['incremental_scan_seconds'])];
        fwrite(STDOUT, sprintf("%s: cold=%.2fs incremental=%.2fs (median of %d)\n", $scenario, $actual['cold_scan_seconds'], $actual['incremental_scan_seconds'], SCENARIO_ROUNDS));
    }

    $costs = [];
    if ($history !== null) {
        foreach ($budgets['sizes'] as $size => $limits) {
            $caps = $history['costs'][$size];
            $samples = benchmarkHistory($analyzer, $temporaryRoot . '/history-' . $size, $limits['files_per_language'], $results[$size]['actual']['corpus_sha256']);
            $costs[$size] = ['corpus_sha256' => $results[$size]['actual']['corpus_sha256'], 'limits' => $caps] + $samples;
            foreach (BENCHMARK_PHASES as $phase) {
                array_push($violations, ...benchmarkPhaseViolations("$size.$phase", $caps, $samples[$phase] ?? []));
            }
        }
    }
    $report = [
        'costs' => $costs,
        'schema_version' => 1,
        'passed' => $violations === [],
        'environment' => [
            'php' => PHP_VERSION,
            'kernel' => php_uname('r'),
            'node' => trim(runMeasured(['node', '--version'], 10)['stdout']),
            'git' => trim(runMeasured(['git', '--version'], 10)['stdout']),
            'sqlite' => (new PDO('sqlite::memory:'))->getAttribute(PDO::ATTR_SERVER_VERSION),
            'sampling_ms' => 5,
            'rss' => 'Linux VmRSS summed per sample over concurrent roots and descendants, shared pages counted per process',
            'history_worker' => 'one foreground history-refresh overlapping change-impact after graph publication',
            'cold' => 'fresh graph, sidecar and continuation cache, OS page cache retained',
            'legacy_mb' => 'MiB',
            'platform' => PHP_OS_FAMILY . '-' . php_uname('m'),
        ],
        'results' => $results,
        'scenarios' => $scenarios,
        'violations' => $violations,
    ];
    writeJsonReport($reportPath, $report, 'benchmark report', 0o755);
    if (!is_file($reportPath) || json_decode((string) file_get_contents($reportPath), true, flags: JSON_THROW_ON_ERROR) != $report) {
        throw new RuntimeException('Unable to verify the benchmark report.');
    }
    if ($violations !== []) {
        fwrite(STDERR, implode("\n", $violations) . "\n");
    }
} catch (Throwable $failure) {
    fwrite(STDERR, 'Benchmark failed: ' . $failure->getMessage() . "\n");
    $failed = true;
} finally {
    removeTree($temporaryRoot);
}
// Outside the try: exit() ends the script without running a finally block,
// so exiting from inside it left the whole corpus in the temp directory.
exit(isset($failed) ? 2 : ($violations === [] ? 0 : 1));
