<?php

declare(strict_types=1);

namespace Knossos\Runtime;

use Knossos\Discovery\SourceClassifier;
use Knossos\Filesystem\RegularFileOpener;
use Knossos\Git\GitProcessRunner;
use Knossos\Install\Installation;
use Knossos\Scan\LanguageDescriptor;
use Knossos\Scan\ScanFailureClass;
use Knossos\Scan\ScanFailureLog;
use Knossos\Scanner\Worker\ProcessScannerClient;
use Knossos\Scanner\Worker\WorkerSourceHash;
use PDO;
use Throwable;

/**
 * Checks that this installation can actually scan.
 *
 * Verifies the runtimes, required extensions, database integrity and migrations,
 * data-directory writability, and starts each scanner worker to confirm it
 * answers on the expected protocol. Every check is reported rather than thrown,
 * so one failure does not hide the others — the usual reason to run this is that
 * something already went wrong and the cause is not obvious.
 */
final readonly class DoctorService
{
    /**
     * The lowest version of each runtime this release supports.
     *
     * Each is a floor with no ceiling — see {@see RuntimeVersionRequirement} for
     * why a newer major is accepted rather than reported as unsupported.
     */
    private const FLOORS = [
        'php' => ['PHP', '/^(\d+\.\d+)\./', '8.3'],
        'node' => ['Node', '/^v(\d+)\./', '24'],
        'python' => ['Python', '/^Python (\d+\.\d+)\./', '3.11'],
    ];

    /**
     * The PHP extensions this release needs, each a `php.extension.<name>` check.
     *
     * tokenizer is the PHP worker's: nikic/php-parser lexes with it. ffi is the
     * file opener's (RegularFileOpener): without it every file read starts a
     * process, and filesystem.opener fails as well. install.sh
     * asks a host's PHP for exactly these before it chooses native mode
     * (InstallDetectionTest ties the two lists).
     */
    public const REQUIRED_EXTENSIONS = ['json', 'mbstring', 'pdo', 'pdo_sqlite', 'tokenizer', 'ffi'];

    public function __construct(private PDO $pdo, private string $installationRoot, private string $databasePath) {}

    /** The version floor for one runtime, by the key it is registered under in {@see self::FLOORS}. */
    private static function requirement(string $runtime): RuntimeVersionRequirement
    {
        [$name, $pattern, $minimum] = self::FLOORS[$runtime];

        return new RuntimeVersionRequirement($name, $pattern, $minimum);
    }

    /**
     * User registrations only. No ordinary database or worker checks run here.
     *
     * @return array{ok:bool,clients:array<string,array<string,string|null>>}
     */
    public static function clients(string $installationRoot, string $databasePath): array
    {
        $diagnostics = new ClientDiagnostics($installationRoot, $databasePath);
        $clients = [];
        foreach (['claude', 'codex'] as $name) {
            $clients[$name] = $diagnostics->inspect(ClientRegistration::read($name, $installationRoot));
        }
        return ['ok' => !in_array('error', array_column($clients, 'status'), true), 'clients' => $clients];
    }

    /**
     * Run every check, reporting each rather than stopping at the first failure.
     *
     * `warnings` counts the checks that passed with a warning: they leave the
     * report `ok`, so a headline that reads only `ok` would bury them.
     *
     * @return array{ok: bool, warnings: int, checks: list<array{name: string, status: string, detail: string}>}
     */
    public function run(): array
    {
        $checks = [];
        $this->check($checks, 'php.version', static fn(): string => self::requirement('php')->verify(PHP_VERSION));
        $this->check($checks, 'php.memory_limit', static function (): string {
            $limit = MemoryLimit::applied();
            $detail = sprintf('%s (%s)', (string) ini_get('memory_limit'), $limit->source);
            if ($limit->failure !== null) {
                throw new \RuntimeException(sprintf('%s; %s', $detail, $limit->failure));
            }
            if ($limit->rejected !== null) {
                throw new \RuntimeException(sprintf('%s; %s=%s is not a valid size', $detail, MemoryLimit::ENVIRONMENT_VARIABLE, $limit->rejected));
            }
            return $detail;
        });
        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $this->check($checks, 'php.extension.' . $extension, static fn(): string => extension_loaded($extension) ? 'loaded' : throw new \RuntimeException('missing'));
        }
        $this->check($checks, 'installation', fn(): string => (new Installation($this->installationRoot))->describe());
        $this->check($checks, 'node.version', fn(): string => self::requirement('node')->verify($this->command(['node', '--version'], hardenGitConfig: false)));
        $this->check($checks, 'git.version', fn(): string => $this->command(['git', '--version']));
        $this->check($checks, 'python.version', fn(): string => self::requirement('python')->verify($this->command(['python3', '--version'], hardenGitConfig: false)));
        $this->check($checks, 'sqlite.integrity', function (): string {
            $result = (string) $this->pdo->query('PRAGMA quick_check')->fetchColumn();
            if ($result !== 'ok') {
                throw new \RuntimeException($result);
            }
            return $result;
        });
        $this->check($checks, 'sqlite.foreign_keys', fn(): string => (string) $this->pdo->query('PRAGMA foreign_keys')->fetchColumn() === '1' ? 'enabled' : throw new \RuntimeException('disabled'));
        $this->check($checks, 'sqlite.migrations', function (): string {
            $applied = array_map('strval', $this->pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
            $missing = array_values(array_diff($this->knownMigrations(), $applied));
            sort($missing);
            if ($missing !== []) {
                throw new \RuntimeException(sprintf('The database lacks migrations this checkout has: %s. A server started before the pull that added them runs older code: reconnect it, or run any knossos command, which applies them.', implode(', ', $missing)));
            }
            if ($applied === []) {
                throw new \RuntimeException('No migrations are applied.');
            }
            return sprintf('%d applied', count($applied));
        });
        $this->compareMigrations($checks);
        if ($this->databasePath !== ':memory:') {
            $this->check($checks, 'data.writable', fn(): string => is_writable(dirname($this->databasePath)) ? dirname($this->databasePath) : throw new \RuntimeException('Data directory is not writable.'));
        }
        $checks[] = $this->scanFailures();
        $helper = RegularFileOpener::whyHelper();
        $checks[] = $helper !== null
            ? ['name' => 'filesystem.opener', 'status' => 'error', 'detail' => $helper]
            : ['name' => 'filesystem.opener', 'status' => 'ok', 'detail' => 'ffi'];
        // Sourced from LanguageDescriptor rather than repeated here, so scan and
        // doctor cannot disagree about a worker's command or its availability.
        foreach (LanguageDescriptor::defaults($this->installationRoot) as $descriptor) {
            $this->worker($checks, $descriptor);
        }

        $count = static fn(string $status): int => count(array_filter($checks, static fn(array $check): bool => $check['status'] === $status));

        return ['ok' => $count('error') === 0, 'warnings' => $count('warning'), 'checks' => $checks];
    }

    /**
     * What the scan failure log holds: a warning for a failure under a day old, so a pane that
     * keeps failing has its reason named here, and ok for an empty log or older lines.
     *
     * @return array{name: string, status: string, detail: string}
     */
    private function scanFailures(): array
    {
        $recent = ScanFailureLog::forDatabase($this->databasePath)?->recent(50) ?? [];
        if ($recent === []) {
            return ['name' => 'scan.failures', 'status' => 'ok', 'detail' => 'none recorded'];
        }
        $fresh = array_values(array_filter($recent, static fn(array $failure): bool => (strtotime((string) ($failure['at'] ?? '')) ?: 0) > time() - 86400));
        if ($fresh === []) {
            return ['name' => 'scan.failures', 'status' => 'ok', 'detail' => 'none in the last 24 hours'];
        }
        $lines = array_map(static fn(array $failure): string => sprintf(
            '%s (%s, started by %s)',
            ScanFailureClass::wording((string) ($failure['class'] ?? 'other'), (string) ($failure['message'] ?? ''), isset($failure['signal']) ? (int) $failure['signal'] : null),
            (string) ($failure['root'] ?? 'unknown'),
            (string) ($failure['started_by'] ?? 'unknown'),
        ), array_slice($fresh, 0, 3));

        return ['name' => 'scan.failures', 'status' => 'warning', 'detail' => sprintf('%d in the last 24 hours, latest first: %s', count($fresh), implode('; ', $lines))];
    }

    /**
     * Record one check's outcome, converting a throw into a reported error.
     *
     * @param list<array{name: string, status: string, detail: string}> $checks
     */
    private function check(array &$checks, string $name, callable $operation): void
    {
        try {
            $checks[] = ['name' => $name, 'status' => 'ok', 'detail' => trim((string) $operation())];
        } catch (Throwable $error) {
            $checks[] = ['name' => $name, 'status' => 'error', 'detail' => $error->getMessage()];
        }
    }

    /**
     * Start one language worker and confirm its identity and protocol version.
     *
     * An optional worker that is not installed reports `skipped`, not `error`:
     * a language whose toolchain the operator never installed is a capability
     * they do not have, not a fault in the installation they do. Reporting it
     * as `skipped` rather than omitting the check entirely keeps that
     * capability visible in `doctor` output, so an operator can tell "not
     * installed" apart from "not a thing". `run()` counts only `error` checks
     * when deciding overall health, and the CLI renderer prints whatever
     * status it is given, so neither needed a change for the new status value.
     *
     * The command and the manifest it must answer with both come from the
     * descriptor ({@see \Knossos\Scanner\Protocol\ScannerManifest::assertDescribes()}),
     * so this cannot drift from what a scan actually launches. The id
     * convention is `knossos.<key>`, which every packaged worker follows.
     *
     * @param list<array{name: string, status: string, detail: string}> $checks
     */
    private function worker(array &$checks, LanguageDescriptor $descriptor): void
    {
        $name = 'worker.' . $descriptor->key;
        if (!$descriptor->isInstalled()) {
            $checks[] = ['name' => $name, 'status' => 'skipped', 'detail' => 'not installed: ' . $descriptor->command[0]];
            return;
        }
        $built = null;
        $this->check($checks, $name, static function () use ($descriptor, &$built): string {
            $client = new ProcessScannerClient($descriptor->command);
            try {
                $manifest = $client->initialize();
                // The id, languages, routed extensions and added-files
                // capability the descriptor launches this worker for.
                $manifest->assertDescribes($descriptor->scannerId(), $descriptor->languages, SourceClassifier::extensionsFor($descriptor->languages), $descriptor->addedFilesAffectAll);
                $built = $manifest->sourceHash;
                return $manifest->id . '@' . $manifest->version . ' protocol ' . $manifest->protocolVersion;
            } finally {
                $client->shutdown();
            }
        });
        $this->compareSource($checks, $descriptor, $built);
    }

    /**
     * The migration versions this installation ships, by file name, or none without a migrations directory.
     *
     * @return list<string>
     */
    private function knownMigrations(): array
    {
        return array_map(static fn(string $file): string => basename($file, '.sql'), glob($this->installationRoot . '/migrations/*.sql') ?: []);
    }

    /**
     * Downgrade the migrations check to a warning when the database carries versions this checkout lacks.
     *
     * Every process applies its own checkout's pending migrations when it opens
     * the database, and never complains about versions it has no file for. A
     * database a newer Knossos migrated therefore opens without error under an
     * older one, whose queries may not expect the newer schema. That is a
     * warning, not an error: the database still opens. An installation without
     * a migrations directory has nothing to compare against and is left alone.
     *
     * @param non-empty-list<array{name: string, status: string, detail: string}> $checks
     */
    private function compareMigrations(array &$checks): void
    {
        $last = array_key_last($checks);
        $known = $this->knownMigrations();
        if ($checks[$last]['status'] !== 'ok' || $known === []) {
            return;
        }
        $applied = $this->pdo->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
        $unknown = array_values(array_diff(array_map('strval', $applied), $known));
        if ($unknown === []) {
            return;
        }
        $checks[$last]['status'] = 'warning';
        // No command deletes the row: the schema change it records stays in
        // the database, and hiding that difference would be worse than the warning.
        $checks[$last]['detail'] .= sprintf(
            '; the database has migrations this checkout does not know (%s): it was used by a newer Knossos. Update this checkout, or point it at its own data directory. If they came from a branch that was dropped, their schema changes stay in the database; once you know they are harmless, clear the warning by running %s in %s. If such a branch lands later, its migration runs again on the schema it already changed.',
            implode(', ', $unknown),
            implode('; ', array_map(static fn(string $version): string => sprintf("DELETE FROM schema_migrations WHERE version = '%s'", str_replace("'", "''", $version)), $unknown)),
            $this->databasePath,
        );
    }

    /**
     * Downgrade the last worker check to a warning when its binary was built from other source.
     *
     * Only a compiled worker, one with a `Cargo.toml` beside its `src/`, is
     * compared. `git pull` updates that source but not the git-ignored binary,
     * so a binary whose embedded `source_hash` differs from the checkout's, or
     * that announces none because it predates the field, runs code older than
     * the checkout. That is a warning, not an error: the worker still works.
     * The comparison hashes content ({@see WorkerSourceHash}), never mtimes,
     * which a checkout resets, and never runs cargo.
     *
     * @param non-empty-list<array{name: string, status: string, detail: string}> $checks
     */
    private function compareSource(array &$checks, LanguageDescriptor $descriptor, ?string $built): void
    {
        $last = array_key_last($checks);
        $root = $this->installationRoot . '/workers/' . $descriptor->key;
        $source = is_file($root . '/Cargo.toml') ? WorkerSourceHash::of($root) : null;
        if ($checks[$last]['status'] !== 'ok' || $source === null || $source === $built) {
            return;
        }
        $checks[$last]['status'] = 'warning';
        $checks[$last]['detail'] .= sprintf(
            '; the binary was not built from the source in workers/%1$s (%2$s), so scans do not run the checked-out code.'
            . ' Rebuild it: run tools/install, or `cargo build --release --locked` in workers/%1$s and copy target/release/%3$s into workers/%1$s/bin/',
            $descriptor->key,
            $built === null
                ? 'the binary predates source hashes'
                : sprintf('binary %s, checkout %s', substr($built, 0, 12), substr($source, 0, 12)),
            basename($descriptor->command[0]),
        );
    }

    /**
     * Run a short-lived version probe under a deadline with non-blocking,
     * bounded reads. Reuses {@see GitProcessRunner}'s select/deadline loop so a
     * chatty or hung probe (e.g. one that floods stderr while stdout stays open)
     * cannot deadlock `doctor` the way sequential blocking pipe reads would.
     *
     * `$hardenGitConfig` must be false for any binary other than `git` itself:
     * the forced `-c key=value` overrides are Git syntax that other binaries
     * (`node`, `python3`) do not understand.
     *
     * @param non-empty-list<string> $command
     */
    private function command(array $command, bool $hardenGitConfig = true): string
    {
        return trim((new GitProcessRunner(hardenGitConfig: $hardenGitConfig))->run($command, 5000, 'command probe'));
    }
}
