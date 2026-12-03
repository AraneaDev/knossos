<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * pytest's declared `python_files` decide which Python files are test code:
 * under `python_files = check_*.py`, `checks/check_foo.py` takes the test
 * role and has its test cases read, and `pkg/test_x.py`, which pytest no
 * longer collects, has neither. Without the setting the core's own path
 * rule decides, as it always has.
 */
#[Group('test-fidelity')]
#[Group('python-scanner')]
final class PythonFilesTestRoleTest extends KnossosTestCase
{
    private const TEST = "from pkg import mod\n\ndef test_it():\n    assert mod.run() == 1\n";

    public function testADeclaredPythonFilesDecidesTheTestRoleAndTheTestFacts(): void
    {
        $pdo = $this->scanned('knossos-stale-python-files', "[pytest]\npython_files = check_*.py\n");

        assertSame(['checks/check_foo.py', 'tests/helpers.py'], self::testRoleFiles($pdo));
        assertSame(['checks/check_foo.py'], self::testCaseFiles($pdo));
    }

    public function testWithoutPythonFilesTheTestFileNamesDecideAsBefore(): void
    {
        $pdo = $this->scanned('knossos-stale-python-files-default', "[pytest]\n");

        assertSame(['pkg/test_x.py', 'tests/helpers.py'], self::testRoleFiles($pdo));
        assertSame(['pkg/test_x.py'], self::testCaseFiles($pdo));
    }

    private function scanned(string $name, string $pytestIni): PDO
    {
        $root = self::scratchPath($name);
        foreach ([
            'pytest.ini' => $pytestIni,
            'pkg/__init__.py' => '',
            'pkg/mod.py' => "def run():\n    return 1\n",
            'checks/check_foo.py' => self::TEST,
            'pkg/test_x.py' => self::TEST,
            'tests/helpers.py' => "def helper():\n    return 1\n",
        ] as $path => $body) {
            is_dir(dirname($root . '/' . $path)) || mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $body);
        }
        $pdo = $this->freshTestDatabase();
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

        return $pdo;
    }

    /** @return list<string> the files whose nodes hold the test role */
    private static function testRoleFiles(PDO $pdo): array
    {
        return self::column($pdo, "SELECT DISTINCT f.relative_path FROM classifications c JOIN files f ON f.id = c.file_id WHERE c.role = 'quality.test_module' ORDER BY 1");
    }

    /** @return list<string> the files that hold test cases */
    private static function testCaseFiles(PDO $pdo): array
    {
        return self::column($pdo, "SELECT DISTINCT f.relative_path FROM nodes n JOIN files f ON f.id = n.file_id WHERE n.kind = 'test_case' ORDER BY 1");
    }

    /** @return list<string> */
    private static function column(PDO $pdo, string $sql): array
    {
        /** @var list<string> $values */
        $values = (array) $pdo->query($sql)?->fetchAll(PDO::FETCH_COLUMN);

        return $values;
    }
}
