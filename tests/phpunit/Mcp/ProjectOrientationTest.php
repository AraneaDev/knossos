<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Mcp;

use Knossos\Mcp\McpServerAssembly;
use Knossos\Query\SessionBriefService;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootException;
use Knossos\Scan\ProjectScanService;
use Knossos\Store\SqliteGraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** A graph belongs to a checkout, even when every checkout has the same name. */
#[Group('mcp')]
final class ProjectOrientationTest extends KnossosTestCase
{
    /** A common parent must ask for a choice. Exact and nearest roots win before pagination. */
    public function testAmbiguityRequiresSelection(): void
    {
        $base = self::scratchDirectory();
        $a = $base . '/a/shop';
        $b = $base . '/b/shop';
        $nested = $a . '/apps/shop';
        mkdir($a . '/src', 0o755, true);
        file_put_contents($a . '/src/Example.php', '<?php class Example {}');
        $git = ['git', '-C', $a, '-c', 'user.name=Fixture', '-c', 'user.email=test@example.invalid'];
        $this->runFixtureCommand([...$git, 'init', '-q']);
        $this->runFixtureCommand([...$git, 'add', '.']);
        $this->runFixtureCommand([...$git, 'commit', '-qm', 'initial']);
        $this->runFixtureCommand([...$git, 'worktree', 'add', '--detach', $b, 'HEAD']);
        mkdir($nested . '/src', 0o755, true);
        file_put_contents($nested . '/src/Item.php', '<?php class Item {}');
        $pdo = $this->freshTestDatabase();
        $scanner = new ProjectScanService($pdo, self::repositoryRoot(), [$base]);
        $ids = [];
        foreach ([$a, $b, $nested] as $path) {
            $ids[$path] = $scanner->scan($path)->projectId;
        }
        $tools = (new McpServerAssembly($pdo, $base . '/no-worker', ':memory:', new AllowedRoots([$base])))->tools;
        $brief = (new SessionBriefService($pdo))->brief($base);
        self::assertStringContainsString('Choose', $brief);
        self::assertStringNotContainsString('scan_project', $brief);
        $choice = $tools->call('list_projects', ['path' => $base, 'include_roots' => true]);
        self::assertSame('ambiguous', $choice->data['selection']);
        self::assertSame([], $choice->data['projects']);
        self::assertStringContainsString('choose', strtolower($choice->summary));
        self::assertStringNotContainsString('scan_project', json_encode($choice->nextSteps, JSON_THROW_ON_ERROR));
        foreach ($ids as $root => $id) {
            foreach ([$root, $root . '/src'] as $path) {
                $answer = $tools->call('list_projects', ['path' => $path, 'limit' => 1]);
                self::assertSame($path === $root ? 'exact' : 'ancestor', $answer->data['selection']);
                self::assertSame([$id], array_column($answer->data['projects'], 'id'));
                self::assertStringNotContainsString($base, json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            }
            $shown = $tools->call('list_projects', ['path' => $root, 'include_roots' => true]);
            self::assertSame([$root], array_column($shown->data['projects'], 'root'));
        }
    }

    /** A denied alias or parent cannot leak an unrelated root. Offline inventory stays available. */
    public function testBothTheInputAndSelectedRootNeedPermission(): void
    {
        $base = self::scratchDirectory();
        mkdir($base . '/sub');
        symlink($base, $base . '/sub/escape');
        $pdo = $this->freshTestDatabase();
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$base]))->scan($base)->projectId;
        $tools = (new McpServerAssembly($pdo, self::repositoryRoot(), ':memory:', new AllowedRoots([$base . '/sub'])))->tools;
        self::assertSame([$id], array_column($tools->call('list_projects', [])->data['projects'], 'id'));
        $missing = $tools->call('list_projects', ['path' => $base . '/sub', 'include_roots' => true]);
        self::assertSame('missing', $missing->data['selection']);
        self::assertSame([], $missing->data['projects']);
        self::assertStringContainsString('scan_project', json_encode($missing->nextSteps, JSON_THROW_ON_ERROR));
        try {
            $tools->call('list_projects', ['path' => $base . '/sub/escape']);
            self::fail('A symlink cannot widen an allowed root.');
        } catch (RootException $error) {
            self::assertStringNotContainsString($base, $error->getMessage());
        }
    }

    /** A missing linked graph must never inherit the outer graph, including on the local CLI. */
    public function testUnscannedWorktreeAndCliFallback(): void
    {
        $base = self::scratchDirectory();
        $pdo = $this->freshTestDatabase();
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$base]))->scan($base)->projectId;
        $child = $base . '/linked';
        mkdir($child);
        file_put_contents($child . '/.git', "gitdir: ../.git/worktrees/linked\n");
        $tools = (new McpServerAssembly($pdo, $base . '/no-worker', ':memory:', new AllowedRoots([$base])))->tools;
        $db = self::scratchPath() . '.sqlite';
        $pdo->exec('VACUUM INTO ' . $pdo->quote($db));
        foreach ([$base, $child] as $path) {
            [$exit, $text] = $this->runFixtureCommandOutput([PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'session-brief', $path, '--db=' . $db]);
            self::assertSame(0, $exit);
            self::assertStringContainsString($path === $base ? $id : 'NOT SCANNED', $text);
        }
        self::assertSame([], $tools->call('list_projects', ['path' => $child])->data['projects']);
    }

    /** A registered checkout can have no snapshot when its first scan never finished. */
    public function testKnownRootWithoutGraphOffersAnAuthorizedScan(): void
    {
        $root = self::scratchDirectory();
        $pdo = $this->freshTestDatabase();
        $id = StableId::project($root);
        $store = new SqliteGraphRepository($pdo);
        $store->saveProject($id, 'shop', $root);
        $server = new McpServerAssembly($pdo, $root . '/no-worker', ':memory:', new AllowedRoots([$root]));
        $answer = $server->tools->call('list_projects', ['path' => $root]);
        self::assertSame('unscanned', $answer->data['projects'][0]['freshness']);
        self::assertStringContainsString('scan_project', json_encode($answer->nextSteps, JSON_THROW_ON_ERROR));
        $text = $server->resources()->read("knossos://{$id}/brief")['contents'][0]['text'];
        self::assertStringContainsString('MISSING', $text);
        self::assertStringContainsString('permission', $text);

        $store->createScan(StableId::scan($id, 'first'), $id, 'full', hash('sha256', 'scanner-set'));
        $running = $server->tools->call('list_projects', ['path' => $root]);
        self::assertStringContainsString('Wait', $running->nextSteps[0]['why']);
        self::assertStringNotContainsString('scan_project', $running->nextSteps[0]['why']);
        $this->assertRunningBrief($server, $id, $root, 'MISSING');
    }

    /** A rescan preserves the previous snapshot, but should never suggest a concurrent scan. */
    public function testBriefWaitsForRefreshOfAnExistingGraph(): void
    {
        $root = self::scratchDirectory();
        $pdo = $this->freshTestDatabase();
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
        (new SqliteGraphRepository($pdo))->createScan(StableId::scan($id, 'second'), $id, 'full', hash('sha256', 'scanner-set'));
        $server = new McpServerAssembly($pdo, $root . '/no-worker', ':memory:', new AllowedRoots([$root]));
        $this->assertRunningBrief($server, $id, $root, 'STALE');
    }

    /** Both MCP and the CLI hook direct clients to wait on the running attempt. */
    private function assertRunningBrief(McpServerAssembly $server, string $id, string $root, string $freshness): void
    {
        $text = $server->resources()->read("knossos://{$id}/brief")['contents'][0]['text'];
        self::assertStringContainsString($freshness, $text);
        $local = $server->queries->services()->sessionBrief(null)->brief($root);
        foreach ([$text, $local] as $brief) {
            self::assertStringContainsString('Wait', $brief);
            self::assertStringContainsString('running scan', $brief);
            self::assertStringNotContainsString('scan_project', $brief);
        }
    }

    /** Only the admitted checkout contributes live constraints and drift to the brief. */
    public function testBriefReportsConstraintsAndFreshnessWithoutDisclosingRoots(): void
    {
        $root = self::scratchDirectory();
        file_put_contents($root . '/Example.php', '<?php class Example {}');
        file_put_contents($root . '/package.json', '{"scripts":{"verify-shop":"test"}}');
        $pdo = $this->freshTestDatabase();
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
        unlink($root . '/Example.php');
        foreach ([[$root], []] as $roots) {
            $server = new McpServerAssembly($pdo, $root . '/no-worker', ':memory:', new AllowedRoots($roots));
            $text = $server->resources()->read("knossos://{$id}/brief")['contents'][0]['text'];
            self::assertStringContainsString($id, $text);
            self::assertStringNotContainsString($root, $text);
            self::assertStringContainsString($roots === [] ? 'UNVERIFIED' : 'STALE', $text);
            self::assertSame($roots !== [], str_contains($text, 'verify-shop'));
            self::assertStringContainsString('Snapshot only', $text);
            self::assertStringContainsString($roots === [] ? 'local' : 'permission', $text);
        }
    }
}
