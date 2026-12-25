<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Git\GitHistoryProvider;
use Knossos\Git\GitTimeout;
use Knossos\Git\HistoryGeneration;
use Knossos\Git\HistoryIndex;
use RuntimeException;
use Throwable;

/** One authorized history window shared by churn and change impact. */
final readonly class HistoryCoverage
{
    /**
     * @param array<string,mixed> $metadata
     * @param array<string|int,int> $counts
     * @param array<string|int,int> $authors
     * @param array<string|int,string> $latest
     * @param array<string|int,true> $excluded
     */
    private function __construct(public array $metadata, public array $counts = [], private array $authors = [], private array $latest = [], private array $excluded = []) {}

    /** Read only an active publication and discard the entire read on interruption.
     * @param list<string> $paths
     */
    public static function read(?HistoryIndex $index, string $id, string $root, int $days, int $maxCommits, RequestBudget $budget, ?GitHistoryProvider $provider = null, array $paths = []): self
    {
        $request = ['since_days' => $days, 'requested_days' => $days, 'max_commits' => $maxCommits];
        if ($budget->waitMs() === 0) {
            return self::missing($request, new HistoryGeneration('interrupted', ['time_limit']));
        }
        if ($provider !== null) {
            return self::provided($provider, $root, $request, $budget->waitMs());
        }
        $view = $index?->status($id, $root, $budget, $paths) ?? new HistoryGeneration('unavailable', ['provider_unavailable']);
        if ($view->state !== 'current' || $view->cutoff === null) {
            return self::missing($request, $view);
        }
        $now = time();
        $since = $now - $days * 86400;
        $reasons = $view->reasons;
        if ($since < $view->cutoff) {
            $reasons[] = 'window_limit';
        }
        try {
            $activity = $view->activity(max($since, $view->cutoff), $budget, $maxCommits);
        } catch (RuntimeException $error) {
            return self::missing($request, new HistoryGeneration('interrupted', [$error instanceof GitTimeout ? 'time_limit' : 'interrupted']));
        }
        if ($activity['limited']) {
            $reasons[] = 'commit_limit';
        }
        if ($view->excluded !== []) {
            $reasons[] = 'history_excluded';
        }
        $covered = min($days, max(0, intdiv($now - $view->cutoff, 86400)));
        $metadata = $request + [
            'available' => true, 'state' => 'current', 'generation' => $view->id, 'head' => $view->head,
            'covered_days' => $covered, 'cutoff' => max($since, $view->cutoff), 'commits_examined' => $activity['commits'],
            'reason' => $reasons[0] ?? null, 'reasons' => $reasons,
        ];
        return new self($metadata, $activity['counts'], $activity['authors'], array_map(static fn(int $at): string => gmdate('c', $at), $activity['latest']), $view->excluded);
    }

    /**
     * Missing or staged history has no usable generation, window or count.
     * @param array<string,int> $request
     */
    private static function missing(array $request, HistoryGeneration $view): self
    {
        return new self($request + [
            'available' => false, 'state' => $view->state, 'generation' => null, 'head' => $view->head,
            'covered_days' => null, 'cutoff' => null, 'commits_examined' => null,
            'reason' => $view->reasons[0] ?? $view->state, 'reasons' => array_values(array_unique([$view->state, ...$view->reasons])),
        ]);
    }

    /**
     * Preserve explicitly supplied readers without forwarding their author identities.
     * @param array<string,int> $request
     */
    private static function provided(GitHistoryProvider $provider, string $root, array $request, int $timeout): self
    {
        try {
            $history = $provider->history($root, $request['since_days'], $request['max_commits'], $timeout);
        } catch (Throwable $error) {
            return self::missing($request, new HistoryGeneration('unavailable', [$error instanceof GitTimeout ? 'time_limit' : substr($error->getMessage(), 0, 500)]));
        }
        $metadata = $request + [
            'available' => true, 'state' => 'provided', 'generation' => null, 'head' => null,
            'covered_days' => $request['since_days'], 'cutoff' => null, 'commits_examined' => $history['commits_examined'],
            'reason' => $history['truncated'] ? 'commit_limit' : null, 'reasons' => $history['truncated'] ? ['commit_limit'] : [],
        ];
        $counts = $authors = $latest = [];
        foreach ($history['files'] as $path => $file) {
            $counts[$path] = $file['commit_count'];
            $authors[$path] = count($file['authors']);
            $latest[$path] = $file['last_changed_at'];
        }
        return new self($metadata, $counts, $authors, $latest);
    }

    /**
     * Only complete coverage supports an observed zero for a file.
     * @return array{commit_count:?int,author_count:?int,last_changed_at:?string,reason?:string}
     */
    public function signal(?string $path): array
    {
        if ($path === null) {
            return ['commit_count' => null, 'author_count' => null, 'last_changed_at' => null];
        }
        if (isset($this->excluded[$path])) {
            return ['commit_count' => null, 'author_count' => null, 'last_changed_at' => null, 'reason' => 'history_excluded'];
        }
        $empty = array_diff($this->metadata['reasons'], ['history_excluded']) === [] ? 0 : null;
        return ['commit_count' => $this->counts[$path] ?? $empty, 'author_count' => $this->authors[$path] ?? $empty, 'last_changed_at' => $this->latest[$path] ?? null];
    }

    /**
     * History reasons suitable for the aggregate search verdict.
     * @return list<string>
     */
    public function reasons(): array
    {
        if (!$this->metadata['available']) {
            return in_array('time_limit', $this->metadata['reasons'], true) ? ['time_limit'] : ['history_' . $this->metadata['state']];
        }
        return $this->metadata['reasons'];
    }
}
