<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use PDO;

/**
 * One dashboard read, begun: it is answered from the last one while nothing
 * it depends on changed ({@see AnswerInputs}), and kept for the next when it
 * had to be computed.
 *
 * {@see DashboardPictures} keeps the last picture whatever happened since, to
 * open the pane on. What is kept here stands in for the read itself, with
 * what its further pages need.
 */
final readonly class StoredDashboard
{
    private const OPERATION = 'dashboard';

    /** The figures behind the ranking, for the health query of this read to fill. */
    public RankedRows $ranks;

    private AnswerInputs $inputs;
    private StoredAnswers $answers;
    private string $question;
    private ?string $stamp;

    /**
     * @param PDO $pdo a migrated graph database
     * @param array{id: string, root: string, snapshot_id: string} $project
     * @param array{fan_in_threshold: int, boundary_axes: int} $options what the pane asked
     * @param array<string, int> $caps what else decides how much the read lists
     */
    public function __construct(private PDO $pdo, private array $project, private array $options, array $caps)
    {
        // The dashboard ranks without the Git history, so that is no input here.
        $this->inputs = new AnswerInputs($pdo);
        $this->answers = new StoredAnswers($pdo);
        $this->question = json_encode($options + $caps, JSON_THROW_ON_ERROR);
        $this->stamp = $this->inputs->stamp($project['id']);
        $this->ranks = new RankedRows();
    }

    /**
     * What a picture was read for, as it is kept beside it.
     *
     * @return array{fan_in_threshold: int, boundary_axes: int}
     */
    public static function options(int $fanInThreshold, int $boundaryAxes): array
    {
        return ['fan_in_threshold' => $fanInThreshold, 'boundary_axes' => $boundaryAxes];
    }

    /**
     * The kept read as this moment's answer: its freshness and its note
     * counts, which follow files no scan reads, are of now, its page handles
     * are new, and it is the picture the pane opens on next.
     * Null when nothing is kept for this question.
     *
     * @return array<string, mixed>|null
     */
    public function again(string $absolute, ?PanePages $pages): ?array
    {
        $id = $this->project['id'];
        $kept = $this->stamp === null ? null : $this->answers->get($id, self::OPERATION, $this->question, $this->stamp);
        if (!is_array($kept) || !$kept['health'] instanceof ResultEnvelope) {
            return null;
        }
        // Counting the labels reads every membership, so only a drifted file asks for them.
        $labelsOf = fn(array $paths): array => $paths === [] ? [] : BoundaryLabels::load($this->pdo, $id)->forFiles($id, $paths);
        $freshness = DashboardFreshness::now($this->pdo, $id, $labelsOf, $this->project['snapshot_id']);

        return $this->handOut(array_replace($kept['dashboard'], ['path' => $absolute, 'freshness' => $freshness, 'notes' => (new NotesService($this->pdo))->counts($id)]), $kept['health'], new RankedRows($kept['figures']), $pages);
    }

    /**
     * A computed read, handed out and kept, unless it ran out of time
     * somewhere or an input changed under it.
     *
     * @param array<string, mixed> $dashboard
     * @return array<string, mixed>
     */
    public function finish(array $dashboard, ResultEnvelope $health, ?PanePages $pages): array
    {
        if ($this->stamp !== null && $dashboard['trend_truncated'] === false && !self::outOfTime($dashboard) && $this->inputs->stamp($this->project['id']) === $this->stamp) {
            $this->answers->put($this->project['id'], self::OPERATION, $this->question, $this->stamp, [
                'dashboard' => $dashboard, 'health' => $health,
                'figures' => $this->ranks->of(array_values(array_unique(array_merge(...array_values($health->ranked))))),
            ]);
        }

        return $this->handOut($dashboard, $health, $this->ranks, $pages);
    }

    /**
     * Stores the picture first: page handles are disposable and stay out of it.
     *
     * @param array<string, mixed> $dashboard
     * @return array<string, mixed>
     */
    private function handOut(array $dashboard, ResultEnvelope $health, RankedRows $ranks, ?PanePages $pages): array
    {
        (new DashboardPictures($this->pdo))->put($this->project['id'], $this->project['snapshot_id'], $this->options, $dashboard, time());

        return $pages?->attach($dashboard, $health, $this->options, $ranks) ?? $dashboard;
    }

    /** Whether any part of `$value` says a time limit cut it. */
    private static function outOfTime(mixed $value): bool
    {
        foreach (is_array($value) ? $value : [] as $part) {
            if (self::outOfTime($part)) {
                return true;
            }
        }

        return $value === 'time_limit';
    }
}
