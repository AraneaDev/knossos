<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Function spans and complexity as the maintainability budgets need them. */
final class PhpFunctionMetricsTest extends KnossosTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        require_once self::repositoryRoot() . '/tools/lib/php-function-metrics.php';
    }

    /** "{$x}" inside a string opens a brace that closes with a plain "}", so it must count as an opener. */
    #[Group('quality-tools')]
    public function testInterpolatedBracesDoNotEndTheFunctionEarly(): void
    {
        $source = "<?php\nfunction f(\$a) {\n    \$s = \"x{\$a}y\";\n    \$t = \"\${a}\";\n    if (\$a) {\n        return 1;\n    }\n    return 2;\n}\nfunction g() {\n    return 3;\n}\n";

        $metrics = \phpFunctionMetrics($source, 'x.php');
        $byName = array_column($metrics, null, 'symbol');

        self::assertSame(8, $byName['f']['lines']);
        self::assertSame(2, $byName['f']['complexity']);
        self::assertSame(3, $byName['g']['lines']);
    }

    /** An abstract method has no body, so it must not claim the next function's braces. */
    #[Group('quality-tools')]
    public function testABodilessMethodDoesNotStealTheNextBody(): void
    {
        $source = "<?php\nabstract class A {\n    abstract function a(): int;\n    function b() {\n        return 1;\n    }\n}\n";

        $byName = array_column(\phpFunctionMetrics($source, 'x.php'), null, 'symbol');

        self::assertArrayNotHasKey('a', $byName);
        self::assertSame(3, $byName['b']['lines']);
    }

    /** Keywords in comments, strings and heredocs are not branches. */
    #[Group('quality-tools')]
    public function testKeywordsInCommentsAndStringsAreNotCounted(): void
    {
        $source = "<?php\n/** A match for if, for and && or ?? here. */\nfinal class A {\n    /** @var string the match if for && ? */\n    private string \$p = 'match if for && || ??';\n    // while case catch\n    # foreach elseif\n    function f(\$a) {\n        \$s = \"if for {\$a} && match\";\n        \$h = <<<T\n        while case catch\n        T;\n        return 1;\n    }\n}\n";

        self::assertSame(0, \phpDecisionPoints($source));
    }

    /** A nowdoc and an attribute's string argument are text, not code. */
    #[Group('quality-tools')]
    public function testNowdocAndAttributeStringsAreNotCounted(): void
    {
        $source = "<?php\n#[Route('if match for && while')]\nfunction f() {\n    \$n = <<<'T'\n    if match foreach && || ?? catch\n    T;\n    return \$n;\n}\n";

        self::assertSame(0, \phpDecisionPoints($source));
    }

    /** A method, function, variable or constant named like a keyword is not a branch. */
    #[Group('quality-tools')]
    public function testIdentifiersNamedLikeKeywordsAreNotCounted(): void
    {
        $source = "<?php\n\$x->match(1);\nfunction match() {}\n\$if = 1;\nA::for();\n\$y?->while();\n";

        self::assertSame(0, \phpDecisionPoints($source));
    }

    /** Real branches count, a match among them, and the file figure equals the sum over its functions. */
    #[Group('quality-tools')]
    public function testRealBranchesCountAndAgreeWithTheFunctionFigure(): void
    {
        $source = "<?php\nfunction f(\$a, \$b) {\n    if (\$a && \$b) {\n        return 1;\n    }\n    return \$a ?? match (\$b) { 1 => 2, default => 3 };\n}\n";

        self::assertSame(4, \phpDecisionPoints($source));
        $metrics = \phpFunctionMetrics($source, 'x.php');
        self::assertSame(4, $metrics[0]['complexity'] - 1);
    }
}
