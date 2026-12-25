<?php

declare(strict_types=1);

namespace Knossos\Scanner\Worker;

use Knossos\Scanner\Protocol\ScannerManifest;
use Knossos\Scanner\ScannerClient;

/** Drives a scanner running as a child process: initialize, scan, cancel, shutdown. */
final class ProcessScannerClient implements ScannerClient
{
    private readonly ScannerProtocolSession $session;

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>|null $environment
     */
    public function __construct(
        array $command,
        WorkerLimits $limits = new WorkerLimits(),
        ?array $environment = null,
    ) {
        $process = new WorkerProcessSupervisor($command, $environment);
        $this->session = new ScannerProtocolSession($process, new NdjsonRpcChannel($process, $limits));
    }
    /** Shut the worker down, so an abandoned client leaves no orphaned process. */

    public function __destruct()
    {
        $this->session->close(true);
    }

    /** {@inheritDoc} */
    public function initialize(): ScannerManifest
    {
        return $this->session->initialize();
    }

    /**
     * Refuse a worker lacking a capability this scan needs.
     *
     * @param list<string> $required
     */
    public function requireCapabilities(array $required): ScannerManifest
    {
        return $this->session->requireCapabilities($required);
    }

    /** {@inheritDoc} */
    public function scan(array $request, ?callable $cancelled = null, ?callable $progress = null): iterable
    {
        return $this->session->scan($request, $cancelled, $progress);
    }

    /**
     * Shut down the worker and reap its process tree.
     *
     * @param callable(): bool|null $cancelled stop waiting for the shutdown reply
     */
    public function shutdown(?callable $cancelled = null): void
    {
        $this->session->shutdown($cancelled);
    }

    /**
     * The most recent scan reply, retained for diagnostics after a failure.
     *
     * @return array<string, mixed>
     */
    public function lastScanResult(): array
    {
        return $this->session->lastScanResult();
    }
}
