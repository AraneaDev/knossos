<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Closure;
use Knossos\Query\AnswerInputs;
use Knossos\Query\ArchitectureHealthQuery;
use Knossos\Query\StoredAnswers;
use Knossos\Runtime\Version;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** A finished answer comes back as it was, and only while nothing it depends on has changed. */
#[Group('query')]
final class StoredAnswersTest extends KnossosTestCase
{
    /** @return array{0: PDO, 1: string, 2: string} the database, the project and its root, a directory that exists */
    private function scanned(?PDO $pdo = null): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture(pdo: $pdo);
        $repository->completeScan($ids['project'], $ids['scan']);
        $root = $this->scratchDirectory('knossos-stored-answers');
        file_put_contents($root . '/knossos.json', '{"version": 1}');
        $pdo->prepare('UPDATE projects SET root_realpath = ?')->execute([$root]);
        $pdo->exec("INSERT INTO annotations(project_id, canonical_name, kind, value, author, created_at, updated_at) VALUES ('{$ids['project']}', 'App\\Kept', 'note', 'first', 'model', '2026-01-01', '2026-01-01')");

        return [$pdo, $ids['project'], $root];
    }

    public function testAStoredAnswerComesBackEqual(): void
    {
        [$pdo, $project] = $this->scanned();
        $envelope = (new ArchitectureHealthQuery($pdo))->architectureHealth($project);
        $store = new StoredAnswers($pdo);
        $store->put($project, 'health', 'default', 'stamp', $envelope);

        self::assertEquals($envelope, $store->get($project, 'health', 'default', 'stamp'));
    }

    public function testAnotherStampOrOtherOptionsIsAMiss(): void
    {
        [$pdo, $project] = $this->scanned();
        $store = new StoredAnswers($pdo);
        $store->put($project, 'health', 'default', 'stamp', ['rows' => 1]);

        assertSame(null, $store->get($project, 'health', 'default', 'other'));
        assertSame(null, $store->get($project, 'health', 'limit=5', 'stamp'));
        assertSame(null, $store->get($project, 'dashboard', 'default', 'stamp'));

        $store->put($project, 'health', 'default', 'newer', ['rows' => 2]);
        assertSame(null, $store->get($project, 'health', 'default', 'stamp'));
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM stored_answers')->fetchColumn());
    }

    /** @return iterable<string, array{Closure(PDO, string, string): mixed}> */
    public static function changes(): iterable
    {
        yield 'a new scan' => [static fn(PDO $pdo, string $project): mixed => $pdo->exec("INSERT INTO scans(id, project_id, mode, status, scanner_set_hash, started_at) SELECT 'scan-2', project_id, mode, status, scanner_set_hash, started_at FROM scans") && $pdo->exec("UPDATE projects SET active_scan_id = 'scan-2'")];
        yield 'a mark' => [static fn(PDO $pdo, string $project): mixed => $pdo->exec("INSERT INTO annotations(project_id, canonical_name, kind, author, created_at, updated_at) VALUES ('$project', 'App\\Checkout', 'intentional', 'user', '2026-01-01', '2026-01-01')")];
        yield 'an edited note' => [static fn(PDO $pdo, string $project): mixed => $pdo->exec("UPDATE annotations SET value = 'second'")];
        yield 'a removed note' => [static fn(PDO $pdo, string $project): mixed => $pdo->exec('DELETE FROM annotations')];
        yield 'an edited knossos.json' => [static fn(PDO $pdo, string $project, string $root): mixed => file_put_contents($root . '/knossos.json', '{"version": 1, "exclude": ["a"]}')];
        yield 'a removed knossos.json' => [static fn(PDO $pdo, string $project, string $root): mixed => unlink($root . '/knossos.json')];
        yield 'a knossos.jsonc beside it' => [static fn(PDO $pdo, string $project, string $root): mixed => file_put_contents($root . '/knossos.jsonc', '{}')];
        yield 'a budgets file' => [static fn(PDO $pdo, string $project, string $root): mixed => file_put_contents($root . '/maintainability-budgets.json', '{}')];
    }

    /** @param Closure(PDO, string, string): mixed $change */
    #[DataProvider('changes')]
    public function testEachInputChangesTheStamp(Closure $change): void
    {
        [$pdo, $project, $root] = $this->scanned();
        $inputs = new AnswerInputs($pdo);
        $before = $inputs->stamp($project);
        assertSame(64, strlen((string) $before));
        assertSame($before, $inputs->stamp($project), 'nothing changed');

        $change($pdo, $project, $root);

        assertNotSame($before, $inputs->stamp($project));
    }

    public function testAnotherVersionAndAnotherHistoryChangeTheStamp(): void
    {
        [$pdo, $project] = $this->scanned();
        $stamp = static fn(string $version, ?string $history): ?string => (new AnswerInputs($pdo, static fn(): ?string => $history, $version))->stamp($project);

        assertSame($stamp(Version::CURRENT, null), (new AnswerInputs($pdo))->stamp($project));
        assertNotSame($stamp(Version::CURRENT, null), $stamp('0.0.1', null));
        assertNotSame($stamp(Version::CURRENT, 'one'), $stamp(Version::CURRENT, 'two'));
        assertNotSame($stamp(Version::CURRENT, 'one'), $stamp(Version::CURRENT, null));
    }

    public function testAProjectWithoutAnActiveScanHasNoStamp(): void
    {
        [$pdo, $project] = $this->scanned();
        $pdo->exec('UPDATE projects SET active_scan_id = NULL');

        assertSame(null, (new AnswerInputs($pdo))->stamp($project));
        assertSame(null, (new AnswerInputs($pdo))->stamp('no-such-project'));
    }

    public function testALockedDatabaseDropsTheStoreWithoutWaiting(): void
    {
        $path = $this->scratchDirectory('knossos-stored-locked') . '/graph.sqlite';
        $pdo = SqliteConnection::open($path);
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        [, $project] = $this->scanned($pdo);
        $store = new StoredAnswers($pdo);
        $store->put($project, 'health', 'default', 'stamp', ['older']);
        $writer = SqliteConnection::open($path);
        $writer->exec('BEGIN IMMEDIATE');

        $started = hrtime(true);
        $store->put($project, 'health', 'default', 'stamp', ['newer']);
        $took = (hrtime(true) - $started) / 1_000_000;
        $writer->exec('ROLLBACK');

        assertSame(['older'], $store->get($project, 'health', 'default', 'stamp'));
        self::assertLessThan(100, $took, "took $took ms");
    }

    public function testAPayloadThisCodeCannotReadIsAMiss(): void
    {
        [$pdo, $project] = $this->scanned();
        $store = new StoredAnswers($pdo);
        foreach (['not serialized', serialize(new \ArrayObject([1])), serialize(['deep' => new \ArrayObject([1])])] as $payload) {
            $store->put($project, 'health', 'default', 'stamp', ['fine']);
            $pdo->prepare('UPDATE stored_answers SET payload = ?')->execute([$payload]);
            assertSame(null, $store->get($project, 'health', 'default', 'stamp'));
        }
    }
}
