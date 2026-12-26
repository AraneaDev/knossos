<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\Verdict;

use InvalidArgumentException;
use Knossos\Query\LedgeredScanner;
use Knossos\Query\PaneCommands;
use Knossos\Query\Verdict\SessionFindings;
use Knossos\Query\Verdict\SessionVerdictService;
use Knossos\Scan\ScanLedger;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** The verdict on a session from real scans: what it began with, and what it left. */
final class SessionVerdictServiceTest extends KnossosTestCase
{
    private const FIXTURE = 'turn-brief';

    #[Group('query')]
    public function testASessionIsJudgedAgainstWhatItBeganWith(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $rev = $this->committed($root);
            $start = (string) (new ScanLedger($pdo))->activeSnapshot($projectId);
            $began = self::verdict($pdo, $root, $start, $rev);
            self::assertSame(['ok', [], [], [], null], [$began['status'], $began['worse'], $began['better'], $began['reach'], $began['untested']]);
            self::assertIsInt($began['began']);

            file_put_contents($root . '/src/Core/Unused.php', "<?php\nnamespace App\\Core;\nfinal class Unused\n{\n    public function idle(): int\n    {\n        return 1;\n    }\n}\n");
            LedgeredScanner::local($pdo, self::repositoryRoot(), [(string) realpath($root)])->scan($root, new ScanOptions(mode: 'incremental'));
            $now = self::verdict($pdo, $root, $start, $rev);

            self::assertSame($began['began'], $now['began']);
            self::assertContains(['dead', 'new', 'src/Core/Unused.php'], array_map(static fn(array $l): array => [$l['type'], $l['change'], $l['path']], $now['worse']));
            self::assertSame(count($now['worse']), $now['totals']['worse']);
            self::assertSame(['src/Core/Unused.php'], array_values(array_unique(array_column($now['untested'], 'path'))));

            unlink($root . '/src/Core/Unused.php');
            LedgeredScanner::local($pdo, self::repositoryRoot(), [(string) realpath($root)])->scan($root, new ScanOptions(mode: 'incremental'));
            $back = self::verdict($pdo, $root, $start, $rev);
            self::assertSame([[], [], []], [$back['worse'], $back['better'], $back['untested']]);
        } finally {
            $this->removeTempTree($root);
        }
    }

    /** As the pane asks it: the snapshot is required and a plain id, and the answer says from when it counts. */
    #[Group('query')]
    public function testThePaneCommandNeedsTheSnapshotTheSessionBeganAt(): void
    {
        [$pdo, , $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $asked = static fn(array $options): array => (new PaneCommands($pdo, '', self::repositoryRoot()))->answer(
                'session-verdict',
                $root,
                static fn(string $name): ?string => $options[$name] ?? null,
                static fn(string $name): bool => false,
            );
            self::assertSame(['since', 'rev'], PaneCommands::options('session-verdict'));
            foreach ([[], ['since' => 'a b']] as $options) {
                try {
                    $asked($options);
                    self::fail('An answer without a start.');
                } catch (InvalidArgumentException) {
                }
            }
            $answer = $asked(['since' => 's1', 'rev' => 'abcdef1']);
            self::assertSame(['ok', 's1'], [$answer['status'], $answer['since']]);
            self::assertIsInt($answer['began']);
            self::assertSame('blob', $pdo->query('SELECT typeof(findings) FROM session_findings')->fetchColumn());
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testWithoutACommitTheUntestedFunctionsAreNotSaid(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture(self::FIXTURE);
        try {
            $start = (string) (new ScanLedger($pdo))->activeSnapshot($projectId);
            self::verdict($pdo, $root, $start, null);
            file_put_contents($root . '/src/Core/More.php', "<?php\nnamespace App\\Core;\nfinal class More {}\n");
            LedgeredScanner::local($pdo, self::repositoryRoot(), [(string) realpath($root)])->scan($root, new ScanOptions(mode: 'incremental'));

            self::assertNull(self::verdict($pdo, $root, $start, null)['untested']);
        } finally {
            $this->removeTempTree($root);
        }
    }

    #[Group('query')]
    public function testOnlyTheNewestSessionsAreKept(): void
    {
        [$pdo, , $ids] = $this->storeFixture();
        $kept = new SessionFindings($pdo);
        $none = ['dead' => [], 'cycles' => [], 'violations' => [], 'gods' => [], 'long' => [], 'dependents' => [], 'partial' => [], 'maybe' => [], 'settings' => []];
        for ($i = 0; $i <= SessionFindings::KEPT; ++$i) {
            $kept->keep($ids['project'], 'start-' . $i, 'scan', $none, 1000 + $i);
        }

        self::assertNull($kept->of($ids['project'], 'start-0'));
        self::assertSame($none, $kept->of($ids['project'], 'start-1')['findings'] ?? null);
        // Another version may judge the same code otherwise.
        $pdo->exec("UPDATE session_findings SET version = '0.0.1' WHERE start = 'start-2'");
        self::assertNull($kept->of($ids['project'], 'start-2'));
        $kept->keep($ids['project'], 'start-2', 'later', $none, 5000);
        self::assertSame('later', $kept->of($ids['project'], 'start-2')['scan_id'] ?? null);
        // Two processes keeping one start: the first is nearest to it.
        $kept->keep($ids['project'], 'start-3', 'later', $none, 5000);
        self::assertSame('scan', $kept->of($ids['project'], 'start-3')['scan_id'] ?? null);
    }

    /** @return array<string, mixed> */
    private static function verdict(PDO $pdo, string $root, string $start, ?string $rev): array
    {
        return (new SessionVerdictService($pdo))->verdict($root, $start, $rev);
    }

    private function committed(string $root): string
    {
        $git = ['git', '-C', $root, '-c', 'user.name=Knossos Test', '-c', 'user.email=test@example.test', '-c', 'commit.gpgsign=false'];
        $this->runFixtureCommand([...$git, 'init', '-q']);
        $this->runFixtureCommand([...$git, 'add', '.']);
        $this->runFixtureCommand([...$git, 'commit', '-q', '-m', 'start']);

        return trim((string) shell_exec('git -C ' . escapeshellarg($root) . ' rev-parse HEAD'));
    }
}
