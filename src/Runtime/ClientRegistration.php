<?php

declare(strict_types=1);

namespace Knossos\Runtime;

use Knossos\Filesystem\RegularFileOpener;
use Knossos\Install\Installation;
use Knossos\Scanner\Worker\NdjsonRpcChannel;
use Knossos\Scanner\Worker\WorkerLimits;
use Knossos\Scanner\Worker\WorkerProcessSupervisor;
use Throwable;

/**
 * The one user-scope knossos registration. Project settings require separate
 * trust decisions. No settings values from this object belong in a report.
 */
final readonly class ClientRegistration
{
    private const LIMIT = 4_194_304;

    private function __construct(
        public string $kind,
        public string $launcher = 'unknown',
        public ?string $command = null,
        public ?string $dataDirectory = null,
        public ?string $rootsFile = null,
    ) {}

    /** User profile only. Never resolve a missing home relative to a project. */
    public static function path(string $client): ?string
    {
        $home = getenv('HOME');
        $codex = getenv('CODEX_HOME');
        $claude = getenv('CLAUDE_CONFIG_DIR');
        // An alternate Claude profile may keep its global state elsewhere.
        // Never diagnose or offer to repair the default account in its place.
        if ($client === 'claude' && $claude !== false && $claude !== '') {
            return null;
        }
        $profile = match ($client) {
            'codex' => $codex !== false && $codex !== '' ? $codex : ($home ? $home . '/.codex' : ''),
            'claude' => $home ?: '',
            default => '',
        };
        if (!str_starts_with($profile, '/')) {
            return null;
        }
        return rtrim($profile, '/') . ($client === 'codex' ? '/config.toml' : '/.claude.json');
    }

    /** Read a bounded regular file, keeping permission failures distinct from absence. */
    public static function read(string $client, string $installationRoot): self
    {
        $path = self::path($client);
        if ($path === null || is_link($path)) {
            return new self('unsupported');
        }
        $file = RegularFileOpener::open($path, self::LIMIT);
        if ($file === null) {
            return new self(self::missing($path) ? 'absent' : 'permission_denied');
        }
        try {
            $contents = @stream_get_contents($file, self::LIMIT + 1);
            return $contents === false ? new self('permission_denied') : self::parse($client, $contents, $installationRoot);
        } finally {
            fclose($file);
        }
    }

    /** Classify exact bytes so an editor can check its snapshot and its proposed change independently. */
    public static function parse(string $client, string $contents, string $installationRoot): self
    {
        if (strlen($contents) > self::LIMIT || !in_array($client, ['claude', 'codex'], true)) {
            return new self('unsupported');
        }
        $process = new WorkerProcessSupervisor(
            ['python3', '-I', '-B', '-S', '-c', self::PARSE],
            ['PATH' => '/usr/local/bin:/usr/bin:/bin:/opt/homebrew/bin'],
        );
        try {
            $channel = new NdjsonRpcChannel($process, new WorkerLimits(2000, 65536, 65536), self::LIMIT * 6 + 128);
            $deadline = $channel->beginRequest();
            $channel->send(['client' => $client, 'contents' => $contents]);
            $fields = $channel->readMessage($deadline);
            if ($fields['kind'] !== 'stdio') {
                return new self($fields['kind']);
            }
            return self::local($fields['command'], $fields['serve'], $fields['data'], $fields['roots'], $installationRoot);
        } catch (Throwable) {
            return new self('unsupported');
        } finally {
            $process->close(true);
        }
    }

    /** Only the current checkout's exact launcher is eligible for an isolated probe. */
    private static function local(string $command, bool $serve, ?string $data, ?string $roots, string $root): self
    {
        $wrapper = !$serve && str_ends_with($command, '/tools/mcp-serve');
        $binary = $serve && str_ends_with($command, '/knossos');
        if ((!$wrapper && !$binary) || is_link($command)) {
            return new self('custom');
        }
        $state = match (true) {
            self::missing($command) => 'missing',
            !is_file($command), !is_readable($command) => 'permission_denied',
            !is_executable($command) => 'not_executable',
            default => 'executable',
        };
        $installation = $binary ? new Installation($root) : null;
        $kind = match (true) {
            $wrapper && $command === $root . '/tools/mcp-serve' => 'local',
            $binary && $command === $root . '/bin/knossos' => 'local',
            $installation?->installDir !== null && $installation->launcher() === $command => 'installed',
            $wrapper && $state === 'missing' => 'stale',
            default => 'custom',
        };
        return new self($kind, $state, $command, $data, $roots);
    }

    /** A failed stat below an inaccessible directory cannot establish absence. */
    private static function missing(string $path): bool
    {
        if (@lstat($path) !== false) {
            return false;
        }
        $parent = dirname($path);
        while ($parent !== '/' && @lstat($parent) === false) {
            $parent = dirname($parent);
        }
        return is_dir($parent) && is_executable($parent);
    }

    /**
     * Use the required Python 3.11 runtime's TOML grammar and reject ambiguous
     * JSON keys too. The isolated parser returns only recognized fields.
     * Do not interpolate paths or import modules from cwd or user profiles.
     */
    private const PARSE = <<<'PY'
        import json, sys, tomllib

        def unique(pairs):
            obj = dict(pairs)
            if len(obj) != len(pairs):
                raise ValueError()
            return obj

        def reject_constant(value):
            raise ValueError()

        def registration(client, contents):
            if client == 'codex':
                servers = tomllib.loads(contents).get('mcp_servers', {})
            else:
                servers = json.loads(contents, object_pairs_hook=unique, parse_constant=reject_constant).get('mcpServers', {})
            if not isinstance(servers, dict):
                return dict(kind='malformed')
            if 'knossos' not in servers:
                return dict(kind='absent')
            entry = servers['knossos']
            if not isinstance(entry, dict):
                return dict(kind='malformed')
            if 'url' in entry or entry.get('type') in ('http', 'sse'):
                return dict(kind='remote')
            command = entry.get('command')
            args = entry.get('args', [])
            env = entry.get('env', {})
            if not isinstance(command, str) or not isinstance(env, dict) or not isinstance(args, list):
                return dict(kind='malformed')
            if set(entry) - {'type', 'command', 'args', 'env', 'enabled'} or entry.get('enabled', True) is not True:
                return dict(kind='custom')
            if entry.get('type', 'stdio') != 'stdio' or args not in ([], ['serve']):
                return dict(kind='custom')
            if set(env) - {'KNOSSOS_DATA_DIR', 'KNOSSOS_ROOTS_FILE'}:
                return dict(kind='custom')
            for path in [command, *env.values()]:
                if not isinstance(path, str) or not path.startswith('/') or '$' in path or not path.isprintable():
                    return dict(kind='custom')
            if any(part in ('', '.', '..') for part in command.split('/')[1:]):
                return dict(kind='custom')
            return dict(kind='stdio', command=command, serve=bool(args),
                        data=env.get('KNOSSOS_DATA_DIR'), roots=env.get('KNOSSOS_ROOTS_FILE'))

        try:
            result = registration(**json.loads(sys.stdin.readline()))
        except (ValueError, AttributeError, RecursionError):
            result = dict(kind='malformed')
        print(json.dumps(dict(jsonrpc='2.0', **result)), flush=True)
        PY;
}
