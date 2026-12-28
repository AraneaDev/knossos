<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `$service = $this->service ?? new Service()` holds whichever operand is set,
 * so the variable has a class exactly when both operands have that one.
 */
#[Group('php-scanner')]
final class PhpCoalescedVariableTest extends KnossosTestCase
{
    public function testAVariableIsTypedOnlyWhenBothOperandsShareOneClass(): void
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-coalesced-variable');
        mkdir($root);
        file_put_contents($root . '/Runner.php', <<<'PHP'
            <?php
            namespace App;

            final class Runner
            {
                public function __construct(private ?Service $service = null, private ?Other $other = null) {}

                public function run($unknown): void
                {
                    $agreed = $this->service ?? new Service();
                    $agreed->agreed();
                    $copied = $agreed ?? new Service();
                    $copied->copied();
                    $disagreed = $this->other ?? new Service();
                    $disagreed->disagreed();
                    $left = $unknown ?? new Service();
                    $left->unknownLeft();
                    $right = $this->service ?? $unknown;
                    $right->unknownRight();
                }
            }
            PHP);
        try {
            $edges = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/Runner.php', 'Runner.php')['edges'];
        } finally {
            $this->removeTempTree($root);
        }

        $calls = [];
        foreach ($edges as $edge) {
            if ($edge['kind'] === 'calls') {
                $calls[$edge['target']] = $edge['confidence'];
            }
        }
        ksort($calls);
        // Both are local flow, so probable, and the other three receivers name no class.
        self::assertSame(['php:method:App\Service::agreed' => 'probable', 'php:method:App\Service::copied' => 'probable'], $calls);
    }
}
