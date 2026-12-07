<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\DashboardService;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertGreaterThanOrEqual;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The dashboard's dead-code marks: what an `intentional` or
 * `false_positive` annotation took out of the dead-code total, and the
 * marks themselves, so the pane can show marked code instead of losing it.
 */
final class DashboardMarkedDeadCodeTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    /**
     * Candidates a person or the model marked intentional or a false positive
     * leave the total but stay in view: counted by kind, listed with their
     * note, and a mark whose component is gone is said to be lost.
     */
    #[Group('query')]
    public function testMarkedDeadCodeIsCountedAndListedApartFromTheTotal(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $before = (new DashboardService($pdo))->dashboard($root);
            assertGreaterThan(0, $before['dead_code_candidates']);
            $candidate = $before['dead_code'][0];
            $annotations = ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries;
            $annotations->upsertAnnotation($projectId, $candidate['canonical_name'], 'intentional', 'kept for the plugin API', execute: true, author: 'user');
            $annotations->upsertAnnotation($projectId, 'App\\Gone', 'false_positive', 'called by reflection', execute: true);
            $annotations->upsertAnnotation($projectId, 'App\\Elsewhere', 'note', 'not a dead-code mark', execute: true);

            $d = (new DashboardService($pdo))->dashboard($root);

            $marked = $d['dead_code_marked'];
            // The counts are of the candidates a mark hid: a mark on a type hides its members too.
            assertGreaterThanOrEqual(1, $marked['intentional']);
            assertSame($before['dead_code_candidates'], $d['dead_code_candidates'] + $marked['intentional']);
            assertSame(0, $marked['false_positive']);
            assertSame(1, $marked['lost']);
            assertSame(false, $marked['truncated']);
            // Every mark, listed or not, so a cut list can say how many it left out.
            assertSame(2, $marked['total']);
            // The lost one first, so it is seen; a plain note is no mark.
            assertSame(['App\\Gone', $candidate['canonical_name']], array_column($marked['items'], 'canonical_name'));
            [$lost, $kept] = $marked['items'];
            assertSame(['name' => 'Gone', 'canonical_name' => 'App\\Gone', 'kind' => 'false_positive', 'value' => 'called by reflection', 'author' => 'model', 'lost' => true, 'component_kind' => null, 'path' => null, 'line' => null], $lost);
            assertSame('intentional', $kept['kind']);
            assertSame('kept for the plugin API', $kept['value']);
            assertSame('user', $kept['author']);
            assertSame(false, $kept['lost']);
            assertSame($candidate['name'], $kept['name']);
            // The node's kind, so the pane names a member with its owner as it does a candidate.
            assertSame($candidate['kind'], $kept['component_kind']);
            assertSame($candidate['path'], $kept['path']);
            assertSame($candidate['line'], $kept['line']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Each name shows the mark dead-code analysis applies: a person's
     * `confirmed_dead` wins over the model's `intentional`, so the component
     * counts as dead and is listed as no mark.
     */
    #[Group('query')]
    public function testAPersonsConfirmedDeadOutranksTheModelsIntentional(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $before = (new DashboardService($pdo))->dashboard($root);
            $candidate = $before['dead_code'][0]['canonical_name'];
            $annotations = ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries;
            $annotations->upsertAnnotation($projectId, $candidate, 'intentional', 'the model thinks it is kept', execute: true);
            $annotations->upsertAnnotation($projectId, $candidate, 'confirmed_dead', 'it is dead', execute: true, author: 'user');

            $d = (new DashboardService($pdo))->dashboard($root);

            assertSame($before['dead_code_candidates'], $d['dead_code_candidates']);
            assertSame(0, $d['dead_code_marked']['intentional']);
            assertSame([], $d['dead_code_marked']['items']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testAnUnscannedPathHasNoMarks(): void
    {
        $pdo = $this->freshTestDatabase();
        $empty = self::scratchPath('knossos-stale');
        mkdir($empty);
        try {
            $d = (new DashboardService($pdo))->dashboard($empty);
            assertSame('unscanned', $d['status']);
            assertSame(['intentional' => 0, 'false_positive' => 0, 'lost' => 0, 'total' => 0, 'items' => [], 'truncated' => false], $d['dead_code_marked']);
        } finally {
            $this->removeTempTree($empty);
        }
    }
}
