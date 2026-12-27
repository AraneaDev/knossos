<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\Verdict;

use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Query\ReportableComponent;
use Knossos\Query\UntestedQueryService;
use Knossos\Query\Verdict\UntestedChanges;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\Scratch;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/** Which changed functions are said to have no test: only those the graph is sure of. */
final class UntestedChangesTest extends KnossosTestCase
{
    private const REV = 'abcdef1234';

    #[Group('query')]
    public function testOnlyAChangedFunctionNoTestCouldReachIsSaid(): void
    {
        // Lines 10 to 19 are `lonely`, and so on; the hunk's own lines look like headers and are none.
        $diff = "diff --git src/a.ts src/a.ts\n--- src/a.ts\n+++ src/a.ts\n@@ -12 +12,2 @@\n-old\n++++ src/other.ts\n+@@ -1 +50 @@\n"
            . "@@ -20,2 +22,0 @@\n-gone\n-gone\n@@ -30 +32 @@\n-x\n+y\n@@ -40 +42 @@\n-x\n+y\n"
            . "@@ -75,8 +69,0 @@\n-g\n-g\n-g\n-g\n-g\n-g\n-g\n-g\n"
            . "--- scripts/run.ts\n+++ scripts/run.ts\n@@ -10 +10 @@\n-x\n+y\n";

        // The last hunk took out what followed `untouched`, from its closing line on.
        self::assertSame([
            ['name' => 'src/a.ts#lonely', 'path' => 'src/a.ts', 'line' => 10],
            // Lines only taken out of it are a change of it too.
            ['name' => 'src/a.ts#shortened', 'path' => 'src/a.ts', 'line' => 20],
            // A file git does not know yet is all change.
            ['name' => 'src/new.ts#fresh', 'path' => 'src/new.ts', 'line' => 10],
        ], $this->untested($diff, "src/new.ts\0"));
    }

    #[Group('query')]
    public function testWithoutAnAnswerFromGitNothingIsSaid(): void
    {
        self::assertNull($this->untested(null, ''));
        self::assertSame([], $this->untested('', ''));
    }

    #[Group('query')]
    public function testTheLongestIsSaidFirst(): void
    {
        $diff = "--- src/a.ts\n+++ src/a.ts\n@@ -10 +10 @@\n-x\n+y\n@@ -205 +205 @@\n-x\n+y";

        self::assertSame(['src/a.ts#long', 'src/a.ts#lonely'], array_column($this->untested($diff, '') ?? [], 'name'));
    }

    #[Group('query')]
    public function testADiffOfSeveralMegabytesIsRead(): void
    {
        $root = Scratch::directory('large-diff', self::class);
        $git = static function (string ...$arguments) use ($root): string {
            exec('git -C ' . escapeshellarg($root) . ' -c user.name=t -c user.email=t@example.test ' . implode(' ', array_map(escapeshellarg(...), $arguments)) . ' 2>&1', $said, $exit);
            self::assertSame(0, $exit, implode("\n", $said));

            return $said[0] ?? '';
        };
        file_put_contents($root . '/a.ts', "a\n");
        $git('init', '-q');
        $git('add', '.');
        $git('commit', '-qm', 'start');
        file_put_contents($root . '/a.ts', str_repeat(str_repeat('x', 99) . "\n", 30_000));
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);

        self::assertSame([], (new UntestedChanges($pdo, new UntestedQueryService($pdo)))->since($ids['project'], $root, $git('rev-parse', 'HEAD')));
    }

    /** @return list<array{name: string, path: string, line: int}>|null */
    private function untested(?string $diff, string $new): ?array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $node = static function (string $path, string $name, int $line, string $kind = 'function', array $attributes = [], int $lines = 10) use ($repository, $ids, $project): string {
            $file = StableId::file($project, $path);
            $repository->saveFile($file, $project, $path, hash('sha256', $path), 10, 1, 'typescript', '1', $ids['scan']);
            $id = StableId::symbol($project, 'typescript', $kind, $name);
            $repository->saveNode($id, $project, 'typescript', $kind, $name, $name, null, $file, $line, $line + $lines - 1, 'ast', 'certain', $attributes, 'ts:file:' . $path, $ids['scan']);

            return $id;
        };
        $node('src/a.ts', 'src/a.ts#lonely', 10);
        $node('src/a.ts', 'src/a.ts#shortened', 20);
        $node('src/a.ts', 'src/a.ts#calledByName', 30);
        $handed = $node('src/a.ts', 'src/a.ts#handedOver', 40);
        $node('src/a.ts', 'src/a.ts#untouched', 60);
        $node('src/a.ts', 'src/a.ts#long', 200, lines: 40);
        $node('src/new.ts', 'src/new.ts#fresh', 10);
        $node('src/new.ts', 'src/new.ts#Box::constructor', 30, 'method');
        $node('src/new.ts', 'src/new.ts#{object}@3:4::run', 50, 'method');
        $node('scripts/run.ts', 'scripts/run.ts#main', 10);
        $user = $node('src/b.ts', 'src/b.ts#user', 1);
        $repository->saveEdge(StableId::edge($project, 'references', $user, $handed, 'h'), $project, 'references', $user, $handed, StableId::file($project, 'src/b.ts'), 2, 2, 'ast', 'certain', [], 'ts:file:src/b.ts', $ids['scan']);
        $test = $node('test/a.test.ts', 'test/a.test.ts', 1, 'module', ['unresolved_member_calls' => ['calledByName']]);
        $pdo->prepare('INSERT INTO classifications (id, project_id, node_id, role, origin, confidence, rule_id, last_scan_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['c1', $project, $test, ReportableComponent::TEST_ROLE, 'rule', 'certain', 'test', $ids['scan']]);
        $repository->completeScan($project, $ids['scan']);
        $git = new class ($diff, $new) implements GitProcessRunnerInterface {
            public function __construct(private readonly ?string $diff, private readonly string $new) {}

            public function run(array $command, int $timeoutMs, string $operation): string
            {
                return in_array('ls-files', $command, true) ? $this->new : ($this->diff ?? throw new RuntimeException('no git'));
            }
        };

        return (new UntestedChanges($pdo, new UntestedQueryService($pdo), $git))->since($project, '/project', self::REV);
    }
}
