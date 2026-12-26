<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Closure;
use Knossos\Configuration\ProjectConfiguration;

/**
 * Starts `knossos warm-metrics` for a project in the background, once a scan
 * has published its snapshot ({@see \Knossos\Query\SnapshotMetricsWarmer}).
 *
 * The warmer runs detached: in a session of its own (`setsid -f`, so it is
 * nobody's child and no process group a caller signals reaches it), at a
 * lower priority (`nice`), with stdin, stdout and stderr on /dev/null and
 * the low descriptors closed, so no pipe a caller reads to its end and no
 * lock a caller holds stays open in it. A caller never waits for it: the scan
 * has already returned its answer by the time it computes anything. Where there
 * is no `setsid`, as on macOS, PHP makes that session ({@see self::detached()}).
 *
 * It is off with `KNOSSOS_NO_WARM=1` in the environment (the test suites set
 * it, so no test leaves a process behind) and for a project whose
 * `knossos.json` sets `limits.warm_metrics` to false.
 */
final readonly class MetricsWarmSpawner
{
    /** The environment variable that turns warming off. */
    public const DISABLE_ENV = 'KNOSSOS_NO_WARM';

    /**
     * Closes descriptors 3 to 9, then runs its arguments. A child inherits
     * what PHP opened without close-on-exec, such as the shared watcher's lock
     * file its scan process inherited in turn, and a warmer that kept one would
     * hold the lock after its owner exits. A POSIX shell names no descriptor
     * past 9; SQLite opens its files close-on-exec.
     */
    private const CLOSE_AND_RUN = 'for fd in 3 4 5 6 7 8 9; do eval "exec $fd>&-"; done; exec "$@"';

    /** The same, for a system without `setsid`: left running in the background. */
    private const CLOSE_AND_LEAVE = 'for fd in 3 4 5 6 7 8 9; do eval "exec $fd>&-"; done; "$@" &';

    /** What `setsid` does, in PHP: a session of its own, and the command in it. */
    private const OWN_SESSION = 'function_exists("posix_setsid") && posix_setsid(); proc_close(proc_open(array_slice($argv, 1), [], $pipes));';

    /**
     * @param string $installationRoot where `bin/knossos` lives
     * @param string $databasePath the graph database the warmer reads and stores into
     * @param (Closure(list<string>): bool)|null $start runs the command line, true when it started; a test's stand-in
     */
    public function __construct(
        private string $installationRoot,
        private string $databasePath,
        private ?Closure $start = null,
    ) {}

    /**
     * Whether warming is off: `KNOSSOS_NO_WARM` set to anything but empty or
     * `0`, or `limits.warm_metrics` false in the project's configuration.
     */
    public static function disabled(?ProjectConfiguration $configuration = null): bool
    {
        $environment = getenv(self::DISABLE_ENV);

        return ($environment !== false && $environment !== '' && $environment !== '0') || $configuration?->warmMetrics === false;
    }

    /**
     * Starts a warmer for `$projectId`, and says whether it did. Not for a
     * database that is no file, nor where there is no shell.
     */
    public function spawn(string $projectId): bool
    {
        return $this->launch('warm-metrics', $projectId);
    }

    /**
     * Brings the database to this version's schema in the background, and says whether it started.
     *
     * Opening the database is what upgrades it. An upgrade that rewrites a
     * large one takes minutes; left to the first command after an update it
     * would run inside a session's hook, be stopped at the hook's time limit
     * and start over in the next. Off with `KNOSSOS_NO_WARM`, as all other
     * background work is; the first command then upgrades it.
     */
    public function upgrade(): bool
    {
        return !self::disabled() && $this->launchCommand(['list-projects', '--limit=1']);
    }

    /** Run either post-scan job with the same descriptor and session isolation. */
    public function launch(string $job, string $projectId): bool
    {
        return $this->launchCommand([$job, $projectId, '--foreground']);
    }

    /**
     * Run one command of this installation on the database, detached.
     *
     * @param list<string> $arguments
     */
    private function launchCommand(array $arguments): bool
    {
        $shell = self::firstExecutable(['/bin/sh', '/usr/bin/sh']);
        if ($shell === null || !is_file($this->databasePath)) {
            return false;
        }
        $command = self::detached(
            [PHP_BINARY, $this->installationRoot . '/bin/knossos', ...$arguments, '--db=' . $this->databasePath],
            $shell,
            self::firstExecutable(['/usr/bin/setsid', '/bin/setsid']),
            self::firstExecutable(['/usr/bin/nice', '/bin/nice']),
        );

        return ($this->start ?? self::detach(...))($command);
    }

    /**
     * `$command` as one that returns at once and leaves it running, out of
     * reach of whatever stops the caller's process group.
     *
     * It runs in a session of its own, so neither a hook's time limit nor a
     * closed terminal, which signal the caller's process group, reaches it.
     * macOS has no `setsid` command; there a PHP process makes the session and
     * waits in it. The shell's job control would not do: without a terminal
     * not every shell has it.
     *
     * @param list<string> $command
     * @return list<string>
     */
    public static function detached(array $command, string $shell, ?string $setsid, ?string $nice): array
    {
        $command = [...($nice === null ? [] : [$nice, '-n', '10']), ...$command];

        return $setsid === null
            ? [$shell, '-c', self::CLOSE_AND_LEAVE, 'knossos-warm', PHP_BINARY, '-r', self::OWN_SESSION, '--', ...$command]
            : [$shell, '-c', self::CLOSE_AND_RUN, 'knossos-warm', $setsid, '-f', ...$command];
    }

    /**
     * Runs `$command` with stdin, stdout and stderr on /dev/null and waits for
     * it to exit, which `setsid -f` does once it has forked the warmer off.
     *
     * @param list<string> $command
     * @param array<string,string>|null $environment Child-only settings, or inherit unchanged.
     */
    public static function detach(array $command, ?array $environment = null): bool
    {
        $null = [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        $process = @proc_open($command, $null, $pipes, env_vars: $environment);

        return is_resource($process) && proc_close($process) === 0;
    }

    /**
     * The first of `$paths` that is an executable file, or null.
     *
     * @param list<string> $paths
     */
    private static function firstExecutable(array $paths): ?string
    {
        foreach ($paths as $path) {
            if (PHP_OS_FAMILY !== 'Windows' && is_executable($path)) {
                return $path;
            }
        }

        return null;
    }
}
