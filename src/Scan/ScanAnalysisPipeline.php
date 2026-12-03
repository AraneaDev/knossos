<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Boundary\BoundaryInference;
use Knossos\Classification\{
    ClassificationEngine,
    EloquentConventionRule,
    ExampleModuleRule,
    FrameworkFileConventionRule,
    LaravelPathRoleRule,
    LaravelRoleRule,
    LibraryPublicApiRule,
    LivewireRoleRule,
    ManifestEntryPointRule,
    ManifestLibraryApiRule,
    NameSuffixRule,
    NestJsRoleRule,
    PhpClassHierarchy,
    PluginHooksEntryRule,
    PythonFrameworkRoleRule,
    RustFrameworkRoleRule,
    SymfonyRoleRule,
    TestModuleRule,
    ToolConfigModuleRule,
    TypeScriptFrameworkRoleRule
};
use Knossos\Discovery\UnitKind;
use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\ScanContribution;
use Knossos\TestFidelity\Rules\{ArityMismatchRule, GhostMemberRule, MocksSubjectRule, ReturnDriftRule, TautologyRule, VisibilityBreachRule};
use Knossos\TestFidelity\TestFidelityAnalysis;

/**
 * Derives roles, boundaries and test-fidelity findings from facts the workers reported.
 *
 * Reasons over the whole set of contributions, reused ones included — a role rule
 * may depend on a class's inheritance, which is only known once every file's facts
 * are present, and a test double is judged against the code it replaces as that
 * code is now.
 */
final readonly class ScanAnalysisPipeline
{
    /** @param TestFidelityAnalysis $testFidelity the test-fidelity rules every scan runs */
    public function __construct(
        private TestFidelityAnalysis $testFidelity = new TestFidelityAnalysis(
            new GhostMemberRule(),
            new ArityMismatchRule(),
            new ReturnDriftRule(),
            new VisibilityBreachRule(),
            new TautologyRule(),
            new MocksSubjectRule(),
        ),
    ) {}

    /**
     * Derive roles, boundaries and test-fidelity findings once the whole graph is present.
     *
     * @param list<object> $contributions
     */
    public function analyze(ScanPlan $plan, array $contributions): ScanAnalysis
    {
        $rules = [
            new NameSuffixRule('core.naming.roles.v1', [
                'Controller' => 'application.controller', 'Service' => 'application.service',
                'Repository' => 'persistence.repository', 'Middleware' => 'application.middleware',
                'Listener' => 'messaging.listener', 'Event' => 'messaging.event', 'Job' => 'messaging.job',
                'Command' => 'application.command',
            ]),
            new NestJsRoleRule(),
            new PythonFrameworkRoleRule(),
            new RustFrameworkRoleRule(),
            new TypeScriptFrameworkRoleRule(),
            new TestModuleRule(),
            new ExampleModuleRule(),
            new ToolConfigModuleRule(),
            new ManifestEntryPointRule(self::manifestEntryPoints($plan), self::manifestEntryPoints($plan, 'main_entry_points')),
            new PluginHooksEntryRule(self::hookModules($plan)),
            FrameworkFileConventionRule::svelteKit(self::svelteKitRoots($plan)),
            new LibraryPublicApiRule(...self::publishedApi($plan, $contributions)),
            new ManifestLibraryApiRule(self::libraryRoots($plan, 'composer'), self::libraryRoots($plan, 'python')),
            FrameworkFileConventionRule::astro(self::appRoots($plan, '#(?:^|/)astro\\.config\\.[cm]?[jt]s$#', 0)),
            FrameworkFileConventionRule::vitePress(self::appRoots($plan, '#(?:^|/)\\.vitepress/config\\.[cm]?[jt]s$#', 1)),
        ];
        // Both rules read the same chain of classes, traits and methods, so it is built once.
        $hierarchy = $plan->preparation->laravel || $plan->preparation->livewire ? PhpClassHierarchy::fromContributions($contributions) : null;
        $warnings = [];
        if ($hierarchy !== null && $plan->preparation->laravel) {
            $rules[] = new LaravelRoleRule();
            $rules[] = new LaravelPathRoleRule();
            $rules[] = new EloquentConventionRule($hierarchy);
            $rules[] = new NameSuffixRule('laravel.naming.roles.v1', [
                'Controller' => 'laravel.controller', 'Command' => 'laravel.command', 'Job' => 'laravel.job',
                'Event' => 'laravel.event', 'Listener' => 'laravel.listener', 'Middleware' => 'laravel.middleware',
                'Provider' => 'laravel.provider', 'Policy' => 'laravel.policy', 'Repository' => 'laravel.repository',
            ], confidence: Confidence::Possible);
        }
        if ($hierarchy !== null && $plan->preparation->livewire) {
            $rules[] = $livewire = new LivewireRoleRule($hierarchy);
            $warnings = $livewire->warnings();
        }
        if ($plan->preparation->symfony) {
            $rules[] = new SymfonyRoleRule();
        }
        $testFidelity = $this->testFidelity->report(array_values(array_filter(
            $contributions,
            static fn(object $contribution): bool => $contribution instanceof ScanContribution,
        )));
        return new ScanAnalysis(
            (new ClassificationEngine($rules))->classify($contributions),
            (new BoundaryInference())->infer(
                $plan->preparation->discovery->units,
                $contributions,
                $plan->preparation->explicitBoundaries,
            ),
            [...$warnings, ...$testFidelity->warnings],
            $testFidelity->findings,
            $this->testFidelity->ruleIds(),
        );
    }

    /**
     * The analysis with the test role added to the shell scripts that are tests.
     *
     * The file components are made after analysis (they need the launches the
     * workers found), so the rules never see them. A shell script discovery
     * found takes the role under the same paths a test module does.
     */
    public function withNamedFiles(ScanAnalysis $analysis, ScanPlan $plan, ScanContribution $named): ScanAnalysis
    {
        $scripts = [];
        foreach ($plan->preparation->discovery->units as $unit) {
            if ($unit->kind === UnitKind::Shell->value) {
                $scripts[$unit->configPath] = true;
            }
        }
        $rule = new TestModuleRule();
        $facts = [];
        foreach ($named->nodes as $node) {
            if ($node->kind === 'file' && isset($scripts[$node->evidence->relativePath])) {
                array_push($facts, ...$rule->classify($node));
            }
        }
        if ($facts === []) {
            return $analysis;
        }

        return new ScanAnalysis(
            [...$analysis->classifications, ...$facts],
            $analysis->boundaries,
            $analysis->warnings,
            $analysis->testFindings,
            $analysis->testFidelityRules,
        );
    }

    /**
     * The ids of the test-fidelity rules every scan runs, sorted; part of
     * what a stored graph was built with, so a change rebuilds it.
     *
     * @return list<string>
     */
    public function testFidelityRuleIds(): array
    {
        return $this->testFidelity->ruleIds();
    }

    /**
     * Every project-relative path the discovered manifests name as a binary, an
     * entry module, a script, or a reference from a non-code file, mapped to
     * the manifest that named it.
     *
     * The claimant travels with the path because the role it produces
     * SUPPRESSES a dead-code candidate. Without it, a maintainer looking at a
     * file nothing appears to use has no way to find out which of the
     * project's manifests, HTML shells, YAML files or tool configs spoke for
     * it.
     *
     * First claimant wins, and units arrive sorted by kind and path, so the
     * attribution is deterministic across scans of the same tree.
     *
     * `main_entry_points` holds the files of which only the module and its
     * `fn main` are entered from outside: a Cargo example's, test's or
     * benchmark's.
     *
     * @param string $key the unit metadata listing the paths
     * @return array<string, string> entry-point path => path of the file naming it
     */
    private static function manifestEntryPoints(ScanPlan $plan, string $key = 'entry_points'): array
    {
        $paths = [];
        foreach ($plan->preparation->discovery->units as $unit) {
            foreach ($unit->metadata[$key] ?? [] as $path) {
                if (is_string($path) && $path !== '' && !isset($paths[$path])) {
                    $paths[$path] = $unit->configPath;
                }
            }
        }
        ksort($paths, SORT_STRING);

        return $paths;
    }

    /**
     * Each hooks module a plugin's `hooks/hooks.json` names, mapped to that
     * manifest; the first to name one wins, as for the entry points.
     *
     * @return array<string, string> module path => path of the `hooks/hooks.json` naming it
     */
    private static function hookModules(ScanPlan $plan): array
    {
        $modules = [];
        foreach ($plan->preparation->discovery->units as $unit) {
            foreach ($unit->metadata['hook_modules'] ?? [] as $path) {
                if (is_string($path) && !isset($modules[$path])) {
                    $modules[$path] = $unit->configPath;
                }
            }
        }

        return $modules;
    }

    /**
     * The directories holding a `svelte.config.*`, which is what makes their
     * `src/routes` and `src/hooks.*` SvelteKit's rather than ordinary modules.
     *
     * @return list<string>
     */
    private static function svelteKitRoots(ScanPlan $plan): array
    {
        $roots = [];
        foreach ($plan->preparation->discovery->files as $file) {
            if (preg_match('#(?:^|/)svelte\.config\.[cm]?[jt]s$#', $file->relativePath) === 1) {
                $directory = dirname($file->relativePath);
                $roots[$directory === '.' ? '' : $directory] = true;
            }
        }
        $roots = array_keys($roots);
        sort($roots, SORT_STRING);

        return array_map(strval(...), $roots);
    }

    /**
     * The app directories a framework's config file marks: the directory
     * holding a matching file, `$up` levels above it (`.vitepress/config.ts`
     * sits one below the site).
     *
     * @return list<string>
     */
    private static function appRoots(ScanPlan $plan, string $configPattern, int $up): array
    {
        $roots = [];
        foreach ($plan->preparation->discovery->files as $file) {
            if (preg_match($configPattern, $file->relativePath) === 1) {
                $directory = dirname($file->relativePath, $up + 1);
                $roots[$directory === '.' ? '' : $directory] = true;
            }
        }
        $roots = array_map(strval(...), array_keys($roots));
        sort($roots, SORT_STRING);

        return $roots;
    }

    /**
     * The directories the `$kind` manifests of the project publish as a library.
     *
     * @return list<string>
     */
    private static function libraryRoots(ScanPlan $plan, string $kind): array
    {
        $roots = [];
        foreach ($plan->preparation->discovery->units as $unit) {
            if ($unit->kind !== $kind) {
                continue;
            }
            foreach ($unit->metadata['library_roots'] ?? [] as $root) {
                if (is_string($root)) {
                    $roots[] = $root;
                }
            }
        }

        return $roots;
    }

    /**
     * What each file publishes as a library's API, and which declarations are exported.
     *
     * Starts from every non-private package's public entries, each of which
     * publishes all it exports, and follows re-export edges: a named
     * re-export passes on its names, `export *` passes on what its source
     * publishes. Returns the arguments of {@see LibraryPublicApiRule}.
     *
     * @param list<object> $contributions
     * @return array{0: array<string, true|array<string, true>>, 1: array<string, true>}
     */
    private static function publishedApi(ScanPlan $plan, array $contributions): array
    {
        $published = self::publicEntryPoints($plan);
        if ($published === []) {
            return [[], []];
        }
        [$exported, $reExports] = self::exportsAndReExports($contributions);

        return [self::followReExports($published, $reExports), $exported];
    }

    /**
     * Every non-private package's public entries, each publishing all it exports.
     *
     * @return array<string, true>
     */
    private static function publicEntryPoints(ScanPlan $plan): array
    {
        $published = [];
        foreach ($plan->preparation->discovery->units as $unit) {
            foreach ($unit->metadata['public_entry_points'] ?? [] as $path) {
                if (is_string($path)) {
                    $published[$path] = true;
                }
            }
        }

        return $published;
    }

    /**
     * The exported declarations, and each TypeScript module's re-exports: the
     * module it re-exports from with the names it passes on, null for `export *`.
     *
     * @param list<object> $contributions
     * @return array{0: array<string, true>, 1: array<string, list<array{0: string, 1: ?array<mixed>}>>}
     */
    private static function exportsAndReExports(array $contributions): array
    {
        $reExports = [];
        $exported = [];
        foreach ($contributions as $contribution) {
            foreach ($contribution->nodes ?? [] as $node) {
                if (($node->attributes['exported'] ?? false) === true || ($node->attributes['default'] ?? false) === true) {
                    $exported[$node->canonicalName] = true;
                }
            }
            foreach ($contribution->edges ?? [] as $edge) {
                if ($edge->kind !== 're_exports'
                    || !str_starts_with($edge->sourceReference, 'ts:module:')
                    || !str_starts_with($edge->targetReference, 'ts:module:')) {
                    continue;
                }
                $names = is_array($edge->attributes['names'] ?? null) ? $edge->attributes['names'] : null;
                $reExports[substr($edge->sourceReference, 10)][] = [substr($edge->targetReference, 10), $names];
            }
        }

        return [$exported, $reExports];
    }

    /**
     * What each file publishes once re-exports are followed from the public
     * entries: a named re-export passes on its names, `export *` passes on
     * what its source publishes.
     *
     * @param array<string, true|array<string, true>> $published
     * @param array<string, list<array{0: string, 1: ?array<mixed>}>> $reExports
     * @return array<string, true|array<string, true>>
     */
    private static function followReExports(array $published, array $reExports): array
    {
        $pending = array_keys($published);
        while ($pending !== []) {
            $source = array_pop($pending);
            $spec = $published[$source];
            foreach ($reExports[$source] ?? [] as [$target, $names]) {
                if ($names === null) {
                    $passed = $spec;
                } else {
                    $passed = [];
                    foreach ($names as $name) {
                        if (is_string($name) && ($spec === true || isset($spec[$name]))) {
                            $passed[$name] = true;
                        }
                    }
                }
                $before = $published[$target] ?? null;
                $after = $before === true || $passed === true ? true : [...($before ?? []), ...$passed];
                if ($after !== $before && $after !== []) {
                    $published[$target] = $after;
                    $pending[] = $target;
                }
            }
        }

        return $published;
    }
}
