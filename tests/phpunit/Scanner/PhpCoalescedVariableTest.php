<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `$service = $this->service ?? new Service()` holds its left operand whenever
 * that is set, so a call on it reaches the left operand's class even where the
 * right one names another class or none.
 */
#[Group('php-scanner')]
final class PhpCoalescedVariableTest extends KnossosTestCase
{
    public function testAVariableIsReadAsItsLeftOperandWhereTheOperandsDisagree(): void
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
                    $thrown = $this->service ?? throw new \LogicException();
                    $thrown->thrownRight();
                    $defaulted = $this->service ?? null;
                    $defaulted?->nullRight();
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
        // All are local flow, so probable. A left operand of no known class leaves the variable untyped.
        self::assertSame([
            'php:method:App\Other::disagreed' => 'probable',
            'php:method:App\Service::agreed' => 'probable',
            'php:method:App\Service::copied' => 'probable',
            'php:method:App\Service::nullRight' => 'probable',
            'php:method:App\Service::thrownRight' => 'probable',
            'php:method:App\Service::unknownRight' => 'probable',
        ], $calls);
    }
}
