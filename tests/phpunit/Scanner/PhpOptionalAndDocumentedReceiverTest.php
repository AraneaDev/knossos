<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Receivers the PHP scanner types from a declaration it already reads, driven
 * in-process: a loop over a promoted constructor parameter whose docblock names
 * its element type, and a nullsafe call on a value declared `?Foo`, whether
 * returned by a call or picked out of a ternary with a null branch; variables
 * destructured from a documented return shape, and a `??` whose operands
 * agree on one class. Each
 * negative case is a receiver nothing declares, and stays untyped.
 */
#[Group('php-scanner')]
final class PhpOptionalAndDocumentedReceiverTest extends KnossosTestCase
{
    public function testALoopOverADocumentedPromotedParameterTypesItsValue(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            use App\Rules\Rule;

            final class Engine
            {
                /** @var list<Rule> */
                private array $documented = [];

                /**
                 * @param list<Rule> $rules
                 * @param array<string, Rule> $byName
                 * @param list<mixed> $mixed
                 * @param array $plain
                 * @param list<Rule> $notPromoted
                 */
                public function __construct(
                    private array $rules,
                    private readonly array $byName,
                    private array $mixed,
                    private array $plain,
                    private array $undocumented,
                    array $notPromoted,
                ) {}

                public function run(): void
                {
                    foreach ($this->rules as $rule) {
                        $rule->classify();
                    }
                    foreach ($this->byName as $name => $named) {
                        $named->label();
                        $name->keyCall();
                    }
                    foreach ($this->documented as $each) {
                        $each->documentedCall();
                    }
                    foreach ($this->mixed as $item) {
                        $item->mixedCall();
                    }
                    foreach ($this->plain as $item) {
                        $item->plainCall();
                    }
                    foreach ($this->undocumented as $item) {
                        $item->undocumentedCall();
                    }
                    foreach ($this->notPromoted as $item) {
                        $item->notPromotedCall();
                    }
                }

                /** @param array<string, Rule> $map */
                public function each(array $map): void
                {
                    foreach ($map as $rule) {
                        $rule->apply();
                    }
                    $kept = $rule;
                    $kept->keep();
                    $one = $map['k'];
                    $one->single();
                }
            }
            PHP);

        assertArrayContains(['calls', 'php:method:App\Engine::run', 'php:method:App\Rules\Rule::classify'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Engine::run', 'php:method:App\Rules\Rule::label'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Engine::run', 'php:method:App\Rules\Rule::documentedCall'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Engine::each', 'php:method:App\Rules\Rule::apply'], $scan['edges']);
        // The docblock names Rule through an import, as the code would: a plain edge.
        assertArrayContains(['calls', 'php:method:App\Engine::each', 'php:method:App\Rules\Rule::keep'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Engine::each', 'php:method:App\Rules\Rule::single'], $scan['edges']);
        self::assertSame([], $scan['speculative']);
        // A map's key, `mixed`, an untyped array, no docblock, and a parameter that declares no property.
        foreach (['keyCall', 'mixedCall', 'plainCall', 'undocumentedCall', 'notPromotedCall'] as $untyped) {
            assertArrayContains($untyped, $scan['untyped']);
        }
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/::(keyCall|mixedCall|plainCall|undocumentedCall|notPromotedCall)$/', $edge[2]) === 1,
        )));
    }

    /**
     * A docblock name that is a `@template` parameter of the enclosing class
     * or callable names no class, so a call on it is speculative, kept only
     * when the reconciler finds the member. Every other name keeps a plain
     * edge: one read in the namespace (a class nothing here declares, or one
     * whose member a vendor parent supplies), an imported, fully qualified
     * or `self` one.
     */
    public function testOnlyATemplateParameterMakesADocumentedReceiverSpeculative(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            use Vendor\Orm\Model;

            /**
             * @template T
             * @psalm-template K of Key
             */
            final class Batch
            {
                /** @var list<K> */
                private array $keys = [];

                /**
                 * @param list<T> $items
                 * @param list<Sibling> $siblings
                 * @param list<Model> $models
                 * @param list<\Vendor\Queue\Job> $jobs
                 * @param list<self> $batches
                 */
                public function __construct(
                    private array $items,
                    private array $siblings,
                    private array $models,
                    private array $jobs,
                    private array $batches,
                ) {}

                /** @param array<string, T> $byName */
                public function run(array $byName): void
                {
                    foreach ($this->items as $item) {
                        $item->handle();
                    }
                    $copy = $item;
                    $copy->again();
                    $one = $byName['k'];
                    $one->single();
                    foreach ($this->keys as $key) {
                        $key->hash();
                    }
                    foreach ($this->own() as $owned) {
                        $owned->owned();
                    }
                    foreach ($this->siblings as $sibling) {
                        $sibling->check();
                    }
                    foreach ($this->models as $model) {
                        $model->save();
                    }
                    foreach ($this->jobs as $job) {
                        $job->fire();
                    }
                    foreach ($this->batches as $batch) {
                        $batch->run([]);
                    }
                }

                /**
                 * @phpstan-template U of Unit
                 * @param list<U> $units
                 * @param array{unit: U} $pair
                 */
                public function each(array $units, array $pair): void
                {
                    foreach ($units as $unit) {
                        $unit->tick();
                    }
                    $paired = $pair['unit'];
                    $paired->paired();
                }

                /** @return list<T> */
                private function own(): array
                {
                    return $this->items;
                }
            }

            final class Other
            {
                /** @param list<T> $named */
                public function plain(array $named): void
                {
                    foreach ($named as $value) {
                        $value->spelled();
                    }
                }
            }
            PHP);

        self::assertSame([
            'php:method:App\T::handle',
            'php:method:App\T::again',
            'php:method:App\T::single',
            'php:method:App\K::hash',
            'php:method:App\T::owned',
            'php:method:App\U::tick',
            'php:method:App\U::paired',
        ], $scan['speculative']);
        // A template counts only where it is declared: another class's `T`
        // reads as the class of that name.
        assertArrayContains(['calls', 'php:method:App\Other::plain', 'php:method:App\T::spelled'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Batch::run', 'php:method:App\Sibling::check'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Batch::run', 'php:method:Vendor\Orm\Model::save'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Batch::run', 'php:method:Vendor\Queue\Job::fire'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Batch::run', 'php:method:App\Batch::run'], $scan['edges']);
    }

    /**
     * A name read in the namespace keeps the plain, probable edge it had
     * before templates were told apart: a global class in code without a
     * namespace, and a same-namespace class whose member a vendor parent
     * supplies, which the worker cannot tell from a class nothing declares.
     */
    public function testANameReadInItsNamespaceKeepsAPlainEdge(): void
    {
        $global = $this->scan(<<<'PHP'
            <?php
            final class Dates
            {
                /** @param list<DateTimeImmutable> $dates */
                public function show(array $dates): void
                {
                    foreach ($dates as $d) {
                        $d->format('Y');
                    }
                }
            }
            PHP);
        $inherited = $this->scan(<<<'PHP'
            <?php
            namespace App;

            class User extends \Vendor\Orm\Model
            {
            }

            final class Users
            {
                /** @param list<User> $users */
                public function persist(array $users): void
                {
                    foreach ($users as $u) {
                        $u->save();
                    }
                }
            }
            PHP);

        assertArrayContains(['calls', 'php:method:Dates::show', 'php:method:DateTimeImmutable::format'], $global['edges']);
        self::assertSame('probable', $global['confidence']['php:method:Dates::show php:method:DateTimeImmutable::format']);
        self::assertSame([], $global['speculative']);
        assertArrayContains(['calls', 'php:method:App\Users::persist', 'php:method:App\User::save'], $inherited['edges']);
        self::assertSame('probable', $inherited['confidence']['php:method:App\Users::persist php:method:App\User::save']);
        self::assertSame([], $inherited['speculative']);
    }

    public function testANullsafeCallOnADeclaredOptionalValueTypesItsReceiver(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            interface Reader
            {
                public function read(): array;
            }

            final class Readers
            {
                public static function json(string $kind): ?Reader
                {
                    return null;
                }

                public static function always(): Reader
                {
                    return new Other();
                }

                public static function either(string $kind): Reader|Other
                {
                    return new Other();
                }
            }

            final class Unit
            {
                public function plain(): void
                {
                    Readers::always()->read();
                }

                public function direct(string $kind): void
                {
                    Readers::json($kind)?->read();
                }

                public function guarded(?string $kind): void
                {
                    ($kind === null ? null : Readers::json($kind))?->read();
                }

                public function held(?string $kind): void
                {
                    $reader = $kind !== null ? Readers::json($kind) : null;
                    $reader?->read();
                }

                public function elsewhere(string $kind): void
                {
                    // Declared in another file: named through the call, for the reconciler.
                    Manifests::json($kind)?->parse();
                    $held = $kind === '' ? null : Manifests::text($kind);
                    $held?->lines();
                }

                public function untyped($value, $other): void
                {
                    $value?->unknownCall();
                    $value->make()?->chainedCall();
                    Readers::either($value)?->unionCall();
                    ($value ? $value : $other)?->ternaryCall();
                    ($value ?: null)?->shortCall();
                }
            }
            PHP);

        foreach (['direct', 'guarded', 'held'] as $caller) {
            assertArrayContains(['calls', 'php:method:App\Unit::' . $caller, 'php:method:App\Reader::read'], $scan['edges']);
        }
        // A native return type is a declaration the call can rest on, and a
        // nullable one makes the call probable, as through another file.
        self::assertNotContains('php:method:App\Reader::read', $scan['speculative']);
        self::assertSame('probable', $scan['confidence']['php:method:App\Unit::direct php:method:App\Reader::read']);
        self::assertSame('certain', $scan['confidence']['php:method:App\Unit::plain php:method:App\Reader::read']);
        assertArrayContains(['calls', 'php:method:App\Unit::elsewhere', 'php:method_of_return:App\Manifests::json::parse'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Unit::elsewhere', 'php:method_of_return:App\Manifests::text::lines'], $scan['edges']);
        foreach (['unknownCall', 'chainedCall', 'ternaryCall', 'shortCall'] as $untyped) {
            assertArrayContains($untyped, $scan['untyped']);
        }
        // A union names no one receiver.
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/^php:method:.*::(unknownCall|chainedCall|unionCall|ternaryCall|shortCall)$/', $edge[2]) === 1,
        )));
    }

    /**
     * `[$a, $b] = $this->pair()` binds each variable to what the method's
     * docblock shape says sits at that position or key. Anything the shape
     * does not name, and every variable a destructuring of an undocumented
     * value binds, is untyped afterwards, whatever it held before.
     */
    public function testADestructuredDocumentedShapeTypesEachVariable(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            use App\Records\Record;

            final class Reader
            {
                public function read(): void
                {
                    [$source, $double, $value] = $this->provenance();
                    $double->positional();
                    $source->sourceCall();
                    $value->valueCall();
                    [, $second] = self::pair();
                    $second->skippedFirst();
                    list($first) = self::pair();
                    $first->listForm();
                    ['graph' => $graph, 'missing' => $missing] = $this->named();
                    $graph->keyed();
                    $missing->missingCall();
                    $held = new Record();
                    [$held] = $this->undocumented();
                    $held->staleCall();
                    $kept = new Record();
                    [[$kept]] = $this->nested();
                    $kept->nestedCall();
                    [$mixed] = $this->mixed();
                    $mixed->mixedCall();
                    [$elsewhere] = Other::pair();
                    $elsewhere->otherFileCall();
                }

                /** @return array{string, ?Record, ?string} */
                private function provenance(): array
                {
                    return ['', null, null];
                }

                /** @return array{0: Graph, 1: Record} */
                private static function pair(): array
                {
                    return [new Graph(), new Record()];
                }

                /** @return array{graph: Graph} */
                private function named(): array
                {
                    return ['graph' => new Graph()];
                }

                private function undocumented(): array
                {
                    return [];
                }

                /** @return array{array{Record}} */
                private function nested(): array
                {
                    return [[new Record()]];
                }

                /** @return array{Record, key: Graph} */
                private function mixed(): array
                {
                    return [new Record(), 'key' => new Graph()];
                }
            }
            PHP);

        assertArrayContains(['calls', 'php:method:App\Reader::read', 'php:method:App\Records\Record::positional'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Reader::read', 'php:method:App\Records\Record::skippedFirst'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Reader::read', 'php:method:App\Graph::listForm'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Reader::read', 'php:method:App\Graph::keyed'], $scan['edges']);
        self::assertSame('probable', $scan['confidence']['php:method:App\Reader::read php:method:App\Records\Record::positional']);
        self::assertSame([], $scan['speculative']);
        // A scalar, a key the shape lacks, an undocumented or nested value, a
        // shape mixing positions and keys, and a method of another file.
        $untyped = ['sourceCall', 'valueCall', 'missingCall', 'staleCall', 'nestedCall', 'mixedCall', 'otherFileCall'];
        foreach ($untyped as $name) {
            assertArrayContains($name, $scan['untyped']);
        }
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/::(' . implode('|', $untyped) . ')$/', $edge[2]) === 1,
        )));
    }

    /**
     * An assignment binds its variables after its value is read, so a value
     * computed from the variable it replaces calls on the old one:
     * `[$x, $y] = $x->split()` and `$x = $x->next()` both call `Foo`.
     */
    public function testAnAssignmentRebindsAfterItsValueIsRead(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            final class Foo
            {
                public function split(): array { return []; }
                public function next(): Foo { return $this; }
            }

            final class Probe
            {
                public function destructured(): void
                {
                    $x = new Foo();
                    [$x, $y] = $x->split();
                    $x->afterSelf();
                }

                public function plain(): void
                {
                    $x = new Foo();
                    $x = $x->next();
                    $x->afterNext();
                }
            }
            PHP);

        assertArrayContains(['calls', 'php:method:App\Probe::destructured', 'php:method:App\Foo::split'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Probe::plain', 'php:method:App\Foo::next'], $scan['edges']);
        // The new `$x` is what `next()` returns, for the reconciler to resolve.
        assertArrayContains(['calls', 'php:method:App\Probe::plain', 'php:method_of_return:App\Foo::next::afterNext'], $scan['edges']);
        // `split` declares no shape, so its destructured result is untyped.
        assertArrayContains('afterSelf', $scan['untyped']);
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/(::next::next|::split::split|::afterSelf)$/', $edge[2]) === 1,
        )));
    }

    /**
     * `($this->service ?? new Service())->run()` calls whichever operand is
     * set, so it is typed when both operands are the same class, and untyped
     * when they differ or one is unknown.
     */
    public function testACoalescedReceiverOfOneClassIsTyped(): void
    {
        $scan = $this->scan(<<<'PHP'
            <?php
            namespace App;

            final class Unit
            {
                public function __construct(private ?Service $service = null, private ?Other $other = null) {}

                public function run($unknown): void
                {
                    ($this->service ?? new Service())->agreed();
                    ($this->other ?? new Service())->disagreed();
                    ($unknown ?? new Service())->unknownLeft();
                    ($this->service ?? $unknown)->unknownRight();
                }
            }
            PHP);

        assertArrayContains(['calls', 'php:method:App\Unit::run', 'php:method:App\Service::agreed'], $scan['edges']);
        self::assertSame('probable', $scan['confidence']['php:method:App\Unit::run php:method:App\Service::agreed']);
        $untyped = ['disagreed', 'unknownLeft', 'unknownRight'];
        foreach ($untyped as $name) {
            assertArrayContains($name, $scan['untyped']);
        }
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/::(' . implode('|', $untyped) . ')$/', $edge[2]) === 1,
        )));
    }

    /**
     * `$service = $this->service ?? new Service()` holds whichever operand is
     * set, so the variable has a class exactly when both operands have that one.
     */
    public function testAVariableHoldingACoalescedValueOfOneClassIsTyped(): void
    {
        $scan = $this->scan(<<<'PHP'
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

        assertArrayContains(['calls', 'php:method:App\Runner::run', 'php:method:App\Service::agreed'], $scan['edges']);
        assertArrayContains(['calls', 'php:method:App\Runner::run', 'php:method:App\Service::copied'], $scan['edges']);
        $called = implode("\n", array_column($scan['edges'], 2));
        foreach (['disagreed', 'unknownLeft', 'unknownRight'] as $method) {
            self::assertStringNotContainsString('::' . $method, $called);
        }
    }

    /** @return array{edges: list<array{string, string, string}>, untyped: list<string>, speculative: list<string>, confidence: array<string, string>} */
    private function scan(string $source): array
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-optional-receivers');
        mkdir($root);
        file_put_contents($root . '/Subject.php', $source);
        try {
            $contribution = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/Subject.php', 'Subject.php');
        } finally {
            $this->removeTempTree($root);
        }
        $edges = [];
        $speculative = [];
        $confidence = [];
        foreach ($contribution['edges'] as $edge) {
            $edges[] = [$edge['kind'], $edge['source'], $edge['target']];
            $confidence[$edge['source'] . ' ' . $edge['target']] = $edge['confidence'];
            if ($edge['kind'] === 'calls' && (((array) $edge['attributes'])['speculative'] ?? false) === true) {
                $speculative[] = $edge['target'];
            }
        }
        $untyped = [];
        foreach ($contribution['nodes'] as $node) {
            foreach (((array) $node['attributes'])['unresolved_member_calls'] ?? [] as $name) {
                $untyped[] = $name;
            }
        }

        return ['edges' => $edges, 'untyped' => $untyped, 'speculative' => $speculative, 'confidence' => $confidence];
    }
}
