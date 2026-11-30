<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Roots\AllowedRoots;
use Knossos\Scan\ScanLedger;
use Knossos\Scan\TreeFingerprint;
use Knossos\TestFidelity\TurnTestFindings;
use PDO;
use Throwable;

/**
 * One {@see LedgeredScanner} scan's entry in the {@see ScanLedger}: what the
 * graph held before the scan, read under the scan's lease before it starts,
 * and then recorded with what the scan left.
 *
 * Before the scan it reads the snapshot the scan starts from, every file's
 * hash, the policy violations of each file about to change, and the keys of
 * the definite test findings every file held ({@see TurnTestFindings::held()}).
 */
final readonly class ScanLedgerEntry
{
    /** Files whose violations are read before a scan; past it, that scan records none. */
    public const MAX_CHECKED = 20;

    /**
     * @param array<string, string> $before the hashes the graph held before the scan
     * @param array<string, array{violations: array<string, array<string, mixed>>, truncated: bool}>|null $baselines
     * @param array<string, array{keys: list<string>, truncated: bool}>|null $tests
     */
    private function __construct(
        private ScanLedger $ledger,
        private string $projectId,
        private ?string $from,
        private array $before,
        private ?array $baselines,
        private ?array $tests,
    ) {}

    /**
     * What the graph of the project at `$root` holds before a scan of it.
     *
     * @param list<array<string, mixed>>|null $policies the policies to check; null reads the project's knossos.json
     */
    public static function before(PDO $pdo, string $projectId, string $root, AllowedRoots $roots, ?array $policies): self
    {
        $ledger = new ScanLedger($pdo);
        $from = $ledger->activeSnapshot($projectId);
        $before = $ledger->hashes($projectId);
        $baselines = self::baselines($pdo, $projectId, $root, $before, $roots, $policies);
        $tests = TurnTestFindings::baselinesOf($pdo, $projectId, $root);

        return new self($ledger, $projectId, $from, $before, $baselines, $tests);
    }

    /** Records the entry, the scan having left the snapshot `$to`. */
    public function record(string $to): void
    {
        $this->ledger->record($this->projectId, $this->from, $to, $this->before, $this->ledger->hashes($this->projectId), $this->baselines, $this->tests);
    }

    /**
     * The violations each file about to change holds now, by path; null when
     * the project declares no policies (or its `knossos.json` cannot be read,
     * which the brief reports itself), the tree cannot be read, or more than
     * {@see self::MAX_CHECKED} files are about to change.
     *
     * @param array<string, string> $graph the hashes the graph holds
     * @param list<array<string, mixed>>|null $configured the policies to check; null reads the project's knossos.json
     * @return array<string, array{violations: array<string, array<string, mixed>>, truncated: bool}>|null
     */
    private static function baselines(PDO $pdo, string $projectId, string $root, array $graph, AllowedRoots $roots, ?array $configured): ?array
    {
        $policies = FileViolationQuery::policies($root, $configured)['policies'];
        if ($policies === []) {
            return null;
        }
        try {
            $tree = TreeFingerprint::of($root, $roots, false);
        } catch (Throwable) {
            return null;
        }
        $changing = array_keys(TreeFingerprint::changes($graph, $tree));
        if (count($changing) > self::MAX_CHECKED) {
            return null;
        }
        $query = new FileViolationQuery($pdo);
        $baselines = [];
        foreach ($changing as $path) {
            $found = $query->inFiles($projectId, $policies, [(string) $path]);
            if ($found !== null) {
                $baselines[(string) $path] = $found;
            }
        }
        return $baselines;
    }
}
