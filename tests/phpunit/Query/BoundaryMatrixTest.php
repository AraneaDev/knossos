<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\BoundaryLabels;
use Knossos\Query\BoundaryMatrix;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/** What the boundary matrix counts as a component of a boundary. */
final class BoundaryMatrixTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    /** A test case sits in a boundary too, and is no component of it, as everywhere else. */
    #[Group('query')]
    public function testTheBoundaryMatrixCountsNoTestCaseAsAComponent(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $matrix = static fn(): array => (new BoundaryMatrix($pdo))->build($projectId, BoundaryLabels::load($pdo, $projectId), []);
            $before = $matrix();
            $one = $pdo->query("SELECT n.id FROM nodes n JOIN boundary_memberships m ON m.node_id = n.id JOIN boundaries b ON b.id = m.boundary_id WHERE b.name = 'Core' AND n.kind = 'class' LIMIT 1")->fetchColumn();
            $pdo->prepare("UPDATE nodes SET kind = 'test_case' WHERE id = ? AND project_id = ?")->execute([$one, $projectId]);
            $after = $matrix();
            $core = static fn(array $read): int => array_combine($read['boundaries'], $read['members'])['Core'];
            assertSame($core($before) - 1, $core($after));
            assertSame($before['labelled'] - 1, $after['labelled']);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
