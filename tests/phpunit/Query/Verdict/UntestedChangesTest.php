<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\Verdict;

use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Query\ReportableComponent;
use Knossos\Query\UntestedQueryService;
use Knossos\Query\Verdict\UntestedChanges;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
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

    /** @return list<array{name: string, path: string, line: int}>|null */
    private function untested(?string $diff, string $new): ?array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $node = static function (string $path, string $name, int $line, string $kind = 'function', array $attributes = []) use ($repository, $ids, $project): string {
            $file = StableId::file($project, $path);
            $repository->saveFile($file, $project, $path, hash('sha256', $path), 10, 1, 'typescript', '1', $ids['scan']);
            $id = StableId::symbol($project, 'typescript', $kind, $name);
            $repository->saveNode($id, $project, 'typescript', $kind, $name, $name, null, $file, $line, $line + 9, 'ast', 'certain', $attributes, 'ts:file:' . $path, $ids['scan']);

            return $id;
        };
        $node('src/a.ts', 'src/a.ts#lonely', 10);
        $node('src/a.ts', 'src/a.ts#shortened', 20);
        $node('src/a.ts', 'src/a.ts#calledByName', 30);
        $handed = $node('src/a.ts', 'src/a.ts#handedOver', 40);
        $node('src/a.ts', 'src/a.ts#untouched', 60);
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
