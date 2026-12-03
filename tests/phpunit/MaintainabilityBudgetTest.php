<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Each maintainability budget refuses the tree once its limit is below what the
 * tree measures, and a limit that is missing or not a number is refused before
 * anything is measured. The tests run the real report against this repository
 * with a budget file of their own.
 */
#[Group('quality')]
final class MaintainabilityBudgetTest extends KnossosTestCase
{
    private string $directory = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = self::scratchPath('knossos-maintainability');
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            $this->runFixtureCommand(['rm', '-rf', $this->directory]);
        }
    }

    public function testTheRepositoryIsWithinItsOwnBudgets(): void
    {
        [$exit, $output, $errors] = $this->report(self::repositoryRoot() . '/maintainability-budgets.json');

        assertSame(0, $exit, $errors);
        assertContains('Maintainability report:', $output);
        $report = json_decode((string) file_get_contents($this->directory . '/maintainability.json'), true, 512, JSON_THROW_ON_ERROR);
        assertSame(1, $report['schema_version']);
    }

    /**
     * The budgets this tree measures above zero. Duplicate blocks it has none
     * of; that budget is refused on a fixture tree below.
     *
     * @return iterable<string, array{string}>
     */
    public static function metrics(): iterable
    {
        foreach (['max_php_function_complexity', 'max_php_function_lines', 'max_dependency_fanout'] as $metric) {
            yield $metric => [$metric];
        }
    }

    #[DataProvider('metrics')]
    public function testABudgetOfZeroRefusesTheTreeAndNamesTheMetric(string $metric): void
    {
        $budgets = $this->repositoryBudgets();
        $budgets[$metric] = 0;

        [$exit, , $errors] = $this->report($this->write($budgets));

        assertSame(1, $exit, $errors);
        assertSame(1, preg_match('/^' . $metric . ' is [1-9]\d*; budget is 0\.$/m', $errors), $errors);
    }

    public function testAnIdenticalEightLineBodyInTwoFilesIsADuplicateBlock(): void
    {
        $body = self::body();
        $root = $this->tree(['src/First.php' => self::prelude('First') . $body, 'src/Second.php' => self::prelude('Second') . $body]);

        [$exit, , $errors] = $this->report($this->write(['cross_file_duplicate_blocks' => 0] + $this->repositoryBudgets()), $root);

        assertSame(1, $exit, $errors);
        assertSame(1, preg_match('/^cross_file_duplicate_blocks is [1-9]\d*; budget is 0\.$/m', $errors), $errors);
    }

    public function testAnIdenticalImportPreludeIsNotADuplicateBlock(): void
    {
        $prelude = "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture\\Shared\\Namespace\\Here;\n\n"
            . implode('', array_map(static fn(int $n): string => "use Fixture\\Some\\Rather\\Long\\Dependency\\Name{$n};\n", range(1, 6)))
            . "use Fixture\\Grouped\\{\n    FirstMember,\n    SecondMember,\n};\n\n";
        $root = $this->tree([
            'src/First.php' => $prelude . "final class First\n{\n    public function one(): int\n    {\n        return 1;\n    }\n}\n",
            'src/Second.php' => $prelude . "final class Second\n{\n    public function two(): int\n    {\n        return 2;\n    }\n}\n",
        ]);

        $this->assertNoDuplicateBlocks($root);
    }

    public function testIdenticalCommentLinesOpenedWithASlashAndStarAreNotADuplicateBlock(): void
    {
        $comments = '';
        foreach (range(1, 4) as $n) {
            $comments .= "    /** A docblock line that both files share word for word, number {$n}. */\n";
            $comments .= "    /* A block comment line that both files share word for word, number {$n}. */\n";
        }
        $root = $this->tree([
            'src/First.php' => self::prelude('First') . "final class First\n{\n{$comments}    public function one(): int\n    {\n        return 1;\n    }\n}\n",
            'src/Second.php' => self::prelude('Second') . "final class Second\n{\n{$comments}    public function two(): int\n    {\n        return 2;\n    }\n}\n",
        ]);

        $this->assertNoDuplicateBlocks($root);
    }

    public function testCodeAfterABlockCommentOnTheSameLineStillCountsTowardsADuplicateBlock(): void
    {
        $body = implode('', array_map(static fn(string $line): string => "/* shared note */ {$line}\n", explode("\n", rtrim(self::body(), "\n"))));
        $root = $this->tree(['src/First.php' => self::prelude('First') . $body, 'src/Second.php' => self::prelude('Second') . $body]);

        [$exit, , $errors] = $this->report($this->write(['cross_file_duplicate_blocks' => 0] + $this->repositoryBudgets()), $root);

        assertSame(1, $exit, $errors);
        assertSame(1, preg_match('/^cross_file_duplicate_blocks is [1-9]\d*; budget is 0\.$/m', $errors), $errors);
    }

    public function testASlashStarInsideAStringLiteralDoesNotStartAComment(): void
    {
        $body = "function globs(): array\n{\n";
        foreach (range(1, 8) as $n) {
            $body .= "    \$glob{$n} = '/* a pattern both files spell the same way, number {$n} */';\n";
        }
        $body .= "    return [\$glob1, \$glob8];\n}\n";
        $root = $this->tree(['src/First.php' => self::prelude('First') . $body, 'src/Second.php' => self::prelude('Second') . $body]);

        [$exit, , $errors] = $this->report($this->write(['cross_file_duplicate_blocks' => 0] + $this->repositoryBudgets()), $root);

        assertSame(1, $exit, $errors);
        assertSame(1, preg_match('/^cross_file_duplicate_blocks is [1-9]\d*; budget is 0\.$/m', $errors), $errors);
    }

    /**
     * The logical lines themselves: a block comment is dropped whether it
     * closes on its own line or a later one, the code after its close is kept,
     * and a slash-star that does not start the line is text.
     */
    public function testLogicalLinesDropBlockCommentsAndKeepTheCodeAroundThem(): void
    {
        require_once self::repositoryRoot() . '/tools/lib/duplicate-blocks.php';

        $lines = [
            '<?php',
            '',
            '/* one line */ $a = 1;',
            '/** @var int $b */ $b = 2; /* trailing */',
            '/* opens here',
            '   prose that does not start with a star',
            '   closes here */ $c = 3;',
            '/*',
            ' * a docblock line',
            ' */',
            '/* first */ /* second */ $d = 4;',
            '/**/ $e = 5;',
            '$f = \'/* in a string */\';',
            '// a line comment',
            '# a hash comment',
            '* a continuation',
        ];

        assertSame(['<?php', '$a = 1;', '$b = 2; /* trailing */', '$c = 3;', '$d = 4;', '$e = 5;', '$f = \'/* in a string */\';'], logicalLines($lines));
    }

    public function testAMissingBudgetIsRefusedBeforeAnythingIsMeasured(): void
    {
        $budgets = $this->repositoryBudgets();
        unset($budgets['max_dependency_fanout']);
        $file = $this->write($budgets);

        [$exit, $output, $errors] = $this->report($file);

        assertSame(1, $exit, $errors);
        assertContains('maintainability budgets ' . $file . ': max_dependency_fanout is missing.', $errors);
        assertSame('', $output);
    }

    public function testAQuotedBudgetIsRefusedRatherThanCast(): void
    {
        $budgets = $this->repositoryBudgets();
        $budgets['max_php_function_lines'] = '205';

        [$exit, , $errors] = $this->report($this->write($budgets));

        assertSame(1, $exit, $errors);
        assertContains('max_php_function_lines is "205"; it must be a number.', $errors);
    }

    public function testItTakesOnlyItsOwnOptions(): void
    {
        [$exit, , $errors] = $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('maintainability-report.php'), '--budget=x']);

        assertSame(2, $exit);
        assertContains('usage: php tools/maintainability-report.php', $errors);
    }

    /** A fixture file's opening lines, different per file. */
    private static function prelude(string $class): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace Fixture\\{$class};\n\n";
    }

    /** A class body long enough to fill a duplicate window, the same in every file that has it. */
    private static function body(): string
    {
        return "final class Shared\n{\n    public function total(array \$values): int\n    {\n        \$total = 0;\n"
            . "        foreach (\$values as \$value) {\n            \$total += is_int(\$value) ? \$value : 0;\n        }\n"
            . "        return \$total * count(\$values) + array_sum(array_map('intval', \$values));\n    }\n}\n";
    }

    /** The fixture tree measures no duplicate block: the report passes a budget of zero for them. */
    private function assertNoDuplicateBlocks(string $root): void
    {
        [$exit, , $errors] = $this->report($this->write(['cross_file_duplicate_blocks' => 0] + $this->repositoryBudgets()), $root);

        assertSame(0, $exit, $errors);
        $report = json_decode((string) file_get_contents($this->directory . '/maintainability.json'), true, 512, JSON_THROW_ON_ERROR);
        assertSame(0, $report['summary']['cross_file_duplicate_blocks']);
    }

    /**
     * A tree of the given files under the scratch directory, for the report's --root.
     *
     * @param array<string, string> $files relative path to content
     */
    private function tree(array $files): string
    {
        $root = $this->directory . '/tree';
        foreach ($files as $path => $content) {
            if (!is_dir(dirname($root . '/' . $path))) {
                mkdir(dirname($root . '/' . $path), 0o700, true);
            }
            file_put_contents($root . '/' . $path, $content);
        }

        return $root;
    }

    /** @return array<string, mixed> */
    private function repositoryBudgets(): array
    {
        return json_decode((string) file_get_contents(self::repositoryRoot() . '/maintainability-budgets.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @param array<string, mixed> $budgets */
    private function write(array $budgets): string
    {
        $file = $this->directory . '/budgets.json';
        file_put_contents($file, json_encode($budgets, JSON_THROW_ON_ERROR));

        return $file;
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function report(string $budgets, ?string $root = null): array
    {
        return $this->runFixtureCommandOutput([
            PHP_BINARY, self::guardTool('maintainability-report.php'), '--root=' . ($root ?? self::repositoryRoot()), '--budgets=' . $budgets,
            // Written beside the budgets, so a test run leaves the checkout's report alone.
            '--report=' . $this->directory . '/maintainability.json',
        ]);
    }
}
