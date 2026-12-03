<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

/**
 * The full URL templates each route answers, with how sure its prefix is:
 * declared by the framework code the scan read, applied by convention, or
 * unknown because a mount or include the scan cannot see adds to it.
 */
final readonly class RouteTemplates
{
    private const MAX_MOUNT_DEPTH = 8;

    /**
     * The full URL templates each route answers, with the methods, name and framework family.
     *
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, array<string, mixed>> $edges
     * @param array<string, string> $evidencePaths node id to evidence path, for records that no longer carry one
     * @return array<string, array{methods: list<string>, name: ?string, family: ?string, templates: list<array{template: UrlTemplate, prefix: string, mounts: list<string>}>}>
     */
    public static function forRoutes(array $nodes, array $edges, array $evidencePaths = []): array
    {
        [$byLocal, $rootUrlconfs, $nestPrefixes] = self::nodeIndex($nodes);
        [$mountsInto, $mountPrefixes] = self::mountIndex($edges);
        $routes = [];
        foreach ($nodes as $id => $node) {
            $route = self::routeRecord($id, $node, $nodes, $evidencePaths, $byLocal, $rootUrlconfs, $nestPrefixes, $mountsInto, $mountPrefixes);
            if ($route !== null) {
                $routes[$id] = $route;
            }
        }

        return $routes;
    }

    /**
     * The node index the routes are resolved against: node id by scanner-local id, the urlconf
     * module names a ROOT_URLCONF setting names, and each NestJS setGlobalPrefix the scan read
     * (its prefix, null when not a literal, and its excluded paths).
     *
     * @param array<string, array<string, mixed>> $nodes
     * @return array{0: array<string, string>, 1: array<string, true>, 2: list<array{prefix: ?string, exclude: list<string>}>}
     */
    private static function nodeIndex(array $nodes): array
    {
        $byLocal = [];
        $rootUrlconfs = [];
        $nestPrefixes = [];
        foreach ($nodes as $id => $node) {
            if ($node['kind'] === 'setting' && ($node['attributes']['framework'] ?? null) === 'nestjs') {
                $exclude = $node['attributes']['exclude'] ?? [];
                $nestPrefixes[] = [
                    'prefix' => is_string($node['attributes']['global_prefix'] ?? null) ? $node['attributes']['global_prefix'] : null,
                    'exclude' => is_array($exclude) ? array_map(static fn(mixed $path): string => trim((string) $path, '/'), $exclude) : [],
                ];
            }
            $local = $node['attributes']['scanner_local_id'] ?? null;
            if (is_string($local)) {
                $byLocal[$local] = $id;
            }
            if ($node['kind'] === 'setting' && str_ends_with((string) ($node['canonical_name'] ?? ''), '.ROOT_URLCONF')
                && is_string($node['attributes']['value'] ?? null)) {
                foreach (self::urlconfNames((string) $node['canonical_name'], $node['attributes']['value']) as $name) {
                    $rootUrlconfs[$name] = true;
                }
            }
        }

        return [$byLocal, $rootUrlconfs, $nestPrefixes];
    }

    /**
     * The mounts each router is mounted by, keyed by the mounted node, and each mount edge's prefix.
     *
     * @param array<string, array<string, mixed>> $edges
     * @return array{0: array<string, list<array{id: string, prefix: string, onto: mixed}>>, 1: array<string, string>}
     */
    private static function mountIndex(array $edges): array
    {
        $mountsInto = [];
        $mountPrefixes = [];
        foreach ($edges as $edgeId => $edge) {
            if ($edge['kind'] === 'mounts') {
                $mountsInto[$edge['target_id']][] = ['id' => $edgeId, 'prefix' => (string) ($edge['attributes']['prefix'] ?? ''), 'onto' => $edge['attributes']['onto'] ?? null];
                $mountPrefixes[$edgeId] = (string) ($edge['attributes']['prefix'] ?? '');
            }
        }

        return [$mountsInto, $mountPrefixes];
    }

    /**
     * One route's record, or null when the node is not a route with a literal path.
     *
     * @param array<string, mixed> $node
     * @param array<string, array<string, mixed>> $nodes
     * @param array<string, string> $evidencePaths
     * @param array<string, string> $byLocal
     * @param array<string, true> $rootUrlconfs
     * @param list<array{prefix: ?string, exclude: list<string>}> $nestPrefixes
     * @param array<string, list<array{id: string, prefix: string, onto: mixed}>> $mountsInto
     * @param array<string, string> $mountPrefixes
     * @return ?array{methods: list<string>, name: ?string, family: ?string, templates: list<array{template: UrlTemplate, prefix: string, mounts: list<string>}>}
     */
    private static function routeRecord(int|string $id, array $node, array $nodes, array $evidencePaths, array $byLocal, array $rootUrlconfs, array $nestPrefixes, array $mountsInto, array $mountPrefixes): ?array
    {
        if ($node['kind'] !== 'route') {
            return null;
        }
        $attributes = $node['attributes'];
        $path = $attributes['path'] ?? null;
        if (!is_string($path)) {
            return null;
        }
        // A pattern is not a path: matching its text as segments would invent routes.
        if (($attributes['regex'] ?? false) === true) {
            return null;
        }
        $own = UrlTemplate::parse($path);
        $templates = [];
        $chains = ($attributes['framework'] ?? null) === 'nestjs'
            ? self::nestGlobalPrefix($path, $nestPrefixes)
            : self::prefixes($node, $evidencePaths[$id] ?? (string) ($node['evidence_path'] ?? ''), $byLocal, $mountsInto, $rootUrlconfs);
        foreach ($chains as [$prefix, $status, $mounts]) {
            foreach (self::ownTemplates($path, $own, $nodes[$byLocal[$attributes['router'] ?? ''] ?? ''] ?? null, $mounts === [] ? null : $mountPrefixes[$mounts[array_key_last($mounts)]] ?? null) as $template) {
                $templates[] = ['template' => $prefix === null ? $template : $template->prepend($prefix), 'prefix' => $status, 'mounts' => $mounts];
            }
        }

        return [
            'methods' => self::methods($attributes),
            'name' => is_string($attributes['name'] ?? null) && $attributes['name'] !== '' ? $attributes['name'] : null,
            'family' => is_string($attributes['framework'] ?? null) ? $attributes['framework'] : null,
            'templates' => $templates,
        ];
    }

    /**
     * The route's own path as templates. A Flask `register_blueprint(url_prefix=...)` replaces the
     * blueprint's own `url_prefix`, which its routes already carry, so that prefix is taken off
     * before the mount's goes on. FastAPI's `include_router(prefix=...)` adds to the router's.
     *
     * @param list<UrlTemplate> $own
     * @param ?array<string, mixed> $router
     * @return list<UrlTemplate>
     */
    private static function ownTemplates(string $path, array $own, ?array $router, ?string $mountPrefix): array
    {
        $declared = $router['attributes']['prefix'] ?? null;
        if (($router['attributes']['framework'] ?? null) !== 'flask' || !is_string($declared) || trim($declared, '/') === '' || trim((string) $mountPrefix, '/') === '') {
            return $own;
        }
        $stripped = '/' . trim($declared, '/');
        $normal = '/' . ltrim($path, '/');
        if ($normal !== $stripped && !str_starts_with($normal, $stripped . '/')) {
            return $own;
        }

        return UrlTemplate::parse(substr($normal, strlen($stripped)) ?: '/');
    }

    /**
     * The methods a route answers, upper case as the contribution schema
     * requires, or ANY for a route that names none.
     *
     * @param array<string, mixed> $attributes
     * @return list<string>
     */
    private static function methods(array $attributes): array
    {
        $methods = $attributes['methods'] ?? null;

        return is_array($methods) && $methods !== []
            ? array_values(array_unique(array_map('strval', $methods)))
            : ['ANY'];
    }

    /**
     * The module names a ROOT_URLCONF value can have in the graph. A settings module nested below the
     * scanned root (`backend.app.settings`) names its urlconf from the package root (`app.urls`), so the
     * packages in front of the value's first part are tried as a prefix too.
     *
     * @return list<string>
     */
    private static function urlconfNames(string $settingName, string $value): array
    {
        $names = [$value];
        $module = explode('.', substr($settingName, 0, -strlen('.ROOT_URLCONF')));
        $first = explode('.', $value)[0];
        foreach ($module as $index => $part) {
            if ($index > 0 && $part === $first) {
                $names[] = implode('.', array_slice($module, 0, $index)) . '.' . $value;
            }
        }

        return $names;
    }

    /**
     * The prefix in front of a NestJS route: the application's `setGlobalPrefix`, unless the route's
     * path is one it excludes. None set is no prefix; one that is not a literal, or two that differ
     * (two applications in one project), leave the prefix unknown.
     *
     * @param list<array{prefix: ?string, exclude: list<string>}> $settings
     * @return list<array{0: ?UrlTemplate, 1: string, 2: list<string>}>
     */
    private static function nestGlobalPrefix(string $path, array $settings): array
    {
        if ($settings === []) {
            return [[null, 'declared', []]];
        }
        $prefixes = array_values(array_unique(array_map(static fn(array $setting): string => json_encode($setting['prefix']) ?: '', $settings)));
        $setting = $settings[0];
        if (count($prefixes) > 1 || $setting['prefix'] === null) {
            return [[null, 'unknown', []]];
        }
        if (in_array(trim($path, '/'), $setting['exclude'], true)) {
            return [[null, 'declared', []]];
        }

        return [[UrlTemplate::parse($setting['prefix'])[0] ?? null, 'declared', []]];
    }

    /**
     * The prefixes in front of a route's own path, each with its status and the mount edges it came through.
     *
     * @param array<string, mixed> $node
     * @param array<string, string> $byLocal
     * @param array<string, list<array{id: string, prefix: string, onto: mixed}>> $mountsInto
     * @param array<string, true> $rootUrlconfs
     * @return list<array{0: ?UrlTemplate, 1: string, 2: list<string>}>
     */
    private static function prefixes(array $node, string $evidencePath, array $byLocal, array $mountsInto, array $rootUrlconfs): array
    {
        $attributes = $node['attributes'];
        $framework = $attributes['framework'] ?? null;
        if (($attributes['prefix'] ?? null) === 'unknown') {
            return [[null, 'unknown', []]];
        }
        if ($framework === 'laravel' && str_ends_with($evidencePath, 'routes/api.php')) {
            return [[UrlTemplate::parse('/api')[0], 'convention', []]];
        }
        if ($framework === 'laravel' && preg_match('#(?:^|/)routes/(?!web\.php$|api\.php$)[^/].*$#', $evidencePath) === 1) {
            // A service provider may load any other route file with a prefix of its own.
            return [[null, 'unknown', []]];
        }
        if ($framework === 'django') {
            // A path() sits in its urlconf module, a DRF route behind its router.
            $router = $attributes['router'] ?? null;
            $module = $attributes['module'] ?? null;
            $start = is_string($router) ? $router : (is_string($module) ? 'py:module:' . $module : null);

            return self::urlconfChains($start, $byLocal, $mountsInto, $rootUrlconfs, []);
        }
        $router = $attributes['router'] ?? null;
        if (!is_string($router)) {
            return [[null, 'declared', []]];
        }
        if ($framework === 'axum' || $framework === 'actix') {
            return self::nestChains($router, $byLocal, $mountsInto, []);
        }

        return self::mountChains($byLocal[$router] ?? null, $byLocal, $mountsInto, []);
    }

    /**
     * The prefixes in front of a Django urlconf module or DRF router, named by its scanner local id
     * (`py:module:<name>`, `py:router:<name>`), one per chain of include() mounts up to
     * ROOT_URLCONF: declared when the chain reaches it, unknown when it stops short.
     *
     * @param array<string, string> $byLocal
     * @param array<string, list<array{id: string, prefix: string, onto: mixed}>> $mountsInto
     * @param array<string, true> $rootUrlconfs
     * @param array<string, true> $seen urlconfs already on this chain, so an include loop ends it
     * @return list<array{0: ?UrlTemplate, 1: string, 2: list<string>}>
     */
    private static function urlconfChains(?string $local, array $byLocal, array $mountsInto, array $rootUrlconfs, array $seen): array
    {
        if ($local !== null && str_starts_with($local, 'py:module:') && isset($rootUrlconfs[substr($local, strlen('py:module:'))])) {
            return [[null, 'declared', []]];
        }
        $id = $local === null ? null : ($byLocal[$local] ?? null);
        $mounts = $id === null ? [] : ($mountsInto[$id] ?? []);
        if ($mounts === [] || isset($seen[(string) $local]) || count($seen) >= self::MAX_MOUNT_DEPTH) {
            return [[null, 'unknown', []]];
        }
        $chains = [];
        foreach ($mounts as $mount) {
            $here = UrlTemplate::parse($mount['prefix'])[0] ?? null;
            $parent = is_string($mount['onto']) ? $mount['onto'] : null;
            foreach (self::urlconfChains($parent, $byLocal, $mountsInto, $rootUrlconfs, $seen + [(string) $local => true]) as [$outer, $status, $through]) {
                $prefix = $here === null ? $outer : ($outer === null ? $here : $here->prepend($outer));
                $chains[] = [$prefix, $status, [...$through, $mount['id']]];
            }
        }

        return $chains;
    }

    /**
     * The prefixes in front of a Rust router, named by the function that builds it
     * (`rust:function:<path>`), one per chain of `nest(...)`/`merge(...)` mounts. Unlike a
     * FastAPI or Flask router, a Rust router nothing mounts is the one the application serves,
     * so a chain that ends without a mount is declared; one that loops is unknown.
     *
     * @param array<string, string> $byLocal
     * @param array<string, list<array{id: string, prefix: string, onto: mixed}>> $mountsInto
     * @param array<string, true> $seen routers already on this chain
     * @return list<array{0: ?UrlTemplate, 1: string, 2: list<string>}>
     */
    private static function nestChains(string $local, array $byLocal, array $mountsInto, array $seen): array
    {
        $id = $byLocal[$local] ?? null;
        $mounts = $id === null ? [] : ($mountsInto[$id] ?? []);
        if ($mounts === []) {
            return [[null, 'declared', []]];
        }
        if (isset($seen[$local]) || count($seen) >= self::MAX_MOUNT_DEPTH) {
            return [[null, 'unknown', []]];
        }
        $chains = [];
        foreach ($mounts as $mount) {
            $here = UrlTemplate::parse($mount['prefix'])[0] ?? null;
            $parent = is_string($mount['onto']) ? $mount['onto'] : '';
            foreach (self::nestChains($parent, $byLocal, $mountsInto, $seen + [$local => true]) as [$outer, $status, $through]) {
                $prefix = $here === null ? $outer : ($outer === null ? $here : $here->prepend($outer));
                $chains[] = [$prefix, $status, [...$through, $mount['id']]];
            }
        }

        return $chains;
    }

    /**
     * The prefixes in front of a router, one per chain of mounts, each with its status.
     *
     * @param array<string, string> $byLocal
     * @param array<string, list<array{id: string, prefix: string, onto: mixed}>> $mountsInto
     * @param array<string, true> $seen routers already on this chain, so a loop of mounts ends it
     * @return list<array{0: ?UrlTemplate, 1: string, 2: list<string>}>
     */
    private static function mountChains(?string $routerId, array $byLocal, array $mountsInto, array $seen): array
    {
        $mounts = $routerId === null ? [] : ($mountsInto[$routerId] ?? []);
        if ($mounts === [] || isset($seen[$routerId]) || count($seen) >= self::MAX_MOUNT_DEPTH) {
            return [[null, 'unknown', []]];
        }
        $chains = [];
        foreach ($mounts as $mount) {
            $here = UrlTemplate::parse($mount['prefix'])[0] ?? UrlTemplate::parse('/')[0];
            if ($mount['onto'] === 'app') {
                $chains[] = [$here, 'declared', [$mount['id']]];
                continue;
            }
            $parent = is_string($mount['onto']) ? ($byLocal[$mount['onto']] ?? null) : null;
            foreach (self::mountChains($parent, $byLocal, $mountsInto, $seen + [$routerId => true]) as [$outer, $status, $through]) {
                $chains[] = [$outer === null ? $here : $here->prepend($outer), $status, [...$through, $mount['id']]];
            }
        }

        return $chains;
    }
}
