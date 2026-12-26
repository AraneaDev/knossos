<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Closure;
use Knossos\Git\GitWorkingTreeProvider;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Result\ResultEnvelope;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * changed_files_impact stops its fan-out at its deadline.
 *
 * It runs one impact analysis per directly changed component (up to 1,000),
 * all under one deadline. Each analysis checked that deadline only inside its
 * walk, so past it every remaining analysis still resolved its component, read
 * its members and built its envelope: a file owning 5,000 classes took about
 * 6 s at a 37 ms budget as at a 2,000 ms one (2.5 times a 50 ms budget when
 * its components resolve by id). The fan-out now checks the deadline before
 * each component and, once it is spent, stops and names `time_limit`.
 */
#[Group('query')]
final class ChangedFilesDeadlineTest extends KnossosTestCase
{
    private const T0 = 1_000_000_000_000;

    /**
     * The fixture shop and a synthetic graph, each read whole under a clock
     * that never moves, give the exact answers the fan-out gave before it
     * checked its deadline (SHA-256 of the JSON envelope, taken at 34157c0c),
     * but for `bounds.truncation_reasons`, added since and checked apart.
     *
     * A change of one file, and of several: two files sharing the components
     * (every third synthetic class moved to the second), and a third file
     * that declares none and is listed unresolved.
     */
    public function testAnAnswerInTimeIsTheSameAsBefore(): void
    {
        $still = static fn(): int => self::T0;
        $several = ['src/Checkout.php', 'src/Billing.php', 'src/Gone.php'];
        foreach ([
            'shop' => [0, 100, ['src/Checkout.php'], 'b0fdb9a4b12fb8b9da936c93b1c6782f5d5b9ecaa885e5305dec2f1960c8340f', []],
            'synthetic, limit 100' => [300, 100, ['src/Checkout.php'], '0226d32c19e086f7d214c6926ef514935336019f64dd2aa8551a6e24b1f3b47a', ['result_limit']],
            'synthetic, limit 5' => [300, 5, ['src/Checkout.php'], '227adb4fe37be7285b08babc04889ba73d6b059acc276d9162d4252a909ed7ed', ['result_limit']],
            'shop, three files' => [0, 100, $several, 'f91307eb6a67cd2c8a39e41f82d05337ff96a5037e7b74ff9dc5be0e2661c50c', []],
            'synthetic, three files, limit 100' => [300, 100, $several, 'b90c012661c27f9f7609eae7940c81ef289d42f0a114451edf0235c720c87152', ['result_limit']],
            'synthetic, three files, limit 5' => [300, 5, $several, '317091acc49d39502e576dd8fc108d8df16b4e371e2654c0856277bdbd0d5df3', ['result_limit']],
        ] as $case => [$nodes, $limit, $files, $hash, $reasons]) {
            $answer = $this->changedFiles($nodes, $still, 1000, $limit, $files);
            $wire = $answer->jsonSerialize();
            self::assertSame(2, $wire['schema_version']);
            self::assertSame($reasons !== [], $wire['presentation']['impacted_components']['more']);
            self::assertArrayNotHasKey('truncation_reasons', $wire['data']['bounds']);
            // Recreate the original field order for the pinned pre-deadline digest only.
            $result = [
                'project_id' => $answer->projectId, 'snapshot_id' => $answer->snapshotId,
                'summary' => $answer->summary, 'data' => $answer->data, 'evidence' => $answer->evidence,
                'warnings' => $answer->warnings, 'truncated' => $answer->truncated,
            ];
            $found = $answer->presentation['impacted_components']['found'];
            self::assertStringContainsString("$found impacted component", $answer->summary, $case);
            // The old digest covers the displayed count. Check that the rows
            // and all other fields survived the change in summary semantics.
            $shown = count($result['data']['impacted_components']);
            $result['summary'] = sprintf('Mapped %d changed file%s to %d direct and %d impacted component%s.', count($files), count($files) === 1 ? '' : 's', count($result['data']['direct_components']), $shown, $shown === 1 ? '' : 's');
            if ($files === $several) {
                // Both declaring files reach the fan-out; the third is no one's.
                self::assertSame(['src/Billing.php', 'src/Checkout.php'], array_values(array_unique(array_column($result['data']['direct_components'], 'relative_path'))), $case);
                self::assertSame(['src/Gone.php'], $result['data']['unresolved_files'], $case);
            }
            self::assertSame($reasons, $result['data']['bounds']['truncation_reasons'], $case);
            unset($result['data']['bounds']['truncation_reasons']);

            self::assertSame($hash, hash('sha256', json_encode($result, JSON_THROW_ON_ERROR)), $case);
            self::assertSame($nodes === 0 && $files !== $several ? 'complete' : 'partial', $answer->answer?->state, $case);
            self::assertSame([], array_values(array_filter($result['warnings'], static fn(string $w): bool => str_contains($w, 'time_limit'))), $case);
        }
    }

    /**
     * A clock past the deadline from its second read on: the fan-out stops
     * before its first component, instead of running a thousand analyses that
     * each stop at once.
     */
    public function testAFanOutPastItsDeadlineStopsBeforeTheNextComponent(): void
    {
        $reads = 0;
        $late = static function () use (&$reads): int {
            return $reads++ === 0 ? self::T0 : self::T0 + 50 * 1_000_000 + 1;
        };

        $result = $this->changedFiles(1_200, $late, 50, 100);

        self::assertLessThan(10, $reads);
        self::assertSame(true, $result->truncated);
        self::assertSame(1_000, count($result->data['direct_components']));
        self::assertSame(['found' => 1_001, 'shown' => 1_000, 'more' => true], $result->presentation['direct_components']);
        self::assertSame([], $result->data['impacted_components']);
        self::assertSame([], $result->data['entry_points']);
        self::assertStringContainsString('time_limit', $result->summary);
        self::assertSame(1, count(array_filter($result->warnings, static fn(string $w): bool => str_contains($w, 'time_limit after 0 of 1000 direct components'))));
        self::assertSame(['direct_component_limit', 'time_limit'], $result->data['bounds']['truncation_reasons']);
    }

    /**
     * Git has what is left of the budget as its timeout, not the whole of it:
     * a clock 300 ms on at Git's turn leaves it 700 of 1,000.
     */
    public function testGitHasWhatIsLeftOfTheBudget(): void
    {
        [$pdo, $project] = $this->graph(0);
        $tree = new class implements GitWorkingTreeProvider {
            public ?int $timeoutMs = null;

            public function changes(string $projectRoot, ?string $baseRef, int $maxFiles, int $timeoutMs): array
            {
                $this->timeoutMs = $timeoutMs;

                return ['paths' => ['src/Checkout.php'], 'renames' => [], 'truncated' => false];
            }
        };
        $reads = 0;
        $clock = static function () use (&$reads): int {
            return self::T0 + ($reads++ === 0 ? 0 : 300 * 1_000_000);
        };

        $result = ArchitectureQueryService::forDatabase($pdo, $clock, gitWorkingTree: $tree)->services()->changeQueries
            ->changedFilesImpact($project, workingTree: true, timeoutMs: 1000);

        self::assertSame(700, $tree->timeoutMs);
        self::assertSame([], $result->data['bounds']['truncation_reasons']);
    }

    /**
     * A clock that moves one millisecond a read: the fan-out reads some
     * components in full and stops at the deadline, and what it lists is
     * what those components reach, nearest first.
     */
    public function testAPartialFanOutKeepsWhatItCovered(): void
    {
        $reads = 0;
        $ticking = static function () use (&$reads): int {
            return self::T0 + ($reads++) * 1_000_000;
        };

        $result = $this->changedFiles(300, $ticking, 40, 5);

        self::assertSame(true, $result->truncated);
        self::assertSame(1, preg_match('/time_limit after (\d+) of 302 direct components/', implode("\n", $result->warnings), $match));
        self::assertGreaterThan(0, (int) $match[1]);
        self::assertLessThan(302, (int) $match[1]);
        self::assertNotSame([], $result->data['impacted_components']);
        self::assertSame(['time_limit', 'result_limit'], $result->data['bounds']['truncation_reasons']);
        $distances = array_column($result->data['impacted_components'], 'distance');
        $sorted = $distances;
        sort($sorted);
        self::assertSame($sorted, $distances);
    }

    /**
     * The shop's two direct components, Checkout then InvoiceService (which
     * Checkout calls), under a clock in time for its first `$k` reads. The
     * deadline passes before the first analysis (k 1-2), inside the second
     * one's walk (k 4-5: that one is not counted as read in full, though the
     * dependant it found by then is listed), or not at all (k 6).
     */
    public function testTheCountNamesOnlyTheComponentsReadInFull(): void
    {
        foreach ([1 => [0, 0], 2 => [0, 0], 3 => [1, 0], 4 => [1, 0], 5 => [1, 1], 6 => [null, 1]] as $k => [$read, $impacted]) {
            $reads = 0;
            $clock = static function () use (&$reads, $k): int {
                return $reads++ < $k ? self::T0 : self::T0 + 50 * 1_000_000 + 1;
            };

            $result = $this->changedFiles(0, $clock, 50, 100);

            $stopped = $read === null ? '' : sprintf(' Stopped at time_limit after %d of 2 direct components were read in full.', $read);
            $summary = $read === 0 ? 'The time limit expired before the search finished.'
                : sprintf('Mapped 1 changed file to 2 direct and %s%d impacted component%s.', $read === null ? '' : 'at least ', $impacted, $impacted === 1 ? '' : 's');
            self::assertSame($summary . $stopped, $result->summary, "k=$k");
            self::assertSame($read !== null, $result->truncated, "k=$k");
            self::assertSame($impacted, count($result->data['impacted_components']), "k=$k");
        }
    }

    /**
     * The real clock: a file owning 5,000 classes at a small budget returns
     * within that budget plus one component's analysis (a few milliseconds;
     * a second of slack for a loaded host, twice that while pcov collects).
     * It took about 6 s before, whatever the budget.
     */
    public function testAFileOwningFiveThousandClassesReturnsNearItsBudget(): void
    {
        [$pdo, $project] = $this->graph(5_000, componentIds: false);
        $slackMs = extension_loaded('pcov') && (bool) ini_get('pcov.enabled') && (string) getenv('KNOSSOS_PHP_COVERAGE_DIR') !== '' ? 2000 : 1000;
        $queries = ArchitectureQueryService::forDatabase($pdo)->services()->changeQueries;

        $started = hrtime(true);
        $result = $queries->changedFilesImpact($project, ['src/Checkout.php'], timeoutMs: 50);
        $elapsedMs = (hrtime(true) - $started) / 1_000_000;

        self::assertLessThan(50 + $slackMs, $elapsedMs);
        self::assertSame(true, $result->truncated);
        self::assertStringContainsString('time_limit', $result->summary);
    }

    /**
     * changed_files_impact for `$files` on the fixture shop, with `$nodes`
     * synthetic classes added to `src/Checkout.php`; when the change names
     * `src/Billing.php` too, InvoiceService and every third synthetic class
     * are declared there instead.
     *
     * @param Closure(): int $clock
     * @param list<string> $files
     */
    private function changedFiles(int $nodes, Closure $clock, int $timeoutMs, int $limit, array $files = ['src/Checkout.php']): ResultEnvelope
    {
        [$pdo, $project] = $this->graph($nodes);
        if (in_array('src/Billing.php', $files, true)) {
            $scan = (string) $pdo->query('SELECT active_scan_id FROM projects')->fetchColumn();
            $billing = StableId::file($project, 'src/Billing.php');
            (new SqliteGraphRepository($pdo))->saveFile($billing, $project, 'src/Billing.php', hash('sha256', 'billing'), 40, 1, 'php', '0.1.0', $scan);
            $pdo->prepare("UPDATE nodes SET file_id = ? WHERE canonical_name = 'App\\InvoiceService' OR (canonical_name LIKE 'App\\Synthetic%' AND CAST(substr(canonical_name, -5) AS INTEGER) % 3 = 0)")->execute([$billing]);
        }

        return ArchitectureQueryService::forDatabase($pdo, $clock)->services()->changeQueries
            ->changedFilesImpact($project, $files, limit: $limit, timeoutMs: $timeoutMs);
    }

    /**
     * The fixture shop with `$nodes` synthetic classes in its one file, ten edges out of each.
     *
     * Under component ids (`symbol_` and 24 hex digits) each analysis finds
     * its component by id. Under SyntheticGraph's own (`node:` and 64 digits)
     * it searches every name for one and finds none: the case Task 6 met,
     * where the fan-out's cost per component is greatest.
     *
     * @return array{0: PDO, 1: string}
     */
    private function graph(int $nodes, bool $componentIds = true): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        if ($nodes > 0) {
            SyntheticGraph::seed($pdo, $ids, $nodes, 10);
        }
        if ($nodes > 0 && $componentIds) {
            // Ids a changed file's components resolve by, as a scan's do: `node:` and 64 digits is no component id.
            $pdo->exec('PRAGMA foreign_keys = OFF');
            $pdo->exec("UPDATE nodes SET id = 'symbol_' || substr(id, -24) WHERE id LIKE 'node:%'");
            $pdo->exec("UPDATE edges SET source_id = 'symbol_' || substr(source_id, -24), target_id = 'symbol_' || substr(target_id, -24) WHERE source_id LIKE 'node:%'");
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project']];
    }
}
