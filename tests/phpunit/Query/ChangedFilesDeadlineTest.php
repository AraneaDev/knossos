<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Closure;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Result\ResultEnvelope;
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
     * checked its deadline (SHA-256 of the JSON envelope, taken at 34157c0c).
     */
    public function testAnAnswerInTimeIsTheSameAsBefore(): void
    {
        $still = static fn(): int => self::T0;
        foreach ([
            'shop' => [0, 100, 'cf1cfbb917bcb1735700d974e5a05ffc7abf319a5ff959aab473ff2b2edf2d97'],
            'synthetic, limit 100' => [300, 100, '37fb0d51b9036eb8c459d747cab3417fff6e35f6dfe39f57de3707b4c2c7f76e'],
            'synthetic, limit 5' => [300, 5, '49932b3b09cfaafab06fb9b5e3cca3d780a2562f36727b49fe1065434f9c2837'],
        ] as $case => [$nodes, $limit, $hash]) {
            $result = $this->changedFiles($nodes, $still, 1000, $limit);

            self::assertSame($hash, hash('sha256', (string) json_encode($result)), $case);
            self::assertSame([], array_values(array_filter($result->warnings, static fn(string $w): bool => str_contains($w, 'time_limit'))), $case);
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
        self::assertSame([], $result->data['impacted_components']);
        self::assertSame([], $result->data['entry_points']);
        self::assertStringContainsString('time_limit', $result->summary);
        self::assertSame(1, count(array_filter($result->warnings, static fn(string $w): bool => str_contains($w, 'time_limit after 0 of 1000 direct components'))));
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
            self::assertSame(sprintf('Mapped 1 changed file to 2 direct and %d impacted component%s.', $impacted, $impacted === 1 ? '' : 's') . $stopped, $result->summary, "k=$k");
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
     * changed_files_impact for `src/Checkout.php` on the fixture shop, with
     * `$nodes` synthetic classes added to that file.
     *
     * @param Closure(): int $clock
     */
    private function changedFiles(int $nodes, Closure $clock, int $timeoutMs, int $limit): ResultEnvelope
    {
        [$pdo, $project] = $this->graph($nodes);

        return ArchitectureQueryService::forDatabase($pdo, $clock)->services()->changeQueries
            ->changedFilesImpact($project, ['src/Checkout.php'], limit: $limit, timeoutMs: $timeoutMs);
    }

    /**
     * The fixture shop with `$nodes` synthetic classes in its one file, ten edges out of each.
     *
     * Under component ids (`symbol_` and 64 hex digits) each analysis finds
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
            $pdo->exec("UPDATE nodes SET id = 'symbol_' || substr(id, 6) WHERE id LIKE 'node:%'");
            $pdo->exec("UPDATE edges SET source_id = 'symbol_' || substr(source_id, 6), target_id = 'symbol_' || substr(target_id, 6) WHERE source_id LIKE 'node:%'");
            $pdo->exec('PRAGMA foreign_keys = ON');
        }
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project']];
    }
}
