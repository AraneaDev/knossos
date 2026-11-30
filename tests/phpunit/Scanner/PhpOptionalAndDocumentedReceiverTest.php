<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Receivers the PHP scanner types from a declaration it already reads, driven
 * in-process: a loop over a promoted constructor parameter whose docblock names
 * its element type, and a nullsafe call on a value declared `?Foo`, whether
 * returned by a call or picked out of a ternary with a null branch. Each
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
        // Only a docblock names Rule, which may be a template parameter or a
        // class nothing declares: the reconciler keeps the edge only if it finds the member.
        assertArrayContains('php:method:App\Rules\Rule::classify', $scan['speculative']);
        assertArrayContains('php:method:App\Rules\Rule::documentedCall', $scan['speculative']);
        // A copy of such a value, and an element read out of such an array.
        assertArrayContains('php:method:App\Rules\Rule::keep', $scan['speculative']);
        assertArrayContains('php:method:App\Rules\Rule::single', $scan['speculative']);
        // A map's key, `mixed`, an untyped array, no docblock, and a parameter that declares no property.
        foreach (['keyCall', 'mixedCall', 'plainCall', 'undocumentedCall', 'notPromotedCall'] as $untyped) {
            assertArrayContains($untyped, $scan['untyped']);
        }
        self::assertSame([], array_values(array_filter(
            $scan['edges'],
            static fn(array $edge): bool => $edge[0] === 'calls' && preg_match('/::(keyCall|mixedCall|plainCall|undocumentedCall|notPromotedCall)$/', $edge[2]) === 1,
        )));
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

                public static function either(string $kind): Reader|Other
                {
                    return new Other();
                }
            }

            final class Unit
            {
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
        // A native return type is a declaration the call can rest on.
        self::assertNotContains('php:method:App\Reader::read', $scan['speculative']);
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

    /** @return array{edges: list<array{string, string, string}>, untyped: list<string>, speculative: list<string>} */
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
        foreach ($contribution['edges'] as $edge) {
            $edges[] = [$edge['kind'], $edge['source'], $edge['target']];
            if ((((array) $edge['attributes'])['speculative'] ?? false) === true) {
                $speculative[] = $edge['target'];
            }
        }
        $untyped = [];
        foreach ($contribution['nodes'] as $node) {
            foreach (((array) $node['attributes'])['unresolved_member_calls'] ?? [] as $name) {
                $untyped[] = $name;
            }
        }

        return ['edges' => $edges, 'untyped' => $untyped, 'speculative' => $speculative];
    }
}
