<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Classification;

use Knossos\Classification\TestModuleRule;
use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\Evidence;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\Origin;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Which paths count as test code, at the edges of the convention.
 *
 * TestModuleRule scored 90% under mutation testing with four survivors, and they
 * are the parts of the path handling nothing exercised: separators that are not
 * forward slashes, the flag that stops an ambiguous directory name counting once
 * it sits under a source root, and the case folding of the filename.
 *
 * The stakes are concrete. This role is what keeps test scaffolding out of hub
 * rankings, entry points and dead-code candidates, so a path it fails to
 * recognise puts a test double in front of an agent as production structure, and
 * one it recognises wrongly hides real code from every report.
 */
final class TestModuleRulePathsTest extends KnossosTestCase
{
    /**
     * The rule never sees a separator other than a forward slash, because
     * evidence cannot carry one.
     *
     * This is why the rule does not normalise the path itself. The guarantee
     * lives one layer up, and asserting it here is what makes removing the
     * second normalisation safe.
     */
    #[Group('classification')]
    public function testEvidenceRefusesAPathThatIsNotAlreadyNormalised(): void
    {
        assertSame(true, self::isTestCode('tests/Foo.php'));

        foreach ([
            'tests\\Foo.php' => 'Evidence path must be a normalized project-relative path.',
            '/tests/Foo.php' => 'Evidence path must not be absolute.',
            'tests/../Foo.php' => 'Evidence path contains an invalid path segment.',
        ] as $rejected => $message) {
            $error = captureThrows(static fn() => new Evidence($rejected, 1, 2), \InvalidArgumentException::class);
            assertSame($message, $error->getMessage());
        }
    }

    /**
     * An ambiguous directory name counts at the root of a package and not
     * underneath a source root.
     *
     * `spec/` at the top is a test directory; `src/spec/` is the OpenAPI
     * specification of an application, and tagging it would hide it from every
     * report that excludes test code.
     */
    #[Group('classification')]
    public function testAnAmbiguousDirectoryCountsOnlyOutsideASourceRoot(): void
    {
        assertSame(true, self::isTestCode('spec/Foo.php'));
        assertSame(false, self::isTestCode('src/spec/Foo.php'), 'Under a source root it is ordinary source.');
        assertSame(false, self::isTestCode('lib/tests/Foo.php'));

        // An unambiguous directory counts wherever it sits.
        assertSame(true, self::isTestCode('src/__tests__/Foo.php'));
    }

    /**
     * `src/test/` is the test root of Maven and Gradle and where Vitest and
     * Jest setups keep their helpers, so `test` directly under `src` counts.
     * Deeper, or under another source root, it stays ordinary source.
     */
    #[Group('classification')]
    public function testATestDirectoryDirectlyUnderSrcIsTestCode(): void
    {
        assertSame(true, self::isTestCode('web/src/test/test-utils.tsx'));
        assertSame(true, self::isTestCode('src/test/java/com/acme/Helpers.java'));
        assertSame(false, self::isTestCode('src/openapi/test/Fixture.php'), 'Deeper under src it is source.');
        assertSame(false, self::isTestCode('lib/test/Foo.php'), 'Only src is a test root this way.');
        assertSame(false, self::isTestCode('src/tests/Foo.php'), 'Only the singular is the Maven layout.');
    }

    /**
     * Laravel's model factories build fixtures for tests: `database/factories/`
     * is test support, wherever the Laravel application sits. A `factories`
     * directory anywhere else is ordinary source.
     */
    #[Group('classification')]
    public function testLaravelModelFactoriesAreTestSupport(): void
    {
        assertSame(true, self::isTestCode('database/factories/UserFactory.php'));
        assertSame(true, self::isTestCode('api/database/factories/Account/UserFactory.php'));
        assertSame(false, self::isTestCode('app/Factories/ReportFactory.php'), 'Only under database/.');
        assertSame(false, self::isTestCode('database/seeders/UserSeeder.php'));
    }

    /** The filename convention is recognised whatever case it is written in. */
    #[Group('classification')]
    public function testTheFilenameConventionIsRecognisedInAnyCase(): void
    {
        foreach (['FOO_TEST.php', 'foo_test.php', 'Foo.Test.ts', 'TEST_foo.py', 'foo.SPEC.js'] as $file) {
            assertSame(true, self::isTestCode('pkg/' . $file), $file);
        }
    }

    /**
     * A `Test` suffix counts at a word boundary, and a bare lowercase one does
     * not, so ordinary words ending in "test" stay production code.
     */
    #[Group('classification')]
    public function testABareLowercaseTestSuffixIsNotAConvention(): void
    {
        assertSame(true, self::isTestCode('pkg/ThingTest.php'));
        assertSame(false, self::isTestCode('pkg/contest.php'));
        assertSame(false, self::isTestCode('pkg/latest.php'));
    }

    /** A scanner's own mark outranks the path convention. */
    #[Group('classification')]
    public function testAScannerMarkOutranksThePathConvention(): void
    {
        assertSame(true, self::isTestCode('src/lib.rs', ['test' => true]));
        assertSame(false, self::isTestCode('src/lib.rs'));
    }

    /**
     * Code in a fixtures directory is test support: a helper the specs import
     * (`tools/eval/fixtures/tmp.mjs`) is reached by tests alone because that
     * is what it is for, not because nothing uses it. `__fixtures__` and
     * `__mocks__` mean that anywhere; a plain `fixtures` under a source root
     * may be product code and is left alone, as `tests` there is.
     */
    #[Group('classification')]
    public function testCodeInAFixturesDirectoryIsTestSupport(): void
    {
        assertSame(true, self::isTestCode('tools/eval/fixtures/tmp.mjs'));
        assertSame(true, self::isTestCode('Fixtures/Shop.php'));
        assertSame(true, self::isTestCode('src/components/__fixtures__/order.ts'));
        assertSame(true, self::isTestCode('lib/__mocks__/fs.js'));
        assertSame(false, self::isTestCode('src/fixtures/loader.ts'));
        assertSame(false, self::isTestCode('app/fixtureset.py'));
    }

    /**
     * A Rust file's name says nothing about tests: they live in `#[cfg(test)]`
     * items, which the worker marks, and under `tests/`. daedalus-ui's
     * `src/layout/hit_test.rs` is the pointer's hit testing, and reading it as
     * a test file made everything only it calls look reached by tests alone.
     */
    #[Group('classification')]
    public function testARustFileNameIsNoTestConvention(): void
    {
        foreach (['src/layout/hit_test.rs', 'src/test_runner.rs', 'src/ThingTest.rs', 'src/a.spec.rs'] as $path) {
            assertSame(false, self::isTestCode($path), $path);
        }
        assertSame(true, self::isTestCode('tests/cli.rs'));
        assertSame(true, self::isTestCode('src/layout/hit_test.rs', ['test' => true]));
        assertSame(true, self::isTestCode('src/foo_test.py'));
    }

    /** @param array<string, mixed> $attributes */
    private static function isTestCode(string $relativePath, array $attributes = []): bool
    {
        $node = new NodeFact(
            'php:class:App\\Thing',
            'class',
            'App\\Thing',
            'Thing',
            Origin::Ast,
            Confidence::Certain,
            new Evidence($relativePath, 1, 2),
            $attributes,
        );

        return (new TestModuleRule())->classify($node) !== [];
    }
}
