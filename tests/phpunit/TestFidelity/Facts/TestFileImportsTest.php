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
