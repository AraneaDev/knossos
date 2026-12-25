<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Git\CouplingIndex;
use Knossos\Git\GitTimeout;
use Knossos\Git\HistoryGeneration;
use Knossos\Git\HistoryIndex;
use Knossos\Git\HistoryRecord;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use PDO;
use RuntimeException;

/** Report historical leads separately from every graph walk and structural verdict. */
final readonly class FileHistoryService extends AbstractArchitectureQueryService
{
    /** Use the request's authorized history provider and shared deadline. */
    public function __construct(PDO $pdo, private ?HistoryIndex $index, ?Closure $clock = null, ?RequestBudget $budget = null)
    {
        parent::__construct($pdo, $clock, $budget);
    }

    /** Resolve an existing project file and use one publication and cutoff for both measurements. */
    public function fileHistory(string $projectId, string $path, ?int $days = null, int $limit = 20): ResultEnvelope
    {
        self::assertLimit($limit);
        if ($days !== null && ($days < 1 || $days > 3650)) {
            throw new InvalidArgumentException('History window must be between 1 and 3650 days.');
        }
        $budget = $this->budget ?? RequestBudget::start(GraphSizedBudget::MAX_MS, $this->clock ?? static fn(): int => hrtime(true));
        $project = $this->project($projectId);
        $root = rtrim((string) $project['root_realpath'], '/');
        $relative = ProjectRelativePath::of($root, $path, literal: true);
        $relative = implode('/', array_filter(explode('/', $relative), static fn(string $part): bool => $part !== '' && $part !== '.'));
        HistoryRecord::path($relative);
        $view = $this->generation($projectId, $root, $relative, $days, $budget);
        $coupling = new CouplingIndex();
        $history = $coupling->related($view, $relative, $days ?? 365, $budget);
        if ($history['cutoff'] !== null) {
            try {
                $activity = $view->activity($history['cutoff'], $budget);
            } catch (RuntimeException $error) {
                $reason = $error instanceof GitTimeout ? 'time_limit' : 'interrupted';
                $history = $coupling->related(new HistoryGeneration('interrupted', [$reason]), $relative, $history['requested_days'], $budget);
            }
        }
        $history['requested_days'] = $days;
        $empty = $history['reasons'] === [] ? 0 : null;
        $count = $activity['counts'][$relative] ?? $empty;
        if ($history['seed_commits'] === 0 && $empty === null) {
            $history['seed_commits'] = null;
        }
        $rows = $history['related'];
        unset($history['related']);
        $data = [
            'path' => $relative,
            'activity' => [
                'commit_count' => $count, 'author_count' => $activity['authors'][$relative] ?? $empty,
                'last_changed_at' => isset($activity['latest'][$relative]) ? gmdate('c', $activity['latest'][$relative]) : null,
            ],
            'history' => $history,
            'related' => array_slice($rows, 0, $limit),
        ];
        $answer = QueryCoverage::search($history['reasons'], $count !== null);
        $summary = $count === null
            ? 'File history inconclusive.'
            : sprintf(
                'Observed %d commit%s in %d day%s and %d historical lead%s. Co-change alone establishes no dependency.',
                $count,
                $count === 1 ? '' : 's',
                $history['covered_days'],
                $history['covered_days'] === 1 ? '' : 's',
                count($rows),
                count($rows) === 1 ? '' : 's',
            );
        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            $summary,
            $data,
            answer: $answer,
            presentation: QueryCoverage::lists($data, ['related' => count($rows)]),
            ranked: ['related' => $rows],
            historyGeneration: $history['generation'],
        );
    }

    /** Never probe a caller's path on disk until the project root is authorized. */
    private function generation(string $id, string $root, string $path, ?int &$days, RequestBudget $budget): HistoryGeneration
    {
        $stop = $budget->stopReason();
        if ($stop !== null) {
            return new HistoryGeneration('interrupted', [$stop]);
        }
        try {
            $window = $this->index?->configuredDays($root);
        } catch (RuntimeException|InvalidArgumentException) {
            $window = null;
        }
        if ($window === null || $this->index === null) {
            return new HistoryGeneration('unavailable', ['unreadable']);
        }
        if (!ProjectFile::exists($root, $path)) {
            throw new InvalidArgumentException('Expected an existing file inside the project.');
        }
        $days ??= $window;
        return $this->index->status($id, $root, $budget, [$path]);
    }
}
