<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A name from outside the project (`fs`, `Record`) is one node, filed under
 * whichever file named it first. Another file using that name says nothing
 * about the first file: read as a use, it kept an orphaned file off the list.
 */
final class SharedNodesDeadCodeTest extends KnossosTestCase
{
    #[Group('query')]
    public function testAnOutsideNameAnotherFileUsesDoesNotKeepAnOrphanedFileOffTheList(): void
    {
        assertSame(['src/orphan.ts'], $this->unusedModules('src/orphan.ts', 'external_class'));
        assertSame(['src/orphan.ts'], $this->unusedModules('src/orphan.ts', 'package'));
        // A declaration of its own that another file uses still does.
        assertSame([], $this->unusedModules('src/orphan.ts', 'function'));
    }

    #[Group('query')]
    public function testAScriptRunByHandIsNotCalledUnused(): void
    {
        assertSame([], $this->unusedModules('scripts/report.ts', 'external_class'));
        assertSame(['src/tools/report.ts'], $this->unusedModules('src/tools/report.ts', 'external_class'));
    }

    /**
     * The unused modules of a project where `$path` holds a node of `$kind` that another file references.
     *
     * @return list<string>
     */
    private function unusedModules(string $path, string $kind): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $file = StableId::file($ids['project'], $path);
        $repository->saveFile($file, $ids['project'], $path, hash('sha256', $path), 10, 1, 'typescript', '1', $ids['scan']);
        $module = StableId::symbol($ids['project'], 'typescript', 'module', $path);
        $repository->saveNode($module, $ids['project'], 'typescript', 'module', $path, $path, null, $file, 1, 9, 'ast', 'certain', [], 'ts:file:' . $path, $ids['scan']);
        $named = StableId::symbol($ids['project'], 'typescript', $kind, 'Named');
        $repository->saveNode($named, $ids['project'], 'typescript', $kind, 'Named', 'Named', null, $file, 2, 2, 'ast', 'certain', [], 'ts:file:' . $path, $ids['scan']);
        $user = StableId::symbol($ids['project'], 'typescript', 'function', 'user');
        $repository->saveNode($user, $ids['project'], 'typescript', 'function', 'user', 'user', null, $ids['file'], 3, 4, 'ast', 'certain', [], 'ts:file:user', $ids['scan']);
        $repository->saveEdge(StableId::edge($ids['project'], 'references', $user, $named, 'n'), $ids['project'], 'references', $user, $named, $ids['file'], 3, 3, 'ast', 'certain', [], 'ts:file:user', $ids['scan']);
        $repository->completeScan($ids['project'], $ids['scan']);

        $candidates = ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($ids['project'], limit: 100, candidatesOnly: true)->data['dead_code_candidates'];

        return array_values(array_column(array_filter($candidates, static fn(array $c): bool => $c['kind'] === 'module'), 'component'));
    }
}
