<?php

declare(strict_types=1);

namespace Knossos\Configuration;

use Closure;
use Knossos\Discovery\IgnoreMatcher;

/** A project's resolved `knossos.json` settings: limits, ignores, boundaries, frameworks, web roots. */
final readonly class ProjectConfiguration
{
    /**
     * @param list<string> $ignores
     * @param list<array<string, mixed>> $boundaries
     * @param list<string> $frameworks
     * @param list<array<string, mixed>> $policies
     * @param array<string, int> $qualityBudgets
     * @param list<string> $deadCodeSuppressions
     * @param list<array{code: string, path: ?string, reason: ?string}> $diagnosticSuppressions diagnostics not to report, by code and optionally path
     * @param list<array{rule: string, path: ?string, reason: ?string}> $testFindingSuppressions test-fidelity findings not to report, by rule and optionally the test's path prefix
     * @param list<array{component: string, reason: string}> $godClassSuppressions god classes not to report, by exact name or a prefix with a trailing `*`
     * @param int|null $watchScanTimeoutMs how long one scan of the shared watcher may run; null for its default
     * @param int|null $refreshBudgetMs how long refresh_if_stale may rescan inside a query, 0 for never; null for its default
     * @param array<string, string> $webRoots URL path prefix (`/static/`) => the project folder a web server serves it from (`web/public/`)
     * @param list<string> $enrichers names of installation-defined enrichers the project asks for
     * @param list<ProjectGate> $gates commands the project runs before a commit, in the order it declared them
     * @param bool|null $warmMetrics false keeps a scan from starting the metrics warmer; null for its default, on
     * @param int|null $languageConcurrency how many languages' workers a scan runs at once; null for its default
     * @param int|null $walkTimeoutMs the time budget of a graph walk tool called without timeout_ms; null to scale it with the graph
     * @param bool $historyEnabled whether local history may be indexed
     * @param int $historyDays requested coverage in days, independent of the 30-day churn view
     */
    public function __construct(
        public ?string $path = null,
        public array $ignores = [],
        public ?int $maxFiles = null,
        public ?int $maxFileBytes = null,
        public ?int $workerTimeoutMs = null,
        public ?int $workerMemoryMb = null,
        public array $boundaries = [],
        public array $frameworks = [],
        public ?int $snapshotRetention = null,
        public array $policies = [],
        public array $qualityBudgets = [],
        public array $deadCodeSuppressions = [],
        public ?int $watchScanTimeoutMs = null,
        public ?int $refreshBudgetMs = null,
        public array $webRoots = [],
        public array $enrichers = [],
        public array $diagnosticSuppressions = [],
        public array $gates = [],
        public array $testFindingSuppressions = [],
        public GodClassLimits $godClassLimits = new GodClassLimits(),
        public array $godClassSuppressions = [],
        public ?bool $warmMetrics = null,
        public ?int $languageConcurrency = null,
        public ?int $walkTimeoutMs = null,
        public bool $historyEnabled = true,
        public int $historyDays = 365,
    ) {}

    /**
     * Hash effective filters in evaluation order. Defer any Git attribute
     * lookup until history is enabled. The caller supplies the digest of
     * generated-file rules that can change independently of HEAD.
     *
     * @param (Closure(): string)|null $generatedFilterFingerprint
     */
    public function historyFingerprint(?Closure $generatedFilterFingerprint = null): string
    {
        return hash('sha256', json_encode([
            'enabled' => $this->historyEnabled,
            'days' => $this->historyDays,
            'rules' => (new IgnoreMatcher($this->ignores))->workerRules(),
            'generated' => $this->historyEnabled && $generatedFilterFingerprint !== null ? $generatedFilterFingerprint() : null,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Select the smallest measured tier covering the source count and
     * saturate at large. Releases omit benchmarks/history-budgets.json,
     * so HistoryConfigurationTest checks these values against it.
     *
     * @return array{subprocess_bytes: int, chunk_ms: int, retained_bytes: int, worker_concurrency: int}
     */
    public static function historyLimits(int $sourceFiles): array
    {
        [$output, $duration, $disk] = match (true) {
            $sourceFiles <= 18 => [262_144, 500, 8_388_608],
            $sourceFiles <= 90 => [1_048_576, 750, 33_554_432],
            default => [4_194_304, 1500, 134_217_728],
        };
        return [
            'subprocess_bytes' => $output,
            'chunk_ms' => $duration,
            'retained_bytes' => $disk,
            'worker_concurrency' => 1,
        ];
    }
}
