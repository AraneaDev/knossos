<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\Direction;
use Knossos\Query\EdgePage;
use Knossos\Query\Truncation;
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
