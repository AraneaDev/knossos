<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\AnswerInputs;
use Knossos\Query\ArchitectureHealthQuery;
use Knossos\Query\DeadCodeCandidates;
use Knossos\Query\StoredAnswers;
use Knossos\Query\StoredHealth;
use Knossos\Result\ResultEnvelope;
use Knossos\Store\MigrationRunner;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The health answer the last scan prepared is the one a computation gives, and is dropped once it would not be. */
#[Group('query')]
final class StoredHealthTest extends KnossosTestCase
{
    /** @return array{0: GraphReads, 1: string, 2: StoredHealth} */
    private function scanned(): array
    {
        $pdo = new GraphReads('sqlite::memory:');
        $pdo->exec('PRAGMA foreign_keys = ON');
        (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();
        [, $repository, $ids] = $this->storeFixture(pdo: $pdo);
        $repository->completeScan($ids['project'], $ids['scan']);

        return [$pdo, $ids['project'], self::health($pdo)];
    }

    private static function health(PDO $pdo, ?ArchitectureHealthQuery $query = null): StoredHealth
    {
        return new StoredHealth($query ?? new ArchitectureHealthQuery($pdo), new AnswerInputs($pdo), new StoredAnswers($pdo));
    }

    public function testTheDefaultAnswerIsServedWithoutReadingTheGraph(): void
    {
        [$pdo, $project, $health] = $this->scanned();
        assertSame(false, $health->settled($project));
        assertSame(true, $health->warm($project));
        assertSame(true, $health->settled($project));

        $pdo->edgeReads = 0;
        $served = $health->answer($project);
        assertSame(0, $pdo->edgeReads);

        (new ArchitectureHealthQuery($pdo))->architectureHealth($project);
        self::assertGreaterThan(0, $pdo->edgeReads, 'the probe sees a computation');
        assertSame('complete', $served->answer?->state);
    }

    public function testAServedAnswerEqualsAComputedOne(): void
    {
        [$pdo, $project, $health] = $this->scanned();
        $health->warm($project);

        $computed = (new ArchitectureHealthQuery($pdo))->architectureHealth($project, timeoutMs: 4321, candidateTimeoutMs: 1234);

        self::assertEquals($computed, $health->answer($project, timeoutMs: 4321, candidateTimeoutMs: 1234));
        assertSame(4321, $computed->bounds['timeout_ms']);
        // By position, the way a tool call hands them over.
        self::assertEquals($computed, $health->answer($project, [], 'possible', 20, $computed->bounds['max_nodes'], $computed->bounds['max_edges'], 4321, false, false, 'possible', 0, 1234));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function otherOptions(): iterable
    {
        yield 'limit' => [['limit' => 5]];
        yield 'path prefix' => [['pathPrefix' => 'src']];
        yield 'candidate offset' => [['candidateOffset' => 1]];
        yield 'god class offset' => [['godClassOffset' => 1]];
        yield 'tests included' => [['includeTests' => true]];
        yield 'candidates only' => [['candidatesOnly' => true]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('otherOptions')]
    public function testOtherOptionsAreComputed(array $options): void
    {
        [$pdo, $project, $health] = $this->scanned();
        $health->warm($project);

        $pdo->edgeReads = 0;
        $answer = $health->answer($project, ...$options);

        self::assertGreaterThan(0, $pdo->edgeReads);
        self::assertEquals((new ArchitectureHealthQuery($pdo))->architectureHealth($project, ...$options), $answer);
        assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM stored_answers')->fetchColumn());
    }

    public function testAComputedDefaultAnswerIsKeptForTheNextQuestion(): void
    {
        [$pdo, $project, $health] = $this->scanned();
        $first = $health->answer($project);

        $pdo->edgeReads = 0;
        self::assertEquals($first, $health->answer($project));
        assertSame(0, $pdo->edgeReads);
    }

    public function testAMarkAddedAfterTheScanLeavesTheListAtOnce(): void
    {
        [$pdo, $project, $health] = $this->scanned();
        $health->warm($project);
        $names = static fn(ResultEnvelope $answer): array => array_column(array_column($answer->data['dead_code_candidates'], 'component'), 'canonical_name');
        $before = $names($health->answer($project));
        self::assertNotSame([], $before, 'the fixture has a candidate');

        $pdo->prepare("INSERT INTO annotations(project_id, canonical_name, kind, author, created_at, updated_at) VALUES (?, ?, 'intentional', 'user', '2026-01-01', '2026-01-01')")->execute([$project, $before[0]]);

        self::assertNotContains($before[0], $names($health->answer($project)));
    }

    public function testAnIncompleteAnswerIsNotStored(): void
    {
        [$pdo, $project] = $this->scanned();
        $now = 0;
        $late = static function () use (&$now): int {
            return $now += 120_000_000_000;
        };
        $health = self::health($pdo, new ArchitectureHealthQuery($pdo, $late, candidates: new DeadCodeCandidates($pdo, $late)));

        assertSame(false, $health->warm($project));
        self::assertNotSame('complete', $health->answer($project)->answer?->state);
        self::assertNotNull($health->stamp($project));

        // Computing it again gives the same until an input changes: the warmer leaves it, a question does not.
        assertSame(true, $health->settled($project));
        $pdo->edgeReads = 0;
        $health->answer($project);
        self::assertGreaterThan(0, $pdo->edgeReads);
        $pdo->exec("INSERT INTO annotations(project_id, canonical_name, kind, value, created_at, updated_at) VALUES ('$project', 'App\\Checkout', 'note', 'a fact', '2026-01-01', '2026-01-01')");
        assertSame(false, $health->settled($project));
    }

    /** The answer of a scan that was replaced while it was computed belongs to neither. */
    public function testAnInputThatChangesMeanwhileKeepsTheAnswerOut(): void
    {
        [$pdo, $project] = $this->scanned();
        $changing = static function () use ($pdo): int {
            $pdo->exec("INSERT OR IGNORE INTO annotations(project_id, canonical_name, kind, value, created_at, updated_at) SELECT id, 'App\\Checkout', 'note', 'meanwhile', '2026-01-01', '2026-01-01' FROM projects");

            return 0;
        };
        $health = self::health($pdo, new ArchitectureHealthQuery($pdo, $changing));

        assertSame(false, $health->warm($project));
        assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM stored_answers')->fetchColumn());
    }
}

/** Counts the statements that read the edges. */
final class GraphReads extends PDO
{
    public int $edgeReads = 0;

    public function __construct(string $dsn)
    {
        parent::__construct($dsn, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    /** @param array<int, mixed> $options */
    public function prepare(string $query, array $options = []): \PDOStatement|false
    {
        $this->edgeReads += preg_match('/\b(FROM|JOIN) edges\b/', $query);

        return parent::prepare($query, $options);
    }
}
