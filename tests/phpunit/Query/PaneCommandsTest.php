<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Git\GitProcessRunnerInterface;
use Knossos\Query\BlastRadiusService;
use Knossos\Query\ChurnService;
use Knossos\Query\PaneCommands;
use Knossos\Query\PathBetweenService;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;

use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * The architecture pane's wider reads and its one write: churn hotspots, a
 * component's blast radius in rings, the routes between two components, and
 * a note on a component, previewed until confirmed.
 */
final class PaneCommandsTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    /** @param list<string> $args */
    private function git(string $root, array $args): void
    {
        $this->runFixtureCommand(['git', '-C', $root, '-c', 'user.name=Knossos Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false', ...$args]);
    }

    /** The fixture with a test of the caller too, scanned again: the caller is then reached by a test. */
    private function withCallerTest(PDO $pdo, string $root): void
    {
        file_put_contents($root . '/tests/CallerTest.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Tests;\n\nuse App\\Caller;\n\nfinal class CallerTest\n{\n    public function testRuns(): string\n    {\n        return (new Caller())->run();\n    }\n}\n");
        (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
    }

    #[Group('query')]
    public function testChurnRanksFilesByCommitsTimesDependentsAndSaysWhenThereIsNoGit(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            assertSame('no-git', (new ChurnService($pdo))->churn($root)['status']);
            $this->runFixtureCommand(['git', 'init', '--quiet', $root]);
            $this->git($root, ['add', '.']);
            $this->git($root, ['commit', '--quiet', '-m', 'first']);
            // The greeter changes twice more, the caller once.
            foreach (['src/Core/Greeter.php', 'src/Core/Greeter.php', 'src/Edge/Caller.php'] as $n => $file) {
                file_put_contents($root . '/' . $file, (string) file_get_contents($root . '/' . $file) . "\n// {$n}\n");
                $this->git($root, ['commit', '--quiet', '-am', "change {$n}"]);
            }
            $churn = (new ChurnService($pdo))->churn($root);
            assertSame('ok', $churn['status']);
            assertSame([4, 30, false], [$churn['commits'], $churn['days'], $churn['truncated']]);
            assertSame(40, strlen((string) $churn['head']));
            // Greeter: 3 commits, 2 dependent files; Caller: 2 commits, nothing depends on it; the test: 1 commit, nothing.
            assertSame(
                [['src/Core/Greeter.php', 3, 2, 6, 'Core'], ['src/Edge/Caller.php', 2, 0, 0, 'Edge'], ['tests/GreeterTest.php', 1, 0, 0, 'namespace:App']],
                array_map(static fn(array $f): array => [$f['path'], $f['commits'], $f['dependents'], $f['score'], $f['boundary']], array_values(array_filter($churn['files'], static fn(array $f): bool => $f['path'] !== 'knossos.json' && $f['path'] !== 'composer.json'))),
            );
            assertSame('unscanned', (new ChurnService($pdo))->churn(sys_get_temp_dir())['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testALogTooLargeToReadWholeIsReadShorterAndSaidToBeCut(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            // A repository whose full window outruns git's output bound: only a shorter log can be read.
            $runner = new class implements GitProcessRunnerInterface {
                /** @var list<string> */
                public array $asked = [];

                public function run(array $command, int $timeoutMs, string $operation): string
                {
                    if (in_array('rev-parse', $command, true)) {
                        return str_repeat('a', 40) . "\n";
                    }
                    $count = (string) current(array_filter($command, static fn(string $arg): bool => str_starts_with($arg, '--max-count=')));
                    $this->asked[] = $count;
                    if ($count === '--max-count=' . ChurnService::COMMITS) {
                        throw new RuntimeException('Git churn output exceeded its configured byte limit.');
                    }
                    return "\0KNOSSOS_CHURN\x1f\0\nsrc/Core/Greeter.php\0\0KNOSSOS_CHURN\x1f\0\nsrc/Core/Greeter.php\0";
                }
            };
            $churn = (new ChurnService($pdo, $runner))->churn($root);
            assertSame(['ok', 2, true], [$churn['status'], $churn['commits'], $churn['truncated']]);
            assertSame('src/Core/Greeter.php', $churn['files'][0]['path']);
            assertSame(2, count($runner->asked));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * Without -z git C-quoted a path holding a double quote, so its churn was
     * counted under `"src/Core/we\"ird.php"`, a name the graph does not hold,
     * and the file never ranked; trim() also cut a real edge space.
     */
    #[Group('query')]
    public function testChurnCountsAPathGitWouldQuoteUnderItsRealName(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            file_put_contents($root . '/src/Core/we"ird.php', "<?php\n\ndeclare(strict_types=1);\n\nnamespace App\\Core;\n\nfinal class Weird\n{\n}\n");
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            $runner = new class implements GitProcessRunnerInterface {
                /** @var list<string> */
                public array $log = [];

                public function run(array $command, int $timeoutMs, string $operation): string
                {
                    if (in_array('rev-parse', $command, true)) {
                        return str_repeat('a', 40) . "\n";
                    }
                    $this->log = $command;

                    // The second commit names its file twice: a commit counts once per file.
                    return "\0KNOSSOS_CHURN\x1f\0\nsrc/Core/we\"ird.php\0src/Core/Greeter.php\0\0KNOSSOS_CHURN\x1f\0\nsrc/Core/we\"ird.php\0src/Core/we\"ird.php\0";
                }
            };
            $churn = (new ChurnService($pdo, $runner))->churn($root);
            assertSame(['ok', 2], [$churn['status'], $churn['commits']]);
            $commits = array_column($churn['files'], 'commits', 'path');
            assertSame([2, 1], [$commits['src/Core/we"ird.php'] ?? null, $commits['src/Core/Greeter.php'] ?? null]);
            assertSame(true, in_array('-z', $runner->log, true));
            assertSame(true, in_array('--since=' . ChurnService::DAYS . '.days.ago', $runner->log, true));
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testALogGitCannotPrintEvenShorterIsSaidToBeUnreadNeverAnEmptyWindow(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $runner = new class implements GitProcessRunnerInterface {
                public function run(array $command, int $timeoutMs, string $operation): string
                {
                    if (in_array('rev-parse', $command, true)) {
                        return str_repeat('a', 40) . "\n";
                    }
                    throw new RuntimeException('Git churn timed out.');
                }
            };
            $churn = (new ChurnService($pdo, $runner))->churn($root);
            assertSame(['unreadable', 0, []], [$churn['status'], $churn['commits'], $churn['files']]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testTheBlastRadiusCountsEachRingAndTheTestsThatReachIt(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $this->withCallerTest($pdo, $root);
            $rings = (new BlastRadiusService($pdo))->rings($root, 'App\\Greeter::greet');
            assertSame('ok', $rings['status']);
            assertSame(['greet', 'App\\Greeter::greet', 'Core'], [$rings['component']['name'], $rings['component']['canonical_name'], $rings['component']['boundary']]);
            [$one, $two, $far] = $rings['rings'];
            // One hop: the caller's method (a test reaches it); the tests are no members of a ring.
            assertSame([1, 1, 1], [$one['hop'], $one['count'], $one['tested']]);
            assertSame(['App\\Caller::run'], array_column($one['items'], 'canonical_name'));
            assertSame([true, 'Edge', 'src/Edge/Caller.php'], [$one['items'][0]['tested'], $one['items'][0]['boundary'], $one['items'][0]['path']]);
            assertSame([['path' => 'tests/CallerTest.php', 'hop' => 2]], $one['tests']['items']);
            assertSame([0, 0, 0], [$two['count'], $far['count'], $far['tests']['count']]);
            assertSame(false, $rings['truncated']);
            assertSame('not-found', (new BlastRadiusService($pdo))->rings($root, 'App\\Nope')['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testARouteIsFoundEitherWayAndAnUnknownEndIsNamed(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $routes = (new PathBetweenService($pdo))->routes($root, 'App\\Caller::run', 'App\\Greeter::greet');
            assertSame(['ok', false], [$routes['status'], $routes['reversed']]);
            assertSame(['run', 'greet'], array_column($routes['routes'][0]['nodes'], 'name'));
            assertSame(['Edge', 'Core'], array_column($routes['routes'][0]['nodes'], 'boundary'));
            assertSame(['calls', 'src/Edge/Caller.php', 11], [$routes['routes'][0]['hops'][0]['kind'], $routes['routes'][0]['hops'][0]['path'], $routes['routes'][0]['hops'][0]['line']]);
            // Picked the wrong way round: the ends as asked, and the route the other way, said so.
            $back = (new PathBetweenService($pdo))->routes($root, 'App\\Greeter::greet', 'App\\Caller::run');
            assertSame(['ok', true, 'App\\Greeter::greet', 'App\\Caller::run'], [$back['status'], $back['reversed'], $back['from']['canonical_name'], $back['to']['canonical_name']]);
            assertSame(['run', 'greet'], array_column($back['routes'][0]['nodes'], 'name'));
            $missing = (new PathBetweenService($pdo))->routes($root, 'App\\Caller::run', 'App\\Nope');
            assertSame(['not-found', 'to'], [$missing['status'], $missing['unresolved']]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testANoteIsPreviewedUntilConfirmedAndARefusalSaysWhy(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $queries = new PaneCommands($pdo);
            $ask = fn(array $options): array => $queries->answer('annotate', $root, static fn(string $name): ?string => $options[$name] ?? null, static fn(string $name): bool => isset($options[$name]));
            $preview = $ask(['component' => 'App\\Greeter', 'value' => 'the one place greetings are worded']);
            assertSame(['ok', false, 'upsert', 'note', 'App\\Greeter'], [$preview['status'], $preview['executed'], $preview['action'], $preview['kind'], $preview['component']]);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM annotations')->fetchColumn());
            $done = $ask(['component' => 'App\\Greeter', 'value' => 'the one place greetings are worded', 'execute' => '1']);
            assertSame([true, null], [$done['executed'], $done['previous']]);
            assertSame('the one place greetings are worded', (string) $pdo->query('SELECT value FROM annotations')->fetchColumn());
            // A note from the pane is the person's.
            assertSame('user', (string) $pdo->query('SELECT author FROM annotations')->fetchColumn());
            // A second note replaces the first, and says what it replaces.
            assertSame('the one place greetings are worded', $ask(['component' => 'App\\Greeter', 'value' => 'v2'])['previous']);
            $refused = $ask(['component' => 'App\\Greeter', 'kind' => 'opinion', 'value' => 'x']);
            assertSame('refused', $refused['status']);
            assertStringContainsString('kind must be one of', (string) $refused['reason']);
            assertSame('unscanned', $queries->answer('annotate', sys_get_temp_dir(), static fn(string $name): ?string => $name === 'component' ? 'X' : null, static fn(): bool => false)['status']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testThePaneRemovesAModelNoteWhenItNamesThatAuthor(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $queries = new PaneCommands($pdo);
            $ask = fn(array $options): array => $queries->answer('annotate', $root, static fn(string $name): ?string => $options[$name] ?? null, static fn(string $name): bool => isset($options[$name]));
            $project = (string) $pdo->query('SELECT id FROM projects')->fetchColumn();
            \Knossos\Query\ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries->upsertAnnotation($project, 'App\\Greeter', 'note', 'an agent found this', execute: true);
            $ask(['component' => 'App\\Greeter', 'value' => 'mine', 'execute' => '1']);
            assertSame(2, (int) $pdo->query('SELECT COUNT(*) FROM annotations')->fetchColumn());

            $ask(['component' => 'App\\Greeter', 'remove' => '1', 'author' => 'model', 'execute' => '1']);
            assertSame([['user', 'mine']], $pdo->query('SELECT author, value FROM annotations')->fetchAll(PDO::FETCH_NUM));
            // A note written in the pane is the person's: naming another author is refused.
            $refused = $ask(['component' => 'App\\Greeter', 'value' => 'x', 'author' => 'model', 'execute' => '1']);
            assertSame('refused', $refused['status']);
            assertStringContainsString('only a remove names an author', (string) $refused['reason']);
            // Without an author, the pane removes the person's own note.
            $ask(['component' => 'App\\Greeter', 'remove' => '1', 'execute' => '1']);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM annotations')->fetchColumn());
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testRankedDashboardPagesAreReplayableAndRequireTheSameAdmittedScan(): void
    {
        $dir = self::scratchPath('knossos-stale-pages');
        $root = $dir . '/app';
        mkdir($root, 0700, true);
        $allowed = getenv('KNOSSOS_ALLOWED_ROOTS');
        $rootsFile = getenv('KNOSSOS_ROOTS_FILE');
        putenv('KNOSSOS_ALLOWED_ROOTS=' . $root);
        putenv('KNOSSOS_ROOTS_FILE=' . $dir . '/roots.json');
        try {
            $db = $dir . '/graph.sqlite';
            $pdo = (new RuntimeFactory(self::repositoryRoot()))->database($db);
            $classes = array_map(static fn(int $i): string => sprintf('class Node%03d extends RootNode {}', $i), range(1, 120));
            file_put_contents($root . '/Nodes.php', "<?php class RootNode {}\n" . implode("\n", $classes));
            $scanner = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $scanner->scan($root);
            $pane = new PaneCommands($pdo, $db);
            $read = static fn(string $command, ?string $cursor = null): array => $pane->answer($command, $root, static fn(): ?string => $cursor, static fn(): bool => false, ['integer' => static fn(string $key, int $default): int => $default]);
            $first = $read('dashboard');
            assertSame(50, count($first['hubs']));
            foreach (['hubs', 'hotspots'] as $name) {
                $cursor = $first['pages'][$name];
                $rows = $first[$name];
                do {
                    $page = $read('pane-page', $cursor);
                    assertSame(['ok', $first['project_id'], $first['snapshot_id'], $name, count($rows), $cursor], [$page['status'], $page['project_id'], $page['snapshot_id'], $page['section'], $page['offset'], $page['cursor']]);
                    assertSame($page['rows'], $read('pane-page', $cursor)['rows']);
                    array_push($rows, ...$page['rows']);
                    $cursor = $page['next'];
                } while ($cursor !== null);
                assertSame(['RootNode', ...array_map(static fn(int $i): string => sprintf('Node%03d', $i), range(1, 120))], array_column($rows, 'name'));
                assertSame(1, $rows[120]['out_degree']);
                assertSame('Nodes.php', $rows[120]['path']);
            }
            $cursor = $first['pages']['hubs'];
            putenv('KNOSSOS_ALLOWED_ROOTS');
            assertSame('continuation_unavailable', $read('pane-page', $cursor)['reason']);
            assertSame(null, $read('dashboard')['pages']['hubs']);
            putenv('KNOSSOS_ALLOWED_ROOTS=' . $root);
            file_put_contents($root . '/Added.php', '<?php class Added extends RootNode {}');
            $scanner->scan($root);
            assertSame('continuation_unavailable', $read('pane-page', $first['pages']['hotspots'])['reason']);
        } finally {
            putenv($allowed === false ? 'KNOSSOS_ALLOWED_ROOTS' : 'KNOSSOS_ALLOWED_ROOTS=' . $allowed);
            putenv($rootsFile === false ? 'KNOSSOS_ROOTS_FILE' : 'KNOSSOS_ROOTS_FILE=' . $rootsFile);
            $this->removeTempTree($dir);
        }
    }

    #[Group('query')]
    public function testEachCommandNamesItsOptions(): void
    {
        assertSame(['cursor'], PaneCommands::options('pane-page'));
        assertSame(['component'], PaneCommands::options('blast-radius'));
        assertSame(['from', 'to'], PaneCommands::options('path-between'));
        assertSame(['component', 'kind', 'value', 'remove', 'author', 'execute'], PaneCommands::options('annotate'));
        assertSame([], PaneCommands::options('churn'));
        assertSame(['filter', 'text'], PaneCommands::options('notes'));
        assertSame(['component', 'value', 'execute'], PaneCommands::options('note-adopt'));
        assertSame(['component', 'to', 'kind', 'author', 'execute'], PaneCommands::options('note-move'));
        assertSame(['component', 'value', 'remove', 'execute'], PaneCommands::options('note-check'));
        assertSame(['component', 'execute'], PaneCommands::options('note-confirm'));
        assertSame(['fan-in-threshold', 'boundaries', 'progress'], PaneCommands::options('dashboard'));
        assertSame(['fan-in-threshold', 'boundaries'], PaneCommands::options('dashboard-stored'));
        assertSame(['files', 'policies', 'no-policies', 'since', 'reuse-scan'], PaneCommands::options('turn-brief'));
        assertSame([], PaneCommands::options('file-context'));
    }

    /**
     * Every command the mod calls is one row: the wrapper supports exactly
     * those, and a name that is none is refused rather than answered as a
     * dashboard, which the wrapper's catch-all arm used to do.
     */
    #[Group('query')]
    public function testAnUnknownCommandIsRefused(): void
    {
        assertSame(23, count(PaneCommands::commands()));
        $wrapper = new \Knossos\Cli\Command\BriefCommand();
        foreach (PaneCommands::commands() as $command) {
            assertSame(true, $wrapper->supports($command), $command);
        }
        assertSame(false, $wrapper->supports('dashboards'));
        assertSame('Unknown pane command dashboards.', captureThrows(static fn() => PaneCommands::options('dashboards'), \InvalidArgumentException::class)->getMessage());
        assertSame('Unknown pane command dashboards.', captureThrows(static fn() => PaneCommands::target('dashboards', []), \InvalidArgumentException::class)->getMessage());
        assertSame('Unknown pane command dashboards.', captureThrows(static fn() => (new PaneCommands(new PDO('sqlite::memory:')))->answer('dashboards', '/', static fn(): ?string => null, static fn(): bool => false), \InvalidArgumentException::class)->getMessage());
    }

    /** The positional shape each command reads: a path, a required file, or a path and a name. */
    #[Group('query')]
    public function testEachCommandReadsItsOwnPositionals(): void
    {
        assertSame(['/p', ''], PaneCommands::target('dashboard', ['/p']));
        assertSame([(string) getcwd(), ''], PaneCommands::target('churn', []));
        assertSame(['/p/a.php', ''], PaneCommands::target('file-context', ['/p/a.php']));
        assertSame('A file path is required.', captureThrows(static fn() => PaneCommands::target('file-detail', []), \InvalidArgumentException::class)->getMessage());
        assertSame(['/p', 'Greeter'], PaneCommands::target('component-detail', ['/p', 'Greeter']));
        assertSame([(string) getcwd(), 'Greeter'], PaneCommands::target('component-detail', ['Greeter']));
        assertSame('A component name is required.', captureThrows(static fn() => PaneCommands::target('component-detail', []), \InvalidArgumentException::class)->getMessage());
        assertSame('Too many arguments.', captureThrows(static fn() => PaneCommands::target('dashboard', ['/p', 'x']), \InvalidArgumentException::class)->getMessage());
    }

    /** The Notes tab's read and its three writes answer through the pane's command, as the wrapper calls them. */
    #[Group('query')]
    public function testTheNotesCommandsAnswerThroughThePane(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $queries = new PaneCommands($pdo);
            $ask = fn(string $command, array $options): array => $queries->answer($command, $root, static fn(string $name): ?string => $options[$name] ?? null, static fn(string $name): bool => isset($options[$name]));
            $project = (string) $pdo->query('SELECT id FROM projects')->fetchColumn();
            \Knossos\Query\ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries->upsertAnnotation($project, 'App\\Greeter', 'note', 'an agent found this', execute: true);
            \Knossos\Query\ArchitectureQueryService::forDatabase($pdo)->services()->annotationQueries->upsertAnnotation($project, 'App\\Gone', 'note', 'left behind', execute: true);

            $check = $ask('note-check', ['component' => 'App\\Greeter', 'value' => 'still right?', 'execute' => '1']);
            $adopt = $ask('note-adopt', ['component' => 'App\\Greeter', 'execute' => '1']);
            $move = $ask('note-move', ['component' => 'App\\Gone', 'to' => 'App\\Caller', 'author' => 'model', 'execute' => '1']);
            $notes = $ask('notes', ['filter' => 'all']);
            $confirm = $ask('note-confirm', ['component' => 'App\\Caller']);

            assertSame(['ok', 'ok', 'ok', 'ok'], [$check['status'], $adopt['status'], $move['status'], $confirm['status']]);
            assertSame(['confirm', false], [$confirm['action'], $confirm['executed']]);
            // The moved model note keeps what it was written against, which its new component's code does not match, so it reads stale.
            assertSame(['total' => 3, 'missing' => 0, 'stale' => 1, 'flagged' => 1], $notes['counts']);
            assertSame(['App\\Caller'], array_column($notes['groups']['stale'], 'component'));
            assertSame(['App\\Greeter', 'App\\Greeter'], array_column($notes['groups']['rest'], 'component'));
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** A note that meets a scan's lock answers with the code, so the pane keeps the typed text and says to retry. */
    #[Group('query')]
    public function testANoteThatMeetsABusyDatabasePassesItsCode(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [\Knossos\Tests\Phpunit\Support\BusyWriteStatement::class, []]);
            \Knossos\Tests\Phpunit\Support\BusyWriteStatement::$failOn = 'INSERT INTO annotations';
            $answer = (new PaneCommands($pdo))->answer('annotate', $root, static fn(string $name): ?string => ['component' => 'App\\Greeter', 'value' => 'typed'][$name] ?? null, static fn(string $name): bool => $name === 'execute');
            \Knossos\Tests\Phpunit\Support\BusyWriteStatement::$failOn = null;

            assertSame(['error', 'KNOSSOS_DATABASE_BUSY'], [$answer['status'], $answer['code']]);
            assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM annotations')->fetchColumn());
        } finally {
            \Knossos\Tests\Phpunit\Support\BusyWriteStatement::$failOn = null;
            $this->removeTempTree($root);
        }
    }
}
