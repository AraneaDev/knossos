<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Result\ResultEnvelope;
use Knossos\Roots\AllowedRoots;
use Knossos\Roots\RootGuard;
use Knossos\Scan\ProjectScanner;
use Knossos\Scan\ScanOptions;
use Knossos\Watch\ProcessScanner;

/**
 * Runs the server's scans as `knossos scan` processes of their own.
 *
 * A server lives as long as its client's session. A scan inside it left
 * hundreds of megabytes allocated for the rest of that session, which made
 * an idle server the process a memory guard such as earlyoom picked, and the
 * client saw a random disconnect. A process per scan gives the memory back
 * when it ends, and a guard that does step in stops the scan, not the server.
 */
final readonly class ChildProcessScanner implements ProjectScanner
{
    /**
     * A bound on a scan nobody waits for any more. The client's own timeout
     * and cancellation are what normally end one, and each worker request is
     * bounded by itself.
     */
    private const TIMEOUT_MS = 86_400_000;

    private ProcessScanner $process;

    public function __construct(string $installationRoot, string $databasePath, private AllowedRoots $allowedRoots)
    {
        $this->process = new ProcessScanner($installationRoot, $databasePath, self::TIMEOUT_MS, historyRoots: $allowedRoots);
    }

    /** {@inheritDoc} */
    public function scan(string $root, ScanOptions $options = new ScanOptions()): ResultEnvelope
    {
        // Checked here: the scan process admits whatever root it is given.
        $resolved = (new RootGuard($this->allowedRoots))->resolve($root);

        return $this->process->run($resolved, self::arguments($options), $options->cancellation);
    }

    /**
     * The options as `knossos scan` takes them.
     *
     * @return list<string>
     */
    private static function arguments(ScanOptions $options): array
    {
        $arguments = ['--started-by=' . $options->startedBy];
        if (!$options->runEnrichers) {
            $arguments[] = '--no-enrichers';
        }
        $values = [
            'name' => $options->name,
            'mode' => $options->mode,
            'max-files' => $options->maxFiles,
            'max-file-bytes' => $options->maxFileBytes,
            'snapshot-retention' => $options->snapshotRetention,
            'worker-timeout-ms' => $options->workerTimeoutMs,
            'worker-memory-mb' => $options->workerMemoryMb,
            'language-concurrency' => $options->languageConcurrency,
        ];
        foreach ($values as $option => $value) {
            if ($value !== null) {
                $arguments[] = sprintf('--%s=%s', $option, $value);
            }
        }
        if ($options->explicitBoundaries !== null) {
            $arguments[] = '--boundaries-json=' . json_encode($options->explicitBoundaries, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        return $arguments;
    }
}
