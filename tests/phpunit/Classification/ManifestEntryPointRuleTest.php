<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Classification;

use Knossos\Classification\ManifestEntryPointRule;
use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\Evidence;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\Origin;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('manifest-entry-point-rule')]
final class ManifestEntryPointRuleTest extends TestCase
{
    public function testIdReturnsConstant(): void
    {
        assertSame('core.manifest.entrypoints.v1', (new ManifestEntryPointRule([]))->id());
    }

    /**
     * `npm run build` invokes `scripts/build.mjs` by name and nothing imports
     * it, so its in-degree is zero however central it is to the project. The
     * manifest is the reference, and the role is what carries it into the
     * graph.
     */
    public function testClassifyTagsAFileNamedByTheManifest(): void
    {
        $rule = new ManifestEntryPointRule(['scripts/build.mjs' => 'package.json', 'bin/tool.js' => 'package.json']);

        $facts = $rule->classify($this->makeNode('scripts/build.mjs'));

        assertSame(1, count($facts));
        assertSame('application.entry_point', $facts[0]->role);
        assertSame('core.manifest.entrypoints.v1', $facts[0]->ruleId);
        assertSame('scripts/build.mjs', $facts[0]->attributes['matched_path']);
    }

    public function testClassifyIgnoresAFileTheManifestDoesNotName(): void
    {
        $rule = new ManifestEntryPointRule(['scripts/build.mjs' => 'package.json']);

        assertSame([], $rule->classify($this->makeNode('src/index.ts')));
    }

    /** A near-miss must not match: resolution is by exact path. */
    public function testClassifyDoesNotMatchOnASuffix(): void
    {
        $rule = new ManifestEntryPointRule(['scripts/build.mjs' => 'package.json']);

        assertSame([], $rule->classify($this->makeNode('packages/web/scripts/build.mjs')));
    }

    public function testClassifyWithNoEntryPointsTagsNothing(): void
    {
        assertSame([], (new ManifestEntryPointRule([]))->classify($this->makeNode('scripts/build.mjs')));
    }

    /**
     * Declarations inside an entry-point file are reached exactly as the file
     * is, so the role is keyed on the file rather than the module node alone.
     */
    public function testClassifyTagsDeclarationsInsideAnEntryPointFile(): void
    {
        $node = new NodeFact(
            'js:function:scripts/build.mjs#main',
            'function',
            'main',
            'main',
            Origin::Ast,
            Confidence::Certain,
            new Evidence('scripts/build.mjs', 3, 8),
            [],
        );

        $facts = (new ManifestEntryPointRule(['scripts/build.mjs' => 'package.json']))->classify($node);

        assertSame(1, count($facts));
        assertSame('js:function:scripts/build.mjs#main', $facts[0]->nodeReference);
    }

    /**
     * An entry-point role suppresses a dead-code candidate without saying so
     * anywhere a reader will look, and after HTML shells, YAML files and tool
     * configs joined the manifest readers there are far more files that can
     * claim one. Recording the claimant turns an unexplained absence into a
     * traceable one.
     */
    #[Group('classification')]
    public function testTheEntryPointRoleNamesTheFileThatClaimedIt(): void
    {
        $rule = new ManifestEntryPointRule(['frontend/src/main.tsx' => 'frontend/index.html']);
        $node = new NodeFact(
            'local-1',
            'module',
            'frontend/src/main.tsx',
            'main.tsx',
            Origin::Ast,
            Confidence::Certain,
            new Evidence('frontend/src/main.tsx', 1, 1),
            [],
        );

        $facts = $rule->classify($node);

        assertSame(1, count($facts));
        assertSame('application.entry_point', $facts[0]->role);
        assertSame('frontend/src/main.tsx', $facts[0]->attributes['matched_path']);
        assertSame('frontend/index.html', $facts[0]->attributes['named_by']);
    }

    /**
     * Cargo runs an example's or a benchmark's `fn main`, but the helpers
     * beside it are called like any other function: of such a file only the
     * root module (the one the scanner marks executable) and `main` are
     * entry points.
     */
    #[Group('classification')]
    public function testOfAMainOnlyFileOnlyTheModuleAndMainAreEntryPoints(): void
    {
        $rule = new ManifestEntryPointRule([], ['benches/speed.rs' => 'Cargo.toml', 'examples/tour.rs' => 'Cargo.toml']);
        $node = static fn(string $kind, string $name, string $path, array $attributes = []): NodeFact => new NodeFact(
            'rust:' . $kind . ':' . $name,
            $kind,
            $name,
            substr((string) strrchr(':' . $name, ':'), 1),
            Origin::Ast,
            Confidence::Certain,
            new Evidence($path, 1, 1),
            $attributes,
        );

        $main = $rule->classify($node('function', 'benches::speed::main', 'benches/speed.rs', ['root_main' => true]));
        assertSame(1, count($main));
        assertSame('application.entry_point', $main[0]->role);
        assertSame('Cargo.toml', $main[0]->attributes['named_by']);
        assertSame(1, count($rule->classify($node('module', 'examples::tour', 'examples/tour.rs', ['executable' => true]))));
        assertSame(1, count($rule->classify($node('function', 'examples::tour::main', 'examples/tour.rs', ['root_main' => true]))));
        assertSame([], $rule->classify($node('function', 'examples::tour::m::main', 'examples/tour.rs')));
        assertSame([], $rule->classify($node('method', 'examples::tour::S::main', 'examples/tour.rs')));

        assertSame([], $rule->classify($node('function', 'src::lib::main', 'src/lib.rs', ['root_main' => true])));
        assertSame([], $rule->classify($node('function', 'benches::speed::helper', 'benches/speed.rs')));
        assertSame([], $rule->classify($node('function', 'examples::tour::helper', 'examples/tour.rs')));
        assertSame([], $rule->classify($node('module', 'examples::tour::inner', 'examples/tour.rs')));
        assertSame([], $rule->classify($node('struct', 'examples::tour::main', 'examples/tour.rs')));
    }

    /** A file a manifest names whole keeps every declaration, even when it is named main-only too. */
    #[Group('classification')]
    public function testAWholeFileEntryPointWinsOverAMainOnlyOne(): void
    {
        $rule = new ManifestEntryPointRule(['examples/tour.rs' => 'Cargo.toml'], ['examples/tour.rs' => 'other/Cargo.toml']);
        $helper = new NodeFact('h', 'function', 'examples::tour::helper', 'helper', Origin::Ast, Confidence::Certain, new Evidence('examples/tour.rs', 1, 1), []);

        $facts = $rule->classify($helper);

        assertSame(1, count($facts));
        assertSame('Cargo.toml', $facts[0]->attributes['named_by']);
    }

    private function makeNode(string $relativePath): NodeFact
    {
        return new NodeFact(
            'file:' . $relativePath,
            'module',
            $relativePath,
            basename($relativePath),
            Origin::Ast,
            Confidence::Certain,
            new Evidence($relativePath, 1, 10),
            [],
        );
    }
}
