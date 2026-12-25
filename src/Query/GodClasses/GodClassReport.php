<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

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
     * @param array<string, mixed> $project the project's row, with `id` and `root_realpath`
     * @return array{items: list<array<string, mixed>>, total: int, bounds: array<string, mixed>, answer: Answer}
     */
    public function page(array $project, int $limit, int $offset): array
    {
        $settings = GodClassSettings::fromProjectRoot((string) $project['root_realpath']);
        $churn = HistoryCoverage::read($this->history, (string) $project['id'], (string) $project['root_realpath'], ChurnService::DAYS, ChurnService::COMMITS, RequestBudget::start(self::HISTORY_MS, static fn(): int => hrtime(true)));
        $known = $churn->metadata['available'] === true;
        $found = (new GodClassQuery($this->pdo))->find((string) $project['id'], $settings, $known ? $churn->counts : null);
        $total = count($found['items']);
        $page = array_slice($found['items'], $offset, $limit);
        $reasons = [...($settings->invalid === null ? [] : ['configuration_invalid']), ...($found['unmeasured'] === [] ? [] : ['span_unknown'])];
        $limits = $settings->limits;

        return [
            'items' => array_map(static fn(array $item): array => array_diff_key($item, ['id' => true]), $page),
            'total' => $total,
            'bounds' => [
                'limits' => ['lines' => $limits->lines, 'methods' => $limits->methods, 'fan_out' => $limits->fanOut, 'reached' => $limits->reached],
                'offset' => $offset,
                'next_offset' => $offset + count($page) < $total ? $offset + count($page) : null,
                'suppressed' => $found['suppressed'],
                'unmeasured' => (object) $found['unmeasured'],
                'changes_known' => $known,
                'configuration_invalid' => $settings->invalid,
            ],
            'answer' => QueryCoverage::search($reasons, $total > 0),
        ];
    }
}
