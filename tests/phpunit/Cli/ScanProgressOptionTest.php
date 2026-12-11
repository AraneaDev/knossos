<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * `knossos scan --progress` and `knossos rescan --progress`, run as the
 * wrapper runs them: stderr carries one JSON progress event per line, in
 * stage order, with each language's parse count reaching its total, and
 * stdout carries the same single result it carries without the option.
 */
#[Group('cli')]
#[Group('scan-progress')]
final class ScanProgressOptionTest extends KnossosTestCase
{
    private const STAGES = ['discover', 'plan', 'parse', 'reconcile', 'commit', 'done'];

    /** @var list<string> */
    private array $databases = [];

    protected function tearDown(): void
    {
        foreach ($this->databases as $path) {
            foreach ([$path, $path . '-shm', $path . '-wal'] as $candidate) {
                if (is_file($candidate)) {
                    unlink($candidate);
                }
            }
        }
    }

    public function testAScanWithProgressReportsEveryStageInOrderAndCountsEveryFile(): void
    {
        [$exit, $stdout, $stderr] = $this->knossos(['scan', $this->fixture(), '--db=' . $this->database(), '--json', '--progress']);

        assertSame(0, $exit);
        $events = self::events($stderr);
        assertSame(self::STAGES, self::stagesInOrder($events));
        assertSame('done', $events[count($events) - 1]['stage']);
        assertSame(['php' => [1, 1], 'typescript' => [2, 2]], self::lastCounts($events));
        self::assertCountsNeverRunBackwards($events);
        assertSame(1, substr_count($stdout, "\n"));
    }

    public function testTheResultIsTheSameWithAndWithoutProgress(): void
    {
        [, $plain, $quiet] = $this->knossos(['scan', $this->fixture(), '--db=' . $this->database(), '--json']);
        [, $reported] = $this->knossos(['scan', $this->fixture(), '--db=' . $this->database(), '--json', '--progress']);

        assertSame('', $quiet);
        assertSame(self::stable($plain), self::stable($reported));
    }

    public function testARescanWithProgressReportsItsStagesAndKeepsItsResult(): void
    {
        $database = $this->database();
        $this->knossos(['scan', $this->fixture(), '--db=' . $database, '--json']);

        [$exit, $stdout, $stderr] = $this->knossos(['rescan', $this->fixture(), '--db=' . $database, '--json', '--progress']);
        [, $plain, $quiet] = $this->knossos(['rescan', $this->fixture(), '--db=' . $database, '--json']);

        assertSame(0, $exit);
        $events = self::events($stderr);
        $stages = self::stagesInOrder($events);
        assertSame(['discover', 'plan', 'parse', 'reconcile', 'done'], array_values(array_diff($stages, ['commit'])));
        assertSame(['php' => [1, 1], 'typescript' => [2, 2]], self::lastCounts($events));
        assertSame('', $quiet);
        $result = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        assertSame('ok', $result['status']);
        assertSame(array_keys(json_decode($plain, true, 512, JSON_THROW_ON_ERROR)), array_keys($result));
    }

    public function testAnUnknownOptionBesideProgressIsStillRefused(): void
    {
        [$exit, $stdout, $stderr] = $this->knossos(['scan', $this->fixture(), '--db=' . $this->database(), '--json', '--progress', '--progres']);

        assertSame(true, $exit !== 0);
        assertSame('', $stdout);
        assertSame(true, str_contains($stderr, '--progres'));
    }

    /**
     * Runs the binary with the fixture as its only allowed root.
     *
     * @param list<string> $arguments
     * @return array{int, string, string}
     */
    private function knossos(array $arguments): array
    {
        return $this->runFixtureCommandOutput([
            'env', 'KNOSSOS_ALLOWED_ROOTS=' . $this->fixture(), 'KNOSSOS_ROOTS_FILE=' . self::scratchFile('knossos-progress-roots'),
            PHP_BINARY, self::repositoryRoot() . '/bin/knossos', ...$arguments,
        ]);
    }

    /** The PHP and TypeScript fixture every test scans. */
    private function fixture(): string
    {
        return self::repositoryRoot() . '/tests/Fixtures/mixed';
    }

    /** A fresh database path, removed after the test. */
    private function database(): string
    {
        $path = self::scratchFile('knossos-progress');
        @unlink($path);
        $this->databases[] = $path;

        return $path;
    }

    /**
     * Every stderr line, each of which must be a progress event.
     *
     * @return list<array<string, mixed>>
     */
    private static function events(string $stderr): array
    {
        $events = [];
        foreach (explode("\n", rtrim($stderr, "\n")) as $line) {
            $event = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            assertSame(['event', 'stage', 'language', 'done', 'total', 'elapsed_ms'], array_keys($event));
            assertSame('progress', $event['event']);
            $events[] = $event;
        }

        return $events;
    }

    /**
     * The stages, heartbeats left out, in the order each first appeared.
     *
     * @param list<array<string, mixed>> $events
     * @return list<string>
     */
    private static function stagesInOrder(array $events): array
    {
        $stages = array_values(array_unique(array_filter(
            array_column($events, 'stage'),
            static fn(string $stage): bool => $stage !== 'heartbeat',
        )));
        // A stage appears once it begins and is never returned to.
        $runs = [];
        foreach (array_column($events, 'stage') as $stage) {
            if ($stage !== 'heartbeat' && end($runs) !== $stage) {
                $runs[] = $stage;
            }
        }
        assertSame($stages, $runs);

        return $stages;
    }

    /**
     * Each language's last parse count, as [done, total].
     *
     * @param list<array<string, mixed>> $events
     * @return array<string, array{int, int}>
     */
    private static function lastCounts(array $events): array
    {
        $counts = [];
        foreach ($events as $event) {
            if ($event['stage'] === 'parse') {
                $counts[$event['language']] = [$event['done'], $event['total']];
            }
        }
        ksort($counts);

        return $counts;
    }

    /**
     * Fails when a language's parse count or the elapsed time ever drops.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function assertCountsNeverRunBackwards(array $events): void
    {
        $done = [];
        $elapsed = 0;
        foreach ($events as $event) {
            assertSame(true, $event['elapsed_ms'] >= $elapsed);
            $elapsed = $event['elapsed_ms'];
            if ($event['stage'] === 'parse') {
                assertSame(true, $event['done'] >= ($done[$event['language']] ?? 0));
                $done[$event['language']] = $event['done'];
            }
        }
    }

    /**
     * A scan result with what differs between any two scans taken out: the
     * snapshot id, the timings and the worker heap figures, each kept as its
     * key alone. What is left must match exactly.
     *
     * @param array<mixed>|null $decoded the part of the result below the top, when recursing
     * @return array<mixed>
     */
    private static function stable(string $stdout, ?array $decoded = null): array
    {
        $result = $decoded ?? json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);
        foreach ($result as $key => $value) {
            $volatile = is_string($key) && preg_match('/(_ms$|milliseconds|_mb$|snapshot_id|scan_id)/', $key) === 1;
            $result[$key] = match (true) {
                $volatile => is_array($value) ? array_keys($value) : null,
                is_array($value) => self::stable('', $value),
                default => $value,
            };
        }

        return $result;
    }
}
