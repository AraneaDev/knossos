<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Classification\TestModuleRule;

/**
 * Which components architecture reporting is about.
 *
 * `architecture_health` ranks hubs and dead-code candidates over the components
 * a maintainer could act on, and the quality-gate budgets are set from what that
 * report shows. The two therefore have to agree on what is out of scope, or a
 * budget read off the health report fails the moment it is applied: counting
 * test modules alone put the gate's `unreferenced_candidates` two orders of
 * magnitude above the candidate pool health had ranked, and let a shared
 * assertion helper — the highest-degree symbol in most repositories — drive
 * `hub_degree_growth` so that adding tests read as an architecture regression.
 *
 * The predicates here are the exclusions both sides share. `architecture_health`
 * layers further, database-backed ones on top (inherited and contract members,
 * annotations, suppressions), so among components with no inbound edge at all
 * its candidate pool is a subset of the gate's. It additionally reports
 * components reached only from test code, which the gate counts as referenced —
 * see {@see \Knossos\Query\SnapshotMetrics::unreferenced()} for why that budget
 * stays narrower.
 */
final readonly class ReportableComponent
{
    /** The role classifiers give to test modules and their members. */
    public const TEST_ROLE = TestModuleRule::ROLE;

    /**
     * Roles whose members something outside the graph reaches: a router, a
     * console kernel, a test runner globbing files, a build tool loading its
     * own config by name. Having no inbound edge is how these are built, not
     * evidence that they are unused.
     */
    public const CONVENTION_DISCOVERED_ROLES = [
        'application.controller', 'application.command', 'application.entry_point',
        'laravel.controller', 'laravel.command', 'laravel.job', 'laravel.listener',
        'laravel.migration', 'laravel.seeder', 'laravel.factory', 'laravel.entry_method',
        // Livewire calls a component's hooks and attributed methods, and its view calls the rest by name.
        'livewire.component', 'livewire.entry_method',
        'symfony.controller', 'symfony.command', 'symfony.event_subscriber', 'symfony.event_listener',
        'symfony.message_handler', 'symfony.route_handler', 'symfony.fixture', 'symfony.voter',
        'symfony.form_type', 'symfony.twig_extension',
        'nestjs.framework_handler',
        // Reached through a URL router, a middleware stack, a task scheduler,
        // an authorization gate or a file-system router, never by name.
        // `application.middleware` is not here: every class named *Middleware
        // gets it, in any project, and one wired by a code reference is dead
        // when nothing references it.
        'django.view', 'django.middleware', 'fastapi.route_handler', 'flask.route_handler', 'python.task',
        'laravel.policy', 'laravel.middleware', 'nextjs.page', 'nextjs.layout', 'nextjs.route_handler',
        'rust.route_handler',
        'library.public_api',
        self::TEST_ROLE,
        'tooling.config',
    ];

    /**
     * Lifecycle methods a runtime calls, one per scanned language.
     *
     * Nothing in the graph references these: an object's construction and
     * destruction are the runtime's, not a call site a maintainer wrote or
     * could add. Counting them charges a budget that no amount of cleanup can
     * pay down, which is the same reason {@see self::isExecutableScript()}
     * exists for a script's module.
     */
    public const RUNTIME_LIFECYCLE_METHODS = ['__construct', '__destruct', 'constructor', '__init__', '__del__'];

    /**
     * The exclusion a component with no inbound edge falls under for a reason
     * its own node and roles show, or null when they show none.
     *
     * These are the grounds `architecture_health` and the quality gate's
     * `unreferenced_candidates` must agree on, so both ask this one method
     * rather than each listing the predicates: a method fulfilling a
     * supertype's member, or a trait impl block of its own (`inherited`), one
     * a runtime or foreign host calls (`constructors`), an executable
     * script's module (`entry_scripts`), a type declaration
     * (`type_declarations`), code compiled only for the tests through a
     * test-support feature (`test_support`), and, checked last, a component
     * reached by convention (`convention_discovered`). Each has no inbound
     * edge by construction. Exclusions that need more than the node, such as
     * a contract member of a used type, stay with each caller.
     *
     * @param array<string, mixed> $node a node row: `kind`, `attributes_json`
     * @param list<string> $roles
     */
    public static function graphLocalExclusion(array $node, array $roles): ?string
    {
        $kind = (string) $node['kind'];
        $attributes = $node['attributes_json'] ?? null;

        return match (true) {
            self::isDeclaredOverride($kind, $attributes), self::isTraitImplBlock($attributes) => 'inherited',
            self::isRuntimeInvoked($attributes) => 'constructors',
            self::isExecutableScript($kind, $attributes) => 'entry_scripts',
            self::isTypeDeclaration($attributes) => 'type_declarations',
            self::isTestSupport($attributes) => 'test_support',
            self::isDiscoveredByConvention($roles) => 'convention_discovered',
            default => null,
        };
    }

    /** Vendor code and unresolved references: not this project's to delete or restructure. */
    public static function isExternal(string $kind, ?string $origin): bool
    {
        return str_starts_with($kind, 'external_') || in_array($origin, ['external', 'unresolved'], true);
    }

    /**
     * Test code, which is measured by coverage rather than by architecture.
     *
     * @param list<string> $roles
     */
    public static function isTest(array $roles): bool
    {
        return in_array(self::TEST_ROLE, $roles, true);
    }

    /**
     * Whether any of these roles means the component is reached by convention.
     *
     * @param list<string> $roles
     */
    public static function isDiscoveredByConvention(array $roles): bool
    {
        // Asked of every node of a project; array_intersect sorted both lists each time.
        static $conventional = array_flip(self::CONVENTION_DISCOVERED_ROLES);
        foreach ($roles as $role) {
            if (isset($conventional[$role])) {
                return true;
            }
        }

        return false;
    }

    /**
     * A module a scanner marked as an executable script.
     *
     * Scanners set this on a module they emitted because the file has a body
     * that runs — a shebang, a `__main__` guard, PHP file-scope code — rather
     * than because it declares things others import. Such a body is entered by
     * something outside the graph: a shell, a web server, a CI step. Nothing in
     * the codebase references it and nothing ever will, so counting it as
     * unreferenced charges a budget nobody can pay down.
     */
    public static function isExecutableScript(string $kind, mixed $attributesJson): bool
    {
        if ($kind !== 'module') {
            return false;
        }
        $decoded = self::attributes($attributesJson);
        return $decoded !== null && ($decoded['executable'] ?? false) === true;
    }

    /**
     * A component declared in a type-declaration file (`.d.ts`, `.d.mts`,
     * `.pyi`) or an ambient block.
     *
     * Such a file describes an implementation that lives elsewhere; it emits no
     * behaviour of its own. Asking whether anything references
     * `color-debt.d.mts#measureTree` therefore answers the wrong question — the
     * unit anyone would delete is the `.mjs` the declaration describes, and that
     * one is reported on its own merits. Deleting the declaration while the
     * implementation stays would break every typed call site.
     *
     * Applies to any kind, not just modules, because both the module node and
     * every symbol inside it are equally not-code.
     */
    public static function isTypeDeclaration(mixed $attributesJson): bool
    {
        $decoded = self::attributes($attributesJson);
        // `ambient` is the same thing written in an ordinary file:
        // `declare global { ... }` or `declare module 'x' { ... }`.
        return $decoded !== null
            && (($decoded['declaration_file'] ?? false) === true || ($decoded['ambient'] ?? false) === true);
    }

    /**
     * {@see self::isTypeDeclaration()} as an SQL condition over the
     * `attributes_json` of the nodes row `$alias`, for a query that filters
     * in the database.
     */
    public static function typeDeclarationSql(string $alias): string
    {
        return "(json_extract({$alias}.attributes_json, '$.declaration_file') = 1 OR json_extract({$alias}.attributes_json, '$.ambient') = 1)";
    }

    /**
     * A trait implementation its scanner made a node of its own: a Rust
     * `impl Trait for u32` has no project type to attach to. It is used
     * wherever a bound on the trait is met (`fn read<T: Trait>(..)` called
     * with a `u32`), which leaves no edge to it, so on its own it is never
     * dead code: the trait is, when nothing bounds on it or calls it.
     */
    public static function isTraitImplBlock(mixed $attributesJson): bool
    {
        $decoded = self::attributes($attributesJson);
        return $decoded !== null && ($decoded['trait_impl'] ?? false) === true;
    }

    /**
     * Code its scanner marked as compiled only for the tests through a
     * test-support feature, which the product never builds: Rust's
     * `#[cfg(feature = "test-support")]` fixtures, which a crate exports for
     * its own and its dependents' tests. Reached from tests or not at all,
     * it is no product code to delete.
     */
    public static function isTestSupport(mixed $attributesJson): bool
    {
        $decoded = self::attributes($attributesJson);
        return $decoded !== null && ($decoded['test_support'] ?? false) === true;
    }

    /**
     * A member a language runtime invokes, marked as such by the scanner.
     *
     * Rust calls `Drop::drop` during destruction, so no call site names it and
     * the graph shows it unreferenced however heavily its type is used. The
     * name alone cannot carry that: an inherent method called `drop` is an
     * ordinary method with ordinary callers, and excluding every `drop` would
     * hide a genuinely dead one. Only the scanner knows which is which, so it
     * says so on the node and this reads the mark.
     */
    public static function isRuntimeInvoked(mixed $attributesJson): bool
    {
        $decoded = self::attributes($attributesJson);
        return $decoded !== null && ($decoded['runtime_invoked'] ?? false) === true;
    }

    /**
     * A method its scanner marked as fulfilling a supertype's member.
     *
     * The source says so, or the language does: a method in a Rust
     * `impl Trait for T`, a PHP `#[\Override]` or a member of a built-in
     * interface the class implements, a Python `@override` or an AST
     * visitor's `visit_*` hook, a TypeScript `override` or a member a
     * heritage type declares. When that supertype lives outside the project,
     * its members are not in the graph, so the inherited-method walk cannot
     * find the contract; whatever dispatches through the supertype (a
     * traverser calling `enterNode`, `json_encode` calling `jsonSerialize`)
     * leaves no edge to the method. It is reached the way an inherited
     * method is.
     */
    public static function isDeclaredOverride(string $kind, mixed $attributesJson): bool
    {
        if ($kind !== 'method') {
            return false;
        }
        $decoded = self::attributes($attributesJson);

        return $decoded !== null && ($decoded['overrides'] ?? false) === true;
    }

    /**
     * A node's `attributes_json` decoded, or null when it is not a JSON object.
     *
     * {@see self::graphLocalExclusion()} asks four of the predicates above of
     * one node in turn, and each read the same string: the one string last
     * decoded is remembered, so a node is decoded once rather than four times.
     *
     * @return array<mixed>|null
     */
    private static function attributes(mixed $attributesJson): ?array
    {
        static $last = null;
        static $decoded = null;
        if (!is_string($attributesJson)) {
            return null;
        }
        if ($attributesJson !== $last) {
            $value = json_decode($attributesJson, true);
            $last = $attributesJson;
            $decoded = is_array($value) ? $value : null;
        }

        return $decoded;
    }

    /**
     * A constructor, which the engine invokes through `new` on the declaring type.
     *
     * No call edge points at it even in code that constructs the type constantly,
     * so an unreferenced constructor is never evidence of dead code on its own.
     */
    public static function isRuntimeLifecycleMethod(string $kind, string $displayName): bool
    {
        return $kind === 'method' && in_array($displayName, self::RUNTIME_LIFECYCLE_METHODS, true);
    }
}
