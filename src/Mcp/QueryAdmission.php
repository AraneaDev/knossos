<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Closure;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\GraphSizedBudget;
use Knossos\Query\RequestBudget;
use Knossos\Result\OperationKinds;

/** Resolve one analytical deadline for the CLI and MCP before dispatch. */
final class QueryAdmission
{
    /** Limit initial SQLite reads before the project default can be resolved. */
    public static function early(string $tool, ?int $timeout, int $admitted, Closure $clock): ?RequestBudget
    {
        if (OperationKinds::for('tool', $tool) !== 'analytical') {
            return null;
        }
        if (isset(ToolBindings::arguments($tool)['timeout_ms'])) {
            $timeout = ToolArgumentSpec::for($tool)->read($timeout === null ? [] : ['timeout_ms' => $timeout], 'timeout_ms') ?? GraphSizedBudget::FLOOR_MS;
        }
        return RequestBudget::start($timeout ?? GraphSizedBudget::MAX_MS, $clock, $admitted);
    }

    /**
     * Resolve the declared default once, charging preflight and graph sizing to admission.
     * Operations without a timeout option use the longest supported graph deadline.
     *
     * @param array<string, mixed> $values
     */
    public static function budget(string $tool, ArchitectureQueryService $queries, array $values, int $admittedNs, ?int $refreshMs = null): ?RequestBudget
    {
        if (OperationKinds::for('tool', $tool) !== 'analytical') {
            return null;
        }
        $clock = $queries->services()->clock;
        $timeout = max(self::timeout($tool, $queries, $values), $refreshMs ?? 0);
        return RequestBudget::start($timeout, $clock, $admittedNs);
    }

    /**
     * Preserve fixed and graph-sized defaults under the declared ceiling.
     * @param array<string, mixed> $values
     */
    public static function timeout(string $tool, ArchitectureQueryService $queries, array $values): int
    {
        if (!array_key_exists('timeout_ms', $values)) {
            return GraphSizedBudget::MAX_MS;
        }
        if ($values['timeout_ms'] !== null) {
            return $values['timeout_ms'];
        }
        $projectId = (string) ($values['project_id'] ?? '');
        $maximum = ToolArgumentSpec::for($tool)->range('timeout_ms')['maximum'];
        return min(
            (new GraphSizedBudget($queries->services()->pdo))->timeoutMs($projectId, $queries->projectRoot($projectId), $maximum === GraphSizedBudget::MAX_MS),
            $maximum,
        );
    }
}
