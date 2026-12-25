<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use Closure;
use Knossos\Git\HistoryIndex;
use Knossos\Query\ChurnService;
use Knossos\Query\HistoryCoverage;
use Knossos\Query\QueryCoverage;
use Knossos\Query\RequestBudget;
use Knossos\Result\Answer;
use PDO;

/**
 * The `god_classes` section of the health answer: one page of
 * {@see GodClassQuery}, the limits it was judged by and what it left out.
 *
 * Recent changes only order classes that are otherwise equal, so a history
 * that cannot be read is said beside the list and does not make it partial.
 * A class whose last line the scan did not record does: it was not judged.
 */
final readonly class GodClassReport
{
    /** How long the history may take; the list does not wait longer for its order. */
    private const HISTORY_MS = 500;

    /** @param PDO $pdo an existing, migrated graph database */
    public function __construct(private PDO $pdo, private ?HistoryIndex $history = null) {}

    /**
     * One page of the project's god classes, `$limit` from `$offset` on, with the total and the limits applied.
     *
     * @param array<string, mixed> $project the project's row, with `id` and `root_realpath`
     * @param (Closure(): bool)|null $expired whether the time for the search is up; null for no limit
     * @return array{items: list<array<string, mixed>>, total: int, bounds: array<string, mixed>, answer: Answer}
     */
    public function page(array $project, int $limit, int $offset, ?Closure $expired = null): array
    {
        $settings = GodClassSettings::fromProjectRoot((string) $project['root_realpath']);
        $churn = $this->churn((string) $project['id'], (string) $project['root_realpath']);
        $known = $churn->metadata['available'] === true;
        $stopped = [];
        try {
            $found = (new GodClassQuery($this->pdo, $expired))->find((string) $project['id'], $settings, $known ? $churn->counts : null);
        } catch (GodClassTimeout) {
            $found = ['items' => [], 'suppressed' => 0, 'unmeasured' => []];
            $stopped = ['time_limit'];
        }
        $total = count($found['items']);
        $page = array_slice($found['items'], $offset, $limit);
        $reasons = [...$stopped, ...($settings->invalid === null ? [] : ['configuration_invalid']), ...($found['unmeasured'] === [] ? [] : ['span_unknown'])];
        $limits = $settings->limits;

        return [
            // A row's limits reached follow from its measures; its changes are left out where the history cannot say.
            'items' => array_map(static fn(array $item): array => array_diff_key($item, ['id' => true, 'reached' => true] + ($item['commits'] === null ? ['commits' => true] : [])), $page),
            'total' => $total,
            // Only what is out of the ordinary beside the limits: the answer has a byte budget, and the rows come first.
            'bounds' => ['limits' => ['lines' => $limits->lines, 'methods' => $limits->methods, 'fan_out' => $limits->fanOut, 'reached' => $limits->reached]] + array_filter([
                'next_offset' => $offset + count($page) < $total ? $offset + count($page) : null,
                'suppressed' => $found['suppressed'],
                'unmeasured' => $found['unmeasured'],
                'configuration_invalid' => $settings->invalid,
            ]),
            'answer' => QueryCoverage::search($reasons, $total > 0),
        ];
    }

    /**
     * What the history adds to a page, by name: the changes per file, which
     * is all a page takes from it. Null when there is none to count in.
     */
    public function historyUsed(string $projectId, string $root): ?string
    {
        $churn = $this->churn($projectId, $root);

        if ($churn->metadata['available'] !== true) {
            return null;
        }
        $counts = $churn->counts;
        ksort($counts);

        return hash('sha256', serialize($counts));
    }

    /** The changes per file over the churn window, within the time a page may spend on them. */
    private function churn(string $projectId, string $root): HistoryCoverage
    {
        return HistoryCoverage::read($this->history, $projectId, $root, ChurnService::DAYS, ChurnService::COMMITS, RequestBudget::start(self::HISTORY_MS, static fn(): int => hrtime(true)));
    }
}
