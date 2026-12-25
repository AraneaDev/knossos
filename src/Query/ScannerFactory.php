<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Configuration\EnrichersFile;
use Knossos\Roots\AllowedRoots;
use Knossos\Scan\HistorySpawner;
use Knossos\Scan\MetricsWarmSpawner;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanFailureLog;
use PDO;

/**
 * Builds the scanners every writer of one graph database uses.
 *
 * One place that wires a scan to the installation's workers and to the
 * enrichers file beside the database and to the metrics warmer that follows
 * every scan that publishes ({@see MetricsWarmSpawner}), and that puts it behind the
 * {@see LedgeredScanner}: a writer built anywhere else is how a scan slips
 * past the scan ledger, and a turn brief or branch gate then cannot account
 * for it.
 */
final readonly class ScannerFactory
{
    private EnrichersFile $enrichers;
    private ?ScanFailureLog $failures;
    private MetricsWarmSpawner $warmer;
    private HistorySpawner $history;

    /**
     * @param PDO $pdo the graph database the scans write
     * @param string $installationRoot where the scanner workers live
     * @param string $databasePath where $pdo lives; sites the enrichers file
     */
    public function __construct(
        private PDO $pdo,
        private string $installationRoot,
        string $databasePath,
    ) {
        $this->enrichers = EnrichersFile::forDatabase($databasePath);
        $this->failures = ScanFailureLog::forDatabase($databasePath);
        // Every scan built here starts the metrics warmer once it publishes, for the database it wrote.
        $this->history = new HistorySpawner($installationRoot, $databasePath);
        $this->warmer = new MetricsWarmSpawner($installationRoot, $databasePath);
    }

    /**
     * A scanner of `$roots` that records each scan of an existing project in the scan ledger.
     *
     * @param AllowedRoots|list<string> $roots
     */
    public function ledgered(AllowedRoots|array $roots): LedgeredScanner
    {
        return LedgeredScanner::local($this->pdo, $this->installationRoot, $roots, enrichers: $this->enrichers, failures: $this->failures, warmer: $this->warmer, history: $this->history);
    }

    /**
     * The scan itself, unrecorded: only for a caller that takes the project's
     * write lease, passes it in the scan options and records the ledger entry
     * itself under that lease.
     *
     * @param AllowedRoots|list<string> $roots
     */
    public function underOwnLease(AllowedRoots|array $roots): ProjectScanService
    {
        return new ProjectScanService($this->pdo, $this->installationRoot, $roots, enrichers: $this->enrichers, failures: $this->failures, warmer: $this->warmer, history: $this->history);
    }
}
