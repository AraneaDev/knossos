<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Python project in a subdirectory imports its packages from there.
 *
 * `backend/pyproject.toml` puts `backend/` on pytest's path, and the code
 * imports `from core.x import Y`. Named from the repository root, every such
 * import resolved nowhere and everything it used read as dead code.
 */
#[Group('query')]
final class PythonNestedSourceRootTest extends KnossosTestCase
{
    public function testAnImportFromANestedProjectsRootIsAUse(): void
    {
        $root = self::scratchPath('knossos-stale-python-nested-root');
        $files = [
            'backend/pyproject.toml' => "[project]\nname = \"app\"\n\n[tool.pytest.ini_options]\npythonpath = [\".\"]\n",
            'backend/core/__init__.py' => '',
            'backend/core/x.py' => "class Y:\n    pass\n\n\ndef unused_helper():\n    return 1\n",
            'backend/services/__init__.py' => '',
            'backend/services/z.py' => "from core.x import Y\n\n\ndef make():\n    return Y()\n",
            'backend/main.py' => "from services.z import make\n\nif __name__ == \"__main__\":\n    make()\n",
        ];
        foreach ($files as $relative => $contents) {
            if (!is_dir(dirname($root . '/' . $relative))) {
                mkdir(dirname($root . '/' . $relative), 0o777, true);
            }
            file_put_contents($root . '/' . $relative, $contents);
        }

        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'))->projectId;
            $queries = ArchitectureQueryService::forDatabase($pdo);
            $usages = [
                ...$queries->listUsages($projectId, 'core.x')->data['usages'] ?? [],
                ...$queries->listUsages($projectId, 'core.x.Y')->data['usages'] ?? [],
            ];
            $data = $queries->services()->healthQueries->architectureHealth($projectId, limit: 100)->data;
        } finally {
            $this->removeTempTree($root);
        }

        $sites = array_map(static fn(array $usage): array => [$usage['kind'], $usage['path']], $usages);
        self::assertContains(['imports', 'backend/services/z.py'], $sites);
        self::assertContains(['calls', 'backend/services/z.py'], $sites);

        $names = array_map(static fn(array $c): string => $c['component']['canonical_name'], $data['dead_code_candidates']);
        $reported = static fn(string $suffix): bool => array_filter($names, static fn(string $name): bool => str_ends_with($name, $suffix)) !== [];
        self::assertFalse($reported('core.x.Y'), 'core.x.Y');
        self::assertFalse($reported('services.z.make'), 'services.z.make');
        // Still reported: nothing calls it under either name.
        self::assertContains('core.x.unused_helper', $names);
    }
}
