<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\FileContextService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/** One file's context for the model's tool: boundary, dependents, tests and latest commits, each cut short. */
final class FileContextServiceTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    #[Group('query')]
    public function testAFileIsAnsweredWithItsBoundaryDependentsTestsAndCommits(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            // Without git the commits are simply absent.
            $plain = (new FileContextService($pdo))->withCoverage($root . '/src/Core/Greeter.php')[0];
            assertSame([], $plain['file']['commits']);
            $git = ['git', '-C', $root, '-c', 'user.name=Knossos Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false'];
            $this->runFixtureCommand(['git', 'init', '--quiet', $root]);
            $this->runFixtureCommand([...$git, 'add', '.']);
            $this->runFixtureCommand([...$git, 'commit', '--quiet', '-m', 'first']);
            $this->runFixtureCommand([...$git, 'commit', '--quiet', '--allow-empty', '-m', 'unrelated']);
            $context = (new FileContextService($pdo))->withCoverage($root . '/src/Core/Greeter.php')[0];
            assertSame('ok', $context['status']);
            $file = $context['file'];
            assertSame(['src/Core/Greeter.php', 'php', 'Core', 2], [$file['path'], $file['language'], $file['boundary'], $file['components']]);
            assertSame(2, $file['dependents']['count']);
            // The test imports the class as well as constructing and calling it, so it is the more connected.
            assertSame(['tests/GreeterTest.php', 'src/Edge/Caller.php'], $file['dependents']['top']);
            assertSame(['tests/GreeterTest.php'], array_column($file['tests']['items'], 'path'));
            // The class and its method; only the commits that touched the file, newest first.
            assertSame(['first'], array_column($file['commits'], 'subject'));
            assertSame('not-found', (new FileContextService($pdo))->withCoverage($root . '/src/Nope.php')[0]['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * A script only a workflow runs has no dependent file, and the answer
     * says what enters it instead. "0 dependent files" alone read as dead
     * code for a release script CI runs on every push.
     */
    #[Group('query')]
    public function testAFileAManifestRunsSaysWhatEntersIt(): void
    {
        $root = self::scratchPath('knossos-stale-entered');
        foreach ([
            '.forgejo/workflows/release.yml' => "jobs:\n  release:\n    steps:\n      - run: php tools/release.php\n",
            'tools/release.php' => "<?php\nfunction release(): void {}\nrelease();\n",
            'src/Plain.php' => "<?php\nfinal class Plain {}\n",
        ] as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        try {
            $pdo = $this->freshTestDatabase();
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

            $entered = (new FileContextService($pdo))->withCoverage($root . '/tools/release.php')[0]['file'];
            assertSame(0, $entered['dependents']['count']);
            assertSame(['.forgejo/workflows/release.yml'], $entered['entered_by']);
            assertSame([], (new FileContextService($pdo))->withCoverage($root . '/src/Plain.php')[0]['file']['entered_by']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A file is named by its own path: a name that reads as a glob does not take in the commits of the files it would match. */
    #[Group('query')]
    public function testAFileWhoseNameReadsAsAGlobHasOnlyItsOwnCommits(): void
    {
        $root = self::scratchPath('knossos-stale-glob-path');
        mkdir($root);
        try {
            $git = ['git', '-C', $root, '-c', 'user.name=Knossos Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false'];
            $this->runFixtureCommand(['git', 'init', '--quiet', $root]);
            foreach (['a.php' => 'plain', '[ab].php' => 'bracketed'] as $file => $subject) {
                file_put_contents($root . '/' . $file, "<?php\n");
                $this->runFixtureCommand([...$git, 'add', '--', $file]);
                $this->runFixtureCommand([...$git, 'commit', '--quiet', '-m', $subject]);
            }

            assertSame(['bracketed'], array_column((new FileContextService($this->freshTestDatabase()))->commits($root, '[ab].php'), 'subject'));
        } finally {
            $this->removeTempTree($root);
        }
    }
}
