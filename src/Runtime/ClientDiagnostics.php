<?php

declare(strict_types=1);

namespace Knossos\Runtime;

use Knossos\Roots\AllowedRoots;
use Knossos\Scanner\Worker\NdjsonRpcChannel;
use Knossos\Scanner\Worker\WorkerErrorCode;
use Knossos\Scanner\Worker\WorkerException;
use Knossos\Scanner\Worker\WorkerLimits;
use Knossos\Scanner\Worker\WorkerProcessSupervisor;
use Throwable;

/** Compare user registrations to the CLI without opening any configured graph or starting a client. */
final readonly class ClientDiagnostics
{
    /** Probe the legacy handshake supported by older installations, independent of server negotiation. */
    private const PROBE_VERSION = '2025-11-25';

    public function __construct(private string $installationRoot, private string $databasePath, private int $timeoutMs = 4000) {}

    /**
     * Only fixed states and a validated product version may reach either renderer.
     *
     * @return array<string,string|null>
     */
    public function inspect(ClientRegistration $registration): array
    {
        $data = $registration->dataDirectory;
        $roots = $registration->rootsFile ?? ($data === null ? null : rtrim($data, '/') . '/roots.json');
        $report = [
            'scope' => 'user',
            'kind' => $registration->kind,
            'launcher' => $registration->launcher,
            'cli_version' => Version::CURRENT,
            'server_version' => null,
            'version_agreement' => 'unknown',
            'data' => self::alignment($data === null ? null : DataDirectory::databaseIn($data), $this->databasePath),
            'roots' => self::alignment($roots, AllowedRoots::defaultConfigPath($this->databasePath)),
            'permissions' => self::permissions($registration, $roots),
            'handshake' => 'skipped',
            'live_connection' => 'unverified',
        ];
        if ($registration->kind === 'local' && $registration->launcher === 'executable') {
            [$state, $version] = $this->probe($registration);
            $report['handshake'] = $state;
            $report['server_version'] = $version;
            if ($version !== null) {
                $report['version_agreement'] = $version === Version::CURRENT ? 'match' : 'mismatch';
            }
        }
        [$status, $remedy] = self::advice($report);
        return $report + ['status' => $status, 'remedy' => $remedy];
    }

    /** Compare configured paths only. A client's inherited environment is unknown. */
    private static function alignment(?string $configured, string $expected): string
    {
        if ($configured === null) {
            return 'unknown';
        }
        return rtrim($configured, '/') === rtrim($expected, '/') ? 'aligned' : 'different';
    }

    /** Check settings and graph access without opening the configured database. */
    private static function permissions(ClientRegistration $registration, ?string $roots): string
    {
        $data = $registration->dataDirectory;
        return match (true) {
            $registration->kind === 'permission_denied' => 'settings_denied',
            in_array($registration->launcher, ['permission_denied', 'not_executable'], true) => 'launcher_denied',
            $data !== null && !self::accessibleDirectory($data, true) => 'data_denied',
            $data !== null && !self::accessibleFile(DataDirectory::databaseIn($data), true) => 'database_denied',
            $roots !== null && !self::accessibleFile($roots, false) => 'roots_denied',
            default => 'none_detected',
        };
    }

    /** A missing path can be usable only if the nearest existing directory allows traversal. */
    private static function accessibleDirectory(string $path, bool $write): bool
    {
        while (@lstat($path) === false) {
            $parent = dirname($path);
            if ($parent === $path) {
                return false;
            }
            $path = $parent;
        }
        return is_dir($path) && is_executable($path) && (!$write || is_writable($path));
    }

    /** Absent files are allowed. A dangling symlink or an inaccessible parent is not absence. */
    private static function accessibleFile(string $path, bool $write): bool
    {
        if (@lstat($path) === false) {
            return self::accessibleDirectory(dirname($path), $write);
        }
        return is_file($path) && is_readable($path) && (!$write || is_writable($path));
    }

    /**
     * Give the first actionable remedy, retaining every independent state in the report.
     *
     * @param array<string,string|null> $report
     * @return array{string,string}
     */
    private static function advice(array $report): array
    {
        return match (true) {
            $report['kind'] === 'absent' => ['skipped', 'Optional user registration absent. Check project settings separately.'],
            $report['kind'] === 'malformed' => ['error', 'Correct the client settings syntax and knossos entry.'],
            $report['kind'] === 'unsupported' => ['manual', 'Check the user profile format and Python 3.11+ availability.'],
            in_array($report['kind'], ['custom', 'remote'], true) => ['manual', 'Verify the custom or remote command manually in the client.'],
            $report['launcher'] === 'missing' => ['error', 'Update the missing launcher path to the current Knossos installation.'],
            $report['permissions'] === 'database_denied' => ['error', 'Check that knossos.sqlite is a readable, writable regular file.'],
            $report['permissions'] !== 'none_detected' => ['error', 'Check access to the indicated settings, launcher, data directory or roots file.'],
            $report['kind'] === 'installed' => ['manual', 'Verify the installed wrapper with server_info in a fresh session.'],
            $report['handshake'] !== 'isolated_ok' => ['error', 'Check launcher dependencies and retry the isolated handshake.'],
            $report['version_agreement'] === 'mismatch' => ['error', 'Update the server and CLI to the same version.'],
            $report['roots'] === 'different', $report['data'] === 'different' => ['error', 'Compare KNOSSOS_DATA_DIR/knossos.sqlite and KNOSSOS_ROOTS_FILE with the CLI database and roots file.'],
            default => ['ok', 'Confirm live paths and version with server_info in a fresh client session.'],
        };
    }

    /**
     * Start only fixed product commands, with a private root, graph and log.
     * The channel caps both frame size and total wait, and closes the process tree.
     *
     * @return array{string,?string}
     */
    private function probe(ClientRegistration $registration): array
    {
        $launcher = $this->installationRoot . '/tools/mcp-serve';
        $binary = $this->installationRoot . '/bin/knossos';
        $command = match ($registration->command) {
            $launcher => [$launcher],
            $binary => [$binary, 'serve'],
            default => null,
        };
        $dir = sys_get_temp_dir() . '/knossos-doctor-' . bin2hex(random_bytes(12));
        if ($command === null || !@mkdir($dir, 0700)) {
            return ['failed', null];
        }
        $process = new WorkerProcessSupervisor($command, [
            'PATH' => dirname(PHP_BINARY) . ':/usr/bin:/bin',
            'HOME' => $dir,
            'KNOSSOS_DATA_DIR' => $dir,
            'KNOSSOS_ALLOWED_ROOTS' => $dir,
            'KNOSSOS_NO_WARM' => '1',
        ]);
        try {
            $channel = new NdjsonRpcChannel($process, new WorkerLimits($this->timeoutMs, 65536, 131072, requestCeilingMs: $this->timeoutMs));
            $version = self::exchange($channel);
            return $version === null ? ['failed', null] : ['isolated_ok', $version];
        } catch (WorkerException $error) {
            return [$error->diagnosticCode === WorkerErrorCode::Timeout->value ? 'timeout' : 'failed', null];
        } catch (Throwable) {
            return ['failed', null];
        } finally {
            $process->close(true);
            foreach (@scandir($dir) ?: [] as $file) {
                if ($file !== '.' && $file !== '..') {
                    @unlink($dir . '/' . $file);
                }
            }
            @rmdir($dir);
        }
    }

    /** Confirm both initialization and a successful server_info tool result within one deadline. */
    private static function exchange(NdjsonRpcChannel $channel): ?string
    {
        $deadline = $channel->beginRequest();
        $channel->send(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
            'protocolVersion' => self::PROBE_VERSION, 'capabilities' => (object) [],
            'clientInfo' => ['name' => 'knossos-doctor', 'version' => Version::CURRENT],
        ]]);
        $hello = $channel->readMessage($deadline);
        if (isset($hello['error']) || ($hello['id'] ?? null) !== 1 || ($hello['result']['protocolVersion'] ?? null) !== self::PROBE_VERSION
            || ($hello['result']['serverInfo']['name'] ?? null) !== 'knossos') {
            return null;
        }
        $channel->send(['jsonrpc' => '2.0', 'method' => 'notifications/initialized', 'params' => []]);
        $channel->send(['jsonrpc' => '2.0', 'id' => 2, 'method' => 'tools/call', 'params' => [
            'name' => 'server_info', 'arguments' => (object) [],
        ]]);
        $reply = $channel->readMessage($deadline);
        $info = $reply['result']['structuredContent']['data'] ?? null;
        $version = $info['version'] ?? null;
        if (isset($reply['error']) || ($reply['id'] ?? null) !== 2 || ($reply['result']['isError'] ?? false) !== false || ($info['name'] ?? null) !== 'knossos'
            || !is_string($version) || !preg_match('/^\d{1,8}\.\d{1,8}\.\d{1,8}$/D', $version)) {
            return null;
        }
        return ($hello['result']['serverInfo']['version'] ?? null) === $version ? $version : null;
    }
}
