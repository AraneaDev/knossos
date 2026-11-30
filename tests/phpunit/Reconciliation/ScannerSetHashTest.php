<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Reconciliation;

use Knossos\Reconciliation\ScannerSetHash;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertNotSame;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The scanner-set hash follows the core source that shapes stored facts, so
 * an upgrade that changes a classification rule or the reconciler rebuilds a
 * stored graph instead of keeping it on the no-change fast path.
 */
final class ScannerSetHashTest extends KnossosTestCase
{
    /** @return iterable<string, array{string}> one source file under each directory whose output a scan stores */
    public static function coreSources(): iterable
    {
        yield 'classification' => ['src/Classification/ClassificationEngine.php'];
        yield 'reconciliation' => ['src/Reconciliation/NamedFiles.php'];
        yield 'manifest parsing' => ['src/Discovery/Manifest/ShellManifest.php'];
        yield 'discovery' => ['src/Discovery/SourceClassifier.php'];
        yield 'scan' => ['src/Scan/ScanAnalysisPipeline.php'];
        yield 'boundary inference' => ['src/Boundary/BoundaryInference.php'];
        yield 'test fidelity' => ['src/TestFidelity/TestFidelityAnalysis.php'];
        yield 'enrichment' => ['src/Enrichment/EnrichmentPhase.php'];
        yield 'contribution protocol' => ['src/Scanner/Protocol/NodeFact.php'];
        yield 'project configuration' => ['src/Configuration/ProjectConfiguration.php'];
        yield 'stable ids' => ['src/Store/StableId.php'];
        yield 'relative path rule' => ['src/Filesystem/RelativePathRule.php'];
        yield 'shared node kinds' => ['src/Store/SharedNodeKinds.php'];
        yield 'analysis hash' => ['src/Filesystem/AnalysisHash.php'];
    }

    #[DataProvider('coreSources')]
    public function testAByteChangedInCoreSourceChangesTheHash(string $relative): void
    {
        $root = $this->installation([$relative, 'src/Query/ArchitectureQueryService.php']);
        try {
            $before = ScannerSetHash::coreSourceOf($root);
            file_put_contents($root . '/' . $relative, ' ', FILE_APPEND);

            assertNotSame($before, ScannerSetHash::coreSourceOf($root));
        } finally {
            $this->removeTempTree($root);
        }
    }

    public function testQuerySourceDoesNotChangeTheHash(): void
    {
        $root = $this->installation(['src/Classification/ClassificationEngine.php', 'src/Query/ArchitectureQueryService.php', 'src/Store/NodeQueries.php']);
        try {
            $before = ScannerSetHash::coreSourceOf($root);
            file_put_contents($root . '/src/Query/ArchitectureQueryService.php', ' ', FILE_APPEND);
            file_put_contents($root . '/src/Store/NodeQueries.php', ' ', FILE_APPEND);

            assertSame($before, ScannerSetHash::coreSourceOf($root));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** Review Focus 3: the same source hashes the same, whatever its mtimes or where it is installed. */
    public function testTheSameTreeHashesTheSameTwiceAndInAnotherPlace(): void
    {
        $files = ['src/Classification/ClassificationEngine.php', 'src/Reconciliation/NamedFiles.php', 'src/Discovery/Manifest/ShellManifest.php'];
        $first = $this->installation($files);
        $second = $this->installation(array_reverse($files));
        try {
            $hash = ScannerSetHash::coreSourceOf($first);
            touch($first . '/src/Classification/ClassificationEngine.php', time() - 3600);

            assertSame($hash, ScannerSetHash::coreSourceOf($first));
            assertSame($hash, ScannerSetHash::coreSourceOf($second));
        } finally {
            $this->removeTempTree($first);
            $this->removeTempTree($second);
        }
    }

    public function testTheScannerSetHashFoldsInTheRunningCoreSource(): void
    {
        $withoutCore = hash('sha256', json_encode([], JSON_THROW_ON_ERROR));

        assertNotSame($withoutCore, ScannerSetHash::of([]));
        assertSame(ScannerSetHash::of([]), ScannerSetHash::of([]));
        assertSame(
            hash('sha256', json_encode([':core' => ScannerSetHash::coreSourceOf(self::repositoryRoot())], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)),
            ScannerSetHash::of([]),
        );
    }

    /**
     * A copy of the named repository files in a fresh installation root.
     *
     * @param list<string> $files
     */
    private function installation(array $files): string
    {
        $root = self::scratchPath('knossos-stale');
        foreach ($files as $relative) {
            @mkdir(dirname($root . '/' . $relative), 0o777, true);
            copy(self::repositoryRoot() . '/' . $relative, $root . '/' . $relative);
        }

        return $root;
    }
}
