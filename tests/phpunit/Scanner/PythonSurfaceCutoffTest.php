<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\IncrementalPythonScans;
use PHPUnit\Framework\Attributes\Group;

/**
 * How far an edit to a Python file reaches: its readers, and theirs only
 * where a rescanned file offers something else than it did. Every case ends
 * with the graph a full scan of the same bytes gives.
 */
#[Group('python-scanner')]
final class PythonSurfaceCutoffTest extends KnossosTestCase
{
    use IncrementalPythonScans;

    /** A chain of importers: what one learns of the next decides how far an edit reaches, whatever its depth. */
    public function testAnEditReachesAsFarAsWhatTheImportersSeeChanges(): void
    {
        $this->write('models.py', "class Doc:\n    def save(self):\n        return 1\n\n\nclass Note:\n    def save(self):\n        return 2\n");
        $this->write('repo.py', "from models import Doc, Note\n\n\ndef load() -> Doc:\n    return Doc()\n");
        $this->write('api.py', "from repo import load\n");
        $this->write('service.py', "from api import load\n\n\ndef store():\n    return load().save()\n");
        $this->write('view.py', "from service import store\n\n\ndef show():\n    return store()\n");
        $this->write('urls.py', "from view import show\n\n\ndef routes():\n    return [show()]\n");
        $pdo = $this->scannedAndStamped();

        // A body: the files that read it are scanned again, `service.py` for the `save` it calls, and no further.
        $this->write('models.py', "class Doc:\n    def save(self):\n        return 3\n\n\nclass Note:\n    def save(self):\n        return 2\n");
        $this->scan($pdo);
        assertSame(['models.py', 'repo.py', 'service.py'], $this->rescannedFiles($pdo));
        $this->assertMatchesAFullScan($pdo);
        $this->stampCacheRows($pdo);

        // What `load` returns: `service.py` types its call through `api.py`, which is not changed by it.
        $this->write('repo.py', "from models import Doc, Note\n\n\ndef load() -> Note:\n    return Note()\n");
        $this->scan($pdo);
        assertSame(['api.py', 'repo.py', 'service.py'], $this->rescannedFiles($pdo));
        $this->assertMatchesAFullScan($pdo);
        $this->stampCacheRows($pdo);

        // `load` comes from elsewhere: every file that imports it passes on another function,
        // `service.py` included, and `view.py` passes on only its own.
        $this->write('other_repo.py', "from models import Doc\n\n\ndef load() -> Doc:\n    return Doc()\n");
        $this->write('repo.py', "from other_repo import load\n");
        $this->scan($pdo);
        assertSame(['api.py', 'other_repo.py', 'repo.py', 'service.py', 'view.py'], $this->rescannedFiles($pdo));
        $this->assertMatchesAFullScan($pdo);
        $this->stampCacheRows($pdo);

        $this->scan($pdo);
        assertSame([], $this->rescannedFiles($pdo));
    }

    /** A module whose importers were left alone still reaches them once it offers them something else. */
    public function testAFileThatStoppedOneEditPassesTheNextOn(): void
    {
        $this->writePackage();
        $pdo = $this->scannedAndStamped();
        $this->write('pkg/star.py', "def helper():\n    return 2\n");
        $this->scan($pdo);
        assertSame(['pkg/__init__.py', 'pkg/star.py'], $this->rescannedFiles($pdo));
        $this->stampCacheRows($pdo);

        $this->write('pkg/star.py', "def helper():\n    return 2\n\n\ndef main():\n    return 3\n");
        $this->scan($pdo);

        assertSame(['app.py', 'cli.py', 'pkg/__init__.py', 'pkg/star.py', 'stars.py'], $this->rescannedFiles($pdo));
        $this->assertMatchesAFullScan($pdo);
    }

    /** A file that no longer parses offers nothing, and one that parses again offers it all. */
    public function testAFileThatBreaksAndIsMendedReachesItsReadersReaders(): void
    {
        $this->writePackage();
        $pdo = $this->scannedAndStamped();

        $this->write('pkg/__init__.py', "from .impl import Engine\nfrom .star import (\n");
        $this->scan($pdo);
        $this->assertMatchesAFullScan($pdo);

        $this->write('pkg/__init__.py', "from .impl import Engine\nfrom .star import *\nfrom .later import Later\n");
        $this->scan($pdo);
        $this->assertMatchesAFullScan($pdo);
    }
}
