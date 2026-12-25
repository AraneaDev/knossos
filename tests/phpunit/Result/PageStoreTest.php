<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Result;

use Knossos\Cancellation\WorkBudget;
use Knossos\Result\Answer;
use Knossos\Result\PageScope;
use Knossos\Result\PageStore;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

final class PageStoreTest extends KnossosTestCase
{
    private const PROJECT = ['id' => 'p', 'root_realpath' => '/repo', 'active_scan_id' => 'scan'];
    private const ROWS = [
        ['path' => 'z', 'distance' => 1, 'via' => ['C']],
        ['path' => 'b', 'distance' => 1, 'via' => ['C']],
        ['path' => 'a', 'distance' => 1, 'via' => ['D']],
    ];

    private function scope(string $project = 'p'): PageScope
    {
        return new PageScope('/repo', $project, 'scan', PageScope::digest('test_impact', ['files' => ['x']]), 'test_files', Answer::partial('depth_horizon'));
    }

    public function testStableReplayAndExpiry(): void
    {
        $now = 100;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $path = self::scratchPath();
        $writer = new PageStore($path, $clock);
        $reader = new PageStore($path, $clock);
        $scope = $this->scope();
        $cursor = $writer->put($scope, self::ROWS, 1);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $cursor);
        self::assertNotSame($cursor, $writer->put($scope, self::ROWS, 1));
        $now += 599;
        self::assertEquals($scope, $reader->resolve(self::PROJECT, $cursor));
        $page = $reader->read($scope, $cursor, 10);
        self::assertSame(['rows' => array_slice(self::ROWS, 1), 'legends' => [], 'offset' => 1, 'total' => 3], $page);
        self::assertSame($page, $writer->read($scope, $cursor, 10));
        self::assertNull($reader->advance($scope, $cursor, 0));
        $next = $reader->advance($scope, $cursor, 1);
        self::assertNotNull($next);
        self::assertSame($next, $writer->advance($scope, $cursor, 1));
        self::assertSame([self::ROWS[2]], $writer->read($scope, $next, 1)['rows']);
        self::assertNull($reader->advance($scope, $next, 1));
        ++$now;
        self::assertSame([], $reader->read($scope, $cursor, 10));
        self::assertNull($reader->resolve(self::PROJECT, $next));
        self::assertNull($writer->advance($scope, $cursor, 1));
    }

    public function testScopeIsBoundToOneQueryAndAuthorizedSnapshot(): void
    {
        $store = new PageStore(self::scratchPath());
        $scope = $this->scope();
        $cursor = $store->put($scope, self::ROWS, 0);
        self::assertNotNull($cursor);
        foreach (array_keys(self::PROJECT) as $key) {
            self::assertNull($store->resolve([$key => 'other'] + self::PROJECT, $cursor));
        }
        self::assertNull($store->resolve(self::PROJECT, $cursor, 'new'));
        self::assertNull($store->resolve(self::PROJECT, strrev($cursor)));
        self::assertSame([], $store->read($this->scope('other'), $cursor, 1));
        foreach (['queryDigest' => str_repeat('a', 64), 'section' => 'other', 'historyGeneration' => 'new', 'snapshotId' => 'other', 'root' => '/other'] as $key => $value) {
            $other = new PageScope(...([$key => $value] + get_object_vars($scope)));
            self::assertSame([], $store->read($other, $cursor, 1));
            self::assertNull($store->advance($other, $cursor, 1));
        }
        self::assertSame(PageScope::digest('tool', ['b' => 2, 'a' => ['x' => 1, 'y' => 2]]), PageScope::digest('tool', ['a' => ['y' => 2, 'x' => 1], 'b' => 2]));
        self::assertNotSame(PageScope::digest('tool', ['a', 'b']), PageScope::digest('tool', ['b', 'a']));
    }

    public function testNestedVerdictAndOperationSurviveWithoutRequestArguments(): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = new PageScope('/repo', 'p', 'scan', PageScope::digest('review_diff', ['token' => 'SECRET']), 'change.test_files', Answer::partial('time_limit'), 'generation', 'review_diff', Answer::complete());
        $cursor = $store->put($scope, self::ROWS, 0);
        self::assertNotNull($cursor);
        self::assertNull($store->resolve(self::PROJECT, $cursor));
        self::assertEquals($scope, $store->resolve(self::PROJECT, $cursor, 'generation'));
        self::assertStringNotContainsString('SECRET', file_get_contents($path));
        self::assertNull($store->put($scope, self::ROWS, -1));
        self::assertNull($store->put($scope, self::ROWS, count(self::ROWS)));
        self::assertSame([], $store->read($scope, $cursor, 0));
        self::assertNull($store->advance($scope, $cursor, -1));
    }

    public function testOnlySafeProjectionsAndReferencedLegendsReachDisk(): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = $this->scope();
        $legends = ['component_legend' => ['C' => ['kind' => 'class', 'boundaries' => ['b']]], 'boundary_legend' => ['b' => ['name' => 'src', 'source' => 'inferred']]];
        $withExtra = $legends;
        $withExtra['component_legend']['SECRET'] = ['kind' => 'class'];
        $cursor = $store->put($scope, self::ROWS, 1, $withExtra);
        self::assertNotNull($cursor);
        self::assertSame($legends, $store->read($scope, $cursor, 1)['legends']);
        $unsafe = new PageScope(...(['section' => 'source_excerpt'] + get_object_vars($scope)));
        self::assertNull($store->put($unsafe, ['SECRET'], 0));
        self::assertNull($store->put($unsafe, [['SECRET']], 0));
        self::assertNull($store->put($scope, [['path' => 'a', 'name' => ['SECRET']]], 0));
        foreach (['source', 'source_excerpt', 'body', 'attributes', 'credentials', 'authorization', 'token', 'unknown'] as $field) {
            self::assertNull($store->put($scope, [['path' => 'x', $field => 'SECRET']], 0));
            self::assertNull($store->put($scope, [['path' => 'x', 'via' => [[$field => 'SECRET']]]], 0));
        }
        self::assertNull($store->put($scope, [['path' => ['body' => 'SECRET']]], 0));
        self::assertNull($store->put($scope, self::ROWS, 1, ['component_legend' => ['C' => ['name' => 'SECRET']]]));
        self::assertNull($store->put($scope, self::ROWS, 1, ['meta' => ['headers' => ['authorization' => 'SECRET']]]));
        self::assertNull($store->put($scope, self::ROWS, 1, ['boundary_legend' => ['C' => ['source' => 'SECRET']]]));
        self::assertNull($store->put($scope, self::ROWS, 1, ['component_legend' => ['C' => ['attributes' => ['body' => 'SECRET']]]]));
        $legends['component_legend']['C']['signature'] = 'SECRET';
        self::assertNull($store->put($scope, self::ROWS, 1, $legends));
        self::assertStringNotContainsString('SECRET', file_get_contents($path));
    }

    public function testNestedFieldsAcceptOnlyTheirOwnRecordShapes(): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = $this->scope();
        $row = ['path' => 'abc', 'evidence' => [['path' => 'src/Example.php', 'start_line' => 1, 'end_line' => null]]];
        $cursor = $store->put($scope, [$row], 0);
        self::assertNotNull($cursor);
        self::assertSame([$row], $store->read($scope, $cursor, 1)['rows']);
        $text = '<?php echo 123;';
        foreach (['evidence', 'node', 'component', 'target', 'location', 'items', 'edges', 'nodes', 'via', 'members', 'roles', 'boundaries', 'files'] as $field) {
            foreach ([$text, [$text], [[$text]]] as $raw) {
                self::assertNull($store->put($scope, [[$field => $raw, 'path' => 'abc']], 0), $field);
            }
        }
        self::assertNull($store->put($scope, [['credentials' => []]], 0));
        self::assertNull($store->put($scope, [['roles' => ['Bearer SECRET']]], 0));
        $citations = new PageScope(...(['section' => 'evidence'] + get_object_vars($scope)));
        self::assertNull($store->put($citations, [['name' => 'arbitrary']], 0));
        self::assertNotNull($store->put($citations, $row['evidence'], 0));
        foreach (['not a citation', ['name' => 'arbitrary'], ['path' => 'a', 'body' => $text], ['path' => $text]] as $invalid) {
            self::assertNull($store->put($scope, [['evidence' => [$invalid]]], 0));
        }
        foreach (['evidence' => [$text], 'roles' => [$text], 'boundaries' => [[$text]], 'path' => 'extra'] as $field => $value) {
            $legend = ['C' => ['kind' => 'class', $field => $value]];
            self::assertNull($store->put($scope, self::ROWS, 0, ['component_legend' => $legend]));
        }
        self::assertNull($store->put($scope, self::ROWS, 0, ['boundary_legend' => ['C' => ['source' => 'explicit', 'name' => $text]]]));
        self::assertStringNotContainsString($text, file_get_contents($path));
    }

    public function testOversizedEscapedValuesCannotExhaustTheFirstAnswerProcess(): void
    {
        $script = <<<'CODE'
            require $argv[1];
            $store = new Knossos\Result\PageStore($argv[2]);
            $scope = new Knossos\Result\PageScope('/repo', 'p', 's', str_repeat('a', 64), 'files', Knossos\Result\Answer::complete());
            $large = str_repeat("\x01", 24 * 1024 * 1024);
            $many = array_fill(0, 16384, str_repeat('a', 4096));
            foreach ([
                [[$large], []],
                [[['path' => 'a', 'via' => [$large]]], []],
                [[['path' => 'a', 'via' => $many]], []],
                [['a'], ['component_legend' => ['a' => ['kind' => 'class', 'roles' => $many]]]],
                [['a'], ['boundary_legend' => ['a' => ['source' => 'explicit', 'name' => $large]]]],
            ] as [$rows, $legends]) {
                if ($store->put($scope, $rows, 0, $legends) !== null) {
                    exit(1);
                }
            }
            echo 'first answer';
            CODE;
        $command = [PHP_BINARY, '-d', 'memory_limit=128M', '-r', $script, self::repositoryRoot() . '/vendor/autoload.php', self::scratchPath()];
        exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $output, $status);
        self::assertSame(0, $status, implode("\n", $output));
        self::assertSame(['first answer'], $output);
    }

    public function testEvictionIsPerProjectOldestFirstAndInvalidatesEveryOffset(): void
    {
        $store = new PageStore(self::scratchPath(), static fn(): int => 100);
        $scope = $this->scope();
        $other = $this->scope('other');
        $independent = $store->put($other, self::ROWS, 1);
        $old = $store->put($scope, self::ROWS, 0);
        $child = $store->advance($scope, $old, 1);
        $recent = $store->put($scope, self::ROWS, 0);
        $rows = array_fill(0, 512, ['path' => str_repeat('x', 65536)]);
        self::assertNull($store->put($scope, $rows, 0));
        self::assertNotNull($store->resolve(self::PROJECT, $old));
        array_pop($rows);
        $large = $store->put($scope, $rows, 0);
        self::assertNotNull($large);
        self::assertNotNull($store->resolve(self::PROJECT, $old));
        // Fill the remaining bytes exactly after evicting the oldest list.
        $overhead = strlen($scope->encode()) + 2;
        $recentBytes = $overhead + array_sum(array_map(static fn(array $row): int => strlen(json_encode($row)), self::ROWS));
        $remaining = 65536 - 512 * strlen('{"path":""}') - 2 * $overhead - $recentBytes;
        self::assertNotNull($store->put($scope, [['path' => str_repeat('x', $remaining)]], 0));
        self::assertNull($store->resolve(self::PROJECT, $old));
        self::assertNull($store->resolve(self::PROJECT, $child));
        self::assertNotNull($store->resolve(self::PROJECT, $recent));
        self::assertNotNull($store->resolve(self::PROJECT, $large));
        self::assertNotEmpty($store->read($other, $independent, 1));
    }

    public function testUnavailableOrContendedSidecarIsAnImmediateMiss(): void
    {
        $path = self::scratchPath();
        $scope = $this->scope();
        $store = new PageStore($path);
        $cursor = $store->put($scope, self::ROWS, 1);
        $lock = new PDO('sqlite:' . $path);
        $lock->exec('BEGIN EXCLUSIVE');
        $start = microtime(true);
        self::assertNull($store->put($scope, self::ROWS, 1));
        self::assertSame([], $store->read($scope, $cursor, 2));
        self::assertLessThan(1, microtime(true) - $start);
        $lock->exec('ROLLBACK');
        self::assertNotEmpty($store->read($scope, $cursor, 2));
        self::assertNull((new PageStore(self::scratchDirectory()))->put($scope, self::ROWS, 1));
    }

    public function testNonPrivateOrLinkedSidecarCannotIssueOrRedeemHandles(): void
    {
        $path = self::scratchPath();
        $scope = $this->scope();
        $owner = new PageStore($path);
        $cursor = $owner->put($scope, self::ROWS, 0);
        self::assertNotNull($cursor);
        $link = self::scratchPath();
        symlink($path, $link);
        $before = file_get_contents($path);
        foreach ([$link, $path] as $location) {
            if ($location === $path) {
                chmod($path, 0640);
            }
            $store = new PageStore($location);
            self::assertNull($store->put($scope, self::ROWS, 1));
            self::assertNull($store->resolve(self::PROJECT, $cursor));
            self::assertSame([], $store->read($scope, $cursor, 1));
            self::assertNull($store->advance($scope, $cursor, 1));
            self::assertSame($before, file_get_contents($path));
        }
        chmod($path, 0600);
        self::assertSame(self::ROWS, $owner->read($scope, $cursor, 3)['rows']);
    }

    public function testMissingRankDoesNotReturnAReorderedPartialPage(): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = $this->scope();
        $cursor = $store->put($scope, self::ROWS, 0);
        self::assertNotNull($cursor);
        (new PDO('sqlite:' . $path))->exec('DELETE FROM ranked WHERE position = 1');
        self::assertSame([], $store->read($scope, $cursor, 3));
    }

    public function testDeadlineReachedDuringFinalProjectionDoesNotCreateStorage(): void
    {
        $path = self::scratchPath();
        $now = 0;
        $budget = WorkBudget::start(10, static function () use (&$now): int {
            return $now;
        });
        $project = static function (array $row) use (&$now): array {
            $now = 10_000_000;
            return $row;
        };
        $store = new PageStore($path);
        self::assertNull($store->put($this->scope(), self::ROWS, 2, projectRow: $project, budget: $budget));
        self::assertSame(10_000_000, $now);
        self::assertFileDoesNotExist($path);
    }

    public function testHistoryFieldsAndComponentDescriptorsRejectUnrecognizedText(): void
    {
        $path = self::scratchPath();
        $store = new PageStore($path);
        $scope = new PageScope(...(['section' => 'risk_ranking'] + get_object_vars($this->scope())));
        $row = ['change_signals' => ['reason' => 'history_excluded'], 'history_reasons' => ['shallow', 'window_limit'], 'components' => [['id' => 'A'], 'B']];
        $cursor = $store->put($scope, [$row, ['components' => 2]], 0);
        self::assertNotNull($cursor);
        self::assertSame([$row, ['components' => 2]], $store->read($scope, $cursor, 2)['rows']);
        foreach ([['change_signals' => ['reason' => 'PRIVATE']], ['history_reasons' => ['PRIVATE']], ['components' => [['signature' => 'PRIVATE']]]] as $bad) {
            self::assertNull($store->put($scope, [$bad + $row], 0));
        }
        foreach (["bad\nkey" => ['kind' => 'class'], 'A' => ['kind' => str_repeat('x', 350000)]] as $key => $legend) {
            self::assertNull($store->put($scope, [$row], 0, ['component_legend' => [$key => $legend]]));
        }
        self::assertStringNotContainsString('PRIVATE', file_get_contents($path));
    }

    public function testFactoryUsesGraphLocationAndDisablesEphemeralStores(): void
    {
        $factory = new RuntimeFactory(self::repositoryRoot());
        $graph = self::scratchPath();
        $store = $factory->pageStore(new PDO('sqlite:' . $graph));
        self::assertFileDoesNotExist($graph . '.pages.sqlite');
        self::assertNotNull($store->put($this->scope(), self::ROWS, 0));
        self::assertFileExists($graph . '.pages.sqlite');
        self::assertSame(0600, fileperms($graph . '.pages.sqlite') & 0777);
        self::assertNull($factory->pageStore(new PDO('sqlite::memory:'))->put($this->scope(), self::ROWS, 0));
    }
}
