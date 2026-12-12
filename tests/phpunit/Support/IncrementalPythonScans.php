<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Support;

use Knossos\Result\ResultEnvelope;
use Knossos\Scan\ProjectScanService;
use PDO;

/** A Python project on disk, edited between scans, and which of its files an incremental scan went over again. */
trait IncrementalPythonScans
{
    /** A cache row an incremental scan reused keeps this stamp; a rescanned one is rewritten. */
    private const UNTOUCHED = 'untouched';

    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-stale-python-reads');
        mkdir($this->root, 0o777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->root);
        parent::tearDown();
    }

    private function writePackage(): void
    {
        $this->write('pkg/__init__.py', "from .impl import Engine\nfrom .star import *\nfrom .later import Later\n");
        $this->write('pkg/impl.py', "class Engine:\n    def run(self):\n        return 1\n");
        $this->write('pkg/star.py', "def helper():\n    return 1\n");
        $this->write('pkg/sub/__init__.py', '');
        $this->write('pkg/sub/user.py', "from ..impl import Engine\n\n\ndef use():\n    return Engine().run()\n");
        $this->write('app.py', "from pkg import Engine\n\n\ndef main():\n    return Engine().run()\n");
        $this->write('cli.py', "from pkg import Engine\n\n\ndef cli():\n    return Engine().run()\n");
        $this->write('stars.py', "from pkg import *\n\n\ndef go():\n    return helper()\n");
        $this->write('other.py', "def unrelated():\n    return 2\n");
    }

    private function scannedAndStamped(): PDO
    {
        $pdo = $this->freshTestDatabase();
        $this->scan($pdo);
        $this->stampCacheRows($pdo);

        return $pdo;
    }

    private function scan(PDO $pdo): ResultEnvelope
    {
        return (new ProjectScanService($pdo, self::repositoryRoot(), [$this->root]))->scan($this->root);
    }

    private function stampCacheRows(PDO $pdo): void
    {
        $pdo->prepare('UPDATE contribution_cache SET updated_at = ?')->execute([self::UNTOUCHED]);
    }

    /** @return list<string> the Python files whose contribution the last scan rewrote */
    private function rescannedFiles(PDO $pdo): array
    {
        $statement = $pdo->prepare("SELECT file_path FROM contribution_cache WHERE scanner_id = 'knossos.python' AND updated_at <> ? ORDER BY file_path");
        $statement->execute([self::UNTOUCHED]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN));
    }

    private function assertMatchesAFullScan(PDO $incremental): void
    {
        $full = $this->freshTestDatabase();
        $this->scan($full);
        assertSame($this->graphSignature($full), $this->graphSignature($incremental));
    }

    private function write(string $relative, string $contents): void
    {
        $path = $this->root . '/' . $relative;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0o777, true);
        }
        file_put_contents($path, $contents);
    }
}
