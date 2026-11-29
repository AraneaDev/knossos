<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\CompositionRoots;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which components {@see CompositionRoots} takes for wiring: what they build
 * counts only when it is the project's own, and what they call counts for
 * functions as well as methods.
 */
final class CompositionRootsTest extends KnossosTestCase
{
    /** Built-ins are no services: six of them and one call is not wiring. */
    #[Group('query')]
    public function testBuiltInConstructionsAreNoWiring(): void
    {
        $builtIns = "new URL('http://x');\nnew Date();\nnew RegExp('a');\nnew Set();\nnew Map();\nnew Error('e');\n";

        self::assertSame([], $this->rootsAmong($builtIns . "fn1();\n", 1));
    }

    /** Six project classes and two project function calls (fewer than half six) is wiring. */
    #[Group('query')]
    public function testProjectClassesWithFewFunctionCallsAreWiring(): void
    {
        self::assertSame(['src/main.mjs'], $this->rootsAmong($this->built() . "fn1();\nfn2();\n", 2));
    }

    /** Three distinct project function calls reach half of six: real work, not wiring. */
    #[Group('query')]
    public function testProjectFunctionCallsCountAgainstWiring(): void
    {
        self::assertSame([], $this->rootsAmong($this->built() . "fn1();\nfn2();\nfn3();\n", 3));
    }

    private function built(): string
    {
        return implode('', array_map(static fn(int $n): string => "new Service{$n}();\n", range(1, 6)));
    }

    /**
     * Scan a project whose `src/main.mjs` has `$body`, and name the modules
     * among its components that are roots.
     *
     * @return list<string>
     */
    private function rootsAmong(string $body, int $functions): array
    {
        $imports = "import { " . implode(', ', array_map(static fn(int $n): string => "Service{$n}", range(1, 6))) . " } from './services.mjs';\n"
            . "import { " . implode(', ', array_map(static fn(int $n): string => "fn{$n}", range(1, max(1, $functions)))) . " } from './fns.mjs';\n";
        $files = [
            'package.json' => "{\"name\":\"fixture\",\"type\":\"module\"}\n",
            'src/services.mjs' => implode('', array_map(static fn(int $n): string => "export class Service{$n} {}\n", range(1, 6))),
            'src/fns.mjs' => implode('', array_map(static fn(int $n): string => "export function fn{$n}() { return {$n}; }\n", range(1, 3))),
            'src/main.mjs' => $imports . $body,
        ];
        $root = self::scratchPath('knossos-stale-roots');
        foreach ($files as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        try {
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $nodes = $pdo->query("SELECT n.id, n.canonical_name FROM nodes n WHERE n.kind = 'module' AND n.canonical_name LIKE 'src/%'")->fetchAll();
            $names = array_column($nodes, 'canonical_name', 'id');
            $roots = CompositionRoots::of($pdo, $projectId, array_map('strval', array_keys($names)));

            $found = array_values(array_map(static fn(string $id): string => (string) $names[$id], array_keys($roots)));
            sort($found, SORT_STRING);

            return $found;
        } finally {
            $this->removeTempTree($root);
        }
    }
}
