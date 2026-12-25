<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use Knossos\Query\ArchitecturePolicyQueryService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

final class ReviewDiffTest extends KnossosTestCase
{
    #[Group('query')]
    public function testComposesChangePolicyAndCycleSections(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $backend = StableId::boundary($ids['project'], 'Backend', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($backend, $ids['project'], 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $ids['project'], $ids['checkout'], $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);
        $queries = ArchitectureQueryService::forDatabase($pdo);

        $policies = [['id' => 'no-billing', 'from_boundary' => $backend, 'deny_targets' => [$billing]]];
        $result = $queries->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies);

        assertSame('evaluated', $result->data['change']['status']);
        assertSame(['src/Checkout.php'], $result->data['change']['changed_files']);
        assertSame('evaluated', $result->data['policy_check']['status']);
        assertSame(1, $result->data['policy_check']['total_violations']);
        // The Checkout→Invoice call violates the policy AND touches the change.
        assertSame(1, count($result->data['policy_check']['violations_touching_change']));
        assertSame('evaluated', $result->data['cycles_touching_change']['status']);
        assertSame([], $result->data['cycles_touching_change']['cycles']);
        // No retained non-active snapshot and no budgets in this fixture:
        assertSame('not_evaluated', $result->data['quality_gate']['status']);
        // dependencyCycles' caveat warning propagates into the envelope:
        assertContains('Cycles are derived', implode(' ', $result->warnings));
        // Policy-check evidence (from the touching violation) is unioned into the envelope evidence:
        $hasPolicyEvidence = false;
        foreach ($result->evidence as $row) {
            if (array_key_exists('policy_id', $row)) {
                $hasPolicyEvidence = true;
                break;
            }
        }
        assertSame(true, $hasPolicyEvidence);
    }

    /** The cycle a change touches is reported however many larger cycles elsewhere sort ahead of it. */
    #[Group('query')]
    public function testATouchingCycleBehindAHundredOthersIsReported(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        // Checkout -> Invoice exists; the back edge closes a two-member cycle in the changed file.
        self::copyRow($pdo, 'edges', $ids['edge'], ['id' => 'edge:back', 'source_id' => $ids['invoice'], 'target_id' => $ids['checkout']]);
        // 101 three-member cycles in another file sort ahead of it by size.
        self::copyRow($pdo, 'files', $ids['file'], ['id' => 'file:other', 'relative_path' => 'src/Other.php']);
        for ($cycle = 0; $cycle < 101; ++$cycle) {
            for ($member = 0; $member < 3; ++$member) {
                self::copyRow($pdo, 'nodes', $ids['invoice'], ['id' => "node:o:{$cycle}:{$member}", 'canonical_name' => "App\\Other{$cycle}x{$member}", 'display_name' => "Other{$cycle}x{$member}", 'file_id' => 'file:other', 'parent_id' => null]);
            }
            for ($member = 0; $member < 3; ++$member) {
                self::copyRow($pdo, 'edges', $ids['edge'], ['id' => "edge:o:{$cycle}:{$member}", 'source_id' => "node:o:{$cycle}:{$member}", 'target_id' => 'node:o:' . $cycle . ':' . (($member + 1) % 3), 'file_id' => 'file:other']);
            }
        }
        $repository->completeScan($ids['project'], $ids['scan']);

        $result = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php']);

        $cycles = $result->data['cycles_touching_change']['cycles'];
        assertSame(1, count($cycles));
        $members = $cycles[0]['member_ids'];
        sort($members);
        $expected = [$ids['checkout'], $ids['invoice']];
        sort($expected);
        assertSame($expected, $members);
    }

    /** A change that touches no component touches no cycle, whatever cycles the project has. */
    #[Group('query')]
    public function testAChangeTouchingNoComponentReportsNoCycles(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        self::copyRow($pdo, 'edges', $ids['edge'], ['id' => 'edge:back', 'source_id' => $ids['invoice'], 'target_id' => $ids['checkout']]);
        $repository->completeScan($ids['project'], $ids['scan']);

        $result = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['docs/notes.md']);

        assertSame([], $result->data['change']['direct_components'] ?? []);
        assertSame('evaluated', $result->data['cycles_touching_change']['status']);
        assertSame([], $result->data['cycles_touching_change']['cycles']);
        // Skipped, not searched and found empty: the cycle search's caveat is not there.
        assertSame(false, str_contains(implode(' ', $result->warnings), 'Cycles are derived'));
    }

    /**
     * A changed shell script is a file component with no file row, and the
     * process it launches is still an edge the change touches.
     */
    #[Group('query')]
    public function testAChangedFileComponentsLaunchIsAViolationTouchingTheChange(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        self::copyRow($pdo, 'nodes', $ids['checkout'], ['id' => 'node:script', 'kind' => 'file', 'language' => 'file', 'canonical_name' => 'scripts/run.sh', 'display_name' => 'run.sh', 'file_id' => null, 'parent_id' => null]);
        self::copyRow($pdo, 'edges', $ids['edge'], ['id' => 'edge:launch', 'kind' => 'launches', 'source_id' => 'node:script', 'target_id' => $ids['invoice'], 'file_id' => null]);
        $scripts = StableId::boundary($ids['project'], 'Scripts', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($scripts, $ids['project'], 'Scripts', ['path_prefix' => 'scripts'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($scripts, $ids['project'], 'node:script', $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);

        $policies = [['id' => 'scripts-stay-out', 'from_boundary' => $scripts, 'deny_targets' => [$billing], 'edge_kinds' => ['launches']]];
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['scripts/run.sh'], policies: $policies);

        assertSame(1, $result->data['policy_check']['total_violations']);
        assertSame(1, $result->data['policy_check']['touching_violation_count']);
        assertSame('edge:launch', $result->data['policy_check']['violations_touching_change'][0]['relationship']['id'] ?? null);
    }

    /**
     * Inserts a copy of one row with some columns replaced.
     *
     * @param array<string, string|null> $replace
     */
    private static function copyRow(\PDO $pdo, string $table, string $id, array $replace): void
    {
        $statement = $pdo->prepare(sprintf('SELECT * FROM %s WHERE id = ?', $table));
        $statement->execute([$id]);
        $row = array_replace((array) $statement->fetch(\PDO::FETCH_ASSOC), $replace);
        $pdo->prepare(sprintf('INSERT INTO %s (%s) VALUES (%s)', $table, implode(', ', array_keys($row)), implode(', ', array_fill(0, count($row), '?'))))->execute(array_values($row));
    }

    #[Group('query')]
    public function testMissingConfigYieldsNotEvaluatedSectionsNotErrors(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        // root_realpath (/workspace/fixture-shop) does not exist on disk:
        // config loading fails soft, sections degrade, envelope still returns.
        $result = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php']);
        assertSame('not_evaluated', $result->data['policy_check']['status']);
        assertSame('not_evaluated', $result->data['quality_gate']['status']);
        assertSame('evaluated', $result->data['change']['status']);
    }

    /**
     * `limit` cuts the impacted list, not the review: a change whose list is
     * cut is still evaluated, says how many it was cut from, and its policy
     * and cycle sections match the components past the list too. ZCaller
     * calls Checkout, sorts after CallerA and CallerB, and is never listed at
     * limit 1; its call into Billing breaks a policy, and it closes a cycle
     * with ZLoop, which reaches the change through it.
     */
    #[Group('query')]
    public function testALimitCutsTheListNotTheReview(): void
    {
        [$pdo, $ids, $policies] = $this->pastTheList();
        $reviews = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries;

        $whole = $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: []);
        $cut = $reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: [], limit: 1);

        $listed = static fn(array $change): array => array_map(static fn(array $record): string => $record['node']['canonical_name'], $change['impacted_components']);
        $total = $whole->data['change']['impacted_total'];
        // CallerA, CallerB, ZCaller and ZLoop. Checkout, which calls InvoiceService, is direct, and a
        // direct component is no dependant: the walk starts from it.
        assertSame(4, $total);
        assertSame(['evaluated', [], $total], [$whole->data['change']['status'], $whole->data['change']['truncation_reasons'], count($whole->data['change']['impacted_components'])]);
        assertSame(['evaluated', [], $total], [$cut->data['change']['status'], $cut->data['change']['truncation_reasons'], $cut->data['change']['impacted_total']]);
        assertSame(array_slice($listed($whole->data['change']), 0, 1), $listed($cut->data['change']));
        assertSame(false, in_array('App\\ZCaller', $listed($cut->data['change']), true));
        assertSame(false, $cut->truncated);
        assertContains(sprintf('%d impacted components', $total), $cut->summary);
        foreach (['whole' => $whole, 'cut' => $cut] as $run => $review) {
            assertSame(1, $review->data['policy_check']['touching_violation_count'], $run);
            assertSame($ids['zcaller'], $review->data['policy_check']['violations_touching_change'][0]['relationship']['source_id'] ?? null, $run);
            $cycles = $review->data['cycles_touching_change']['cycles'];
            assertSame(1, count($cycles), $run);
            $members = $cycles[0]['member_ids'];
            sort($members);
            $expected = [$ids['zcaller'], $ids['zloop']];
            sort($expected);
            assertSame($expected, $members, $run);
        }
    }

    /**
     * The cycle section lists at most 100 cycles and counts them all: 101
     * separate cycles, each a caller of Checkout looping with a partner, are
     * listed 100 with `cycles_total` 101. A list cut only at its limit is a
     * finished search, so the section stays evaluated, as the change does.
     */
    #[Group('query')]
    public function testTheCycleSectionCountsTheCyclesPastItsList(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $class = static fn(string $name): string => StableId::symbol($ids['project'], 'php', 'class', $name);
        $call = static function (string $from, string $to) use ($repository, $ids): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, "{$from}>{$to}"), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], 'php:file:src/Loops.php', $ids['scan']);
        };
        for ($i = 0; $i < 101; $i++) {
            [$caller, $partner] = [$class("App\\Caller{$i}"), $class("App\\Partner{$i}")];
            foreach ([$caller => "App\\Caller{$i}", $partner => "App\\Partner{$i}"] as $id => $name) {
                $repository->saveNode($id, $ids['project'], 'php', 'class', $name, $name, null, null, null, null, 'ast', 'certain', [], 'php:file:src/Loops.php', $ids['scan']);
            }
            $call($caller, $ids['checkout']);
            $call($caller, $partner);
            $call($partner, $caller);
        }
        $repository->completeScan($ids['project'], $ids['scan']);

        $review = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], budgets: []);
        $section = $review->data['cycles_touching_change'];
        self::assertSame(['found' => 101, 'shown' => 100, 'more' => true], $review->presentation['cycles_touching_change.cycles']);
        self::assertSame(['found' => 2, 'shown' => 2, 'more' => false], $review->presentation['cycles_touching_change.cycles.0.members'] ?? null);

        assertSame(['evaluated', 100, 101, []], [$section['status'], count($section['cycles']), $section['cycles_total'], $section['truncation_reasons']]);

        // Missing partner rows leave the cycles visible but their details incomplete.
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec("DELETE FROM nodes WHERE canonical_name LIKE 'App\Partner%'");
        $pdo->exec('PRAGMA foreign_keys = ON');
        $partial = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], budgets: []);
        self::assertArrayNotHasKey('cycles_total', $partial->data['cycles_touching_change']);
        self::assertSame(['found' => 101, 'shown' => 100, 'more' => true], $partial->presentation['cycles_touching_change.cycles']);
        self::assertSame(['found' => 2, 'shown' => 1, 'more' => true], $partial->presentation['cycles_touching_change.cycles.0.members']);
    }

    /**
     * The listed impacted components come nearest first, then by name, then
     * by id: two classes both named App\\Twin (one PHP, one TypeScript),
     * saved b before a and each calling Checkout, are listed a before b,
     * between CallerB and ZCaller.
     */
    #[Group('query')]
    public function testTheListIsNearestFirstThenByNameThenById(): void
    {
        [$pdo, $ids, $policies] = $this->pastTheList(complete: false);
        $repository = new \Knossos\Store\SqliteGraphRepository($pdo);
        foreach (['twin:b' => 'php', 'twin:a' => 'typescript'] as $twin => $language) {
            $repository->saveNode($twin, $ids['project'], $language, 'class', 'App\\Twin', 'Twin', null, null, null, null, 'ast', 'certain', [], 'php:file:src/Twins.php', $ids['scan']);
            // b's edge is the surer, so the walk meets b first: only the id puts a ahead.
            $repository->saveEdge('edge:' . $twin, $ids['project'], 'calls', $twin, $ids['checkout'], null, 1, 1, 'ast', $twin === 'twin:b' ? 'certain' : 'probable', [], 'php:file:src/Twins.php', $ids['scan']);
        }
        $repository->completeScan($ids['project'], $ids['scan']);
        $reviews = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries;

        $listed = static fn(array $change): array => array_map(static fn(array $record): array => [$record['distance'], $record['node']['canonical_name'], $record['node']['id']], $change['impacted_components']);
        $whole = $listed($reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: [])->data['change']);

        $name = static fn(string $class): string => StableId::symbol($ids['project'], 'php', 'class', $class);
        assertSame([
            [1, 'App\\CallerA', $name('App\\CallerA')],
            [1, 'App\\CallerB', $name('App\\CallerB')],
            [1, 'App\\Twin', 'twin:a'],
            [1, 'App\\Twin', 'twin:b'],
            [1, 'App\\ZCaller', $name('App\\ZCaller')],
            [2, 'App\\ZLoop', $name('App\\ZLoop')],
        ], $whole);
        // Cut at 3, the list is the first three of that order.
        $cut = $listed($reviews->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: [], limit: 3)->data['change']);
        assertSame(array_slice($whole, 0, 3), $cut);
    }

    /**
     * Stopped by the clock after each of its reads in turn, with its list cut
     * at 1: the change is truncated exactly when its analysis was (naming
     * `time_limit`), never for the list, and evaluated only when whole.
     */
    #[Group('query')]
    public function testAChangeCutByTimeIsTruncatedAndItsListNeverIs(): void
    {
        [$pdo, $ids, $policies] = $this->pastTheList();
        $seen = [];
        for ($k = 0; $k <= 40; ++$k) {
            $reads = 0;
            $clock = static function () use (&$reads, $k): int {
                return $reads++ < $k ? 0 : 1_000_000_000_000;
            };
            $change = ArchitectureQueryService::forDatabase($pdo, clock: $clock)->services()->reviewQueries
                ->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: $policies, budgets: [], limit: 1, timeoutMs: 1000)->data['change'];

            assertSame(false, in_array('result_limit', $change['truncation_reasons'], true), "k=$k");
            assertSame($change['truncation_reasons'] === [] ? 'evaluated' : 'truncated', $change['status'], "k=$k");
            assertSame(min(1, $change['impacted_total']), count($change['impacted_components']), "k=$k");
            $seen[$change['status']] = true;
            if ($change['status'] === 'truncated') {
                assertSame(['time_limit'], $change['truncation_reasons'], "k=$k");
            }
        }
        // Both outcomes occur across the loop.
        assertSame(['evaluated' => true, 'truncated' => true], array_intersect_key($seen, ['evaluated' => true, 'truncated' => true]));
    }

    /**
     * A change whose impacted set is wider than the policy check's narrowed
     * read takes (8,220 components: 20 hubs calling Checkout, each called by
     * 410 leaves) is still checked, by reading every edge and keeping those
     * touching it, and the one violation it touches is found past its list.
     */
    #[Group('query')]
    public function testAChangeWiderThanTheNarrowedReadIsCheckedWhole(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $bind = ['project' => $ids['project'], 'scan' => $ids['scan']];
        // Hub h is wide:h, leaf l of hub h is wide:h:l; every one calls the next ring in.
        $pdo->prepare(
            'INSERT INTO nodes (id, project_id, language, kind, canonical_name, display_name, parent_id, file_id, start_line, end_line, origin, confidence, attributes_json, owner_key, last_scan_id) ' .
            'WITH RECURSIVE h(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM h WHERE i < 19), l(j) AS (SELECT -1 UNION ALL SELECT j + 1 FROM l WHERE j < 409) ' .
            "SELECT CASE WHEN j < 0 THEN 'wide:' || i ELSE 'wide:' || i || ':' || j END, :project, 'php', 'class', 'App\\Wide' || i || 'x' || j, 'Wide' || i || 'x' || j, " .
            "NULL, NULL, NULL, NULL, 'ast', 'certain', '{}', 'php:file:src/Wide.php', :scan FROM h, l",
        )->execute($bind);
        $pdo->prepare(
            'INSERT INTO edges (id, project_id, kind, source_id, target_id, file_id, start_line, end_line, origin, confidence, attributes_json, owner_key, last_scan_id) ' .
            "SELECT 'edge:' || id, :project, 'calls', id, CASE WHEN instr(substr(id, 6), ':') = 0 THEN :checkout ELSE substr(id, 1, 5 + instr(substr(id, 6), ':') - 1) END, " .
            "NULL, 1, 1, 'ast', 'certain', '{}', 'php:file:src/Wide.php', :scan FROM nodes WHERE id LIKE 'wide:%'",
        )->execute($bind + ['checkout' => $ids['checkout']]);
        $pdo->prepare(
            "INSERT INTO edges (id, project_id, kind, source_id, target_id, file_id, start_line, end_line, origin, confidence, attributes_json, owner_key, last_scan_id) VALUES ('edge:leaf-invoice', :project, 'calls', 'wide:19:409', :invoice, NULL, 1, 1, 'ast', 'certain', '{}', 'php:file:src/Wide.php', :scan)",
        )->execute($bind + ['invoice' => $ids['invoice']]);
        $wide = StableId::boundary($ids['project'], 'Wide', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($wide, $ids['project'], 'Wide', ['path_prefix' => 'src/Wide'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($wide, $ids['project'], 'wide:19:409', $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);
        $still = static fn(): int => 0;

        $review = ArchitectureQueryService::forDatabase($pdo, clock: $still)->services()->reviewQueries
            ->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: [['id' => 'wide-not-billing', 'from_boundary' => $wide, 'deny_targets' => [$billing]]], budgets: []);

        assertSame(true, $review->data['change']['impacted_total'] > ArchitecturePolicyQueryService::MAX_TOUCHING_IDS);
        assertSame(['evaluated', []], [$review->data['change']['status'], $review->data['change']['truncation_reasons']]);
        assertSame(['evaluated', 1, 1], [$review->data['policy_check']['status'], $review->data['policy_check']['total_violations'], $review->data['policy_check']['touching_violation_count']]);
        assertSame('edge:leaf-invoice', $review->data['policy_check']['violations_touching_change'][0]['relationship']['id'] ?? null);
    }

    /**
     * The store fixture with CallerA, CallerB and ZCaller calling Checkout,
     * ZCaller in a Callers boundary that may not call Billing (it does), and
     * ZCaller and ZLoop calling each other; its scan completed unless
     * `$complete` is false, for a caller that adds to it first.
     *
     * @return array{0: \PDO, 1: array<string, string>, 2: list<array<string, mixed>>}
     */
    private function pastTheList(bool $complete = true): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $class = static fn(string $name): string => StableId::symbol($ids['project'], 'php', 'class', $name);
        $call = static function (string $from, string $to, string $key) use ($repository, $ids): void {
            $repository->saveEdge(StableId::edge($ids['project'], 'calls', $from, $to, $key), $ids['project'], 'calls', $from, $to, null, 1, 1, 'ast', 'certain', [], 'php:file:src/Callers.php', $ids['scan']);
        };
        foreach (['App\\CallerA', 'App\\CallerB', 'App\\ZCaller', 'App\\ZLoop'] as $name) {
            $repository->saveNode($class($name), $ids['project'], 'php', 'class', $name, $name, null, null, null, null, 'ast', 'certain', [], 'php:file:src/Callers.php', $ids['scan']);
        }
        foreach (['App\\CallerA', 'App\\CallerB', 'App\\ZCaller'] as $name) {
            $call($class($name), $ids['checkout'], $name);
        }
        $call($class('App\\ZCaller'), $ids['invoice'], 'zcaller-invoice');
        $call($class('App\\ZCaller'), $class('App\\ZLoop'), 'zcaller-zloop');
        $call($class('App\\ZLoop'), $class('App\\ZCaller'), 'zloop-zcaller');
        $callers = StableId::boundary($ids['project'], 'Callers', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($callers, $ids['project'], 'Callers', ['path_prefix' => 'src/Callers'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($callers, $ids['project'], $class('App\\ZCaller'), $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        if ($complete) {
            $repository->completeScan($ids['project'], $ids['scan']);
        }

        return [$pdo, $ids + ['zcaller' => $class('App\\ZCaller'), 'zloop' => $class('App\\ZLoop')], [['id' => 'callers-not-billing', 'from_boundary' => $callers, 'deny_targets' => [$billing]]]];
    }

    #[Group('query')]
    public function testFilesWithBaseRefIsRejected(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        assertThrows(
            fn() => ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff($ids['project'], baseRef: 'main', files: ['src/Checkout.php']),
            InvalidArgumentException::class,
        );
    }

    #[Group('query')]
    public function testQualityGateIsEvaluatedAgainstARetainedSnapshot(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        // Archive scan-1's snapshot before it's superseded, so it becomes the
        // latest non-active snapshot once scan-2 takes over as active.
        $repository->archiveActiveSnapshot($ids['project'], hash('sha256', '{}'), 5);

        $scan2 = StableId::scan($ids['project'], 'scan-2');
        $repository->createScan($scan2, $ids['project'], 'full', hash('sha256', 'scanner-set'));
        $repository->completeScan($ids['project'], $scan2);

        $result = ArchitectureQueryService::forDatabase($pdo)->services()->reviewQueries->reviewDiff(
            $ids['project'],
            files: ['src/Checkout.php'],
            budgets: ['new_cycles' => 0],
        );
        assertSame('evaluated', $result->data['quality_gate']['status']);
        assertSame(true, is_bool($result->data['quality_gate']['passed']));
    }

    /**
     * The gate compares against the scan before the active one unless told
     * otherwise, so its verdict means "no regression since that scan". The
     * result names that baseline, and says when base_ref was asked for but
     * is not what the gate compared against.
     */
    #[Group('query')]
    public function testTheGateNamesItsBaselineAndWhenItIsNotTheBaseRef(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $repository->archiveActiveSnapshot($ids['project'], hash('sha256', '{}'), 5);
        $scan2 = StableId::scan($ids['project'], 'scan-2');
        $repository->createScan($scan2, $ids['project'], 'full', hash('sha256', 'scanner-set'));
        $repository->completeScan($ids['project'], $scan2);
        $queries = ArchitectureQueryService::forDatabase($pdo);

        $previous = $queries->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], budgets: ['new_cycles' => 0])->data['quality_gate']['baseline'];
        assertSame($ids['scan'], $previous['snapshot']);
        assertSame('previous_scan', $previous['source']);
        assertSame(true, is_int($previous['age_seconds']) && $previous['age_seconds'] >= 0);

        $given = $queries->services()->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], budgets: ['new_cycles' => 0], baselineSnapshot: $ids['scan'])->data['quality_gate']['baseline'];
        assertSame('argument', $given['source']);

        $tree = new class implements \Knossos\Git\GitWorkingTreeProvider {
            public function changes(string $projectRoot, ?string $baseRef, int $maxFiles, int $timeoutMs): array
            {
                return ['paths' => ['src/Checkout.php'], 'renames' => [], 'truncated' => false];
            }
        };
        $fromGit = ArchitectureQueryService::forDatabase($pdo, gitWorkingTree: $tree);
        $warnings = $fromGit->services()->reviewQueries->reviewDiff($ids['project'], baseRef: 'main', budgets: ['new_cycles' => 0])->warnings;
        assertSame(1, count(array_filter($warnings, static fn(string $w): bool => str_contains($w, 'not the graph of base_ref main'))));
        $named = $fromGit->services()->reviewQueries->reviewDiff($ids['project'], baseRef: 'main', budgets: ['new_cycles' => 0], baselineSnapshot: $ids['scan'])->warnings;
        assertSame(0, count(array_filter($named, static fn(string $w): bool => str_contains($w, 'not the graph of base_ref'))));
    }

    #[Group('query')]
    public function testDispatchThroughToolService(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $tools = new \Knossos\Mcp\ToolService(
            new \Knossos\Scan\ProjectScanService($pdo, self::repositoryRoot(), [self::repositoryRoot() . '/tests/Fixtures/mixed']),
            ArchitectureQueryService::forDatabase($pdo),
            new \Knossos\Maintenance\DatabaseMaintenanceService($pdo, ':memory:'),
            new \Knossos\Mcp\ResultEnricher(new \Knossos\Query\StalenessProbe($pdo), new \Knossos\Mcp\NextStepPlanner()),
        );
        $result = $tools->call('review_diff', ['project_id' => $ids['project'], 'files' => ['src/Checkout.php']]);
        assertSame(true, array_key_exists('change', $result->data));
        assertSame(true, array_key_exists('policy_check', $result->data));
        assertSame(true, array_key_exists('quality_gate', $result->data));
        assertSame(true, array_key_exists('cycles_touching_change', $result->data));
    }
}
