<?php

declare(strict_types=1);

namespace Knossos\Query;

use JsonException;
use PDO;
use PDOException;

/**
 * The last dashboard read for each project, kept so the pane can open on it
 * while the real read runs ({@see DashboardService::stored()}).
 *
 * Storing is best effort and never waits: the read that computed a dashboard
 * must not stall behind a scan that holds the write lock, so a store that
 * would block is dropped and the older picture stays.
 *
 * @phpstan-type Options array{fan_in_threshold: int, boundary_axes: int}
 */
final readonly class DashboardPictures
{
    /**
     * The shape of a stored dashboard. Raise it when a field the pane already
     * reads changes its meaning or type; a field that is only added needs no
     * new number, since the pane takes a dashboard without it.
     */
    public const FORMAT = 1;

    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo) {}

    /**
     * Keeps `$dashboard`, read for `$options` at snapshot `$scanId`, as the
     * project's picture when the database takes the write at once.
     *
     * @param Options $options
     * @param array<string, mixed> $dashboard
     */
    public function put(string $projectId, string $scanId, array $options, array $dashboard, int $now): void
    {
        $timeout = (int) $this->pdo->query('PRAGMA busy_timeout')->fetchColumn();
        $this->pdo->exec('PRAGMA busy_timeout = 0');
        try {
            $this->pdo->prepare(
                'INSERT OR REPLACE INTO dashboard_pictures(project_id, scan_id, format, options_json, stored_at, payload_json) VALUES (:project, :scan, :format, :options, :now, :payload)',
            )->execute([
                'project' => $projectId, 'scan' => $scanId, 'format' => self::FORMAT, 'now' => $now,
                'options' => json_encode($options, JSON_THROW_ON_ERROR), 'payload' => json_encode($dashboard, JSON_THROW_ON_ERROR),
            ]);
        } catch (PDOException|JsonException) {
            // Locked, read-only, the project went in between, or a name JSON cannot hold: the older picture stays.
        } finally {
            $this->pdo->exec('PRAGMA busy_timeout = ' . $timeout);
        }
    }

    /**
     * The project's picture, what it was read for and when; null when there
     * is none this code can read.
     *
     * @return array{scan_id: string, options: Options, stored_at: int, dashboard: array<string, mixed>}|null
     */
    public function of(string $projectId): ?array
    {
        $statement = $this->pdo->prepare('SELECT scan_id, options_json, stored_at, payload_json FROM dashboard_pictures WHERE project_id = :project AND format = :format');
        $statement->execute(['project' => $projectId, 'format' => self::FORMAT]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        try {
            $options = json_decode((string) $row['options_json'], true, 4, JSON_THROW_ON_ERROR);
            $dashboard = json_decode((string) $row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($dashboard) || !is_int($options['fan_in_threshold'] ?? null) || !is_int($options['boundary_axes'] ?? null)) {
            return null;
        }

        return [
            'scan_id' => (string) $row['scan_id'],
            'options' => ['fan_in_threshold' => $options['fan_in_threshold'], 'boundary_axes' => $options['boundary_axes']],
            'stored_at' => (int) $row['stored_at'],
            'dashboard' => $dashboard,
        ];
    }
}
