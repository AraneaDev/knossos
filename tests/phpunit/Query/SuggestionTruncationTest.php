<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `suggest_location` reports truncation at exactly its member and edge limits.
 *
 * A ranking computed over a truncated slice of the graph is weaker evidence,
 * and the envelope's `truncated` flag with its reasons is how a caller learns
 * that. The limit comparisons were never exercised at the boundary, so either
 * could become `>=` and report a complete scan as truncated (or the reverse)
 * with the suite green.
 *
 * The fixture holds exactly two boundary memberships and two edges, so a limit
 * of 2 sits on each boundary and a limit of 1 falls just inside it.
 */
final class SuggestionTruncationTest extends KnossosTestCase
{
    #[Group('query')]
    public function testTheMemberLimitTruncatesOnlyWhenMembersExceedIt(): void
    {
        [$queries, $project] = $this->queries();

        $atLimit = $queries->services()->locationQueries->suggestLocation($project, 'checkout refunds', 5, 2)->data['bounds'];
        assertSame(false, in_array('member_limit', $atLimit['truncation_reasons'], true), 'Two members fit a limit of two.');
        assertSame(2, $atLimit['members_examined']);

        $over = $queries->services()->locationQueries->suggestLocation($project, 'checkout refunds', 5, 1);
        assertSame(true, in_array('member_limit', $over->data['bounds']['truncation_reasons'], true));
        assertSame(true, $over->truncated);
        assertSame(1, $over->data['bounds']['members_examined'], 'Only the members within the limit are examined.');
    }

    /**
     * A member cap is shared across the boundaries: it used to take the first
     * memberships by boundary id, so the first boundaries were scored on all
     * their members and the last on none. Ten, three and ten members under a
     * cap of twelve: four each, the small boundary passing on what it cannot
     * use, and the one left over to the first boundary by id.
     */
    #[Group('query')]
    public function testTheMemberLimitIsSharedFairlyAcrossBoundaries(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $sizes = ['Alpha' => 10, 'Beta' => 3, 'Gamma' => 10];
        foreach ($sizes as $name => $size) {
            $boundary = StableId::boundary($project, $name, 'explicit');
            $repository->saveBoundary($boundary, $project, $name, ['path_prefix' => 'src/' . $name], 'explicit', $ids['scan']);
            for ($index = 0; $index < $size; ++$index) {
                $node = StableId::symbol($project, 'php', 'class', "App\\{$name}\\Part{$index}");
                $repository->saveNode($node, $project, 'php', 'class', "App\\{$name}\\Part{$index}", "Part{$index}", null, $ids['file'], 1, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
                $repository->saveBoundaryMembership($boundary, $project, $node, $ids['scan']);
            }
        }
        $repository->completeScan($project, $ids['scan']);
        $large = [StableId::boundary($project, 'Alpha', 'explicit'), StableId::boundary($project, 'Gamma', 'explicit')];
        sort($large, SORT_STRING);

        $result = ArchitectureQueryService::forDatabase($pdo)->services()->locationQueries->suggestLocation($project, 'part alpha', 5, 12);
        $scored = [];
        foreach ($result->data['candidates'] as $candidate) {
            $scored[$candidate['boundary']['id']] = $candidate['factors']['boundary_members'];
        }

        assertSame(12, $result->data['bounds']['members_examined']);
        assertSame(['member_limit'], $result->data['bounds']['truncation_reasons']);
        assertSame([5, 3, 4], [$scored[$large[0]], $scored[StableId::boundary($project, 'Beta', 'explicit')], $scored[$large[1]]]);
    }

    /**
     * Which members a capped boundary scores is a matter of the graph, not of
     * the order a scan wrote its memberships in: written first to last or last
     * to first, the same three are scored, the first by node id.
     */
    #[Group('query')]
    public function testACappedBoundaryScoresTheSameMembersWhateverOrderTheyWereWritten(): void
    {
        $scored = [];
        foreach (['forward' => false, 'reverse' => true] as $order => $reverse) {
            [$pdo, $repository, $ids] = $this->storeFixture();
            $project = $ids['project'];
            $boundary = StableId::boundary($project, 'Parts', 'explicit');
            $repository->saveBoundary($boundary, $project, 'Parts', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
            $nodes = [];
            for ($index = 0; $index < 10; ++$index) {
                $nodes[] = $node = StableId::symbol($project, 'php', 'class', "App\\Part{$index}");
                $repository->saveNode($node, $project, 'php', 'class', "App\\Part{$index}", "Part{$index}", null, $ids['file'], 1, 2, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            }
            foreach ($reverse ? array_reverse($nodes) : $nodes as $node) {
                $repository->saveBoundaryMembership($boundary, $project, $node, $ids['scan']);
            }
            $repository->completeScan($project, $ids['scan']);

            $candidate = ArchitectureQueryService::forDatabase($pdo)->services()->locationQueries->suggestLocation($project, 'part', 5, 3)->data['candidates'][0];
            $scored[$order] = array_column($candidate['related_members'], 'id');
            sort($scored[$order], SORT_STRING);
            sort($nodes, SORT_STRING);
            assertSame(array_slice($nodes, 0, 3), $scored[$order], $order);
        }

        assertSame($scored['forward'], $scored['reverse']);
    }

    #[Group('query')]
    public function testTheEdgeLimitTruncatesOnlyWhenEdgesExceedIt(): void
    {
        [$queries, $project] = $this->queries();

        $atLimit = $queries->services()->locationQueries->suggestLocation($project, 'checkout refunds', 5, 20_000, 2)->data['bounds'];
        assertSame(false, in_array('edge_limit', $atLimit['truncation_reasons'], true), 'Two edges fit a limit of two.');
        assertSame(2, $atLimit['edges_examined']);

        $over = $queries->services()->locationQueries->suggestLocation($project, 'checkout refunds', 5, 20_000, 1);
        assertSame(true, in_array('edge_limit', $over->data['bounds']['truncation_reasons'], true));
        assertSame(true, $over->truncated, 'An edge cut must set the envelope flag, not only record a reason.');
        assertSame(1, $over->data['bounds']['edges_examined'], 'Only the edges within the limit are examined.');
    }

    #[Group('query')]
    public function testNothingIsTruncatedWhenEveryLimitHolds(): void
    {
        [$queries, $project] = $this->queries();

        $result = $queries->services()->locationQueries->suggestLocation($project, 'checkout refunds', 5, 2, 2);

        assertSame([], $result->data['bounds']['truncation_reasons']);
        assertSame(false, $result->truncated);
    }

    /**
     * Two boundaries, one member each, and two edges between them.
     *
     * @return array{0: ArchitectureQueryService, 1: string}
     */
    private function queries(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $backend = StableId::boundary($ids['project'], 'Backend', 'explicit');
        $billing = StableId::boundary($ids['project'], 'Billing', 'explicit');
        $repository->saveBoundary($backend, $ids['project'], 'Backend', ['path_prefix' => 'src/Checkout'], 'explicit', $ids['scan']);
        $repository->saveBoundary($billing, $ids['project'], 'Billing', ['path_prefix' => 'src/Invoice'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $ids['project'], $ids['checkout'], $ids['scan']);
        $repository->saveBoundaryMembership($billing, $ids['project'], $ids['invoice'], $ids['scan']);
        $repository->saveEdge(
            StableId::edge($ids['project'], 'calls', $ids['invoice'], $ids['checkout'], 'truncation-reverse'),
            $ids['project'],
            'calls',
            $ids['invoice'],
            $ids['checkout'],
            $ids['file'],
            30,
            30,
            'ast',
            'certain',
            [],
            'truncation:file:src/Invoice.php',
            $ids['scan'],
        );
        $repository->completeScan($ids['project'], $ids['scan']);

        return [ArchitectureQueryService::forDatabase($pdo), $ids['project']];
    }
}
