<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Reconciliation;

use Knossos\Discovery\{DiscoveredFile, DiscoveryResult};
use Knossos\Reconciliation\{FullScanRequest, GraphAssembler, LaunchHelpers};
use Knossos\Scanner\Protocol\{Confidence, EdgeFact, Evidence, NodeFact, Origin, ScanContribution, ScannerManifest};
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\{assertNotSame, assertNull, assertSame};

/**
 * A reconcile builds the launch helpers once, whoever reads them: the file
 * components that name the launched files, and the graph assembly that binds
 * the launch edges.
 */
final class LaunchHelpersSharingTest extends KnossosTestCase
{
    private const OWNER = 'knossos.php';

    private static function evidence(): Evidence
    {
        return new Evidence('tests/ATest.php', 3, 3);
    }

    /** A helper method that joins `tools/`, and a test method that launches through it. */
    private static function languageContribution(): ScanContribution
    {
        return new ScanContribution(
            self::OWNER,
            [
                new NodeFact('php:method:Base::guardTool', 'method', 'Base::guardTool', 'guardTool', Origin::Ast, Confidence::Certain, self::evidence(), ['path_prefix' => 'tools/']),
                new NodeFact('php:method:ATest::run', 'method', 'ATest::run', 'run', Origin::Ast, Confidence::Certain, self::evidence()),
            ],
            [
                new EdgeFact('extends', 'php:class:ATest', 'php:class:Base', Origin::Ast, Confidence::Certain, self::evidence()),
                self::launch(),
            ],
        );
    }

    private static function launch(): EdgeFact
    {
        return new EdgeFact('launches', 'php:method:ATest::run', 'php:launched_file:x.php', Origin::Ast, Confidence::Probable, self::evidence(), ['helper' => 'php:method:ATest::guardTool']);
    }

    public function testManyLaunchesAndConsumersBuildTheIndexOnce(): void
    {
        $helpers = new LaunchHelpers([self::languageContribution()]);

        // The file components resolve every launch, then the assembly resolves the same edges.
        for ($pass = 0; $pass < 3; ++$pass) {
            assertSame('php:launched_file:tools/x.php', $helpers->reference(self::launch()));
        }

        assertSame(1, $helpers->indexBuilds());
    }

    public function testTheAssemblyReadsTheSharedIndexInsteadOfBuildingItsOwn(): void
    {
        $language = self::languageContribution();
        $helpers = new LaunchHelpers([$language]);
        assertSame(0, $helpers->indexBuilds());

        $evidence = new Evidence('tests/ATest.php', 1, 20);
        $discovery = new DiscoveryResult(
            '/workspace/launch',
            [new DiscoveredFile('tests/ATest.php', '/workspace/launch/tests/ATest.php', 'php', 40, 1_000, hash('sha256', 'a'))],
            [],
            [],
            hash('sha256', 'inputs'),
            hash('sha256', 'config'),
        );
        $manifests = [new ScannerManifest('knossos.php', '0.1.0', '1.0', '1.0', ['php'], ['php'], [])];
        $withClass = new ScanContribution(self::OWNER, [
            ...$language->nodes,
            new NodeFact('php:class:ATest', 'class', 'ATest', 'ATest', Origin::Ast, Confidence::Certain, $evidence),
            new NodeFact('php:class:Base', 'class', 'Base', 'Base', Origin::Ast, Confidence::Certain, $evidence),
        ], $language->edges);

        $shared = (new GraphAssembler())->assemble(new FullScanRequest('launch', 'Launch', $discovery, $manifests, [$withClass], launchHelpers: $helpers));
        // The assembly resolved the launch through the instance it was handed: that instance built its index.
        $afterAssembly = $helpers->indexBuilds();

        // A second assembly, and the file components' read, use the index already built.
        (new GraphAssembler())->assemble(new FullScanRequest('launch', 'Launch', $discovery, $manifests, [$withClass], launchHelpers: $helpers));
        assertSame('php:launched_file:tools/x.php', $helpers->reference(self::launch()));
        assertSame([1, 1], [$afterAssembly, $helpers->indexBuilds()]);

        $alone = (new GraphAssembler())->assemble(new FullScanRequest('launch', 'Launch', $discovery, $manifests, [$withClass]));
        assertSame($alone->edges, $shared->edges);
        assertSame($alone->nodes, $shared->nodes);
    }

    public function testLaterContributionsWithoutMethodsOrInheritanceKeepTheSharedInstance(): void
    {
        $helpers = new LaunchHelpers([self::languageContribution()]);
        $named = new ScanContribution('knossos.files:named', [new NodeFact('file:tools/x.php', 'file', 'tools/x.php', 'x.php', Origin::Derived, Confidence::Certain, self::evidence())]);
        $enriched = new ScanContribution('enricher:e', [new NodeFact('ext:e/n', 'ext:thing', 'n', 'n', Origin::Enricher, Confidence::Probable, self::evidence())], [
            new EdgeFact('calls', 'ext:e/n', 'php:method:ATest::run', Origin::Enricher, Confidence::Probable, self::evidence()),
        ]);

        assertSame($helpers, $helpers->extendedWith([]));
        assertSame($helpers, $helpers->extendedWith([$named, $enriched]));
    }

    public function testAnEnricherEdgeOfInheritanceOrAMethodChangesTheIndexSoItIsRebuilt(): void
    {
        $language = new ScanContribution(self::OWNER, [
            new NodeFact('php:method:Base::guardTool', 'method', 'Base::guardTool', 'guardTool', Origin::Ast, Confidence::Certain, self::evidence(), ['path_prefix' => 'tools/']),
        ]);
        $helpers = new LaunchHelpers([$language]);
        // Without an inheritance edge the subclass finds no helper, and a bare name launch resolves to nothing.
        $bare = new EdgeFact('launches', 'php:method:ATest::run', 'php:launched_file:x.php', Origin::Ast, Confidence::Probable, self::evidence(), ['helper' => 'php:method:ATest::guardTool', 'bare' => true]);
        assertNull($helpers->reference($bare));

        $inherits = new ScanContribution('enricher:e', [], [new EdgeFact('extends', 'php:class:ATest', 'php:class:Base', Origin::Enricher, Confidence::Probable, self::evidence())]);
        $extended = $helpers->extendedWith([$inherits]);
        $methods = $helpers->extendedWith([new ScanContribution('enricher:m', [new NodeFact('php:method:ATest::guardTool', 'method', 'ATest::guardTool', 'guardTool', Origin::Enricher, Confidence::Probable, self::evidence())])]);

        $fresh = new LaunchHelpers([$language, $inherits]);
        assertNotSame($helpers, $extended);
        assertNotSame($helpers, $methods);
        assertSame($fresh->reference(self::launch()), $extended->reference(self::launch()));
        assertSame('php:launched_file:tools/x.php', $extended->reference(self::launch()));
    }
}
