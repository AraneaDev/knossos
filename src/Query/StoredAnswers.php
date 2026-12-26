<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use PDO;
use PDOException;
use Throwable;

/**
 * Finished answers, each kept with the stamp of what it depended on
 * ({@see AnswerInputs}) and handed out for that stamp only.
 *
 * Storing is best effort and never waits, as {@see DashboardPictures} does
 * it: a store that would block behind a scan is dropped.
 */
final readonly class StoredAnswers
{
    /** What an answer may be made of beside arrays and scalars. */
    private const CLASSES = [ResultEnvelope::class, Answer::class];

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo) {}

    /** Keeps `$answer` as the only one of `$operation` for `$options`, when the database takes the write at once. */
    public function put(string $projectId, string $operation, string $options, string $stamp, mixed $answer): void
    {
        $timeout = (int) $this->pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $this->pdo->exec('PRAGMA busy_timeout = 0');
        try {
            $this->pdo->prepare('INSERT OR REPLACE INTO stored_answers(project_id, operation, options, stamp, payload) VALUES (?, ?, ?, ?, ?)')
                ->execute([$projectId, $operation, $options, $stamp, serialize($answer)]);
        } catch (PDOException) {
            // Locked, read-only, or the project went in between: the older answer stays.
        } finally {
            $this->pdo->exec('PRAGMA busy_timeout = ' . $timeout);
        }
    }

    /** The answer kept for exactly this question and stamp; null when there is none this code can read. */
    public function get(string $projectId, string $operation, string $options, string $stamp): mixed
    {
        try {
            $statement = $this->pdo->prepare('SELECT payload FROM stored_answers WHERE project_id = ? AND operation = ? AND options = ? AND stamp = ?');
            $statement->execute([$projectId, $operation, $options, $stamp]);
            $payload = $statement->fetchColumn();
            if (!is_string($payload)) {
                return null;
            }
            $answer = @unserialize($payload, ['allowed_classes' => self::CLASSES]);
        } catch (Throwable) {
            return null;
        }

        return $answer === false || self::foreign($answer) ? null : $answer;
    }

    /** Whether `$value` holds an object of a class an answer is not made of. */
    private static function foreign(mixed $value): bool
    {
        foreach (is_array($value) ? $value : [] as $part) {
            if (self::foreign($part)) {
                return true;
            }
        }

        return $value instanceof \__PHP_Incomplete_Class;
    }
}
