<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * review_diff's `timeout_ms` bounds the whole call, its quality gate
 * included. The gate took no budget at all and ran for 11 s on this
 * repository with `timeout_ms` 1000. Bounded, it stops between its phases and
 * says so (`truncated`, `time_limit`), never a pass it did not finish. A
 * complete archive's baseline figures are computed once and kept, and the
 * review's whole-project policy check is the gate's too.
 */
final class ReviewDiffBudgetTest extends KnossosTestCase
{
    /** What the gate is asked: one budget of each kind the fixture can move, all held. */
    private const BUDGETS = ['new_cycles' => 0, 'boundary_violations' => 5, 'hub_degree_growth' => 10, 'unreferenced_candidates' => 100];

    /**
     * The store fixture with a Backend → Billing policy it breaks once, its
     * scan archived as the baseline and a second scan active. With
     * `$cycle`, an Invoice → Checkout edge closes a cycle through the
     * changed file in both scans, so no budget fails on it.
     *
     * @return array{0: PDO, 1: array<string, string>, 2: list<array<string, mixed>>}
     */
    private function gated(bool $cycle = false): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        if ($cycle) {
            $statement = $pdo->prepare('SELECT * FROM edges WHERE id = ?');
            $statement->execute([$ids['edge']]);
            $row = array_replace((array) $statement->fetch(PDO::FETCH_ASSOC), ['id' => 'edge:back', 'source_id' => $ids['invoice'], 'target_id' => $ids['checkout']]);
            $pdo->prepare(sprintf('INSERT INTO edges (%s) VALUES (%s)', implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))->execute(array_values($row));
        }
        $backend = StableId::boundary($ids['project'], 'Backend', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($backend, $ids['project'], 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $ids['project'], $ids['checkout'], $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);
        $repository->archiveActiveSnapshot($ids['project'], hash('sha256', '{}'), 5);
        $next = StableId::scan($ids['project'], 'scan-2');
        $repository->createScan($next, $ids['project'], 'full', hash('sha256', 'scanner-set'));
        $repository->completeScan($ids['project'], $next);

        return [$pdo, $ids, [['id' => 'no-billing', 'from_boundary' => $backend, 'deny_targets' => [$billing]]]];
    }

    /**
     * Stopped by the clock after each of its reads in turn, the gate either
     * finishes with the unbounded answer or says it was truncated: never a
     * pass, and never a count it did not finish.
     */
    #[Group('query')]
    public function testAGateStoppedAtAnyPointIsTruncatedAndNeverPasses(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $reads = 0;
        $jumpAfter = PHP_INT_MAX;
        // Still until the chosen read, then 1,000 s on: past any deadline from there.
        $clock = static function () use (&$reads, &$jumpAfter): int {
            return $reads++ < $jumpAfter ? 0 : 1_000_000_000_000;
        };
        $gates = ArchitectureQueryService::forDatabase($pdo, clock: $clock)->services()->gateQueries;
        $full = $gates->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies)->data;
        assertSame(true, $full['passed']);

        $outcomes = ['truncated' => 0, 'complete' => 0];
        for ($jumpAfter = 0; $jumpAfter <= 40; $jumpAfter++) {
            $reads = 0;
            // Cold every time, so the baseline is read and the clock can stop it there.
            $pdo->exec('DELETE FROM snapshot_gate_figures');
            $gate = $gates->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies, timeoutMs: 1000);
            if ($gate->truncated) {
                assertSame(['passed' => false, 'status' => 'truncated', 'reason' => 'time_limit', 'baseline_snapshot' => $ids['scan'], 'active_snapshot' => StableId::scan($ids['project'], 'scan-2')], $gate->data);
                $outcomes['truncated']++;
            } else {
                assertSame($full, $gate->data);
                $outcomes['complete']++;
            }
        }
        // Both outcomes happen: the loop stopped the gate at some point and let it finish at others.
        assertSame(true, $outcomes['truncated'] > 0 && $outcomes['complete'] > 0);
    }

    /**
     * A reused check that stopped at its own time cap, while the gate still
     * has budget, is a truncated scan: the boundary budget is indeterminate
     * and the gate fails it, as without a budget. Reporting the gate
     * truncated instead advised raising timeout_ms, which a check capped at
     * 5,000 ms never answers to.
     */
    #[Group('query')]
    public function testACheckStoppedAtItsOwnCapWithBudgetLeftIsIndeterminateNotTruncated(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $reads = 0;
        // The check reads its start, then every read after is 1,000 s on: it stops at time_limit.
        $late = static function () use (&$reads): int {
            return $reads++ === 0 ? 0 : 1_000_000_000_000;
        };
        $check = ArchitectureQueryService::forDatabase($pdo, clock: $late)->services()->policyQueries->checkArchitecture($ids['project'], $policies, timeoutMs: 5000);
        assertSame(['time_limit'], $check->data['bounds']['truncation_reasons']);

        $gate = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries
            ->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies, timeoutMs: 30_000, policyCheck: $check);

        assertSame('partial', $gate->answer?->state);
        assertSame(false, $gate->truncated);
        assertSame(false, $gate->data['passed']);
        assertSame(false, array_key_exists('status', $gate->data));
        $boundary = array_values(array_filter($gate->data['checks'], static fn(array $c): bool => $c['metric'] === 'boundary_violations'))[0];
        assertSame('inconclusive', $boundary['answer']['state']);
        assertSame([false, true, 'boundary_violation_scan_truncated'], [$boundary['passed'], $boundary['indeterminate'], $boundary['indeterminate_reason']]);
    }

    /** A stopped policy export leaves unrelated checks intact and cannot set a baseline. */
    #[Group('query')]
    public function testStoppedPolicyExportWithOnlyADiagnosticsBudget(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $now = 0;
        $clock = static function () use (&$now): int {
            return $now += 6_000_000_000;
        };
        $gate = ArchitectureQueryService::forDatabase($pdo, clock: $clock)->services()->gateQueries
            ->qualityGate($ids['project'], $ids['scan'], ['error_diagnostics' => 0], $policies, sarif: true, proposeBaseline: true);

        self::assertSame('partial', $gate->answer?->state);
        self::assertSame(['time_limit'], $gate->answer->reasons);
        self::assertFalse($gate->data['passed']);
        self::assertTrue($gate->data['checks'][0]['passed']);
        self::assertSame('complete', $gate->data['checks'][0]['answer']['state']);
        $coverage = ['state' => 'inconclusive', 'reasons' => ['time_limit']];
        self::assertSame($coverage, $gate->data['policy_check']['answer']);
        self::assertSame($coverage, $gate->data['sarif']['runs'][0]['properties']['policy_check']['answer']);
        self::assertSame($gate->answer->jsonSerialize(), $gate->data['proposed_baseline']['answer']);
        self::assertArrayNotHasKey('boundary_violations', $gate->data['proposed_baseline']['budgets']);
    }

    /** A review whose budget is spent before its gate reports the gate truncated, never passed. */
    #[Group('query')]
    public function testAReviewPastItsDeadlineReportsTheGateTruncated(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $now = 0;
        // Every read is 400 ms later than the last, so a 1,000 ms review is spent by its gate.
        $clock = static function () use (&$now): int {
            return $now += 400_000_000;
        };
        $review = ArchitectureQueryService::forDatabase($pdo, clock: $clock)->services()->reviewQueries
            ->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, timeoutMs: 1000);

        $gate = $review->data['quality_gate'];
        assertSame('truncated', $gate['status']);
        assertSame('time_limit', $gate['reason']);
        assertSame(false, array_key_exists('passed', $gate));
        assertSame($ids['scan'], $gate['baseline_snapshot']);
        assertSame(true, $review->truncated);
        assertContains('gate truncated', $review->summary);
        assertSame(1, count(array_filter($review->warnings, static fn(string $w): bool => str_contains($w, 'The quality gate stopped'))));
        // The change's impact stopped at its share too, and says so apart from the gate:
        // its section is truncated, never evaluated on a part.
        assertSame(1, count(array_filter($review->warnings, static fn(string $w): bool => str_starts_with($w, 'Stopped at time_limit'))));
        assertSame('truncated', $review->data['change']['status']);
        assertSame(true, in_array('time_limit', $review->data['change']['truncation_reasons'], true));
        assertSame(false, array_key_exists('truncation_reasons', $review->data['bounds']));
    }

    /**
     * The archive is decoded once: a second gate against it reads its kept
     * figures and never the archive, and answers the same.
     */
    #[Group('query')]
    public function testASecondGateReadsTheKeptBaselineFiguresNotTheArchive(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        $gates = ArchitectureQueryService::forDatabase($pdo)->services()->gateQueries;
        RecordingStatement::drain();

        $first = $gates->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies);
        // Drained once and searched for both reads: a streamed blob (PHP 8.4) or the fetched string (8.3).
        $firstRuns = RecordingStatement::drain();
        $read = static fn(string $needle): int => count(array_filter($firstRuns, static fn(array $run): bool => str_contains($run[0], $needle)));
        assertSame(true, $read('FROM scan_snapshots WHERE scan_id = :scan AND typeof(payload_json)') + $read('SELECT payload_json FROM scan_snapshots') > 0);
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM snapshot_gate_figures')->fetchColumn());
        RecordingStatement::drain();

        $second = $gates->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies);
        $recorded = RecordingStatement::drain();
        $archiveReads = array_filter($recorded, static fn(array $run): bool => str_contains($run[0], 'scan_snapshots') && str_contains($run[0], 'payload_json'));
        $keptReads = array_filter($recorded, static fn(array $run): bool => str_contains($run[0], 'FROM snapshot_gate_figures'));
        assertSame(0, count($archiveReads));
        assertSame(1, count($keptReads));
        assertSame($first->data, $second->data);

        // And it never decodes the archive again: unreadable, the kept figures still answer.
        $pdo->exec("UPDATE scan_snapshots SET payload_json = 'unreadable' WHERE scan_id = '" . $ids['scan'] . "'");
        assertSame($first->data, $gates->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies)->data);
    }

    /**
     * The review's whole-project policy check is the gate's too: two checks
     * per review (the whole project and the change's edges), not three.
     */
    #[Group('query')]
    public function testTheGateReusesTheReviewsWholeProjectPolicyCheck(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        $reviews = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries;
        $checks = static fn(): int => count(array_filter(RecordingStatement::drain(), static fn(array $run): bool => str_contains($run[0], 'SELECT node_id, boundary_id FROM boundary_memberships')));
        RecordingStatement::drain();

        $review = $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, timeoutMs: 5000);
        assertSame('evaluated', $review->data['quality_gate']['status']);
        assertSame(2, $checks());

        // At another confidence the review's check is not the gate's, which runs its own.
        $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, minConfidence: 'certain', timeoutMs: 5000);
        assertSame(3, $checks());
    }

    /**
     * Output-identical: the review's gate, cold and warm, is the gate run on
     * its own without a budget, and the policy section counts what the two
     * checks it used to run on their own count.
     */
    #[Group('query')]
    public function testTheReviewAnswersWhatItsUnboundedPartsAnswer(): void
    {
        [$pdo, $ids, $policies] = $this->gated();
        $services = ArchitectureQueryService::forDatabase($pdo)->services();
        $alone = $services->gateQueries->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies);
        $pdo->exec('DELETE FROM snapshot_gate_figures');
        $whole = $services->policyQueries->checkArchitecture($ids['project'], $policies, timeoutMs: 5000);

        foreach (['cold', 'warm'] as $run) {
            $review = $services->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, timeoutMs: 5000);
            $gate = $review->data['quality_gate'];
            assertSame(['evaluated', $alone->data['passed'], $alone->data['checks'], $alone->data['baseline_snapshot']], [$gate['status'], $gate['passed'], $gate['checks'], $gate['baseline_snapshot']], $run);
            assertSame($whole->data['bounds']['violation_count'], $review->data['policy_check']['total_violations'], $run);
            assertSame(1, $review->data['policy_check']['touching_violation_count'], $run);
            assertSame(['evaluated', []], [$review->data['change']['status'], $review->data['change']['truncation_reasons']], $run);
            assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM snapshot_gate_figures')->fetchColumn(), $run);
        }
    }

    /**
     * Stopped by the clock after each of its reads in turn, the review's
     * policy and cycle sections either finish with the unbounded answer or
     * say they were truncated, naming `time_limit`: never `evaluated` on a
     * check they did not finish, whose 0 would read as none. The gate never
     * passes on a policy check that was cut.
     */
    #[Group('query')]
    public function testAPolicyOrCycleSectionCutByTimeIsTruncatedNeverEvaluated(): void
    {
        [$pdo, $ids, $policies] = $this->gated(cycle: true);
        $reads = 0;
        $jumpAfter = PHP_INT_MAX;
        // Still until the chosen read, then 1,000 s on and still again: only the part running then is cut.
        $clock = static function () use (&$reads, &$jumpAfter): int {
            return $reads++ < $jumpAfter ? 0 : 1_000_000_000_000;
        };
        $reviews = ArchitectureQueryService::forDatabase($pdo, clock: $clock)->services()->reviewQueries;
        $review = static fn(): array => $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, timeoutMs: 5000)->data;
        $full = $review();
        assertSame(['evaluated', 1, 1, []], [$full['policy_check']['status'], $full['policy_check']['total_violations'], $full['policy_check']['touching_violation_count'], $full['policy_check']['truncation_reasons']]);
        assertSame(['evaluated', 1, 1, []], [$full['cycles_touching_change']['status'], count($full['cycles_touching_change']['cycles']), $full['cycles_touching_change']['cycles_total'], $full['cycles_touching_change']['truncation_reasons']]);
        assertSame(true, $full['quality_gate']['passed']);

        $cut = ['policy_check' => 0, 'cycles_touching_change' => 0];
        for ($jumpAfter = 0; $jumpAfter <= 200; $jumpAfter++) {
            $reads = 0;
            $pdo->exec('DELETE FROM snapshot_gate_figures');
            $result = $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: self::BUDGETS, timeoutMs: 5000);
            $whole = $result->data['change']['status'] === 'evaluated';
            foreach (array_keys($cut) as $name) {
                $section = $result->data[$name];
                if ($section['status'] === 'truncated') {
                    assertSame(true, in_array('time_limit', $section['truncation_reasons'], true), "{$name} at {$jumpAfter}");
                    assertSame(true, $result->truncated);
                    // A policy count cut short is a lower bound; a cut cycle search gives no total at all.
                    if ($name === 'policy_check') {
                        assertSame(true, $section['total_violations'] <= $full[$name]['total_violations'], "{$name} at {$jumpAfter}");
                    } else {
                        assertSame(false, array_key_exists('cycles_total', $section), "{$name} at {$jumpAfter}");
                    }
                    $cut[$name]++;
                } elseif ($whole) {
                    assertSame($full[$name], $section, "{$name} at {$jumpAfter}");
                }
            }
            if ($result->data['policy_check']['status'] === 'truncated') {
                assertContains('policies truncated', $result->summary);
                assertSame(false, $result->data['quality_gate']['passed'] ?? false, "gate at {$jumpAfter}");
            }
        }
        // The loop cut each section at some point.
        assertSame(true, $cut['policy_check'] > 0 && $cut['cycles_touching_change'] > 0, json_encode($cut, JSON_THROW_ON_ERROR));
    }

    #[Group('query')]
    public function testColdGateStopsAtSharedEdgeLimitWithoutCachingFigures(): void
    {
        [$pdo, $ids, $policies] = $this->gated(true);
        $clock = static fn(): int => 0;
        $budget = \Knossos\Query\RequestBudget::start(500, $clock);
        $budget->charge('edges', \Knossos\Query\QueryBounds::MAX_EDGES - 1);
        $gate = ArchitectureQueryService::forDatabase($pdo, $clock)->services()->forRequest($budget)
            ->services()->gateQueries->qualityGate($ids['project'], $ids['scan'], self::BUDGETS, $policies);
        self::assertSame('inconclusive', $gate->answer?->state);
        self::assertSame('edge_limit', $gate->data['reason']);
        self::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM snapshot_gate_figures')->fetchColumn());
    }
}
