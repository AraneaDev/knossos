<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;

use PHPUnit\Framework\Attributes\Group;

/**
 * A stored diagnostic names its path through the file it is anchored to. A
 * skipped symlink is no discovered file, so DISCOVERY_SYMLINK_SKIPPED reached
 * the graph with no path at all, and nobody could tell which link it meant.
 */
final class DiscoveryDiagnosticPathTest extends KnossosTestCase
{
    #[Group('scan')]
    public function testASkippedSymlinkIsNamedInItsDiagnostic(): void
    {
        $root = self::scratchPath('knossos-stale-symlink-path');
        mkdir($root . '/src', 0o700, true);
        file_put_contents($root . '/src/real.ts', "export const real = 1;\n");
        file_put_contents($root . '/package.json', "{\"name\": \"app\", \"private\": true}\n");
        mkdir($root . '/dist', 0o700, true);
        file_put_contents($root . '/dist/real.js', "export const real = 1;\n");
        symlink($root . '/src/real.ts', $root . '/src/linked.ts');
        $pdo = $this->freshTestDatabase();
        try {
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

            $rows = $pdo->query("SELECT message, file_id FROM diagnostics WHERE code = 'DISCOVERY_SYMLINK_SKIPPED'")
                ->fetchAll(PDO::FETCH_ASSOC);
            assertCount(1, $rows);
            assertStringContainsString('src/linked.ts', (string) $rows[0]['message']);

            // A message that already names its path is not given it twice.
            $skipped = $pdo->query("SELECT message FROM diagnostics WHERE code = 'DISCOVERY_BUILD_OUTPUT_SKIPPED'")
                ->fetchAll(PDO::FETCH_COLUMN);
            assertSame(['Skipped build output directory dist/; add "!/dist" to ignores to scan it.'], $skipped);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }
}
