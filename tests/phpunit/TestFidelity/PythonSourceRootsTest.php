<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A pytest `pythonpath` directory is a Python source root: `patch("pkg.io.ghost")`
 * resolves `pkg` under `bin/`, so the ghost and the arity are judged; without
 * the `pythonpath` line the module is `bin.pkg.io`, and both rules go silent.
 */
#[Group('test-fidelity')]
#[Group('python-scanner')]
final class PythonSourceRootsTest extends KnossosTestCase
{
    private const PYPROJECT = "[tool.pytest.ini_options]\npythonpath = [\"bin\"]\n";

    public function testAPatchUnderAPytestPythonpathRootIsJudged(): void
    {
        $root = self::scratchPath('knossos-stale-python-roots');
        foreach ([
            'pyproject.toml' => self::PYPROJECT,
            'bin/pkg/__init__.py' => '',
            'bin/pkg/io.py' => "def read(path, limit):\n    return b\"\"\n",
            'tests/test_io.py' => "from unittest.mock import patch\nfrom pkg import io\n\ndef test_ghost():\n    with patch(\"pkg.io.ghost\"):\n        io.read(\"a\", 1)\n\ndef test_arity():\n    with patch.object(io, \"read\") as reader:\n        io.read(\"a\", 1)\n        reader.assert_called_once_with(\"a\", 1, 2)\n",
        ] as $path => $body) {
            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $body);
        }
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $projectId = $service->scan($root)->projectId;

        assertSame(['ARITY_MISMATCH/call_arity@tests/test_io.py:9', 'GHOST_MEMBER/missing_export@tests/test_io.py:5'], self::findings($pdo, $projectId));

        // Without the root the module is `bin.pkg.io`: nothing resolves, so both rules fall silent.
        file_put_contents($root . '/pyproject.toml', "[tool.pytest.ini_options]\n");
        $service->scan($root);

        assertSame([], self::findings($pdo, $projectId));
    }

    /**
     * A `tox.ini` `[pytest]` `pythonpath` is a source root the same way: the
     * planted ghost fires under the short module name, and once the line
     * goes the module is `bin.pkg.io` again and the rule falls silent.
     */
    public function testAPatchUnderAToxIniPythonpathRootIsJudged(): void
    {
        $root = self::scratchPath('knossos-python-tox-roots');
        foreach ([
            'tox.ini' => "[tox]\nenvlist = py311\n\n[pytest]\npythonpath = bin\n",
            'bin/pkg/__init__.py' => '',
            'bin/pkg/io.py' => "def read(path, limit):\n    return b\"\"\n",
            'tests/test_io.py' => "from unittest.mock import patch\nfrom pkg import io\n\ndef test_ghost():\n    with patch(\"pkg.io.ghost\"):\n        io.read(\"a\", 1)\n",
        ] as $path => $body) {
            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $body);
        }
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $projectId = $service->scan($root)->projectId;

        assertSame(['GHOST_MEMBER/missing_export@tests/test_io.py:5'], self::findings($pdo, $projectId));

        // tox.ini is no discovered unit: its recorded read is what makes the edit reach the reused contributions.
        file_put_contents($root . '/tox.ini', "[tox]\nenvlist = py311\n\n[pytest]\n");
        $service->scan($root);

        assertSame([], self::findings($pdo, $projectId));
    }

    /**
     * A test module imports `helper_mod` from the directory its `conftest.py`
     * puts on `sys.path`: the planted ghost is judged against that module.
     * A test beside it that no such conftest governs stays silent.
     */
    public function testAPatchOfAModuleAConftestPutsOnThePathIsJudged(): void
    {
        $root = self::scratchPath('knossos-python-conftest-path');
        $test = "from unittest.mock import patch\nimport helper_mod\n\ndef test_ghost():\n    with patch.object(helper_mod, \"ghost\"):\n        helper_mod.read(\"a\")\n";
        foreach ([
            'tests/conftest.py' => "import sys\nfrom pathlib import Path\n\nsys.path.insert(0, str(Path(__file__).parent / \"helpers\"))\n",
            'tests/helpers/helper_mod.py' => "def read(path):\n    return b\"\"\n",
            'tests/unit/test_io.py' => $test,
            'other/test_io.py' => $test,
        ] as $path => $body) {
            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $body);
        }
        $pdo = $this->freshTestDatabase();
        $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;

        assertSame(['GHOST_MEMBER/missing_export@tests/unit/test_io.py:5'], self::findings($pdo, $projectId));
    }

    /** @return list<string> */
    private static function findings(PDO $pdo, string $projectId): array
    {
        $items = ArchitectureQueryService::forDatabase($pdo)->services()->testFidelityQueries->auditTests($projectId, limit: 200)->data['items'];
        $found = [];
        foreach ($items as $item) {
            if (in_array($item['category'], ['GHOST_MEMBER', 'ARITY_MISMATCH'], true)) {
                $found[] = sprintf('%s/%s@%s:%d', $item['category'], $item['sub_rule'], $item['file'], $item['line']);
            }
        }
        sort($found);

        return $found;
    }
}
