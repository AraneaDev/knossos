<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity\Facts;

use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A PHP test file sends an `imports` edge for each class it imports, so the
 * over-mocking rule can weigh the classes it mocks against those it uses;
 * a production file sends none.
 */
#[Group('php-scanner')]
#[Group('test-fidelity')]
final class TestFileImportsTest extends KnossosTestCase
{
    public function testATestFileImportsEachClassItUses(): void
    {
        $scan = $this->scan('tests/RepoTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            use App\Repo;
            use App\{Calc, Clock};
            use function App\helper;
            use const App\LIMIT;
            use function App\{first, second};
            use App\{Mixed, function third};
            use PHPUnit\Framework\TestCase;

            final class RepoTest extends TestCase
            {
                public function testFinds(): void
                {
                    $repo = $this->createStub(Repo::class);
                    $fn = function () { return new Calc(); };
                    self::assertNotNull($repo);
                }
            }
            PHP);

        $imports = array_values(array_filter($scan['edges'], static fn(array $edge): bool => $edge['kind'] === 'imports'));
        $targets = array_map(static fn(array $edge): string => $edge['target'], $imports);
        sort($targets);
        // A typed group of functions gives no edge; a mixed group gives one for its class only.
        assertSame(['php:class:App\Calc', 'php:class:App\Clock', 'php:class:App\Mixed', 'php:class:App\Repo', 'php:class:PHPUnit\Framework\TestCase'], $targets);
        assertSame(['php:module:tests/RepoTest.php'], array_values(array_unique(array_map(static fn(array $edge): string => $edge['source'], $imports))));
        $byTarget = array_column($imports, null, 'target');
        assertSame(['kind' => 'imports', 'source' => 'php:module:tests/RepoTest.php', 'target' => 'php:class:App\Repo', 'origin' => 'ast', 'confidence' => 'certain',
            'evidence' => ['path' => 'tests/RepoTest.php', 'start_line' => 4, 'end_line' => 4], 'attributes' => []], [...$byTarget['php:class:App\Repo'], 'attributes' => (array) $byTarget['php:class:App\Repo']['attributes']]);
        assertSame(5, $byTarget['php:class:App\Clock']['evidence']['start_line'], 'A group use is evidenced by its own line.');
    }

    public function testATestFileDependsOnClassesItNamesWithoutAUse(): void
    {
        $scan = $this->scan('tests/RepoTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            use PHPUnit\Framework\TestCase;

            final class RepoTest extends TestCase
            {
                public function testFinds(): void
                {
                    $repo = $this->createStub(\App\Repo::class);
                    $clock = new \App\Clock();
                    $again = new \App\Clock();
                    $failure = new \RuntimeException('x');
                    \PHPUnit\Framework\Assert::assertTrue(true);
                }
            }
            PHP);

        $imports = self::imports($scan);
        // A global class like \RuntimeException is no dependency; a framework class is, until the core excludes it.
        assertSame(['php:class:App\Clock', 'php:class:App\Repo', 'php:class:PHPUnit\Framework\Assert', 'php:class:PHPUnit\Framework\TestCase'], array_keys($imports));
        assertSame(
            ['php:class:App\Clock' => 11, 'php:class:App\Repo' => 10, 'php:class:PHPUnit\Framework\Assert' => 14, 'php:class:PHPUnit\Framework\TestCase' => 4],
            array_map(static fn(array $edge): int => $edge['evidence']['start_line'], $imports),
            'Each edge is evidenced by its first site.',
        );
    }

    public function testASameNamespaceClassIsADependency(): void
    {
        $scan = $this->scan('tests/MailerTest.php', <<<'PHP'
            <?php
            namespace App;

            final class MailerTest extends \PHPUnit\Framework\TestCase
            {
                public function testSends(): void
                {
                    $mailer = $this->createMock(Mailer::class);
                    self::assertNotNull($mailer);
                }
            }
            PHP);

        assertSame(['php:class:App\Mailer', 'php:class:PHPUnit\Framework\TestCase'], array_keys(self::imports($scan)));
    }

    public function testANamespaceImportIsNoClass(): void
    {
        $prefixOnly = $this->scan('tests/UserTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            use App\Models;

            final class UserTest extends \PHPUnit\Framework\TestCase
            {
                public function testMakes(): void
                {
                    self::assertNotNull($this->createStub(Models\User::class));
                }
            }
            PHP);
        assertSame(['php:class:App\Models\User', 'php:class:PHPUnit\Framework\TestCase'], array_keys(self::imports($prefixOnly)));

        $bareToo = $this->scan('tests/UserTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            use App\Models;

            final class UserTest extends \PHPUnit\Framework\TestCase
            {
                public function testMakes(): void
                {
                    self::assertNotNull(new Models());
                    self::assertNotNull($this->createStub(Models\User::class));
                }
            }
            PHP);
        assertSame(['php:class:App\Models', 'php:class:App\Models\User', 'php:class:PHPUnit\Framework\TestCase'], array_keys(self::imports($bareToo)));
    }

    public function testAnUnusedUseStillCounts(): void
    {
        $scan = $this->scan('tests/UnusedTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            use App\Unused;

            final class UnusedTest extends \PHPUnit\Framework\TestCase
            {
                public function testNothing(): void
                {
                    self::assertTrue(true);
                }
            }
            PHP);

        assertSame(['php:class:App\Unused', 'php:class:PHPUnit\Framework\TestCase'], array_keys(self::imports($scan)));
    }

    public function testEveryClassPositionIsADependency(): void
    {
        $scan = $this->scan('tests/PositionsTest.php', <<<'PHP'
            <?php
            namespace App\Tests;

            interface Child extends \App\Slot\ParentIface {}

            enum Kind implements \App\Slot\EnumIface
            {
                case One;
            }

            final class Helper implements \App\Slot\Iface {}

            final class PositionsTest extends \PHPUnit\Framework\TestCase
            {
                private \App\Slot\Typed $typed;

                public function testPositions(?\App\Slot\Maybe $maybe, \App\Slot\Param $param, \App\Slot\U1|\App\Slot\U2 $union): \App\Slot\Ret
                {
                    try {
                        $x = 1;
                    } catch (\App\Slot\Caught $e) {
                    }
                    self::assertTrue($x instanceof \App\Slot\Checked);
                }
            }
            PHP);

        assertSame([
            'php:class:App\Slot\Caught',
            'php:class:App\Slot\Checked',
            'php:class:App\Slot\EnumIface',
            'php:class:App\Slot\Iface',
            'php:class:App\Slot\Maybe',
            'php:class:App\Slot\Param',
            'php:class:App\Slot\ParentIface',
            'php:class:App\Slot\Ret',
            'php:class:App\Slot\Typed',
            'php:class:App\Slot\U1',
            'php:class:App\Slot\U2',
            'php:class:PHPUnit\Framework\TestCase',
        ], array_keys(self::imports($scan)));
    }

    public function testAFileWithNoDoublesOrTestsSendsNoImports(): void
    {
        $scan = $this->scan('src/Service.php', <<<'PHP'
            <?php
            namespace App;

            use App\Repo;
            use App\{Calc, Clock};

            final class Service
            {
                public function __construct(private Repo $repo, private Calc $calc, private Clock $clock) {}
            }
            PHP);

        assertSame([], array_values(array_filter($scan['edges'], static fn(array $edge): bool => $edge['kind'] === 'imports')));
        assertSame([], array_values(array_filter($scan['nodes'], static fn(array $node): bool => $node['kind'] === 'module')));
    }

    /**
     * A scan's `imports` edges, keyed and sorted by target.
     *
     * @param array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} $scan
     * @return array<string, array<string, mixed>>
     */
    private static function imports(array $scan): array
    {
        $imports = [];
        foreach ($scan['edges'] as $edge) {
            if ($edge['kind'] === 'imports') {
                assertSame(false, isset($imports[$edge['target']]), 'An edge to ' . $edge['target'] . ' is sent once.');
                $imports[$edge['target']] = $edge;
            }
        }
        ksort($imports);

        return $imports;
    }

    /**
     * Scan one file through the PHP worker in process.
     *
     * @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>}
     */
    private function scan(string $relativePath, string $source): array
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-test-imports');
        mkdir(dirname($root . '/' . $relativePath), 0777, true);
        file_put_contents($root . '/' . $relativePath, $source);
        try {
            $contribution = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/' . $relativePath, $relativePath);
        } finally {
            $this->removeTempTree($root);
        }

        return ['nodes' => $contribution['nodes'], 'edges' => $contribution['edges']];
    }
}
