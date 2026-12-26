<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\QueryBounds;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * review_diff reads what depends on a change by one walk from all its
 * components ({@see \Knossos\Query\ChangeImpactQueryService::changeReach()}),
 * where it used to merge one walk per component. What its policy and cycle
 * sections consume is the touched set: the direct components and every
 * dependant within max_depth. Where neither reading is cut, the one walk's
 * touched set is the per-component walks' union, and the sections the review
 * builds from it are the ones that union gives. Which hop `via` names on a
 * tie, and a direct component no longer listed as another's dependant, may
 * differ, and are not compared.
 */
#[Group('query')]
final class ReviewReachEquivalenceTest extends KnossosTestCase
{
    /**
     * The fixture shop: Checkout calls InvoiceService, which calls back,
     * against a Backend → Billing policy, and a Caller outside the change
     * calls Checkout.
     */
    public function testTheShopsTouchedSetAndSectionsAreTheUnions(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->saveEdge(StableId::edge($ids['project'], 'calls', $ids['invoice'], $ids['checkout'], 'back'), $ids['project'], 'calls', $ids['invoice'], $ids['checkout'], null, 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $caller = StableId::symbol($ids['project'], 'php', 'class', 'App\\Caller');
        $repository->saveNode($caller, $ids['project'], 'php', 'class', 'App\\Caller', 'Caller', null, null, null, null, 'ast', 'certain', [], 'php:file:src/Caller.php', $ids['scan']);
        $repository->saveEdge(StableId::edge($ids['project'], 'calls', $caller, $ids['checkout'], 'caller'), $ids['project'], 'calls', $caller, $ids['checkout'], null, 1, 1, 'ast', 'certain', [], 'php:file:src/Caller.php', $ids['scan']);
        $policies = $this->billingPolicy($repository, $ids, [$ids['checkout']]);
        $repository->completeScan($ids['project'], $ids['scan']);

        $this->assertEquivalent($pdo, $ids['project'], ['src/Checkout.php'], $policies);
    }

    /**
     * Scanned fixtures, several files of each changed at once: Laravel's
     * controller, event, contract and model, and the Svelte, Vue and
     * TypeScript components of the frontend fixture.
     */
    public function testScannedFixturesTouchedSetsAreTheUnions(): void
    {
        foreach ([
            'laravel' => ['app/Contracts/PaymentGateway.php', 'app/Events/CheckoutCompleted.php', 'app/Http/Controllers/CheckoutController.php', 'app/Models/Order.php'],
            'components' => ['svelte/src/components/Button.svelte', 'svelte/src/lib/format.ts', 'svelte/stubs/svelte.d.ts', 'vue/src/components/Card.vue', 'vue/src/components/UserCard.vue', 'vue/src/util.ts'],
        ] as $fixture => $files) {
            [$pdo, $project] = $this->scanTempFixture($fixture);
            $this->assertEquivalent($pdo, $project, $files, []);
        }
    }

    /**
     * A change of three files over a graph of 300 synthetic classes, ten
     * edges out of each, with a back edge closing loops and a policy the
     * low-numbered classes break.
     */
    public function testAMultiFileChangesTouchedSetAndSectionsAreTheUnions(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        SyntheticGraph::seed($pdo, $ids, 300, 10);
        SyntheticGraph::edge($pdo, $ids, 'edge:back', 'calls', 299, 150);
        // Ids a changed file's components resolve by, as a scan's do: one walk per component finds its component by id.
        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec("UPDATE nodes SET id = 'symbol_' || substr(id, -24) WHERE id LIKE 'node:%'");
        $pdo->exec("UPDATE edges SET source_id = 'symbol_' || substr(source_id, -24), target_id = 'symbol_' || substr(target_id, -24) WHERE source_id LIKE 'node:%'");
        $pdo->exec('PRAGMA foreign_keys = ON');
        $node = static fn(int $i): string => 'symbol_' . substr(SyntheticGraph::node($i), -24);
        $billing = StableId::file($ids['project'], 'src/Billing.php');
        $repository->saveFile($billing, $ids['project'], 'src/Billing.php', hash('sha256', 'billing'), 40, 1, 'php', '0.1.0', $ids['scan']);
        $pdo->prepare("UPDATE nodes SET file_id = ? WHERE canonical_name = 'App\\InvoiceService' OR (canonical_name LIKE 'App\\Synthetic%' AND CAST(substr(canonical_name, -5) AS INTEGER) % 3 = 0)")->execute([$billing]);
        // Only the last ninety synthetic classes are declared by a changed file: the rest are dependants.
        $other = StableId::file($ids['project'], 'src/Other.php');
        $repository->saveFile($other, $ids['project'], 'src/Other.php', hash('sha256', 'other'), 40, 1, 'php', '0.1.0', $ids['scan']);
        $pdo->prepare("UPDATE nodes SET file_id = ? WHERE canonical_name LIKE 'App\\Synthetic%' AND CAST(substr(canonical_name, -5) AS INTEGER) < 210")->execute([$other]);
        // Synthetic5 reaches the change in four hops (5, 69, 133, 197, 261) and calls into Billing.
        $repository->saveEdge('edge:into-billing', $ids['project'], 'calls', $node(5), $ids['invoice'], null, 1, 1, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $policies = $this->billingPolicy($repository, $ids, array_map($node, range(0, 199)));
        $repository->completeScan($ids['project'], $ids['scan']);

        $this->assertEquivalent($pdo, $ids['project'], ['src/Checkout.php', 'src/Billing.php', 'src/Gone.php'], $policies);
    }

    /**
     * The one walk's touched set is the per-component walks' union, neither
     * cut, and the review's policy and cycle sections are what that union
     * gives, under a clock that never moves.
     *
     * @param list<string> $files
     * @param list<array<string, mixed>> $policies
     */
    private function assertEquivalent(PDO $pdo, string $project, array $files, array $policies): void
    {
        $services = ArchitectureQueryService::forDatabase($pdo, static fn(): int => 0)->services();
        $perComponent = $services->changeQueries->changedFilesImpact($project, $files, limit: 1500, timeoutMs: 5000);
        [$change, $reached] = $services->changeQueries->changeReach($project, $files, false, null, 4, 100, 'possible', 5000);
        self::assertSame([], $perComponent->data['bounds']['truncation_reasons']);
        self::assertSame([], $change->data['bounds']['truncation_reasons']);
        $direct = array_column($perComponent->data['direct_components'], 'id');
        self::assertSame($direct, array_column($change->data['direct_components'], 'id'));
        self::assertNotSame([], $reached, 'Nothing depends on the change, so this compares nothing.');

        $union = array_values(array_unique([...$direct, ...array_map(static fn(array $record): string => (string) $record['node']['id'], $perComponent->data['impacted_components'])]));
        $touched = array_values(array_unique([...$direct, ...$reached]));
        sort($union);
        sort($touched);
        self::assertSame($union, $touched);

        $review = $services->reviewQueries->reviewDiff($project, files: $files, policies: $policies, budgets: [], timeoutMs: 30_000);
        self::assertSame('evaluated', $review->data['change']['status']);
        self::assertSame(count($reached), $review->data['change']['impacted_total']);
        $cycles = $services->cycleQueries->dependencyCycles($project, [], 'possible', 100, QueryBounds::MAX_NODES, QueryBounds::MAX_EDGES, 5000, touchingIds: $union);
        self::assertSame($cycles->data['cycles'], $review->data['cycles_touching_change']['cycles']);
        if ($policies === []) {
            return;
        }
        $check = $services->policyQueries->checkArchitecture($project, $policies, 'possible', 100, timeoutMs: 5000, touchingIds: $union);
        self::assertNotSame(0, $check->data['bounds']['violation_count'], 'No violation touches the change, so this compares nothing.');
        self::assertSame(
            [$check->data['bounds']['violation_count'], $check->data['violations']],
            [$review->data['policy_check']['touching_violation_count'], $review->data['policy_check']['violations_touching_change']],
        );
    }

    /**
     * A Backend boundary holding `$members` that may not depend on a Billing
     * boundary holding InvoiceService.
     *
     * @param array<string, string> $ids
     * @param list<string> $members
     * @return list<array<string, mixed>>
     */
    private function billingPolicy(SqliteGraphRepository $repository, array $ids, array $members): array
    {
        $backend = StableId::boundary($ids['project'], 'Backend', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($backend, $ids['project'], 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        foreach ($members as $member) {
            $repository->saveBoundaryMembership($backend, $ids['project'], $member, $ids['scan']);
        }
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);

        return [['id' => 'no-billing', 'from_boundary' => $backend, 'deny_targets' => [$billing]]];
    }
}
