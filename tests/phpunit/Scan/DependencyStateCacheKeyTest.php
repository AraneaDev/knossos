<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scan;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * Installing a package's dependencies changes what every TypeScript file
 * importing one resolves to, yet touches no file discovery hashes: the
 * compiler skips every probe below a node_modules that does not exist, so no
 * recorded read disagrees afterwards. The lockfile and the state of
 * node_modules beside each package.json are therefore part of the TypeScript
 * cache key, and a plain rescan after `npm ci` rebuilds what was resolved
 * without them.
 */
final class DependencyStateCacheKeyTest extends KnossosTestCase
{
    #[Group('scan')]
    public function testInstallingDependenciesInvalidatesTheTypescriptCache(): void
    {
        $root = self::scratchPath('knossos-stale-dependency-state');
        mkdir($root . '/src', 0o700, true);
        file_put_contents($root . '/package.json', "{\"name\": \"app\", \"private\": true, \"dependencies\": {\"dep\": \"1.0.0\"}}\n");
        file_put_contents($root . '/package-lock.json', "{\"lockfileVersion\": 3}\n");
        file_put_contents($root . '/tsconfig.json', "{\"compilerOptions\": {\"strict\": true, \"noEmit\": true}, \"include\": [\"src\"]}\n");
        file_put_contents($root . '/src/a.ts', "import { Dep } from 'dep';\nexport const dep: Dep = new Dep();\n");
        $pdo = $this->freshTestDatabase();
        try {
            $scanner = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
            $scanner->scan($root);

            $unchanged = $scanner->scan($root)->data;
            assertSame(0, $unchanged['changed_files'], 'Nothing changed, so nothing is rescanned.');

            mkdir($root . '/node_modules/dep', 0o700, true);
            file_put_contents($root . '/node_modules/dep/package.json', "{\"name\": \"dep\", \"version\": \"1.0.0\", \"types\": \"index.d.ts\"}\n");
            file_put_contents($root . '/node_modules/dep/index.d.ts', "export declare class Dep {}\n");
            file_put_contents($root . '/node_modules/.package-lock.json', "{\"lockfileVersion\": 3, \"packages\": {\"node_modules/dep\": {\"version\": \"1.0.0\"}}}\n");
            $installed = $scanner->scan($root)->data;

            assertSame(0, $installed['unchanged_files'], 'Installing the dependencies rebuilds what was resolved without them.');
            assertGreaterThan(0, $installed['changed_files']);
        } finally {
            unset($pdo);
            $this->removeTempTree($root);
        }
    }
}
