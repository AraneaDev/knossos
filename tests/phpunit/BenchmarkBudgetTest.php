<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit;

use Knossos\Scan\LanguageDescriptor;
use Knossos\Scan\ScanBatchQueue;
use Knossos\Scanner\Worker\WorkerErrorCode;
use Knossos\Scanner\Worker\WorkerException;
use Knossos\Scanner\Worker\WorkerLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The benchmark refuses a run over its limits, a run that measured nothing, and
 * a budget file it could not hold a run to. The end-to-end tests run the real
 * benchmark on its smallest corpus, one file per language, which takes a few
 * seconds.
 */
#[Group('quality')]
final class BenchmarkBudgetTest extends KnossosTestCase
{
    /** Limits a one-file-per-language corpus stays well inside. */
    private const GENEROUS = [
        'files_per_language' => 1,
        'cold_scan_seconds' => 60,
        'incremental_scan_seconds' => 60,
        'query_seconds' => 30,
        'peak_rss_mb' => 4096,
        'sqlite_mb' => 256,
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        require_once self::guardTool('lib/benchmark-budgets.php');
        $this->directory = self::scratchPath('knossos-benchmark-budget');
        mkdir($this->directory . '/data', 0o700, true);
        mkdir($this->directory . '/tmp', 0o700);
    }

    /** Synthetic dense files fit individual frames but oversized requests discard their work. */
    #[TestWith(['php', 60, 10])]
    #[TestWith(['python', 60, 10])]
    #[TestWith(['rust', 24, 25])]
    public function testDenseScanSendsEachFileOnce(string $language, int $count, int $expansion): void
    {
        $descriptors = array_column(LanguageDescriptor::defaults(''), null, 'key');
        $descriptor = $descriptors[$language];
        $files = array_map(static fn(int $id) => (object) ['id' => $id, 'size' => 60_000], range(1, $count));
        $budget = $descriptor->scanBatchSourceBytes;
        $queue = new ScanBatchQueue($files, $descriptor, $budget);
        $sent = 0;
        $completed = [];
        while (($batch = $queue->next()) !== null) {
            $sent += count($batch['files']);
            if (array_sum(array_column($batch['files'], 'size')) * $expansion > (new WorkerLimits())->maxOutputBytes) {
                $queue->retry($batch, new WorkerException(WorkerErrorCode::OutputLimit->value, 'Synthetic overflow'));
                continue;
            }
            array_push($completed, ...$batch['files']);
        }
        assertSame($files, $completed);
        assertSame($count, $sent);
    }

    /** Worker CPU and writes survive reaping even if a worker fits between RSS samples. */
    public function testProfileShortLivedWorker(): void
    {
        $profile = $this->profile(<<<'PHP'
            $pid = pcntl_fork();
            if (!$pid) {
                $start = getrusage();
                while (getrusage()['ru_utime.tv_usec'] - $start['ru_utime.tv_usec'] < 20000) {}
                file_put_contents('/dev/null', str_repeat('a', 1000000));
                exit;
            }
            pcntl_waitpid($pid, $status);
            PHP);
        self::assertGreaterThan(19, $profile['cpuMs']);
        assertSame(1000000, $profile['logicalWriteBytes']);
    }

    /** Retained allocations must show up after repeated requests, including when idle. */
    public function testProfileGrowingProcess(): void
    {
        $profile = $this->profile(<<<'PHP'
            for ($i = 0; $i < 3; ++$i) {
                usleep(100000);
                posix_kill(posix_getppid(), SIGUSR1);
                usleep(30000);
                $data[] = str_repeat('a', 8388608);
            }
            usleep(100000);
            PHP);
        self::assertGreaterThan(24 * 1024 * 1024, $profile['peakRssBytes']);
        self::assertGreaterThan(5, $profile['samples']);
        self::assertCount(3, $profile['idle']);
        self::assertGreaterThan(12000000, $profile['idle'][2] - $profile['idle'][0]);
    }

    /** Three PHP lanes are three workers even with one language and multiple samples per PID. */
    public function testProfileConcurrentWorkers(): void
    {
        $profile = $this->profile(<<<'PHP'
            for ($i = 0; $i < 3; ++$i) {
                if (pcntl_fork() === 0) {
                    pcntl_exec(PHP_BINARY, ['-n', '-r', 'usleep(250000);', '/fixture/workers/php/bin/worker']);
                    exit(1);
                }
            }
            while (pcntl_wait($status) > 0) {}
            PHP);
        assertSame(3, $profile['peakWorkers']);
        assertSame(['php' => 3], $profile['workers']);
        self::assertGreaterThan(3, $profile['activity']['php']);
    }

    /** Missing procfs readings are distinct from an observed zero. */
    public function testProfileMissingMetrics(): void
    {
        require_once self::guardTool('lib/benchmark-profile.php');
        assertSame(null, \benchmarkTree(-1));
        assertSame(null, \benchmarkIoDelta(false, false)['logicalReadBytes']);
        assertSame(null, \benchmarkIoDelta('', '')['writeBytes']);
    }

    /** @return array<string,mixed> */
    private function profile(string $script): array
    {
        if (!function_exists('pcntl_fork') || !is_readable('/proc/self/io')) {
            self::markTestSkipped('Linux procfs and pcntl required.');
        }
        [$code, , $error] = $this->runFixtureCommandOutput([
            PHP_BINARY, self::guardTool('benchmark.php'), '--profile', PHP_BINARY, '-r', $script,
        ]);
        assertSame(0, $code, $error);

        $lines = preg_split('/\n+/', trim($error)) ?: [];
        $profile = json_decode((string) array_pop($lines), true, flags: JSON_THROW_ON_ERROR);
        foreach ($profile['idle'] as $index => $rss) {
            assertSame('knossos-idle ' . ($index + 1), $lines[$index] ?? null);
        }

        return $profile;
    }

    /** A pair needs every planned repetition under the same conditions. */
    public function testPairedSamplesRequireCompleteCompatibleRuns(): void
    {
        $pin = str_repeat('a', 64);
        $scenario = ['scenario' => 'example/query', 'cache' => 'warm', 'workers' => 1, 'unit' => 'ms', 'corpus' => $pin];
        $builds = ['baseline' => str_repeat('a', 40), 'candidate' => str_repeat('b', 40)];
        $rows = [];
        foreach ([1, 2, 3] as $i) {
            foreach ($builds as $arm => $sha) {
                $rows[] = $scenario + ['arm' => $arm, 'analyzer' => $sha, 'iteration' => $i, 'environment' => $pin, 'value' => $arm === 'baseline' ? 100 : 80 + $i];
            }
        }
        $compare = static fn(array $samples): array => \benchmarkComparison([$scenario], $builds, $pin, $samples);
        $summary = $compare($rows)[0];
        assertSame([-19, -18, -17], $summary['differences']);
        assertSame('improvement', $summary['flag']);
        assertSame(82, $summary['candidate']['median']);
        $changed = $rows;
        $changed[1]['value'] = 150;
        $changed[3]['value'] = 110;
        $summary = $compare($changed)[0];
        assertSame('regression', $summary['flag']);
        assertSame(true, $summary['uncertain']);
        $changed[3]['value'] = 109;
        assertSame(null, $compare($changed)[0]['flag']);
        $baseline = \benchmarkComparison([$scenario], ['baseline' => $builds['baseline']], $pin, [$rows[0], $rows[2], $rows[4]]);
        assertSame(0, $baseline[0]['baseline']['spread']);
        self::assertArrayNotHasKey('flag', $baseline[0]);
        $invalid = [[], array_slice($rows, 1), [...$rows, $rows[0]]];
        foreach (['environment', 'analyzer', 'corpus', 'workers', 'unit', 'cache', 'iteration', 'scenario', 'arm', 'value'] as $field) {
            $changed = $rows;
            $changed[1][$field] = $field === 'value' ? null : 'different';
            $invalid[] = $changed;
        }
        foreach ($invalid as $samples) {
            try {
                $compare($samples);
                self::fail('Accepted missing or incompatible samples.');
            } catch (\InvalidArgumentException $exception) {
                self::assertNotEmpty($exception->getMessage());
            }
        }
    }

    /** Missing and invalid samples fail even when the remaining measurements fit. */
    public function testMissingMeasurementCannotPass(): void
    {
        assertSame(0, \benchmarkPeak([10, 0, 20]));
        assertSame(20, \benchmarkPeak([10, 20]));
        assertSame(['history.small.warm was not measured'], \benchmarkCostViolations('history.small.warm', ['seconds' => 2], []));
        $limits = ['seconds' => 2, 'peak_rss_bytes' => 200];
        foreach ([null, 0, '10', NAN, -1] as $sample) {
            $actual = ['seconds' => 1];
            if ($sample !== null) {
                $actual['peak_rss_bytes'] = $sample;
            }
            assertSame(['history.small.cold.peak_rss_bytes was not measured'], \benchmarkCostViolations('history.small.cold', $limits, $actual));
        }
        foreach (['history', 'combined'] as $group) {
            $name = $group . '.small.warm';
            assertSame([], \benchmarkCostViolations($name, $limits, $limits));
            assertSame([$name . '.seconds 3 exceeds 2'], \benchmarkCostViolations($name, $limits, ['seconds' => 3] + $limits));
        }
        $actual = $this->measured(['query_seconds' => 31]);
        unset($actual['sqlite_mb']);
        assertSame(['tiny.query_seconds 31.00 exceeds 30.00', 'tiny.sqlite_mb was not measured'], \benchmarkViolations('tiny', self::GENEROUS, $actual, true));
    }

    /** Control measurements are mandatory even though only enabled costs have upper bounds. */
    public function testMissingDisabledControlCannotPass(): void
    {
        $caps = $this->historyBudgets()['costs']['small'];
        $sample = $caps + ['disabled' => $caps['combined']];
        $sample['disabled']['peak_rss_bytes'] *= 2;
        assertSame([], \benchmarkPhaseViolations('small.cold', $caps, $sample));
        foreach (['peak_rss_bytes', 'overlap_rss_bytes', 'scan_seconds', 'query_seconds'] as $metric) {
            $incomplete = $sample;
            unset($incomplete['disabled'][$metric]);
            $error = ["disabled.small.cold.$metric was not measured"];
            assertSame($error, \benchmarkPhaseViolations('small.cold', $caps, $incomplete));
            $incomplete['disabled'][$metric] = 0;
            assertSame($error, \benchmarkPhaseViolations('small.cold', $caps, $incomplete));
        }
        assertSame(['disabled.small.cold was not measured'], \benchmarkPhaseViolations('small.cold', $caps, $caps));
    }

    /** The combined measurement includes both live command trees and their children. */
    public function testConcurrentMemory(): void
    {
        if (!is_dir('/proc/self')) {
            self::markTestSkipped('RSS measurement requires Linux procfs.');
        }
        $child = 'usleep(250000);';
        $worker = [PHP_BINARY, '-r', 'passthru(escapeshellarg(PHP_BINARY) . " -r " . escapeshellarg("usleep(250000);"));'];
        $runs = \measureCommands(['graph' => [PHP_BINARY, '-r', $child], 'worker' => $worker], 5);
        $graph = $runs['graph'];
        $worker = $runs['worker'];
        self::assertSame(0, $worker['exit_code']);
        self::assertGreaterThan($graph['peak_rss_bytes'], $worker['peak_rss_bytes']);
        self::assertGreaterThan($worker['peak_rss_bytes'], $graph['overlap_rss_bytes']);
        self::assertLessThanOrEqual($graph['peak_rss_bytes'] + $worker['peak_rss_bytes'], $graph['group_peak_rss_bytes']);
    }

    /** Pin every original structural and runtime limit independently of the new calibration. */
    public function testExistingLimitsAreUnchanged(): void
    {
        assertSame('259ab102d7f2425d41e70e48c9e039141f0318233c98e8f02a5c615c4561ae0c', hash_file('sha256', self::repositoryRoot() . '/benchmarks/budgets.json'));
        $history = $this->historyBudgets();
        assertSame([
            'small' => [18, 262144, 500, 8388608, 1],
            'medium' => [90, 1048576, 750, 33554432, 1],
            'large' => [300, 4194304, 1500, 134217728, 1],
        ], array_map('array_values', $history['sizes']));
    }

    /** The real worker and graph command must both be accounted for, even on a failed gate. */
    public function testComparativeCosts(): void
    {
        $history = $this->historyBudgets();
        $history['costs']['small']['history']['refresh_seconds'] = 0;
        $history['costs']['small']['combined']['storage_bytes'] = 0;
        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => ['small' => ['files_per_language' => 6] + self::GENEROUS]], $history);
        assertSame(1, $exit, $output . $errors);
        $report = $this->report();
        assertSame(false, $report['passed']);
        foreach (['cold', 'warm', 'incremental'] as $phase) {
            assertContains("history.small.$phase.refresh_seconds", $errors);
            assertContains("combined.small.$phase.storage_bytes", $errors);
            $row = $report['costs']['small'][$phase];
            $worker = $row['history'];
            $total = $row['combined'];
            self::assertGreaterThan(0, $worker['git_calls']);
            self::assertGreaterThan(0, $worker['bulk_commits']);
            self::assertGreaterThan($worker['sidecar_bytes'], $total['storage_bytes']);
            if (is_dir('/proc/self')) {
                self::assertGreaterThan(0, $total['overlap_rss_bytes']);
                self::assertGreaterThanOrEqual($worker['peak_rss_bytes'], $total['peak_rss_bytes']);
                self::assertGreaterThan(0, $row['disabled']['overlap_rss_bytes']);
                self::assertGreaterThan(0, $row['disabled']['peak_rss_bytes']);
            } else {
                foreach (['disabled', 'combined', 'history'] as $group) {
                    assertContains("$group.small.$phase.peak_rss_bytes was not measured", $errors);
                }
                assertContains("disabled.small.$phase.overlap_rss_bytes was not measured", $errors);
                assertContains("combined.small.$phase.overlap_rss_bytes was not measured", $errors);
            }
            assertSame($total['graph_bytes'] + $total['cache_bytes'] + $worker['sidecar_bytes'], $total['storage_bytes']);
            assertSame(0, $row['disabled']['sidecar_bytes']);
            assertSame(0, $row['disabled']['git_log_calls']);
            assertSame(0, $total['fallback_count']);
        }
        assertSame(19, $report['costs']['small']['warm']['combined']['replayed_files']);
        assertSame([], array_values(array_diff((array) scandir($this->directory . '/tmp'), ['.', '..'])));
    }

    /** A malformed history file must fail before generating any fixtures. */
    public function testInvalidHistoryBudget(): void
    {
        $history = $this->historyBudgets();
        unset($history['costs']['small']['combined']['peak_rss_bytes']);
        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => ['small' => ['files_per_language' => 6] + self::GENEROUS]], $history);
        assertSame(2, $exit, $errors);
        assertContains('costs.small.combined.peak_rss_bytes', $errors);
        assertSame('', $output);
    }

    /** @return array<string,mixed> */
    private function historyBudgets(): array
    {
        return json_decode((string) file_get_contents(self::repositoryRoot() . '/benchmarks/history-budgets.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testARunWithinItsLimitsPasses(): void
    {
        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => ['tiny' => self::GENEROUS]]);

        assertSame(0, $exit, $output . $errors);
        assertContains('tiny: cold=', $output);
        assertSame(true, $this->report()['passed']);
        // Where /proc exists, peak memory is read from it and a 0 would be refused;
        // only a system without it may say the peak was not measured.
        assertSame(!is_dir('/proc/self'), str_contains($errors, 'peak_rss_mb NOT measured'), $errors);
    }

    /** The same run against a limit of 0 is refused, so the pass above is the limits' doing. */
    public function testALimitOfZeroIsExceededAndNamed(): void
    {
        $limits = self::GENEROUS;
        $limits['query_seconds'] = 0;

        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => ['tiny' => $limits]]);

        assertSame(1, $exit, $output . $errors);
        assertSame(1, preg_match('/^tiny\.query_seconds \d+\.\d\d exceeds 0\.00$/m', $errors), $errors);
        assertSame(false, $this->report()['passed']);
        // exit() inside the try skipped its finally, and the corpus stayed behind.
        assertSame([], array_values(array_diff((array) scandir($this->directory . '/tmp'), ['.', '..'])));
    }

    /** A file with no sizes ran no scan and passed; a run that measured nothing proves nothing. */
    public function testABudgetFileWithNoSizesIsRefused(): void
    {
        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => []]);

        assertSame(1, $exit, $output . $errors);
        assertContains('no sizes measured', $errors);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidSizes(): iterable
    {
        $missing = self::GENEROUS;
        unset($missing['sqlite_mb']);
        yield 'a missing limit' => [$missing, 'sizes.tiny.sqlite_mb is missing.'];
        yield 'a quoted limit' => [['cold_scan_seconds' => '10'] + self::GENEROUS, 'sizes.tiny.cold_scan_seconds is "10"; it must be a number.'];
        yield 'a negative limit' => [['peak_rss_mb' => -1] + self::GENEROUS, 'sizes.tiny.peak_rss_mb is -1; it must be at least 0.'];
        yield 'no files to scan' => [['files_per_language' => 0] + self::GENEROUS, 'sizes.tiny.files_per_language must be a whole number at least 1.'];
    }

    /** @param array<string, mixed> $limits */
    #[DataProvider('invalidSizes')]
    public function testASizeWhoseLimitCannotActIsRefusedBeforeAnyScan(array $limits, string $error): void
    {
        [$exit, $output, $errors] = $this->benchmark(['schema_version' => 1, 'sizes' => ['tiny' => $limits]]);

        assertSame(2, $exit, $output . $errors);
        assertContains($error, $errors);
        assertSame('', $output);
    }

    /** A scenario runs its own corpus after the sizes and is held to its own limit. */
    #[Group('slow')]
    public function testAScenarioOverItsLimitIsNamed(): void
    {
        [$exit, $output, $errors] = $this->benchmark([
            'schema_version' => 1,
            'sizes' => ['tiny' => self::GENEROUS],
            'scenarios' => ['test_fidelity_rescan_one_file' => ['incremental_scan_seconds' => 0], 'test_fidelity_rescan_one_file_php' => ['incremental_scan_seconds' => 0], 'test_fidelity_rescan_one_file_python' => ['incremental_scan_seconds' => 0], 'test_fidelity_rescan_one_file_rust' => ['incremental_scan_seconds' => 0]],
        ]);

        assertSame(1, $exit, $output . $errors);
        assertContains('test_fidelity_rescan_one_file: cold=', $output);
        assertSame(1, preg_match('/^scenarios\.test_fidelity_rescan_one_file\.incremental_scan_seconds \d+\.\d\d exceeds 0\.00$/m', $errors), $errors);
        assertSame(1, preg_match('/^scenarios\.test_fidelity_rescan_one_file_php\.incremental_scan_seconds \d+\.\d\d exceeds 0\.00$/m', $errors), $errors);
        assertSame(1, preg_match('/^scenarios\.test_fidelity_rescan_one_file_python\.incremental_scan_seconds \d+\.\d\d exceeds 0\.00$/m', $errors), $errors);
        assertSame(1, preg_match('/^scenarios\.test_fidelity_rescan_one_file_rust\.incremental_scan_seconds \d+\.\d\d exceeds 0\.00$/m', $errors), $errors);
        $scenarios = $this->report()['scenarios'];
        $actual = $scenarios['test_fidelity_rescan_one_file']['actual'];
        assertSame(5, count($actual['incremental_rounds_seconds']));
        // Every round parsed the production file and its five test files again.
        assertSame(6, $actual['incremental_parsed_files']);
        assertSame(true, in_array($actual['incremental_scan_seconds'], $actual['incremental_rounds_seconds'], true));
        // A PHP round parses the production class alone; its five test files are reused and judged against it.
        assertSame([5, 1], [count($scenarios['test_fidelity_rescan_one_file_php']['actual']['incremental_rounds_seconds']), $scenarios['test_fidelity_rescan_one_file_php']['actual']['incremental_parsed_files']]);
        // A Python round parses the class and its five test files again, as each reads the class's module to resolve its patches.
        assertSame([5, 6], [count($scenarios['test_fidelity_rescan_one_file_python']['actual']['incremental_rounds_seconds']), $scenarios['test_fidelity_rescan_one_file_python']['actual']['incremental_parsed_files']]);
        // A Rust round parses the trait's module and its five test files again, as each imports its mock from that module.
        assertSame([5, 6], [count($scenarios['test_fidelity_rescan_one_file_rust']['actual']['incremental_rounds_seconds']), $scenarios['test_fidelity_rescan_one_file_rust']['actual']['incremental_parsed_files']]);
    }

    /** @return iterable<string, array{mixed, string}> */
    public static function invalidScenarios(): iterable
    {
        yield 'an unknown scenario' => [['rescan_everything' => ['incremental_scan_seconds' => 1]], 'scenarios.rescan_everything is not a scenario the benchmark runs (test_fidelity_rescan_one_file, test_fidelity_rescan_one_file_php, test_fidelity_rescan_one_file_python, test_fidelity_rescan_one_file_rust, audit_tests_on_request_medium, check_fixtures_medium).'];
        yield 'a query scenario with a rescan limit' => [['check_fixtures_medium' => ['incremental_scan_seconds' => 1]], 'scenarios.check_fixtures_medium.query_seconds is missing.'];
        yield 'a quoted query limit' => [['audit_tests_on_request_medium' => ['query_seconds' => '2']], 'scenarios.audit_tests_on_request_medium.query_seconds is "2"; it must be a number.'];
        yield 'a rescan scenario with a query limit' => [['test_fidelity_rescan_one_file_php' => ['query_seconds' => 1]], 'scenarios.test_fidelity_rescan_one_file_php.incremental_scan_seconds is missing.'];
        yield 'a missing limit' => [['test_fidelity_rescan_one_file' => []], 'scenarios.test_fidelity_rescan_one_file.incremental_scan_seconds is missing.'];
        yield 'a quoted limit' => [['test_fidelity_rescan_one_file' => ['incremental_scan_seconds' => '2']], 'scenarios.test_fidelity_rescan_one_file.incremental_scan_seconds is "2"; it must be a number.'];
        yield 'a list' => [[['incremental_scan_seconds' => 1]], 'scenarios must be an object of scenarios.'];
    }

    #[DataProvider('invalidScenarios')]
    public function testAScenarioWhoseLimitCannotActIsRefused(mixed $scenarios, string $error): void
    {
        assertSame([$error], \benchmarkBudgetErrors(['schema_version' => 1, 'sizes' => ['tiny' => self::GENEROUS], 'scenarios' => $scenarios]));
    }

    public function testAScenarioWithinItsLimitBreaksNothing(): void
    {
        assertSame([], \benchmarkScenarioViolations('test_fidelity_rescan_one_file', 2.07, 2.07));
        assertSame(
            ['scenarios.test_fidelity_rescan_one_file.incremental_scan_seconds 2.08 exceeds 2.07'],
            \benchmarkScenarioViolations('test_fidelity_rescan_one_file', 2.07, 2.08),
        );
    }

    public function testAQueryScenarioIsHeldToItsQueryLimit(): void
    {
        assertSame([], \benchmarkScenarioViolations('check_fixtures_medium', 3.0, 3.0, 'query_seconds'));
        assertSame(
            ['scenarios.check_fixtures_medium.query_seconds 3.01 exceeds 3.00'],
            \benchmarkScenarioViolations('check_fixtures_medium', 3.0, 3.01, 'query_seconds'),
        );
    }

    /** A query that answered less than its corpus gives would time a cheaper answer, and pass for it. */
    public function testAQueryScenarioRoundAnsweringLessIsRefused(): void
    {
        assertSame(null, \benchmarkQueryScenarioError('audit_tests_on_request_medium', 0, 24, null));
        assertSame(null, \benchmarkQueryScenarioError('check_fixtures_medium', 4, 50, 500));
        assertSame(
            'scenarios.audit_tests_on_request_medium round 3 reported 23 items, fewer than the 24 its corpus gives; it would not measure the query it is for.',
            \benchmarkQueryScenarioError('audit_tests_on_request_medium', 2, 23, null),
        );
        assertSame(
            'scenarios.check_fixtures_medium round 1 reported an unknown number of items, fewer than the 50 its corpus gives; it would not measure the query it is for.',
            \benchmarkQueryScenarioError('check_fixtures_medium', 0, null, 500),
        );
        assertSame(
            'scenarios.check_fixtures_medium round 2 checked 499 fixture files, not the 500 its corpus holds; it would not measure the query it is for.',
            \benchmarkQueryScenarioError('check_fixtures_medium', 1, 50, 499),
        );
        assertSame(
            'scenarios.check_fixtures_medium round 1 checked an unknown number of fixture files, not the 500 its corpus holds; it would not measure the query it is for.',
            \benchmarkQueryScenarioError('check_fixtures_medium', 0, 50, null),
        );
    }

    /**
     * The on-request corpus is the size profile byte for byte, with the tests
     * and fixtures it adds on top: each of those, and nothing else, differs.
     */
    public function testTheOnRequestCorpusIsTheSizeProfileWithTestsAndFixturesAdded(): void
    {
        $profile = $this->directory . '/profile';
        $onRequest = $this->directory . '/on-request';
        [$exit, $profileOut] = $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('generate-benchmark-corpus.php'), $profile, '6']);
        assertSame(0, $exit, $profileOut);
        [$exit, $output, $errors] = $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('generate-on-request-corpus.php'), $onRequest, '6', '--tests', '--fixtures=12']);
        assertSame(0, $exit, $output . $errors);
        $generated = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        assertSame([6, 18, 12], [$generated['files_per_language'], $generated['generated_source_files'], $generated['fixture_files']]);
        assertSame(18, count($generated['test_files']));

        $before = self::tree($profile);
        $after = self::tree($onRequest);
        // The size profile's files are untouched, but the tsconfig, which now includes the tests.
        assertSame(['typescript/tsconfig.json'], array_keys(array_diff_assoc(array_intersect_key($after, $before), $before)));
        $added = array_keys(array_diff_key($after, $before));
        $fixtures = array_values(array_filter($added, static fn(string $path): bool => str_starts_with($path, 'fixtures/')));
        assertSame(12, count($fixtures));
        assertSame(3, count(array_filter($fixtures, static fn(string $path): bool => str_ends_with($path, '.yaml'))));
        $expected = [...$generated['test_files'], ...$fixtures, 'php/src/Invoice.php', 'pyproject.toml', 'python/app/parcel.py', 'typescript/src/shipment.ts'];
        sort($expected);
        assertSame($expected, $added);
        // The first and every fifth TypeScript and Python test doubles its own service; the others its dependency.
        assertContains("vi.spyOn(service, 'dependency')", (string) file_get_contents($onRequest . '/typescript/tests/service-0004.test.ts'));
        assertContains("vi.spyOn(dependency, 'dependency')", (string) file_get_contents($onRequest . '/typescript/tests/service-0003.test.ts'));
        assertContains('patch.object(Service0000, "dependency"', (string) file_get_contents($onRequest . '/python/tests/test_service_0000.py'));
        assertContains('patch.object(Service0000, "dependency"', (string) file_get_contents($onRequest . '/python/tests/test_service_0001.py'));
        // Every tenth fixture misses a required field of its first record.
        $drifted = json_decode((string) file_get_contents($onRequest . '/fixtures/invoices/invoices-0009.json'), true, 512, JSON_THROW_ON_ERROR);
        assertSame([['id', 'number'], ['id', 'number', 'paid']], [array_keys($drifted['invoices'][0]), array_keys($drifted['invoices'][1])]);
        assertSame(64, strlen((string) $generated['corpus_sha256']));
    }

    /** A rescan that parsed fewer files than its edit reaches would time something else, and pass for it. */
    public function testAScenarioRoundParsingOtherFilesIsRefused(): void
    {
        assertSame(null, \benchmarkScenarioParseError('test_fidelity_rescan_one_file', 0, 6, 6));
        assertSame(
            'scenarios.test_fidelity_rescan_one_file round 2 parsed 1 files, not the 6 its edit reaches; it would not measure the rescan it is for.',
            \benchmarkScenarioParseError('test_fidelity_rescan_one_file', 1, 6, 1),
        );
        assertSame(
            'scenarios.test_fidelity_rescan_one_file round 1 parsed an unknown number of files, not the 6 its edit reaches; it would not measure the rescan it is for.',
            \benchmarkScenarioParseError('test_fidelity_rescan_one_file', 0, 6, null),
        );
    }

    public function testMeasurementsWithinTheirLimitsBreakNone(): void
    {
        assertSame([], \benchmarkViolations('tiny', self::GENEROUS, $this->measured(['peak_rss_mb' => 300.5]), true));
    }

    public function testAMeasurementOverItsLimitIsNamed(): void
    {
        assertSame(
            ['tiny.sqlite_mb 300.00 exceeds 256.00'],
            \benchmarkViolations('tiny', self::GENEROUS, $this->measured(['sqlite_mb' => 300]), true),
        );
    }

    /** A peak of 0 where /proc exists is a failed reading, not a frugal scan. */
    public function testAPeakMemoryOfZeroIsRefusedWhereProcExists(): void
    {
        assertSame(
            ['tiny.peak_rss_mb was not measured: /proc reported no resident memory for the scans'],
            \benchmarkViolations('tiny', self::GENEROUS, $this->measured(['peak_rss_mb' => 0.0]), true),
        );
        // Without /proc there is nothing to read; the runner says so on stderr instead.
        assertSame([], \benchmarkViolations('tiny', self::GENEROUS, $this->measured(['peak_rss_mb' => 0.0]), false));
    }

    /**
     * @param array<string, int|float> $overrides
     * @return array<string, int|float>
     */
    private function measured(array $overrides): array
    {
        return $overrides + ['cold_scan_seconds' => 1.0, 'incremental_scan_seconds' => 1.0, 'query_seconds' => 0.05, 'peak_rss_mb' => 300.0, 'sqlite_mb' => 0.4];
    }

    /**
     * @param array<string, mixed> $budgets
     * @return array{0: int, 1: string, 2: string}
     */
    private function benchmark(array $budgets, ?array $history = null): array
    {
        $file = $this->directory . '/budgets.json';
        file_put_contents($file, json_encode($budgets, JSON_THROW_ON_ERROR));

        $options = [];
        if ($history !== null) {
            file_put_contents($this->directory . '/history.json', json_encode($history, JSON_THROW_ON_ERROR));
            $options[] = '--history-budgets=' . $this->directory . '/history.json';
        }
        return $this->runFixtureCommandOutput([
            'env', 'KNOSSOS_DATA_DIR=' . $this->directory . '/data', 'TMPDIR=' . $this->directory . '/tmp',
            PHP_BINARY, self::guardTool('benchmark.php'), '--budgets=' . $file, '--report=' . $this->directory . '/report.json', ...$options,
        ]);
    }

    /**
     * Each file's sha256 under `$root`, by relative path.
     *
     * @return array<string, string>
     */
    private static function tree(string $root): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $entry) {
            \assert($entry instanceof \SplFileInfo);
            $files[substr($entry->getPathname(), strlen($root) + 1)] = (string) hash_file('sha256', $entry->getPathname());
        }
        ksort($files);

        return $files;
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return json_decode((string) file_get_contents($this->directory . '/report.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
