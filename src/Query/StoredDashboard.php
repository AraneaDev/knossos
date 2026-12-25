<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use PDO;

/**
 * A finished dashboard read with what its further pages need, kept until
 * something it depends on changes ({@see AnswerInputs}).
 *
 * {@see DashboardPictures} keeps the last picture whatever happened since, to
 * open the pane on. This one stands in for the read itself.
 *
 * @phpstan-type Kept array{dashboard: array<string, mixed>, health: ResultEnvelope, ranks: RankedRows}
 */
final readonly class StoredDashboard
{
    private const OPERATION = 'dashboard';

    private AnswerInputs $inputs;
    private StoredAnswers $answers;

    public function __construct(PDO $pdo)
    {
        // Its services rank without the Git history, so that is no input here.
        $this->inputs = new AnswerInputs($pdo);
        $this->answers = new StoredAnswers($pdo);
    }

    public function stamp(string $projectId): ?string
    {
        return $this->inputs->stamp($projectId);
    }

    /**
     * The read kept for the same options and inputs; null when there is none.
     *
     * @param array<string, int> $options
     * @return Kept|null
     */
    public function of(string $projectId, array $options, ?string $stamp): ?array
    {
        $kept = $stamp === null ? null : $this->answers->get($projectId, self::OPERATION, json_encode($options, JSON_THROW_ON_ERROR), $stamp);

        return is_array($kept) && $kept['health'] instanceof ResultEnvelope
            ? ['dashboard' => $kept['dashboard'], 'health' => $kept['health'], 'ranks' => new RankedRows($kept['figures'])]
            : null;
    }

    /**
     * Keeps a read that began at `$stamp`, unless it ran out of time somewhere or an input changed under it.
     *
     * @param array<string, int> $options
     * @param array<string, mixed> $dashboard
     */
    public function keep(string $projectId, array $options, ?string $stamp, array $dashboard, ResultEnvelope $health, RankedRows $ranks): void
    {
        if ($stamp === null || $dashboard['trend_truncated'] === true || self::outOfTime($dashboard) || $this->inputs->stamp($projectId) !== $stamp) {
            return;
        }
        $this->answers->put($projectId, self::OPERATION, json_encode($options, JSON_THROW_ON_ERROR), $stamp, [
            'dashboard' => $dashboard, 'health' => $health,
            'figures' => $ranks->of(array_values(array_unique(array_merge(...array_values($health->ranked))))),
        ]);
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
