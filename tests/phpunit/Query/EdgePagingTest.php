<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\Direction;
use Knossos\Query\EdgePage;
use Knossos\Query\Truncation;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * review_diff's walk reads every edge into a node, a page at a time, where
 * a walk per component reads one page of 500 and names `per_node_edge_limit`
 * for the rest. A hub of this repository has 3,600 inbound edges, so a
 * review touching it was truncated whatever its budget.
 */
#[Group('query')]
final class EdgePagingTest extends KnossosTestCase
{
    /** Callers of Checkout beyond one page. */
    private const CALLERS = 1200;

    /**
     * A hub with 1,200 callers is read whole by the review's walk, and in
     * the order one page reads: its first 500 are that page.
     */
    public function testAHubPastOnePageIsReadWhole(): void
    {
        [$pdo, $ids] = $this->hub();
        $kinds = AbstractArchitectureQueryService::IMPACT_EDGE_KINDS;
        $truncation = new Truncation();

        $all = EdgePage::fetchAll($pdo, $ids['project'], $ids['checkout'], $kinds, 1, static fn(): bool => false, $truncation);
        $page = EdgePage::fetch($pdo, $ids['project'], Direction::Incoming, $ids['checkout'], $kinds, 1, new Truncation());

        self::assertSame(self::CALLERS, count($all));
        self::assertSame([], $truncation->reasons());
        self::assertSame($page, array_slice($all, 0, EdgePage::LIMIT));
        self::assertSame(count($all), count(array_unique(array_column($all, 'id'))));

        $services = ArchitectureQueryService::forDatabase($pdo, static fn(): int => 0)->services();
        [$change, $reached] = $services->changeQueries->changeReach($ids['project'], ['src/Checkout.php'], false, null, 4, 100, 'possible', 5000);
        self::assertSame([], $change->data['bounds']['truncation_reasons']);
        self::assertSame(self::CALLERS, count($reached));
        // One page each, as changed_files_impact reads it, names what it left.
        $perComponent = $services->changeQueries->changedFilesImpact($ids['project'], ['src/Checkout.php'], limit: 1500, timeoutMs: 5000);
        self::assertSame(true, in_array(EdgePage::TRUNCATION_REASON, $perComponent->data['bounds']['truncation_reasons'], true));
    }

    /** Past the deadline, the read stops between pages and names `time_limit`. */
    public function testAReadPastItsDeadlineStopsBetweenPages(): void
    {
        [$pdo, $ids] = $this->hub();
        $truncation = new Truncation();
        $pages = 0;
        $expired = static function () use (&$pages): bool {
            return ++$pages > 1;
        };

        $rows = EdgePage::fetchAll($pdo, $ids['project'], $ids['checkout'], AbstractArchitectureQueryService::IMPACT_EDGE_KINDS, 1, $expired, $truncation);

        self::assertSame(['time_limit'], $truncation->reasons());
        self::assertSame(2 * EdgePage::PAGE, count($rows));
    }

    /**
     * A class read with its members reads each member once, as one page does,
     * even when two `contains` edges name the same member.
     */
    public function testAMemberContainedTwiceIsReadOnce(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $pay = StableId::symbol($project, 'php', 'method', 'App\\Checkout::pay');
        $repository->saveNode($pay, $project, 'php', 'method', 'App\\Checkout::pay', 'pay', null, $ids['file'], 4, 5, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        foreach (['first', 'second'] as $key) {
            $repository->saveEdge(StableId::edge($project, 'contains', $ids['checkout'], $pay, $key), $project, 'contains', $ids['checkout'], $pay, $ids['file'], 4, 4, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->saveEdge(StableId::edge($project, 'calls', $ids['invoice'], $pay, 'pays'), $project, 'calls', $ids['invoice'], $pay, $ids['file'], 9, 9, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $repository->completeScan($project, $ids['scan']);
        $kinds = AbstractArchitectureQueryService::IMPACT_EDGE_KINDS;

        $page = EdgePage::fetch($pdo, $project, Direction::Incoming, $ids['checkout'], $kinds, 1, new Truncation(), withMembers: true);
        $all = EdgePage::fetchAll($pdo, $project, $ids['checkout'], $kinds, 1, static fn(): bool => false, new Truncation(), withMembers: true);

        self::assertSame(1, count(array_filter($all, static fn(array $edge): bool => $edge['target_id'] === $pay && $edge['kind'] === 'calls')));
        self::assertSame($page, $all);
    }

    /**
     * A review whose clock runs out between two pages of the hub's callers
     * reports its change truncated with `time_limit`, never evaluated on the
     * page it read. The clock is in time for its first `$k` reads, for each
     * `$k` in turn: some runs stop inside the hub's read (500 or 1,000 callers
     * reached), and a run whose deadline is set past the jump reads all 1,200.
     * A run that reads all 1,200 but stops before their own dependants is
     * truncated too.
     */
    public function testAReviewCutBetweenTwoPagesIsTruncated(): void
    {
        [$pdo, $ids] = $this->hub();
        $reached = [];
        for ($k = 0; $k <= 60; ++$k) {
            $reads = 0;
            $clock = static function () use (&$reads, $k): int {
                return $reads++ < $k ? 0 : 1_000_000_000_000;
            };
            $change = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->reviewQueries
                ->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: [], budgets: [], timeoutMs: 15_000)->data['change'];

            self::assertSame($change['truncation_reasons'] === [] ? 'evaluated' : 'truncated', $change['status'], "k=$k");
            if ($change['status'] === 'truncated') {
                self::assertSame(['time_limit'], $change['truncation_reasons'], "k=$k");
            } else {
                self::assertSame(self::CALLERS, $change['impacted_total'], "k=$k");
            }
            $reached[$change['status'] . ' ' . $change['impacted_total']] = true;
        }
        // Cut inside the hub's read, after its first page and after its second, and read whole.
        foreach (['truncated ' . EdgePage::PAGE, 'truncated ' . 2 * EdgePage::PAGE, 'evaluated ' . self::CALLERS] as $outcome) {
            self::assertSame(true, isset($reached[$outcome]), $outcome . ' never occurred: ' . implode(', ', array_keys($reached)));
        }
    }

    /**
     * The fixture shop with 1,200 callers of Checkout, a third of each
     * confidence, in a file of their own.
     *
     * @return array{0: PDO, 1: array<string, string>}
     */
    private function hub(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $bind = ['project' => $ids['project'], 'scan' => $ids['scan']];
        $pdo->prepare(
            'INSERT INTO nodes (id, project_id, language, kind, canonical_name, display_name, parent_id, file_id, start_line, end_line, origin, confidence, attributes_json, owner_key, last_scan_id) ' .
            'WITH RECURSIVE seq(i) AS (SELECT 1 UNION ALL SELECT i + 1 FROM seq WHERE i < ' . self::CALLERS . ') ' .
            "SELECT 'caller:' || printf('%05d', i), :project, 'php', 'class', 'App\\Caller' || printf('%05d', i), 'Caller' || i, NULL, NULL, NULL, NULL, 'ast', 'certain', '{}', 'php:file:src/Callers.php', :scan FROM seq",
        )->execute($bind);
        $pdo->prepare(
            'INSERT INTO edges (id, project_id, kind, source_id, target_id, file_id, start_line, end_line, origin, confidence, attributes_json, owner_key, last_scan_id) ' .
            "SELECT 'edge:' || id, :project, 'calls', id, :checkout, NULL, 1, 1, 'ast', CASE CAST(substr(id, 8) AS INTEGER) % 3 WHEN 0 THEN 'certain' WHEN 1 THEN 'probable' ELSE 'possible' END, " .
            "'{}', 'php:file:src/Callers.php', :scan FROM nodes WHERE id LIKE 'caller:%'",
        )->execute($bind + ['checkout' => $ids['checkout']]);
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids];
    }
}
