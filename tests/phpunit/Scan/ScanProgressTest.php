<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Cancellation\CancellationToken;
use Knossos\Scan\ScanProgress;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The `--progress` events a scan writes to stderr: one complete JSON line per
 * event, a heartbeat when nothing else was said for a while, and parse counts
 * that never flood the reader. The clock is a stand-in, so no test sleeps.
 */
#[Group('scan-progress')]
final class ScanProgressTest extends KnossosTestCase
{
    /** @var list<string> */
    private array $lines = [];

    private int $now = 0;

    public function testAStageIsOneJsonLineWithEveryContractField(): void
    {
        $progress = $this->progress();
        $this->advance(812);

        $progress->stage('discover', done: 3184);

        assertSame(
            ['{"event":"progress","stage":"discover","language":null,"done":3184,"total":null,"elapsed_ms":812}'],
            $this->lines,
        );
    }

    public function testAHeartbeatRepeatsTheLastLanguageAndCountsOnceTheIntervalPasses(): void
    {
        $progress = $this->progress(heartbeatMs: 2000);
        $progress->parsed('python', 812, 2042);
        $this->advance(1999);
        $progress->tick();
        assertSame(1, count($this->lines));

        $this->advance(1);
        $progress->tick();
        $progress->tick();

        assertSame(2, count($this->lines));
        assertSame(
            ['event' => 'progress', 'stage' => 'heartbeat', 'language' => 'python', 'done' => 812, 'total' => 2042, 'elapsed_ms' => 2000],
            $this->decoded(1),
        );
    }

    public function testAnyLineRestartsTheHeartbeatInterval(): void
    {
        $progress = $this->progress(heartbeatMs: 2000);
        $this->advance(1500);
        $progress->stage('plan');
        $this->advance(1500);
        $progress->tick();

        assertSame(['plan'], array_map(fn(int $index): string => $this->decoded($index)['stage'], array_keys($this->lines)));
    }

    public function testParseCountsBetweenTheFirstAndTheLastAreThrottled(): void
    {
        $progress = $this->progress(parseMs: 250);
        $progress->parsed('python', 0, 3);
        $progress->parsed('python', 1, 3);
        $this->advance(250);
        $progress->parsed('python', 2, 3);
        $progress->parsed('python', 3, 3);

        assertSame([0, 2, 3], array_map(fn(int $index): int => $this->decoded($index)['done'], array_keys($this->lines)));
    }

    public function testTheFirstCountOfAnotherLanguageIsNeverHeldBack(): void
    {
        $progress = $this->progress();
        $progress->parsed('php', 1, 2);
        $progress->parsed('typescript', 0, 5);

        assertSame(['php', 'typescript'], array_map(fn(int $index): string => $this->decoded($index)['language'], array_keys($this->lines)));
    }

    public function testAStageClearsTheLanguageAndCountsAHeartbeatRepeats(): void
    {
        $progress = $this->progress(heartbeatMs: 10);
        $progress->parsed('php', 2, 2);
        $progress->stage('commit');
        $this->advance(10);
        $progress->tick();

        $heartbeat = $this->decoded(2);
        assertSame(['heartbeat', null, null, null], [$heartbeat['stage'], $heartbeat['language'], $heartbeat['done'], $heartbeat['total']]);
    }

    public function testAWatchedTokenTicksOnEveryPollAndStillCancels(): void
    {
        $progress = $this->progress(heartbeatMs: 10);
        $inner = new CancellationToken();
        $watched = $progress->watching($inner);

        $this->advance(10);
        assertSame(false, $watched->isCancelled());
        assertSame('heartbeat', $this->decoded(0)['stage']);

        $inner->cancel();
        assertSame(true, $watched->isCancelled());
    }

    public function testAWatchedAbsentTokenNeverCancels(): void
    {
        $watched = $this->progress()->watching(null);

        assertSame(false, $watched->isCancelled());
    }

    public function testAStreamGetsOneCompleteLinePerEvent(): void
    {
        $stream = fopen('php://memory', 'w+');
        $progress = ScanProgress::toStream($stream);
        $progress->stage('discover');
        $progress->stage('done');
        rewind($stream);
        $written = (string) stream_get_contents($stream);

        $lines = explode("\n", $written);
        assertSame(3, count($lines));
        assertSame('', $lines[2]);
        assertSame('discover', json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR)['stage']);
        assertSame('done', json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR)['stage']);
    }

    public function testTheProductionClockCountsFromConstruction(): void
    {
        $stream = fopen('php://memory', 'w+');
        ScanProgress::toStream($stream)->stage('discover');
        rewind($stream);

        $elapsed = json_decode((string) stream_get_contents($stream), true, 512, JSON_THROW_ON_ERROR)['elapsed_ms'];
        assertSame(true, is_int($elapsed) && $elapsed >= 0 && $elapsed < 5000);
    }

    /** A progress writing into $this->lines on the stand-in clock. */
    private function progress(int $heartbeatMs = ScanProgress::HEARTBEAT_MS, int $parseMs = ScanProgress::PARSE_MS): ScanProgress
    {
        return new ScanProgress(
            function (string $line): void {
                $this->lines[] = $line;
            },
            $heartbeatMs,
            $parseMs,
            fn(): int => $this->now,
        );
    }

    /** Moves the stand-in clock on by `$milliseconds`. */
    private function advance(int $milliseconds): void
    {
        $this->now += $milliseconds * 1_000_000;
    }

    /**
     * The line at `$index`, decoded.
     *
     * @return array<string, mixed>
     */
    private function decoded(int $index): array
    {
        $decoded = json_decode($this->lines[$index], true, 512, JSON_THROW_ON_ERROR);
        assert(is_array($decoded));

        return $decoded;
    }
}
