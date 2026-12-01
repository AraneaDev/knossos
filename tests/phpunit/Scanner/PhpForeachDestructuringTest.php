<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A `foreach` that destructures each element, `foreach ($pairs as [$k, $v])`,
 * driven through the PHP scanner in-process. Each variable the pattern binds
 * takes the class the iterated list's documented element shape gives its
 * position or key, and forgets what it held before when nothing documents it.
 * A variable the pattern does not bind keeps its type.
 */
#[Group('php-scanner')]
final class PhpForeachDestructuringTest extends KnossosTestCase
{
    /**
     * The element shape comes from a `@var` on the loop or on the assignment
     * of the list, a `@param`, or the `@return` of a method of this file.
     */
    public function testADocumentedElementShapeTypesEachBoundVariable(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            use App\Models\Foo;

            final class Walker
            {
                /** @param list<array{a: Foo, b: string}> $rows */
                public function walk(array $pairs, array $rows, array $listed): void
                {
                    /** @var list<array{0: Bar, 1: Baz}> $pairs */
                    foreach ($pairs as [$k, $v]) {
                        $k->m();
                        $v->n();
                    }
                    foreach ($rows as ['a' => $x, 'b' => $label]) {
                        $x->keyed();
                    }
                    foreach ($this->pairs() as $index => list(, $second)) {
                        $second->returned();
                    }
                    /** @var array{Baz, Bar}[] $listed */
                    $listed = $this->load();
                    foreach ($listed as [$first]) {
                        $first->assigned();
                    }
                }

                /** @return list<array{Foo, Bar}> */
                private function pairs(): array
                {
                    return [];
                }

                private function load(): array
                {
                    return [];
                }
            }
            PHP);

        assertArrayContains('php:method:App\Bar::m', $calls['typed']);
        assertArrayContains('php:method:App\Baz::n', $calls['typed']);
        assertArrayContains('php:method:App\Models\Foo::keyed', $calls['typed']);
        assertArrayContains('php:method:App\Bar::returned', $calls['typed']);
        assertArrayContains('php:method:App\Baz::assigned', $calls['typed']);
    }

    /**
     * An undocumented list, a `@var` naming another variable, a key or
     * position the shape lacks and a nested pattern all leave their
     * variables untyped, whatever they held before the loop. A variable the
     * pattern does not bind keeps its type.
     */
    public function testAnUndocumentedDestructuringForgetsWhatItRebinds(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            final class Walker
            {
                /** @param list<array{a: Foo}> $rows */
                public function walk(array $pairs, array $rows, array $other): void
                {
                    $k = new Foo();
                    $kept = new Foo();
                    foreach ($pairs as [$k, $v]) {
                        $k->m();
                        $kept->stay();
                    }
                    $named = new Foo();
                    /** @var list<array{Foo}> $elsewhere */
                    foreach ($other as [$named]) {
                        $named->otherVariable();
                    }
                    $missing = new Foo();
                    foreach ($rows as ['b' => $missing]) {
                        $missing->missingKey();
                    }
                    $deep = new Foo();
                    foreach ($rows as [[$deep]]) {
                        $deep->nested();
                    }
                }
            }
            PHP);

        assertArrayContains('php:method:App\Foo::stay', $calls['typed']);
        $untyped = ['m', 'otherVariable', 'missingKey', 'nested'];
        foreach ($untyped as $name) {
            assertArrayContains($name, $calls['untyped']);
        }
        self::assertSame([], preg_grep('/::(' . implode('|', $untyped) . ')$/', $calls['typed']));
    }

    /**
     * The targets of the `calls` edges the scanned file gives, and the member
     * calls it could not type.
     *
     * @return array{typed: list<string>, untyped: list<string>}
     */
    private function calls(string $source): array
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-foreach-destructuring');
        mkdir($root);
        file_put_contents($root . '/Walker.php', $source);
        try {
            $contribution = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/Walker.php', 'Walker.php');
        } finally {
            $this->removeTempTree($root);
        }
        $typed = array_values(array_map(
            static fn(array $edge): string => $edge['target'],
            array_filter($contribution['edges'], static fn(array $edge): bool => $edge['kind'] === 'calls'),
        ));
        $untyped = array_merge([], ...array_map(
            static fn(array $node): array => array_values(((array) $node['attributes'])['unresolved_member_calls'] ?? []),
            $contribution['nodes'],
        ));

        return ['typed' => $typed, 'untyped' => $untyped];
    }
}
