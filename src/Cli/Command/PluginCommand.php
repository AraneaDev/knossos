<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Runtime\DataDirectory;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\MetricsWarmSpawner;
use Throwable;

/**
 * Installs the agent orientation plugin from this installation.
 *
 * Never from a public marketplace. A marketplace clone of this repository has
 * no `vendor/`, so its `bin/knossos` would not run, and the hook fails silent
 * by design: that install would produce nothing, forever, with nothing to
 * diagnose. Sourcing the plugin from a checkout that is already running the
 * server makes a serverless install impossible rather than merely discouraged.
 *
 * Its failure contract is the opposite of SessionCommand's. A bad invocation
 * here must throw, because a silent no-op would look exactly like a successful
 * install.
 */
final class PluginCommand implements CliCommand
{
    private const SCOPES = ['user', 'project', 'local'];
    private const DEFAULT_IMAGE = 'knossos:dev';

    /**
     * @param string $version what this CLI is, written into the materialised
     *   manifest. Injected the way {@see MetaCommand} takes it rather than read
     *   from {@see \Knossos\Application}, so a command stays testable without
     *   the constant the whole application is versioned by.
     */
    public function __construct(private readonly string $version = '0.0.0') {}

    /** The directories this skill was installed under by earlier releases, which an install removes from the target. */
    private const STALE_SKILLS = ['/skills/knossos', '/skills/ask-the-graph'];

    /** The directories a materialised plugin needs, in creation order. */
    private const DIRECTORIES = ['/.claude-plugin', '/hooks', '/hooks/kit', '/hooks/lib', '/hooks/mod', '/hooks/scripts', '/skills', '/skills/graph', '/types'];

    /**
     * Copied verbatim from the installation root into a materialised plugin,
     * besides the mod's own files under `hooks/`, which {@see copies()} finds
     * by walking the tree.
     */
    private const COPIES = [
        '/skills/graph/SKILL.md',
        '/types/index.d.ts',
    ];

    /** The directory the mod's files are walked from, relative to the installation root. */
    private const HOOKS_DIRECTORY = '/hooks';

    /**
     * Directories under `hooks/` the walk never descends into: the shell
     * scripts are written by each mode itself with its own substitutions, test
     * fixtures are not the mod's, and an installed dependency tree is not
     * either. Hidden directories and symlinked ones are skipped as well, see
     * {@see self::descends()}.
     */
    private const UNSHIPPED_DIRECTORIES = ['scripts', '__tests__', 'node_modules'];

    /**
     * Files under `hooks/` that stay behind: specs and tests, the ambient
     * declarations only the type-checker reads, and its configuration.
     */
    private const UNSHIPPED_FILE = '~(\.spec\.tsx?|\.test\.tsx?|\.d\.ts)$|^tsconfig.*\.json$~';

    /** The file types under `hooks/` that ship: the mod's sources and its hook configuration. */
    private const SHIPPED_FILE = '~\.(ts|tsx|json)$~';

    /** The manifest, read from the installation root and rewritten with this CLI's version. */
    private const MANIFEST = '/.claude-plugin/plugin.json';

    /** The files a materialised plugin has besides the copies and its scripts: the two it writes itself. */
    private const WRITTEN_FILES = ['.claude-plugin/plugin.json', '.claude-plugin/marketplace.json'];

    /** The host scripts' library, sourced rather than executed, with the install-time values baked in. */
    private const LIBRARY_SCRIPT = 'hooks/scripts/lib.sh';

    /**
     * The scripts both modes source verbatim: the PATH guard and the argument
     * checks the local and the container wrapper share. Sourced, like the
     * library, so none of them is made executable.
     */
    private const SHARED_SCRIPTS = ['hooks/scripts/guard.sh', 'hooks/scripts/run-args.sh'];

    /**
     * The marketplace descriptor, byte for byte as an install needs it.
     *
     * Generated rather than committed. A copy of this file at the root of the
     * public repository is what makes `claude plugin marketplace add
     * AraneaDev/knossos` resolve, and the clone it resolves to has no
     * `vendor/`: its `bin/knossos` cannot run and the hook fails silent, so
     * that install produces nothing, forever. Absent, the same command fails
     * immediately with "Marketplace file not found", which is the whole point.
     */
    private const MARKETPLACE = <<<'JSON'
        {
          "name": "knossos",
          "owner": { "name": "AraneaDev", "url": "https://github.com/AraneaDev" },
          "description": "The labyrinth mapped once, so nobody has to wander it again.",
          "plugins": [
            {
              "name": "knossos",
              "source": "./",
              "description": "Session-start architecture orientation, plus a skill for when to ask the graph."
            }
          ]
        }
        JSON . "\n";

    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return $command === 'install-agent-plugin';
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        // `db` is accepted and has no effect: the installer opens no graph,
        // and refusing it now would break a command line that passed it.
        // execute, no-register, plugin-dir, bin and data-dir are what an older
        // release's self-update passes to this one: never rename or remove them
        // (ProcessReleaseProbe::pluginArguments, PluginRefreshContractTest).
        return ['db', 'json', 'scope', 'execute', 'out', 'data', 'image', 'data-dir', 'plugin-dir', 'bin', 'no-register'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $root = $context->installationRoot();
        $out = $context->options->single($options, 'out');
        if ($out !== null) {
            $this->emit($root, $out, $options, $context);
            return CliCommand::EXIT_OK;
        }
        $scope = $context->options->single($options, 'scope') ?? 'user';
        if (!in_array($scope, self::SCOPES, true)) {
            throw new InvalidArgumentException('scope must be one of: ' . implode(', ', self::SCOPES) . '.');
        }
        $dataDir = $this->dataDirectory($context->options->single($options, 'data-dir'));
        // A checkout's own `.plugin` and `bin/knossos`; an installed release's `<install dir>/plugin` and launcher.
        $target = PluginTarget::resolve($root, $context->options->single($options, 'plugin-dir'), $context->options->single($options, 'bin'));
        $pluginDirectory = $target->directory;
        // --no-register writes the files and runs no claude command: self-update refreshes a plugin that way.
        $commands = $context->options->flag($options, 'no-register') ? [] : [
            sprintf('claude plugin marketplace add %s --scope %s', escapeshellarg($pluginDirectory), $scope),
            sprintf('claude plugin install knossos@knossos --scope %s --yes', $scope),
        ];
        $json = $context->options->flag($options, 'json');
        if (!$context->options->flag($options, 'execute')) {
            // The commands themselves, as a list, because that is the only
            // thing a preview has to say and the only thing a caller could act
            // on: a script that wants to run them, or check them, needs them
            // one per element rather than glued into a paragraph it would have
            // to parse back apart.
            $context->output(
                [
                    'scope' => $scope,
                    'plugin_directory' => $pluginDirectory,
                    'data_dir' => $dataDir,
                    'commands' => $commands,
                    'executed' => false,
                    'preview' => true,
                ],
                $json,
                implode(PHP_EOL, $commands) . PHP_EOL
                . $this->dataDirectoryLine($dataDir) . PHP_EOL
                . sprintf('The first command needs %s, which --execute writes before running it.', $pluginDirectory) . PHP_EOL
                . 'Preview only. Re-run with --execute to apply.',
            );
            return CliCommand::EXIT_OK;
        }
        // Only here, never on the preview path: a preview writes nothing at
        // all. The marketplace this install registers does not exist until now,
        // because it is derived from the installation rather than committed to
        // it; this is the one place that knows the root is an installation
        // which already runs the server.
        $scripts = $this->sharedScripts($root);
        foreach (['session-brief.sh', 'knossos-run.sh'] as $script) {
            $scripts['hooks/scripts/' . $script] = $this->read($root . '/hooks/scripts/' . $script);
        }
        // Sourced by both scripts above, so it ships with them. The data
        // location and the binary are baked in here, once: a hook cannot ask
        // the MCP server which directory it was started with, and must never
        // go looking for a binary inside the project it serves.
        $scripts[self::LIBRARY_SCRIPT] = strtr(
            $this->read($root . '/' . self::LIBRARY_SCRIPT),
            [
                '__KNOSSOS_DATA_DIR__' => $this->singleQuoted($dataDir, 'data-dir'),
                '__KNOSSOS_BIN__' => $this->singleQuoted($target->bin, 'bin'),
            ],
        );
        $copies = $this->copies($root);
        $this->materialise($root, $pluginDirectory, $copies, $scripts, prune: true);
        // Only as self-update calls it: a person installing from a checkout must not upgrade their graph to it.
        if ($commands === [] && $context->options->single($options, 'data-dir') !== null) {
            (new MetricsWarmSpawner($context->installationRoot(), DataDirectory::databaseIn($dataDir)))->upgrade();
        }
        foreach ($commands as $line) {
            $status = 0;
            passthru($line, $status);
            if ($status !== 0) {
                throw new InvalidArgumentException(sprintf('Command failed (exit %d): %s', $status, $line));
            }
        }
        // After passthru(), whose output went to STDOUT: under --json this record is the last line.
        $context->output(
            [
                'scope' => $scope,
                'plugin_directory' => $pluginDirectory,
                'data_dir' => $dataDir,
                'files' => $this->pluginFiles($copies, $scripts),
                'commands' => $commands,
                'executed' => true,
            ],
            $json,
            sprintf('Installed the plugin from %s.', $pluginDirectory) . PHP_EOL . $this->dataDirectoryLine($dataDir),
        );
        return CliCommand::EXIT_OK;
    }

    /**
     * Write a self-contained plugin directory for a containerised installation.
     *
     * All-or-nothing: anything created before a mid-way failure is removed
     * before the exception propagates, so a failed emit never leaves a
     * directory that looks like a plugin but is missing pieces. Anything that
     * was already on disk before this call, whether that is the `--out`
     * directory itself or files inside it, is left exactly as it was found.
     *
     * @param array<string, list<string>> $options
     */
    private function emit(string $root, string $out, array $options, CliCommandContext $context): void
    {
        $data = $context->options->single($options, 'data');
        if ($data === null || $data === '') {
            throw new InvalidArgumentException(
                'A containerised install needs --data=HOSTPATH, the host path of the Knossos data volume. ' .
                'A process inside the container cannot discover it.',
            );
        }
        if (!str_starts_with($data, '/')) {
            // `docker run -v` reads a relative source as a named volume, not a
            // directory, so the hooks would mount an empty graph.
            throw new InvalidArgumentException(sprintf('data must be an absolute host path, got "%s".', $data));
        }
        $image = $context->options->single($options, 'image') ?? self::DEFAULT_IMAGE;
        // The container templates ship under the host names, with the guard and
        // the argument checks they source but without the host library: they
        // run docker, so there is no binary to find and no data location to bake.
        $scripts = $this->sharedScripts($root);
        foreach (['session-brief' => 'session-brief', 'knossos-run' => 'knossos-run'] as $name => $installed) {
            $scripts['hooks/scripts/' . $installed . '.sh'] = strtr(
                $this->read($root . '/hooks/scripts/' . $name . '-container.sh'),
                [
                    '__KNOSSOS_IMAGE__' => $this->singleQuoted($image, 'image'),
                    '__KNOSSOS_DATA__' => $this->singleQuoted($data, 'data'),
                ],
            );
        }
        // Never pruned: `--out` names any directory (a person's own hooks directory among them), and what else is there is not the plugin's.
        $copies = $this->copies($root);
        $existed = $this->materialise($root, $out, $copies, $scripts, prune: false);

        $message = sprintf('Wrote a container plugin to %s.', $out);
        if ($existed) {
            $message .= PHP_EOL . 'The target directory already existed; its files were replaced.';
        }
        if ($context->options->flag($options, 'execute')) {
            $message .= PHP_EOL . '--out writes directly; --execute is not needed here and was ignored.';
        }
        if ($context->options->single($options, 'data-dir') !== null) {
            $message .= PHP_EOL . '--data-dir only applies to a host install and was ignored; the container scripts read --data.';
        }
        $message .= PHP_EOL . sprintf('Install it with: claude plugin marketplace add %s --scope user', escapeshellarg($out));
        // The directory and what is now in it, relative to that directory: a
        // caller that wants to copy, mount or checksum the emitted plugin needs
        // the file list, and absolute paths would only repeat the prefix it
        // already has. `existed` is reported because it is the one fact the
        // prose carries that changes what the caller wrote to: an emit into an
        // existing directory replaced files that were already there.
        $context->output(
            [
                'out' => $out,
                'existed' => $existed,
                'image' => $image,
                'data' => $data,
                'files' => $this->pluginFiles($copies, $scripts),
            ],
            $context->options->flag($options, 'json'),
            $message,
        );
    }

    /**
     * The scripts both modes ship verbatim, keyed by their installed path.
     *
     * @return array<string, string> installed relative path => content
     */
    private function sharedScripts(string $root): array
    {
        $scripts = [];
        foreach (self::SHARED_SCRIPTS as $relative) {
            $scripts[$relative] = $this->read($root . '/' . $relative);
        }
        return $scripts;
    }

    /**
     * Write a self-contained plugin directory at $out, with $scripts as its
     * shell scripts.
     *
     * The one place either mode writes a plugin. The two differ only in those
     * scripts: an install from a checkout ships the ones that find a binary on
     * the host, a containerised emit ships the ones that run `docker run`.
     * Everything else, the descriptor and the mod's files included, is the
     * same in both.
     *
     * All-or-nothing: anything created before a mid-way failure is removed
     * before the exception propagates, so a failure never leaves a directory
     * that looks like a plugin but is missing pieces. Anything that was
     * already on disk before this call, whether that is $out itself or files
     * inside it, is left exactly as it was found.
     *
     * @param list<string> $copies relative paths copied verbatim from $root, each with a leading slash
     * @param array<string, string> $scripts installed relative path => content
     * @param bool $prune whether to delete what an earlier install left that this one does not ship, files and the
     *   skill directories of earlier releases alike: only in the plugin directory this command manages, never in a
     *   directory `--out` names
     * @return bool whether $out already existed before this call
     */
    private function materialise(string $root, string $out, array $copies, array $scripts, bool $prune): bool
    {
        $transaction = new EmitTransaction($out);
        // Where a stale skill directory from an earlier install was moved to,
        // so a failure further down can put it back.
        $retired = [];
        // Files an earlier install left that this one no longer ships, as they were, so a failure can put them back.
        $pruned = [];
        try {
            foreach (self::DIRECTORIES as $directory) {
                $transaction->mkdir($out . $directory);
            }
            // Retiring renames and later deletes whole directories, so like the prune it is the managed
            // plugin directory's alone: a `--out` target's `skills/knossos` may be the person's own.
            if ($prune) {
                $retired = $this->retireStaleSkills($out);
            }
            foreach ($copies as $relative) {
                $transaction->mkdir(dirname($out . $relative));
                $transaction->copy($root . $relative, $out . $relative, $relative);
            }
            if ($prune) {
                $this->pruneUnshipped($out, $this->pluginFiles($copies, $scripts), $pruned);
            }
            // Read and rewritten rather than copied. Claude Code caches an
            // installed plugin by the version in this file, so a manifest
            // frozen at a placeholder can never be refreshed: `claude plugin
            // update` finds the cached version equal to the declared one and
            // reports there is nothing to do, leaving whatever was first
            // installed in place forever. Everything else in the file stays
            // the file's business.
            $transaction->write($out . self::MANIFEST, $this->versionedManifest($root . self::MANIFEST));
            // Generated, not copied. The descriptor is not committed, so a
            // fresh checkout legitimately has none to copy from, and a
            // materialise that depended on one would fail for every install.
            // Written unconditionally, replacing a hand-edited one.
            $transaction->write($out . '/.claude-plugin/marketplace.json', self::MARKETPLACE);
            foreach ($scripts as $relative => $content) {
                $scriptPath = $out . '/' . $relative;
                $transaction->write($scriptPath, $content);
                $sourced = $relative === self::LIBRARY_SCRIPT || in_array($relative, self::SHARED_SCRIPTS, true);
                if (!@chmod($scriptPath, $sourced ? 0o644 : 0o755)) {
                    throw new InvalidArgumentException(sprintf('Unable to set the mode of %s.', $scriptPath));
                }
            }
        } catch (Throwable $error) {
            $this->restorePruned($pruned);
            foreach ($retired as $original => $parked) {
                @rename($parked, $original);
            }
            $transaction->rollback();
            throw $error;
        }
        // Only now that nothing after it can fail is the old copy deleted.
        foreach ($retired as $parked) {
            EmitTransaction::removeTree($parked);
        }

        return $transaction->existed();
    }

    /**
     * Delete the files in the plugin's own directories that this install does not ship.
     *
     * An earlier release's file left in `hooks/lib/` (a module since renamed or
     * removed) is still bundled by the engine and read by nothing, and a file
     * there is what a person debugging the plugin reads first. Only the files
     * directly inside the directories a plugin is made of are looked at, never
     * their subdirectories, never the target's own root, and never a
     * directory that is a link or resolves outside the target. Only the
     * plugin directory the host install manages is pruned: a `--out`
     * directory is whatever the person named, and a file of theirs in its
     * `hooks/` is not the plugin's to delete. Each file's bytes are kept so a later failure can
     * restore it.
     *
     * @param list<string> $files every file this install ships, relative to $out, as {@see pluginFiles()} lists them
     * @param array<string, array{link: ?string, contents: string, mode: int}> $pruned filled with each deleted file as it
     *   was, as it is deleted, so a failure half way still knows what to put back
     */
    private function pruneUnshipped(string $out, array $files, array &$pruned): void
    {
        $shipped = array_flip($files);
        $base = realpath($out);
        if ($base === false) {
            return;
        }
        foreach (self::DIRECTORIES as $directory) {
            $path = $out . $directory;
            $resolved = realpath($path);
            if (is_link($path) || $resolved === false || !str_starts_with($resolved . '/', $base . '/')) {
                continue;
            }
            foreach (scandir($path) ?: [] as $entry) {
                $file = $path . '/' . $entry;
                $relative = ltrim($directory, '/') . '/' . $entry;
                if ($entry === '.' || $entry === '..' || isset($shipped[$relative]) || (is_dir($file) && !is_link($file))) {
                    continue;
                }
                $was = $this->asFound($file);
                if (!@unlink($file)) {
                    throw new InvalidArgumentException(sprintf('Unable to remove the stale %s.', $file));
                }
                $pruned[$file] = $was;
            }
        }
    }

    /**
     * A file as it is now, enough to write it back: a link's target, else its bytes and mode.
     *
     * @return array{link: ?string, contents: string, mode: int}
     */
    private function asFound(string $file): array
    {
        if (is_link($file)) {
            $target = readlink($file);
            if ($target === false) {
                throw new InvalidArgumentException(sprintf('Unable to read the stale %s.', $file));
            }
            return ['link' => $target, 'contents' => '', 'mode' => 0];
        }
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('Unable to read the stale %s.', $file));
        }

        return ['link' => null, 'contents' => $contents, 'mode' => fileperms($file) & 0o777];
    }

    /**
     * Put back the files {@see pruneUnshipped()} deleted, as they were.
     *
     * @param array<string, array{link: ?string, contents: string, mode: int}> $pruned
     */
    private function restorePruned(array $pruned): void
    {
        foreach ($pruned as $file => $was) {
            if ($was['link'] !== null) {
                @symlink($was['link'], $file);
                continue;
            }
            if (@file_put_contents($file, $was['contents']) !== false) {
                @chmod($file, $was['mode']);
            }
        }
    }

    /**
     * Move aside the skill directories earlier releases installed under their old names.
     *
     * The skill was `skills/knossos`, then `skills/ask-the-graph`. Claude Code
     * loads every directory under `skills/`, so an updated install that only
     * added the renamed one would offer the same instructions twice. Each old
     * directory is renamed rather than deleted so that a later failure can
     * restore it, and is only removed once the whole install has succeeded.
     * Called only for the plugin directory the host install manages: a
     * directory `--out` names may hold a `skills/knossos` of the person's own.
     *
     * @return array<string, string> original path => where it was parked
     */
    private function retireStaleSkills(string $out): array
    {
        $retired = [];
        foreach (self::STALE_SKILLS as $relative) {
            $stale = $out . $relative;
            if (!is_dir($stale) && !is_link($stale)) {
                continue;
            }
            $parked = $out . '/skills/.retired-' . bin2hex(random_bytes(4));
            if (!@rename($stale, $parked)) {
                foreach ($retired as $original => $moved) {
                    @rename($moved, $original);
                }
                throw new InvalidArgumentException(sprintf('Unable to remove the stale %s.', $stale));
            }
            $retired[$stale] = $parked;
        }

        return $retired;
    }

    /**
     * Every file a materialised plugin holds, sorted, for reporting.
     *
     * @param list<string> $copies relative paths copied verbatim, each with a leading slash
     * @param array<string, string> $scripts installed relative path => content
     * @return list<string>
     */
    private function pluginFiles(array $copies, array $scripts): array
    {
        $copies = array_map(static fn(string $copy): string => ltrim($copy, '/'), $copies);
        $files = [...self::WRITTEN_FILES, ...$copies, ...array_keys($scripts)];
        sort($files);

        return $files;
    }

    /**
     * The data directory the installed hooks will read, as a value to bake in.
     *
     * The option wins, then the installer's own `KNOSSOS_DATA_DIR`, then the
     * directory of the installation's graph (`~/.knossos`) when that graph
     * exists, which is the one the server reads. Only when none of them
     * exists is it the empty string, which keeps the hooks deriving the graph
     * from the project path. A newline, carriage return or NUL is rejected because the value ends up inside a
     * single-quoted shell assignment, where either would break the script.
     */
    private function dataDirectory(?string $option): string
    {
        $value = $option;
        if ($value === null || $value === '') {
            $value = DataDirectory::named() ?? '';
        }
        if ($value === '') {
            $home = RuntimeFactory::homeDatabasePath();
            $value = $home === null ? '' : dirname($home);
        }
        if ($value !== '' && !str_starts_with($value, '/')) {
            // A relative path would be resolved against each project's
            // directory by the hooks, which is a different graph from the one
            // the server reads. The value is refused rather than anchored the
            // way DataDirectory::resolve() anchors it, because the installer's
            // working directory says nothing about where the person meant.
            throw new InvalidArgumentException(sprintf('data-dir must be an absolute path, got "%s".', $value));
        }
        $this->singleQuoted($value, 'data-dir');

        return $value;
    }

    /**
     * $value made safe to sit between the single quotes of a shell assignment.
     *
     * A single quote is closed, escaped and reopened, so no character inside
     * can expand or end the string. A newline, carriage return or NUL is
     * rejected outright: none belongs in a path or an image name, and each
     * breaks a line-oriented script.
     */
    private function singleQuoted(string $value, string $name): string
    {
        if (str_contains($value, "\n") || str_contains($value, "\r") || str_contains($value, "\0")) {
            throw new InvalidArgumentException(sprintf('%s must not contain a newline, carriage return or NUL.', $name));
        }

        return str_replace("'", "'\\''", $value);
    }

    /** The sentence that tells a person which graph the installed hooks read. */
    private function dataDirectoryLine(string $dataDir): string
    {
        return $dataDir === ''
            ? 'Data directory: not set, the hooks derive the graph from the project path.'
            : sprintf('Data directory: %s (the hooks read the graph there).', $dataDir);
    }

    /**
     * The installation's manifest with this CLI's version substituted in.
     *
     * Key order is the source file's, because json_decode() preserves it and
     * json_encode() writes it back in the same order: the emitted file reads
     * as the committed one with a different version, not as a reordering of
     * it. Slashes are left unescaped for the same reason, so the URLs in it
     * stay readable to anyone who opens it.
     */
    private function versionedManifest(string $source): string
    {
        /** @var array<string, mixed> $manifest */
        $manifest = json_decode($this->read($source), true, 16, JSON_THROW_ON_ERROR);
        $manifest['version'] = $this->version;

        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * Read a file the plugin is assembled from, or say which one was missing.
     *
     * An unreadable source is reported by name because the two candidates,
     * the local hook and the container template, are different installations'
     * problems: one means a broken checkout, the other an image built without
     * the container variant.
     */
    private function read(string $path): string
    {
        $contents = @file_get_contents($path);
        if ($contents === false) {
            throw new InvalidArgumentException(sprintf('Unable to read %s.', $path));
        }

        return $contents;
    }

    /**
     * Every file copied verbatim into a materialised plugin, in copy order.
     *
     * The mod's files are found by walking `hooks/` in $root rather than kept
     * in a list, so a module added to the tree can never be left out of an
     * install and fail to load there. Specs, tests, declarations and
     * configuration are excluded by name, and only the file types the mod is
     * made of are taken, so nothing that sits beside the sources can reach an
     * installed plugin. The entries outside `hooks/` follow.
     *
     * @return list<string> relative paths, each with a leading slash
     */
    private function copies(string $root): array
    {
        return [...$this->hookFiles($root, self::HOOKS_DIRECTORY), ...self::COPIES];
    }

    /**
     * The shipped files under $relative in $root: a directory's own files
     * first, sorted, then each subdirectory's in turn.
     *
     * @return list<string> relative paths, each with a leading slash
     */
    private function hookFiles(string $root, string $relative): array
    {
        $entries = @scandir($root . $relative);
        if ($entries === false) {
            throw new InvalidArgumentException(sprintf('Unable to read %s.', $root . $relative));
        }
        $files = [];
        $directories = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $relative . '/' . $entry;
            if (is_dir($root . $path)) {
                if (self::descends($root . $path, $entry)) {
                    $directories[] = $path;
                }
                continue;
            }
            if (preg_match(self::SHIPPED_FILE, $entry) === 1 && preg_match(self::UNSHIPPED_FILE, $entry) !== 1) {
                $files[] = $path;
            }
        }
        foreach ($directories as $directory) {
            $files = [...$files, ...$this->hookFiles($root, $directory)];
        }

        return $files;
    }

    /**
     * Whether the walk enters the directory $entry at $path: not a listed
     * one, not a hidden one, and not a symlink, which could point anywhere,
     * the walk's own ancestors included.
     */
    private static function descends(string $path, string $entry): bool
    {
        return !in_array($entry, self::UNSHIPPED_DIRECTORIES, true)
            && !str_starts_with($entry, '.')
            && !is_link($path);
    }
}
