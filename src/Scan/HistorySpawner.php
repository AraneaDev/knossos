<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Closure;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Roots\AllowedRoots;
use Throwable;

/** Schedule one detached history job. The child rechecks root access and owns the writer lock. */
final readonly class HistorySpawner
{
    /** @param (Closure(list<string>): bool)|null $start Override process launch for tests. */
    public function __construct(private string $installationRoot, private string $databasePath, private ?Closure $start = null) {}

    /**
     * Carry only this canonical project into a scan or detached worker.
     * A file grant must still exist at each Git access. An intermediate
     * scan must never upgrade it to the scan command's explicit path grant.
     *
     * @return array<string,string>
     */
    public static function environment(string $root, AllowedRoots $roots): array
    {
        $roots = self::inherited($root) ?? $roots;
        return [
            'KNOSSOS_HISTORY_ROOT' => $root,
            'KNOSSOS_HISTORY_SOURCE' => $roots->staticallyAllows($root) ? 'static' : 'file',
            'KNOSSOS_HISTORY_FILE' => $roots->configPath() ?? '',
        ];
    }

    /** Null denotes an ordinary invocation. Never widen a mismatched child grant. */
    public static function inherited(string $root): ?AllowedRoots
    {
        $expected = getenv('KNOSSOS_HISTORY_ROOT');
        if ($expected === false) {
            return null;
        }
        if ($expected !== $root || realpath($root) !== $root) {
            return new AllowedRoots([]);
        }
        return getenv('KNOSSOS_HISTORY_SOURCE') === 'static'
            ? new AllowedRoots([$root])
            : new AllowedRoots([], getenv('KNOSSOS_HISTORY_FILE') ?: null);
    }

    /** A watcher may see Git or configuration changes without a structural rescan. */
    public function poll(string $projectId, string $root, AllowedRoots $roots): void
    {
        try {
            if (!MetricsWarmSpawner::disabled() && ProjectConfigurationLoader::load($root, $roots)->historyEnabled) {
                $this->spawn($projectId, (string) realpath($root), $roots);
            }
        } catch (Throwable) {
            // Retry on a later poll. The watcher still serves the active graph.
        }
    }

    /** Never fail an already published scan, even if process creation is disabled. */
    public function spawn(string $projectId, string $root, AllowedRoots $roots): bool
    {
        try {
            if (MetricsWarmSpawner::disabled() || realpath($root) !== $root) {
                return false;
            }
            $environment = self::environment($root, $roots);
            $start = $this->start ?? static fn(array $command): bool => MetricsWarmSpawner::detach($command, $environment + getenv());
            return (new MetricsWarmSpawner($this->installationRoot, $this->databasePath, $start))->launch('history-refresh', $projectId);
        } catch (Throwable) {
            return false;
        }
    }
}
