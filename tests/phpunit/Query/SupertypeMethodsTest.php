<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\SupertypeMethods;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertArrayNotHasKey;
use function PHPUnit\Framework\assertEqualsCanonicalizing;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/** The supertype methods a method fulfils: the same-named methods of its class's ancestors. */
final class SupertypeMethodsTest extends KnossosTestCase
{
    #[Group('query')]
    public function testAMethodFulfilsTheSameNamedMethodsOfItsClasssAncestorsOnly(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $kind, string $name, string $display) use ($repository, $ids, $owner): string {
            $id = StableId::symbol($ids['project'], 'php', $kind, $name);
            $repository->saveNode($id, $ids['project'], 'php', $kind, $name, $display, null, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
            return $id;
        };
        $edge = function (string $kind, string $from, string $to) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], $kind, $from, $to, 'x'), $ids['project'], $kind, $from, $to, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $class = function (string $kind, string $name, array $methods) use ($node, $edge): array {
            $id = $node($kind, $name, $name);
            $members = [];
            foreach ($methods as $method) {
                $members[$method] = $node('method', "{$name}::{$method}", $method);
                $edge('contains', $id, $members[$method]);
            }
            return [$id, $members];
        };
        [$reads, $readsM] = $class('interface', 'App\\Reads', ['read']);
        [$base, $baseM] = $class('class', 'App\\Base', ['read', 'helper']);
        [$impl, $implM] = $class('class', 'App\\Impl', ['read', 'helper', 'own']);
        [, $otherM] = $class('class', 'App\\Other', ['read']);
        [$a, $aM] = $class('class', 'App\\A', ['m']);
        [$b, $bM] = $class('class', 'App\\B', ['m']);
        $edge('implements', $base, $reads);
        $edge('extends', $impl, $base);
        $edge('extends', $a, $b);
        $edge('extends', $b, $a);
        $repository->completeScan($ids['project'], $ids['scan']);

        $of = SupertypeMethods::of($pdo, $ids['project'], [$implM['read'], $implM['helper'], $implM['own'], $baseM['read'], $otherM['read'], $impl, $aM['m']]);

        assertEqualsCanonicalizing([$baseM['read'], $readsM['read']], $of[$implM['read']]);
        assertSame([$baseM['helper']], $of[$implM['helper']]);
        assertSame([$readsM['read']], $of[$baseM['read']]);
        // A cycle of parents ends, each finding the other's method once.
        assertSame([$bM['m']], $of[$aM['m']]);
        foreach ([$implM['own'], $otherM['read'], $impl] as $none) {
            assertArrayNotHasKey($none, $of);
        }
        assertSame([], SupertypeMethods::of($pdo, $ids['project'], []));
    }

    /** A trait's method a using class redeclares is the class's supertype method, and the class's is its implementation. */
    #[Group('query')]
    public function testATraitsMethodIsFulfilledByTheUsingClasssMethodOfTheSameName(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $kind, string $name, string $display) use ($repository, $ids, $owner): string {
            $id = StableId::symbol($ids['project'], 'php', $kind, $name);
            $repository->saveNode($id, $ids['project'], 'php', $kind, $name, $display, null, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
            return $id;
        };
        $edge = function (string $kind, string $from, string $to) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], $kind, $from, $to, 'x'), $ids['project'], $kind, $from, $to, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $trait = $node('trait', 'App\\Steps', 'Steps');
        $traitStep = $node('method', 'App\\Steps::step', 'step');
        $edge('contains', $trait, $traitStep);
        $class = $node('class', 'App\\Job', 'Job');
        $classStep = $node('method', 'App\\Job::step', 'step');
        $edge('contains', $class, $classStep);
        $edge('uses_trait', $class, $trait);
        $repository->completeScan($ids['project'], $ids['scan']);

        assertSame([$classStep => [$traitStep]], SupertypeMethods::of($pdo, $ids['project'], [$classStep]));
        assertSame([$traitStep => [$classStep]], SupertypeMethods::implementationsOf($pdo, $ids['project'], [$traitStep]));
    }

    /**
     * A call to an abstract method may run the implementation a subclass takes
     * from a trait: that trait method fulfils the abstract one, through a trait
     * of a trait too. A subclass declaring its own method runs that one, not
     * its trait's, and a trait only an unrelated class uses fulfils nothing.
     */
    #[Group('query')]
    public function testATraitMethodASubclassTakesFulfilsTheAbstractMethodItImplements(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $owner = 'php:file:src/Checkout.php';
        $node = function (string $kind, string $name, string $display) use ($repository, $ids, $owner): string {
            $id = StableId::symbol($ids['project'], 'php', $kind, $name);
            $repository->saveNode($id, $ids['project'], 'php', $kind, $name, $display, null, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
            return $id;
        };
        $edge = function (string $kind, string $from, string $to) use ($repository, $ids, $owner): void {
            $repository->saveEdge(StableId::edge($ids['project'], $kind, $from, $to, 'x'), $ids['project'], $kind, $from, $to, $ids['file'], 1, 1, 'ast', 'certain', [], $owner, $ids['scan']);
        };
        $class = function (string $kind, string $name, array $methods) use ($node, $edge): array {
            $id = $node($kind, $name, $name);
            $members = [];
            foreach ($methods as $method) {
                $members[$method] = $node('method', "{$name}::{$method}", $method);
                $edge('contains', $id, $members[$method]);
            }
            return [$id, $members];
        };
        [$base, $baseM] = $class('class', 'App\\Rule', ['confidence']);
        [$certain, $certainM] = $class('trait', 'App\\Certain', ['confidence']);
        [$outer] = $class('trait', 'App\\Outer', []);
        [$inner, $innerM] = $class('trait', 'App\\Inner', ['confidence']);
        [$own, $ownM] = $class('trait', 'App\\Own', ['confidence']);
        [$loose, $looseM] = $class('trait', 'App\\Loose', ['confidence']);
        [$mid] = $class('class', 'App\\Mid', []);
        [$sub] = $class('class', 'App\\Sub', []);
        [$nested] = $class('class', 'App\\Nested', []);
        [$sub2, $sub2M] = $class('class', 'App\\Sub2', ['confidence']);
        [$other] = $class('class', 'App\\Other', []);
        // Sub takes Certain's through Mid, below Rule; Nested takes Inner's through Outer.
        $edge('extends', $mid, $base);
        $edge('uses_trait', $mid, $certain);
        $edge('extends', $sub, $mid);
        $edge('extends', $nested, $base);
        $edge('uses_trait', $nested, $outer);
        $edge('uses_trait', $outer, $inner);
        // Sub2 overrides the method its trait brings; Other is outside the hierarchy.
        $edge('extends', $sub2, $base);
        $edge('uses_trait', $sub2, $own);
        $edge('uses_trait', $other, $loose);
        $repository->completeScan($ids['project'], $ids['scan']);

        $of = SupertypeMethods::of($pdo, $ids['project'], [$certainM['confidence'], $innerM['confidence'], $ownM['confidence'], $looseM['confidence'], $sub2M['confidence']]);

        assertSame([$baseM['confidence']], $of[$certainM['confidence']]);
        assertSame([$baseM['confidence']], $of[$innerM['confidence']]);
        assertEqualsCanonicalizing([$baseM['confidence'], $ownM['confidence']], $of[$sub2M['confidence']]);
        assertArrayNotHasKey($ownM['confidence'], $of);
        assertArrayNotHasKey($looseM['confidence'], $of);
        $implementations = SupertypeMethods::implementationsOf($pdo, $ids['project'], [$baseM['confidence']]);
        assertEqualsCanonicalizing([$certainM['confidence'], $innerM['confidence'], $sub2M['confidence']], $implementations[$baseM['confidence']]);
    }
}
