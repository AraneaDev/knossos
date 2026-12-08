<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\ScanContribution;

/**
 * Finds what a launched process or a console command call runs, for one reconcile.
 *
 * A launch names a file by its path, or only by the tail of it, and an Artisan
 * call names a command by the name its class declares; the scanner reads the
 * launch and the declaration in different files. Both are bound here against
 * every file's nodes, which only the reconciler holds together.
 *
 * Built by {@see EdgeTargetResolver} once per node map; the module-by-path and
 * command-by-name indexes are built on the first edge that needs them and kept
 * on this instance.
 */
final class LaunchTargets
{
    /** @var ?array<string, string> Artisan command name => declaring class, built on the first Artisan call. */
    private ?array $artisanCommands = null;

    /** @var array<string, ?string>|null project-relative path => the reference of that file's module, null for a scanned file with none; built on first use */
    private ?array $modulesByPath = null;

    /**
     * @param array<string, string> $nodeMap reference to node id
     * @param list<ScanContribution> $contributions
     */
    public function __construct(
        private readonly array $nodeMap,
        private readonly array $contributions,
        private readonly TypeMemberLookup $members,
    ) {}

    /**
     * The module of the file a launched process runs: `<lang>:launched_file:bin/worker` reaches
     * the module node of the project file at that path, or of the one file whose path ends with
     * it (an argv joins the path to a root the scanner cannot read); a `$suffix` launch, known
     * only by its tail, the file at exactly that tail when it has a directory, else the one file
     * at or ending with it. Null when none, or several, match.
     *
     * A tail `$joined` to the directory of the helper that built it is not at that path
     * from the project root for certain: the helper joins the directory to a root of its
     * own (`__DIR__`), so it, too, binds only to the one file at or ending with it.
     */
    public function launchedFileTarget(string $reference, bool $suffix, bool $joined = false): ?string
    {
        $parts = explode(':', $reference, 3);
        if (count($parts) !== 3 || $parts[1] !== 'launched_file') {
            return null;
        }
        $this->modulesByPath ??= self::modulesByPath($this->contributions);
        $path = $parts[2];
        $module = $joined || ($suffix && !str_contains($path, '/')) ? null : $this->modulesByPath[$path] ?? null;
        if ($module === null) {
            // A suffix counts every scanned file, so one with no module still makes the tail ambiguous.
            $endings = array_values(array_filter(array_keys($this->modulesByPath), fn(string $known): bool => ($suffix || $this->modulesByPath[$known] !== null) && (($suffix && $known === $path) || str_ends_with($known, '/' . $path))));
            $module = count($endings) === 1 ? $this->modulesByPath[$endings[0]] : null;
        }

        return $module === null ? null : ($this->nodeMap[$module] ?? null);
    }

    /**
     * Each scanned file's module reference, by the file's project-relative path; null for one with no module.
     * A file with a root `main` (a Rust crate root's) maps to that `main` instead.
     *
     * @param list<ScanContribution> $contributions
     * @return array<string, ?string>
     */
    private static function modulesByPath(array $contributions): array
    {
        $modules = [];
        $mains = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution->nodes as $node) {
                // A file no worker scans has a `file` component when something names it (NamedFiles).
                $modules[$node->evidence->relativePath] ??= $node->kind === 'module' || $node->kind === 'file' ? $node->localId : null;
                // Running a compiled program runs its root `main`, not the module that holds it: only a launch
                // reaches it, never an import of the module.
                if (($node->attributes['root_main'] ?? false) === true) {
                    $mains[$node->evidence->relativePath] ??= $node->localId;
                }
            }
        }

        return array_replace($modules, array_intersect_key($mains, $modules));
    }

    /**
     * The entry method of the console command an Artisan call names:
     * `php:artisan_command:orders:poll` reaches `handle()` (or `__invoke()`)
     * of the command whose `$signature` or `$name` declares `orders:poll`.
     * The scanner reads each declaration and the call in different files, so
     * only here are the two together. Null when no command declares the name.
     */
    public function artisanCommandTarget(string $reference): ?string
    {
        if (!str_starts_with($reference, 'php:artisan_command:')) {
            return null;
        }
        $this->artisanCommands ??= self::artisanCommands($this->contributions);
        $command = $this->artisanCommands[substr($reference, strlen('php:artisan_command:'))] ?? null;
        if ($command === null) {
            return null;
        }
        foreach (['handle', '__invoke'] as $entry) {
            $method = 'php:method:' . $command . '::' . $entry;
            $target = $this->nodeMap[$method] ?? $this->members->inheritedMemberTarget($method);
            if ($target !== null) {
                return $target;
            }
        }

        return null;
    }

    /**
     * Artisan command name => the class declaring it, from the `artisan_command`
     * attribute the PHP scanner puts on a command's `$signature` or `$name`.
     * The first declaration wins, as it does for a duplicate node.
     *
     * @param list<ScanContribution> $contributions
     * @return array<string, string>
     */
    private static function artisanCommands(array $contributions): array
    {
        $commands = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution->nodes as $node) {
                $name = $node->attributes['artisan_command'] ?? null;
                $separator = strrpos($node->canonicalName, '::$');
                if (is_string($name) && $separator !== false) {
                    $commands[$name] ??= substr($node->canonicalName, 0, $separator);
                }
            }
        }

        return $commands;
    }
}
