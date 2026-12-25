<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use InvalidArgumentException;
use Knossos\Cli\ProjectReference;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;

/** One CLI argument names a project either way: its id, or a path inside it. */
#[Group('cli')]
final class ProjectReferenceTest extends KnossosTestCase
{
    /** A nested checkout cannot borrow its parent's test findings before its own scan. */
    #[TestWith(['verify-test-doubles'])]
    #[TestWith(['audit-tests'])]
    public function testSignatureChecksRespectLinkedCheckoutBoundaries(string $command): void
    {
        $root = self::scratchPath();
        $db = self::scratchPath() . '.sqlite';
        $pdo = (new RuntimeFactory(self::repositoryRoot()))->database($db);
        $scanner = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $this->copyTree(self::repositoryRoot() . '/tests/Fixtures/turn-brief', $root);
        $outer = $scanner->scan($root)->projectId;
        $linked = $root . '/linked';
        mkdir($linked . '/src', 0700, true);
        file_put_contents($linked . '/.git', "gitdir: ../.git/worktrees/linked\n");
        $cli = [PHP_BINARY, self::repositoryRoot() . '/bin/knossos'];
        $arguments = $command === 'audit-tests' ? [] : ['Greeter'];
        [$exit, $output, $error] = $this->runFixtureCommandOutput([...$cli, $command, $linked . '/src', ...$arguments, '--db=' . $db, '--json']);
        self::assertNotSame(0, $exit, $command);
        self::assertStringContainsString('Project not found', $output . $error);
        self::assertStringNotContainsString($outer, $output . $error);
        $reference = new ProjectReference($pdo, $db);
        self::assertNull($reference->find($linked));
        self::assertSame($outer, $reference->resolve($outer)['id']);
        $inner = $scanner->scan($linked)->projectId;
        self::assertNotSame($outer, $inner);
        self::assertSame($inner, $reference->resolve($linked . '/src')['id']);
    }

    public function testAnIdAPathAndASubdirectoryNameTheSameProject(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture('turn-brief');
        try {
            $reference = new ProjectReference($pdo, '/data/knossos.sqlite');
            $expected = ['id' => $projectId, 'root' => realpath($root)];
            self::assertSame($expected, $reference->resolve($projectId));
            self::assertSame($expected, $reference->resolve($root));
            self::assertSame($expected, $reference->resolve($root . '/src/Core'));
            // A directory named like an id is still a path when no such row exists.
            mkdir($root . '/project_x');
            self::assertSame($expected, $reference->resolve($root . '/project_x'));
            self::assertNull($reference->find('/nowhere/at/all'));
            // Only an exact id: a path inside the project is no id.
            self::assertSame($expected, $reference->byId($projectId));
            self::assertNull($reference->byId($root . '/src/gone'));
            try {
                $reference->resolve('project_nope');
                self::fail('An unknown argument resolved.');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Project not found: project_nope (database: /data/knossos.sqlite)', $error->getMessage());
            }
        } finally {
            $this->removeTempTree($root);
        }
    }
}
