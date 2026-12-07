<?php

declare(strict_types=1);

namespace Knossos\Classification;

use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\NodeFact;
use Knossos\Scanner\Protocol\Origin;

/**
 * Tags modules that a test runner discovers by convention rather than by import.
 *
 * Such modules have an in-degree of zero in every project by construction, which
 * would otherwise make every one of them a dead-code candidate.
 */
final readonly class TestModuleRule implements ClassificationRule
{
    public const ROLE = 'quality.test_module';

    /** Unambiguous test directories: always tag regardless of nesting. Fixtures and mocks are test support. */
    private const UNAMBIGUOUS_SEGMENTS = ['__tests__', '__test__', '__fixtures__', '__mocks__'];

    /**
     * Ambiguous directory names that are only a test convention at the root of
     * a package. Nested under a recognized source root (e.g. `src/openapi/spec`)
     * they are ordinary source directories, not test modules. `fixtures`
     * holds what the specs import to set themselves up, which tests alone
     * reach because that is what it is for.
     */
    private const AMBIGUOUS_SEGMENTS = ['tests', 'test', 'spec', 'e2e', 'fixtures'];

    /** Directories a package keeps its product code in. */
    public const SOURCE_ROOTS = ['src', 'lib', 'app', 'source'];

    /** {@inheritDoc} */
    public function id(): string
    {
        return 'core.test.modules.v1';
    }

    /** {@inheritDoc} */
    public function classify(NodeFact $node): array
    {
        // Every declaration inside a test file is glob-discovered too, so the role is
        // keyed on the file the node came from rather than on the module node alone.
        //
        // Not normalised here: Evidence refuses a path that is not already
        // project-relative with forward slashes, so a backslash cannot reach
        // this rule. Normalising again only hid that guarantee.
        $path = $node->evidence->relativePath;
        // A scanner mark wins over the path convention, either way. Rust keeps
        // `#[cfg(test)] mod tests` beside the code it covers, so there is no
        // test directory to recognise and only the worker can tell us. The
        // Python worker marks every node of a file `true` or `false` when
        // pytest's configuration declares `python_files`, whose patterns then
        // replace the test file names this rule knows. Unmarked, the path decides.
        $mark = $node->attributes['test'] ?? null;
        if ($mark === false || ($mark !== true && !$this->isTestPath($path))) {
            return [];
        }

        return [
            new ClassificationFact(
                $node->localId,
                self::ROLE,
                $this->id(),
                Origin::Derived,
                Confidence::Probable,
                $node->evidence,
                ['matched_path' => $path],
            ),
        ];
    }
    /** Whether a path looks like test code, which excludes it from hub and hotspot ranking. */

    private function isTestPath(string $path): bool
    {
        $segments = explode('/', $path);
        $file = array_pop($segments) ?? '';
        $underSourceRoot = false;
        $previous = null;
        foreach ($segments as $segment) {
            $lower = strtolower($segment);
            if (in_array($lower, self::UNAMBIGUOUS_SEGMENTS, true)) {
                return true;
            }
            if (in_array($lower, self::AMBIGUOUS_SEGMENTS, true) && !$underSourceRoot) {
                return true;
            }
            // Maven and Gradle keep tests in `src/test/`, and Vitest and Jest
            // setups their helpers: the one place under a source root where
            // an ambiguous name is still the test convention.
            if ($lower === 'test' && $previous === 'src') {
                return true;
            }
            // Laravel's model factories build fixtures for tests, so what they
            // declare is test support, not product code only tests reach.
            if ($lower === 'factories' && $previous === 'database') {
                return true;
            }
            if (in_array($lower, self::SOURCE_ROOTS, true)) {
                $underSourceRoot = true;
            }
            $previous = $lower;
        }

        // Filename conventions: foo.test.ts, foo.spec.js, test_foo.py, foo_test.py, FooTest.php.
        // Rust has none: its tests are `#[cfg(test)]` items, which the worker
        // marks, and files under `tests/`, which the directories above catch.
        // A `hit_test.rs` is code like any other.
        if (str_ends_with($file, '.rs')) {
            return false;
        }
        $stem = (string) preg_replace('/\.[^.]+$/', '', $file);
        $lower = strtolower($stem);

        if (
            str_ends_with($lower, '.test')
            || str_ends_with($lower, '.spec')
            || str_starts_with($lower, 'test_')
            || str_ends_with($lower, '_test')
        ) {
            return true;
        }

        // The PHPUnit convention is PascalCase (`ThingTest`), so the `Test` suffix only
        // counts at a word boundary. A bare lowercase `test` suffix is not a convention
        // anywhere and would swallow ordinary words such as `contest` or `latest`.
        return preg_match('/(?:^|[^A-Za-z])Test$|[a-z0-9]Test$/', $stem) === 1;
    }
}
