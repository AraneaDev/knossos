<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\DashboardService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The dashboard's over-budget card: the files holding a PHP function longer
 * than the project's `max_php_function_lines`, test code left out as the
 * maintainability gate leaves it out.
 */
final class DashboardOverBudgetTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    /**
     * The files holding a PHP function longer than the project's line
     * budget, the longest first, counted in full. A long test method is never
     * over; a long function that is not classified as test code is, under a
     * test-looking path or with no classification at all.
     */
    #[Group('query')]
    public function testFilesOverTheMaintainabilityBudgetAreListed(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            // Without a budgets file there is no budget to be over.
            assertSame(null, (new DashboardService($pdo))->dashboard($root)['over_budget']);
            file_put_contents($root . '/maintainability-budgets.json', json_encode(['max_php_function_lines' => 6]));
            $body = static fn(int $lines): string => str_repeat("        \$x = 1;\n", $lines);
            file_put_contents($root . '/src/Edge/Long.php', "<?php\nnamespace App;\nfinal class Long\n{\n    public function short(): void\n    {\n    }\n\n    public function long(): void\n    {\n" . $body(20) . "    }\n\n    public function longer(): void\n    {\n" . $body(9) . "    }\n}\n");
            file_put_contents($root . '/src/Edge/Mid.php', "<?php\nnamespace App;\nfunction mid(): void\n{\n" . $body(8) . "}\n");
            file_put_contents($root . '/tests/LongTest.php', "<?php\nnamespace App\\Tests;\nfinal class LongTest\n{\n    public function testLong(): void\n    {\n" . $body(30) . "    }\n}\n");
            // Production code under a path that reads like tests: only the test role leaves a function out.
            mkdir($root . '/src/Testing');
            file_put_contents($root . '/src/Testing/Long.php', "<?php\nnamespace App\\Testing;\nfunction fixtureLong(): void\n{\n" . $body(12) . "}\n");
            $this->rescan($pdo, $root);
            // A role other than test leaves it counted too.
            $pdo->exec("INSERT INTO classifications (id, project_id, node_id, role, origin, confidence, rule_id, last_scan_id) SELECT 'classification:service', n.project_id, n.id, 'service', 'test', 'certain', 'test', n.last_scan_id FROM nodes n JOIN files f ON f.id = n.file_id WHERE f.relative_path = 'src/Testing/Long.php' AND n.kind = 'function'");
            $over = (new DashboardService($pdo))->dashboard($root)['over_budget'];
            assertSame('maintainability-budgets.json', $over['source']);
            assertSame(6, $over['max_function_lines']);
            assertSame(3, $over['total']);
            assertSame(['src/Edge/Long.php', 'src/Testing/Long.php', 'src/Edge/Mid.php'], array_column($over['files'], 'path'));
            assertSame(['functions' => 2, 'longest' => 23, 'line' => 9], array_diff_key($over['files'][0], ['path' => true]));
            assertSame(1, $over['files'][2]['functions']);
            // Only a scan changes the graph; this test does it by hand, so it drops the kept read too.
            $pdo->exec('DELETE FROM stored_answers');
            // A function with no classification row is not test code: it still counts. The long
            // test method, its test role gone, counts too, so the role is what left it out.
            $pdo->exec("DELETE FROM classifications WHERE node_id IN (SELECT n.id FROM nodes n JOIN files f ON f.id = n.file_id WHERE f.relative_path IN ('src/Edge/Mid.php', 'tests/LongTest.php'))");
            $over = (new DashboardService($pdo))->dashboard($root)['over_budget'];
            assertSame(['tests/LongTest.php', 'src/Edge/Long.php', 'src/Testing/Long.php', 'src/Edge/Mid.php'], array_column($over['files'], 'path'));
            // A budget the file does not declare is no budget: nothing is said to be over it.
            file_put_contents($root . '/maintainability-budgets.json', json_encode(['max_dependency_fanout' => 10]));
            assertSame(null, (new DashboardService($pdo))->dashboard($root)['over_budget']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    private function rescan(PDO $pdo, string $root): void
    {
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(snapshotRetention: 20));
    }
}
