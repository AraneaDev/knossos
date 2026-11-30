<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A class name built by concatenation names the namespace it starts in, read
 * in-process: `new ('App\\Cards\\' . $name)` may build any class there, and a
 * separator after a runtime part puts it in a namespace below that one.
 */
#[Group('php-scanner')]
final class PhpClassPrefixInProcessTest extends KnossosTestCase
{
    public function testAConcatenatedClassNameReferencesItsNamespace(): void
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-class-prefix');
        mkdir($root);
        file_put_contents($root . '/Subject.php', <<<'PHP'
            <?php
            namespace App;

            final class Factory
            {
                public function flat(string $name): object
                {
                    return new ('App\\Cards\\' . $name)();
                }

                public function nested(string $segment, string $name): object
                {
                    return new ('\\App\\' . 'Cards\\' . $segment . '\\' . $name)();
                }

                public function unknown(string $name): object
                {
                    return new ($name . 'Card')();
                }

                public function notANamespace(string $name): object
                {
                    return new ('Card' . $name)();
                }
            }
            PHP);
        try {
            $contribution = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/Subject.php', 'Subject.php');
        } finally {
            $this->removeTempTree($root);
        }
        $prefixes = [];
        foreach ($contribution['edges'] as $edge) {
            if (str_starts_with($edge['target'], 'php:class_prefix:')) {
                $prefixes[] = [$edge['source'], substr($edge['target'], strlen('php:class_prefix:'))];
            }
        }

        self::assertSame([
            ['php:method:App\Factory::flat', 'App\Cards'],
            ['php:method:App\Factory::nested', 'App\Cards\**'],
        ], $prefixes);
    }
}
