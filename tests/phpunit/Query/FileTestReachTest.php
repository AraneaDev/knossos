<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ChangeImpactQueryService;
use Knossos\Query\FileTestReach;
use Knossos\Query\QueryServices;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * How many tests reach each changed file, one file at a time: a count only
 * where it is known, within a cap on files and a deadline across them.
 */
final class FileTestReachTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    #[Group('query')]
    public function testThePreviewCountsDistinctTestsAcrossChunksBeforeSlicing(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $files = [];
            for ($i = 1; $i <= 60; ++$i) {
                $files[] = $file = "tests/Extra{$i}Test.php";
                file_put_contents($root . '/' . $file, "<?php namespace App; final class Extra{$i}Test extends \PHPUnit\Framework\TestCase { public function testIt(): void {} }");
            }
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            // Thirty distinct tests per chunk, then duplicates from both chunks.
            $paths = [...array_slice($files, 0, 30), ...array_slice($files, 0, 20), ...array_slice($files, 30), $files[0]];
            $result = FileTestReach::testsOf(QueryServices::wire($pdo)->changeQueries, $projectId, $paths, 20);
            assertSame(60, $result['found']);
            assertSame(20, count($result['tests']));
            assertSame('complete', $result['answer']->state);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testEachFileIsCountedOnItsOwnAndAFileWithoutComponentsIsLeftOut(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            file_put_contents($root . '/src/Core/Alone.php', "<?php\nnamespace App;\nfinal class Alone {}\n");
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            $reach = (new FileTestReach($pdo))->reach($projectId, ['src/Core/Greeter.php', 'src/Core/Alone.php', 'composer.json', 'tests/GreeterTest.php']);
            // The greeter's test reaches it; nothing reaches the lone class; a test reaches itself.
            assertSame(['src/Core/Greeter.php' => 1, 'src/Core/Alone.php' => 0, 'tests/GreeterTest.php' => 1], $reach);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Code a few layers under what a test calls is still reached: `Deep`
     * sits five hops from its test (`Deep` < `L1` < `L2` < `L3` < `L4` <
     * the test), past the four an impact query looks by default.
     */
    #[Group('query')]
    public function testAFileFiveHopsFromItsTestIsReached(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $php = static fn(string $class, string $calls): string => "<?php\nnamespace App;\nfinal class {$class}\n{\n    public static function run(): string\n    {\n        return {$calls};\n    }\n}\n";
            file_put_contents($root . '/src/Core/Deep.php', $php('Deep', "'deep'"));
            foreach (['L1' => 'Deep', 'L2' => 'L1', 'L3' => 'L2', 'L4' => 'L3'] as $class => $callee) {
                file_put_contents($root . "/src/Core/{$class}.php", $php($class, "{$callee}::run()"));
            }
            file_put_contents($root . '/tests/LayersTest.php', "<?php\nnamespace App\\Tests;\n\nuse App\\L4;\nuse PHPUnit\\Framework\\TestCase;\n\nfinal class LayersTest extends TestCase\n{\n    public function testRuns(): void\n    {\n        self::assertSame('deep', L4::run());\n    }\n}\n");
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);

            assertSame(['src/Core/Deep.php' => 1], (new FileTestReach($pdo))->reach($projectId, ['src/Core/Deep.php']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testFilesPastTheCapOrTheDeadlineAreNotCounted(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $files = array_merge(['src/Core/Greeter.php'], array_fill(0, FileTestReach::MAX_FILES, 'src/Edge/Caller.php'), ['tests/GreeterTest.php']);
            assertSame(false, array_key_exists('tests/GreeterTest.php', (new FileTestReach($pdo))->reach($projectId, $files)));
            // A clock already past the deadline after the first file: only that one is counted.
            $ticks = 0;
            $clock = static function () use (&$ticks): float {
                return $ticks++ < 2 ? 0.0 : (float) FileTestReach::DEADLINE_MS;
            };
            assertSame(['src/Core/Greeter.php' => 1], (new FileTestReach($pdo, $clock))->reach($projectId, ['src/Core/Greeter.php', 'src/Edge/Caller.php']));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testTheTestsOfManyFilesKeepToOneDeadlineAndSayWhenTheyWereCut(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $queries = QueryServices::wire($pdo)->changeQueries;
            // Two searches: fifty copies of the caller, then the greeter.
            $files = [...array_fill(0, ChangeImpactQueryService::MAX_FILES, 'src/Edge/Caller.php'), 'src/Core/Greeter.php'];
            $all = FileTestReach::testsOf($queries, $projectId, $files, 10);
            assertSame(false, $all['truncated']);
            assertContains('tests/GreeterTest.php', array_column($all['tests'], 'path'));
            // A clock past the deadline once the first search is done: the second is never asked, and the list says it was cut.
            $ticks = 0;
            $clock = static function () use (&$ticks): float {
                return $ticks++ < 2 ? 0.0 : (float) FileTestReach::TESTS_DEADLINE_MS;
            };
            $cut = FileTestReach::testsOf($queries, $projectId, $files, 10, $clock);
            assertSame(true, $cut['truncated']);
            assertSame(3, $ticks);
            // More tests than asked for is a cut list too.
            assertSame(true, FileTestReach::testsOf($queries, $projectId, ['src/Core/Greeter.php', 'tests/GreeterTest.php', 'src/Edge/Caller.php'], 0)['truncated']);
        } finally {
            $this->removeTempTree($root);
        }
    }
}
