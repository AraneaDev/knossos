<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\GodClasses;

use Knossos\Configuration\GodClassLimits;
use Knossos\Query\GodClasses\GodClassRule;
use Knossos\Tests\Phpunit\KnossosTestCase;

/** What a class is measured by, and when it is said to carry too much. */
final class GodClassRuleTest extends KnossosTestCase
{
    /** @var array<string, array<string, mixed>> */
    private array $nodes = [];

    /** @var array<string, string> */
    private array $owners = [];

    /** @var list<array<string, mixed>> */
    private array $uses = [];

    public function testAClassIsMeasuredByItsLinesMethodsAndTheClassesItUses(): void
    {
        $this->type('A', 1, 40);
        $this->type('B', 1, 5);
        $this->type('C', 1, 5);
        $this->method('A::one', 'A', 2, 4);
        $this->method('A::two', 'A', 5, 9);
        $this->method('B::go', 'B', 2, 3);
        $this->use('calls', 'A::one', 'B::go');
        $this->use('constructs', 'A::two', 'B');
        $this->use('extends', 'A', 'C');
        // A class does not use itself.
        $this->use('calls', 'A::one', 'A::two');

        self::assertSame(['lines' => 40, 'methods' => 2, 'fan_out' => 2], $this->measured()['A']);
        self::assertSame(['lines' => 5, 'methods' => 1, 'fan_out' => 0], $this->measured()['B']);
    }

    /** Rust writes methods in `impl` blocks, after the struct or in another file. */
    public function testMethodsOutsideTheClassAddTheirLines(): void
    {
        $this->type('S', 10, 19);
        $this->method('S::beside', 'S', 30, 34);
        $this->method('S::elsewhere', 'S', 11, 13, 'other');
        $this->method('S::inside', 'S', 12, 14);

        self::assertSame(['lines' => 18, 'methods' => 3, 'fan_out' => 0], $this->measured()['S']);
    }

    /** What a string spells, what is only imported, and what is not this project's own code are no uses. */
    public function testOnlyRealUsesOfReportableClassesCount(): void
    {
        foreach (['A', 'Real', 'Spelled', 'Imported', 'InATest'] as $name) {
            $this->type($name, 1, 9);
        }
        $this->use('references', 'A', 'Real');
        $this->use('references', 'A', 'Spelled', '{"name_string":true}');
        $this->use('imports', 'A', 'Imported');
        $this->use('calls', 'A', 'InATest');

        $measured = $this->measured(except: ['InATest']);

        self::assertSame(1, $measured['A']['fan_out']);
        self::assertArrayNotHasKey('InATest', $measured);
    }

    /** A class without its last line cannot be measured, which is not the same as being small. */
    public function testAClassWithoutASpanIsNotMeasured(): void
    {
        $this->type('A', 1, null);

        self::assertSame([], $this->measured());
    }

    public function testTwoOfThreeLimitsMakeACandidateAndReachingALimitCounts(): void
    {
        $limits = new GodClassLimits(lines: 500, methods: 20, fanOut: 15);

        self::assertSame(['lines', 'methods', 'fan_out'], $limits->reachedBy(['lines' => 500, 'methods' => 20, 'fan_out' => 15]));
        self::assertTrue($limits->judges(['lines' => 500, 'methods' => 20, 'fan_out' => 0]));
        self::assertTrue($limits->judges(['lines' => 500, 'methods' => 0, 'fan_out' => 15]));
        self::assertTrue($limits->judges(['lines' => 0, 'methods' => 20, 'fan_out' => 15]));
        self::assertFalse($limits->judges(['lines' => 9_000, 'methods' => 19, 'fan_out' => 14]));
        self::assertTrue((new GodClassLimits(500, 20, 15, reached: 1))->judges(['lines' => 500, 'methods' => 0, 'fan_out' => 0]));
        self::assertFalse((new GodClassLimits(500, 20, 15, reached: 3))->judges(['lines' => 500, 'methods' => 20, 'fan_out' => 14]));
    }

    /** More limits first, then how far past them all three values are together. */
    public function testTheExcessComparesAcrossLimits(): void
    {
        $limits = new GodClassLimits(lines: 500, methods: 20, fanOut: 15);

        self::assertSame(3.0, $limits->excess(['lines' => 500, 'methods' => 20, 'fan_out' => 15]));
        self::assertSame(4.0, $limits->excess(['lines' => 1_000, 'methods' => 20, 'fan_out' => 15]));
    }

    private function type(string $id, int $start, ?int $end): void
    {
        $this->nodes[$id] = ['id' => $id, 'kind' => 'class', 'file_id' => 'file', 'start_line' => $start, 'end_line' => $end];
    }

    private function method(string $id, string $owner, int $start, int $end, string $file = 'file'): void
    {
        $this->nodes[$id] = ['id' => $id, 'kind' => 'method', 'file_id' => $file, 'start_line' => $start, 'end_line' => $end];
        $this->owners[$id] = $owner;
    }

    private function use(string $kind, string $source, string $target, ?string $attributes = null): void
    {
        $this->uses[] = ['kind' => $kind, 'source_id' => $source, 'target_id' => $target, 'attributes_json' => $attributes];
    }

    /**
     * @param list<string> $except the nodes that are not reportable
     * @return array<string, array{lines: int, methods: int, fan_out: int}>
     */
    private function measured(array $except = []): array
    {
        return iterator_to_array(GodClassRule::measure($this->nodes, $this->owners, $this->uses, array_diff_key(array_fill_keys(array_keys($this->nodes), true), array_flip($except))));
    }
}
