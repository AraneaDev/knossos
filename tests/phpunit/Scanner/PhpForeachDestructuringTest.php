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
     * A loop rebinds its key variable to something nothing types, so the
     * key forgets what it held, with a destructured value or a plain one.
     * The iterated value is read first: a call on the old variable there
     * keeps its type.
     */
    public function testALoopForgetsWhatItsKeyVariableHeld(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            final class Walker
            {
                public function walk(array $pairs, array $list): void
                {
                    $key = new Stale();
                    foreach ($pairs as $key => [$a]) {
                        $key->destructuredKey();
                    }
                    $name = new Stale();
                    foreach ($list as $name => $value) {
                        $name->plainKey();
                    }
                    $self = new Stale();
                    foreach ($self->pairs() as $self => $v) {
                        $self->reboundKey();
                    }
                    $item = new Stale();
                    foreach ($item->items() as $item) {
                        $item->reboundValue();
                    }
                }
            }
            PHP);

        assertArrayContains('php:method:App\Stale::pairs', $calls['typed']);
        assertArrayContains('php:method:App\Stale::items', $calls['typed']);
        $untyped = ['destructuredKey', 'plainKey', 'reboundKey', 'reboundValue'];
        foreach ($untyped as $name) {
            assertArrayContains($name, $calls['untyped']);
        }
        self::assertSame([], preg_grep('/::(' . implode('|', $untyped) . ')$/', $calls['typed']));
    }

    /**
     * An assignment inside the iterated expression runs before the loop
     * binds: `foreach ($y = new C() as $y)` leaves `$y` an element of `C`,
     * not a `C`. A variable the loop does not bind keeps the assigned type,
     * and a closure iterated there is left before the loop binds.
     */
    public function testALoopBindsAfterAnAssignmentInItsIteratedValue(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            final class Walker
            {
                public function walk(): void
                {
                    foreach ($y = new Rows() as $y) {
                        $y->reboundValue();
                    }
                    foreach ($k = new Rows() as $k => $v) {
                        $k->reboundKey();
                    }
                    foreach ($kept = new Rows() as $row) {
                        $kept->assignedOnly();
                    }
                    $f = new Rows();
                    foreach (function () use ($f): void {} as $f) {
                        $f->reboundOutsideClosure();
                    }
                }
            }
            PHP);

        assertArrayContains('php:method:App\Rows::assignedOnly', $calls['typed']);
        assertArrayContains('reboundValue', $calls['untyped']);
        assertArrayContains('reboundKey', $calls['untyped']);
        assertArrayContains('reboundOutsideClosure', $calls['untyped']);
        self::assertSame([], preg_grep('/::(reboundValue|reboundKey|reboundOutsideClosure)$/', $calls['typed']));
    }

    /**
     * A `@template` name is a template only in the class or callable that
     * declares it, a closure's own included. A same-named class read
     * anywhere else, another method, a function or top-level code, keeps a
     * plain edge.
     */
    public function testATemplateNameIsATemplateOnlyWhereItIsDeclared(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            final class Box
            {
                /** @param list<Item> $items */
                public function real(array $items): void
                {
                    foreach ($items as $item) {
                        $item->inOtherMethod();
                    }
                }

                public function closures(array $other): void
                {
                    $run = /** @template U */ function (array $us): void {
                        /** @var list<array{U}> $us */
                        foreach ($us as [$u]) {
                            $u->closureTemplate();
                        }
                    };
                    /** @var list<array{U}> $other */
                    foreach ($other as [$o]) {
                        $o->outsideClosure();
                    }
                }

                /**
                 * @template Item
                 * @param list<array{Item}> $xs
                 */
                public function generic(array $xs): void
                {
                    foreach ($xs as [$x]) {
                        $x->methodTemplate();
                    }
                }
            }

            /** @var list<array{Item}> $rows */
            foreach ($rows as [$row]) {
                $row->topLevelCode();
            }

            /** @param list<Item> $items */
            function top(array $items): void
            {
                foreach ($items as $item) {
                    $item->inFunction();
                }
            }
            PHP);

        self::assertSame(['php:method:App\U::closureTemplate', 'php:method:App\Item::methodTemplate'], $calls['speculative']);
        foreach (['Item::inOtherMethod', 'U::outsideClosure', 'Item::topLevelCode', 'Item::inFunction'] as $member) {
            assertArrayContains('php:method:App\\' . $member, $calls['typed']);
        }
    }

    /** `@phpstan-var` and `@psalm-var` win over a plain `@var` for the same variable. */
    public function testAnAnalyserVarTagWinsOverAPlainOne(): void
    {
        $calls = $this->calls(<<<'PHP'
            <?php
            namespace App;

            final class Walker
            {
                public function walk(array $pairs): void
                {
                    /**
                     * @phpstan-var list<array{Precise}> $pairs
                     * @var list<array{Loose}> $pairs
                     */
                    foreach ($pairs as [$p]) {
                        $p->analysed();
                    }
                }
            }
            PHP);

        assertArrayContains('php:method:App\Precise::analysed', $calls['typed']);
        self::assertNotContains('php:method:App\Loose::analysed', $calls['typed']);
    }

    /**
     * The targets of the `calls` edges the scanned file gives, those marked
     * speculative, and the member calls it could not type.
     *
     * @return array{typed: list<string>, speculative: list<string>, untyped: list<string>}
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
        $speculative = array_values(array_map(
            static fn(array $edge): string => $edge['target'],
            array_filter($contribution['edges'], static fn(array $edge): bool => $edge['kind'] === 'calls' && (((array) $edge['attributes'])['speculative'] ?? false) === true),
        ));
        $untyped = array_merge([], ...array_map(
            static fn(array $node): array => array_values(((array) $node['attributes'])['unresolved_member_calls'] ?? []),
            $contribution['nodes'],
        ));

        return ['typed' => $typed, 'speculative' => $speculative, 'untyped' => $untyped];
    }
}
