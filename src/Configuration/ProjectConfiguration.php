<?php

declare(strict_types=1);

namespace Knossos\Configuration;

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
     * @param int|null $watchScanTimeoutMs how long one scan of the shared watcher may run; null for its default
     * @param int|null $refreshBudgetMs how long refresh_if_stale may rescan inside a query, 0 for never; null for its default
     * @param array<string, string> $webRoots URL path prefix (`/static/`) => the project folder a web server serves it from (`web/public/`)
     * @param list<string> $enrichers names of installation-defined enrichers the project asks for
     * @param list<ProjectGate> $gates commands the project runs before a commit, in the order it declared them
     * @param bool|null $warmMetrics false keeps a scan from starting the metrics warmer; null for its default, on
     * @param int|null $languageConcurrency how many languages' workers a scan runs at once; null for its default
     * @param int|null $walkTimeoutMs the time budget of a graph walk tool called without timeout_ms; null to scale it with the graph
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
        public ?bool $warmMetrics = null,
        public ?int $languageConcurrency = null,
        public ?int $walkTimeoutMs = null,
    ) {}
}
