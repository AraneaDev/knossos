<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Git\HistoryIndex;
use Knossos\Runtime\RuntimeFactory;
use PDO;

/** Rank recent indexed activity by the number of dependent files in the graph. */
final readonly class ChurnService
{
    /** The window, in days. */
    public const DAYS = 30;

    /** The most commits read from the window, newest first. */
    public const COMMITS = 500;

    /** The most files ranked: the ones changed most often. */
    private const FILES = 300;

    /** Files listed, the highest score first. */
    public const LIMIT = 40;

    public function __construct(private PDO $pdo, private ?HistoryIndex $index = null) {}

    /**
     * The scanned project's hotspots and separate history verdict.
     * @return array<string,mixed>
     */
    public function churn(string $path): array
    {
        $envelope = ['project_id' => null, 'snapshot_id' => null, 'days' => self::DAYS, 'head' => null, 'commits' => null, 'truncated' => false, 'files' => []];

        return PaneProject::answer($this->pdo, $path, $envelope, fn(array $project, array $envelope): array => $this->churnIn($project['id'], $project['root'], $envelope));
    }

    /**
     * The churn hotspots of the scanned project `$id` at `$root`, in `$envelope`.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function churnIn(string $id, string $root, array $envelope): array
    {
        $index = $this->index ?? RuntimeFactory::historyIndex($this->pdo, [$envelope['path']]);
        $history = HistoryCoverage::read($index, $id, $root, self::DAYS, self::COMMITS, RequestBudget::start(3000, static fn(): int => hrtime(true)));
        $metadata = $history->metadata;
        $envelope['history'] = $metadata + ['max_files' => self::FILES];
        $envelope['head'] = $metadata['head'];
        if (!$metadata['available']) {
            return ['status' => 'unreadable', 'sections' => ['files' => QueryCoverage::search($history->reasons(), false)]] + $envelope;
        }
        $counts = $history->counts;
        arsort($counts);
        $bounded = count($counts) > self::FILES;
        $counts = array_slice($counts, 0, self::FILES, true);
        $query = new FileFanInQuery($this->pdo);
        $known = $query->held($id, array_map('strval', array_keys($counts)));
        // Dependents and the file's own boundary as the fan-in map and the file detail count them.
        $fanIn = $known === [] ? [] : $query->forPaths($id, $known, 0);
        $files = [];
        foreach ($fanIn as $file => $row) {
            $count = $counts[$file];
            $files[] = ['path' => $file, 'commits' => $count, 'dependents' => $row['dependent_files'], 'score' => $count * $row['dependent_files'], 'boundary' => $row['boundary']];
        }
        usort($files, static fn(array $a, array $b): int => [$b['score'], $b['commits'], $a['path']] <=> [$a['score'], $a['commits'], $b['path']]);

        return [
            'status' => 'ok',
            'commits' => $metadata['commits_examined'],
            'truncated' => $history->reasons() !== [],
            'files' => array_slice($files, 0, self::LIMIT),
            'sections' => ['files' => QueryCoverage::search([...$history->reasons(), ...($bounded ? ['file_limit'] : [])], $files !== [])],
            'presentation' => ['files' => \Knossos\Result\Presentation::list(count($files), min(count($files), self::LIMIT))],
        ] + $envelope;
    }
}
