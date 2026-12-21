<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Query\DashboardService;
use Knossos\Query\PaneCoverage;
use Knossos\Query\QueryServices;
use Knossos\Query\RequestBudget;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

#[Group('query')]
final class WorkflowParityTest extends KnossosTestCase
{
    /** @return array<string, mixed> */
    private static function fixture(): array
    {
        return json_decode((string) file_get_contents(self::repositoryRoot() . '/tools/eval/fixtures/stale-refresh.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function testSameEvidenceAfterStaleRefresh(): void
    {
        $brief = self::fixture()['brief'];
        $input = $brief;
        unset($input['answer'], $input['pane_format'], $input['sections']['policy'], $input['sections']['test_findings']);
        $pane = PaneCoverage::project('turn-brief', $input, null);
        self::assertSame($brief['answer'], $pane['answer']);
        self::assertSame($brief['sections'], $pane['sections']);
        self::assertSame($brief['presentation']['tests'], ((array) $pane['presentation'])['tests']);
        self::assertSame(self::fixture()['expected']['freshness'], $pane['freshness']['state']);
        self::assertSame($brief['snapshot_id'], $pane['snapshot_id']);
    }

    public function testMixedReviewAndGateScope(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $expected = self::fixture()['expected'];
        $service = QueryServices::wire($pdo)->reviewQueries;
        foreach (['optional' => [], 'explicit' => ['new_cycles' => 0]] as $kind => $budgets) {
            $review = $service->reviewDiff($ids['project'], files: ['src/Checkout.php', 'unknown.php'], policies: [], budgets: $budgets);
            self::assertSame('partial', $review->answer?->state);
            self::assertSame('partial', $review->data['change']['answer']['state']);
            self::assertSame(['unknown.php'], $review->data['change']['unresolved_files']);
            self::assertNotEmpty($review->data['change']['direct_components']);
            self::assertSame($expected[$kind], $review->data['quality_gate']['answer']);
            self::assertArrayNotHasKey('passed', $review->data['quality_gate']);
        }
        $budget = RequestBudget::start(10, static fn(): int => 11_000_000, 0);
        $expired = QueryServices::wire($pdo, budget: $budget)->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], budgets: ['new_cycles' => 0]);
        self::assertContains('time_limit', $expired->data['quality_gate']['answer']['reasons']);
        self::assertNotSame('complete', $expired->answer?->state);
    }

    public function testReplacingLegacyPicturePreservesEveryGraphAndAnnotationRow(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $root = (string) $pdo->query('SELECT root_realpath FROM projects')->fetchColumn();
        $pdo->prepare("INSERT INTO annotations(project_id, canonical_name, kind, value, author, created_at, updated_at) VALUES (?, 'Checkout', 'note', 'Keep', 'user', 'now', 'now')")->execute([$ids['project']]);
        $pdo->prepare('INSERT INTO dashboard_pictures(project_id,scan_id,format,options_json,stored_at,payload_json) VALUES (?,?,1,?,0,?)')
            ->execute([$ids['project'], $ids['scan'], '{"fan_in_threshold":20,"boundary_axes":12}', '{"status":"ok","hubs_truncated":false}']);
        $rows = static fn(string $table): array => $pdo->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
        $tables = ['annotations', 'scans', 'nodes', 'edges'];
        $before = array_map($rows, $tables);
        foreach ($before as $records) {
            self::assertNotEmpty($records);
        }
        $service = new DashboardService($pdo);
        self::assertSame('none', $service->stored($root)['status']);
        self::assertSame($before, array_map($rows, $tables));
        $live = $service->dashboard($root);
        self::assertSame(2, $rows('dashboard_pictures')[0]['format']);
        $stored = $service->stored($root);
        self::assertSame($ids['scan'], $stored['snapshot_id']);
        self::assertSame($live['answer'], $stored['answer']);
        self::assertSame($before, array_map($rows, $tables));
    }
}
