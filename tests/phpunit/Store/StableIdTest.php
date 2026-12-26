<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Store;

use InvalidArgumentException;
use Knossos\Store\StableId;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('stable-id')]
final class StableIdTest extends TestCase
{
    public function testProjectReturnsPrefixAndDeterministicHash(): void
    {
        $id = StableId::project('my-app');

        $payload = $this->payload(['my-app']);
        assertSame('project_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testFileReturnsPrefixAndHash(): void
    {
        $id = StableId::file('proj-1', 'src/Foo.php');

        $payload = $this->payload(['proj-1', 'src/Foo.php']);
        assertSame('file_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testScanReturnsPrefixAndHash(): void
    {
        $id = StableId::scan('proj-1', 'nonce-abc');

        $payload = $this->payload(['proj-1', 'nonce-abc']);
        assertSame('scan_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testSymbolReturnsFourPartHash(): void
    {
        $id = StableId::symbol('proj-1', 'php', 'class', 'App\\Foo');

        $payload = $this->payload(['proj-1', 'php', 'class', 'App\\Foo']);
        assertSame('symbol_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testStableIdSymbolTakesNoSignature(): void
    {
        // A signature would produce a distinct id for two symbols that collide on
        // nodes' UNIQUE (project_id, language, kind, canonical_name).
        $parameters = (new \ReflectionMethod(StableId::class, 'symbol'))->getParameters();
        assertSame(4, count($parameters));
    }

    public function testEdgeReturnsPrefixAndHash(): void
    {
        $id = StableId::edge('proj-1', 'calls', 'symbol-a', 'symbol-b', 'evidence-x');

        $payload = $this->payload(['proj-1', 'calls', 'symbol-a', 'symbol-b', 'evidence-x']);
        assertSame('edge_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testClassificationReturnsPrefixAndHash(): void
    {
        $id = StableId::classification('proj-1', 'symbol-a', 'laravel.controller', 'laravel.explicit.types.v1');

        $payload = $this->payload(['proj-1', 'symbol-a', 'laravel.controller', 'laravel.explicit.types.v1']);
        assertSame('classification_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testBoundaryReturnsPrefixAndHash(): void
    {
        $id = StableId::boundary('proj-1', 'payments', 'explicit');

        $payload = $this->payload(['proj-1', 'payments', 'explicit']);
        assertSame('boundary_' . substr(hash('sha256', $payload), 0, 24), $id);
    }

    public function testIdenticalInputsProduceIdenticalHashesAcrossCalls(): void
    {
        // StableId is a pure function factory — same inputs always yield same output.
        $first = StableId::project('my-app');
        $second = StableId::project('my-app');
        $third = StableId::project('my-app');

        assertSame($first, $second);
        assertSame($second, $third);
    }

    public function testDifferentInputsProduceDifferentHashes(): void
    {
        $a = StableId::project('app-a');
        $b = StableId::project('app-b');

        assertNotSame($a, $b);
    }

    public function testAnIdKeepsTwentyFourHexCharactersOfItsHash(): void
    {
        // SHA-256 hex digest is 64 lowercase hex characters; prefix is variable length.
        $ids = [
            StableId::project('a'),
            StableId::file('b', 'c'),
            StableId::scan('d', 'e'),
            StableId::symbol('f', 'g', 'h', 'i'),
            StableId::edge('m', 'n', 'o', 'p', 'q'),
            StableId::classification('r', 's', 't', 'u'),
            StableId::boundary('v', 'w', 'x'),
        ];

        foreach ($ids as $id) {
            $hashPart = substr($id, strpos($id, '_') + 1);
            assertSame(24, strlen($hashPart));
            $this->assertMatchesRegularExpression('/^[a-f0-9]{24}$/', $hashPart);
        }
    }

    public function testAnIdIsTheStartOfTheOneAnEarlierVersionMade(): void
    {
        $seed = StableId::seed('root:/a');
        assertSame('project_' . hash('sha256', '["root:/a"]'), $seed);
        assertSame(StableId::project('root:/a'), StableId::short($seed));
        // An earlier version hashed the project's id, which was the seed.
        self::assertStringStartsWith(StableId::file($seed, 'src/A.php'), 'file_' . hash('sha256', json_encode([$seed, 'src/A.php'], JSON_UNESCAPED_SLASHES)));
    }

    public function testOnlyAnIdWithTheWholeHashIsCut(): void
    {
        $hash = hash('sha256', 'x');
        foreach (['bundle-' . $hash, $hash, 'symbol_' . substr($hash, 0, 24), 'symbol_' . $hash . '0', 'see symbol_' . $hash, "symbol_{$hash}\n", ''] as $kept) {
            assertSame($kept, StableId::short($kept));
        }
        assertSame(
            ['id' => 'test_finding_' . substr($hash, 0, 24), 'content_hash' => $hash, 'line' => 3, 'file_id' => null],
            StableId::shortRow(['id' => 'test_finding_' . $hash, 'content_hash' => $hash, 'line' => 3, 'file_id' => null]),
        );
    }

    public function testEmptyProjectIdentityThrows(): void
    {
        $error = captureThrows(static fn() => StableId::project(''), InvalidArgumentException::class);

        assertSame('project ID parts must not be empty.', $error->getMessage());
    }

    public function testEmptyFileRelativePathThrows(): void
    {
        $error = captureThrows(static fn() => StableId::file('proj-1', ''), InvalidArgumentException::class);

        assertSame('file ID parts must not be empty.', $error->getMessage());
    }

    public function testEmptyFileProjectIdThrows(): void
    {
        $error = captureThrows(static fn() => StableId::file('', 'src/Foo.php'), InvalidArgumentException::class);

        assertSame('file ID parts must not be empty.', $error->getMessage());
    }

    public function testEmptyScanNonceThrows(): void
    {
        $error = captureThrows(static fn() => StableId::scan('proj-1', ''), InvalidArgumentException::class);

        assertSame('scan ID parts must not be empty.', $error->getMessage());
    }

    public function testEmptySymbolKindThrows(): void
    {
        $error = captureThrows(
            static fn() => StableId::symbol('proj-1', 'php', '', 'App\\Foo'),
            InvalidArgumentException::class,
        );

        assertSame('symbol ID parts must not be empty.', $error->getMessage());
    }

    public function testConstructorIsPrivateSoTheClassCannotBeInstantiated(): void
    {
        $reflection = new \ReflectionClass(StableId::class);
        $constructor = $reflection->getConstructor();

        $this->assertNotNull($constructor);
        assertSame(true, $constructor->isPrivate());
        assertSame(true, $reflection->isFinal());
    }

    public function testEmptyEdgeEvidenceIdentityThrows(): void
    {
        $error = captureThrows(
            static fn() => StableId::edge('proj-1', 'calls', 'a', 'b', ''),
            InvalidArgumentException::class,
        );

        assertSame('edge ID parts must not be empty.', $error->getMessage());
    }

    // ----- helpers -----

    /**
     * Replicates the source's exact json_encode call (flags must match):
     *   json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
     */
    private function payload(array $parts): string
    {
        return json_encode(
            $parts,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
        );
    }

    /** An id someone kept is cut to the form it is stored in; a name that looks like one is what it says. */
    public function testOnlyAFieldThatCanHoldAnIdIsCut(): void
    {
        $long = 'file_' . str_repeat('0a', 32);

        assertSame(StableId::short($long), StableId::typed($long, 'project_id'));
        assertSame(StableId::short($long), StableId::typed($long, 'component'));
        foreach (['name', 'query', 'value', 'path', 'path-prefix', 'task_description'] as $text) {
            assertSame($long, StableId::typed($long, $text));
        }
        $parser = new \Knossos\Cli\CliOptionParser();
        $cut = StableId::short($long);
        assertSame([[$cut, $long], []], $parser->parse([$long, $long], 'search-architecture'));
        assertSame([[$cut, $cut], ['query' => [$long], 'boundary' => [$cut]]], $parser->parse([$long, $long, '--query=' . $long, '--boundary=' . $long], 'graph-search'));
    }

    /** Every command whose arguments are names, files or text keeps them, and still cuts the id before them. */
    public function testACommandKeepsTheTextItTakes(): void
    {
        $long = 'file_' . str_repeat('0a', 32);
        $cut = StableId::short($long);
        $parser = new \Knossos\Cli\CliOptionParser();
        $expected = [
            'find-component' => [$cut, $long, $long, $long], 'suggest-location' => [$cut, $long, $long, $long],
            'annotate-component' => [$cut, $cut, $cut, $long], 'test-impact' => [$cut, $long, $long, $long],
            'file-context' => [$long, $long, $long, $long], 'impact-analysis' => [$cut, $cut, $cut, $cut],
        ];
        foreach ($expected as $command => $positionals) {
            assertSame($positionals, $parser->parse([$long, $long, $long, $long], $command)[0], $command);
        }
    }

    /** A list follows its own field, an object the field of each entry. */
    public function testTheArgumentsOfAToolCallAreReadByTheirField(): void
    {
        $long = 'file_' . str_repeat('0a', 32);
        $cut = StableId::short($long);

        assertSame(
            ['project_id' => $cut, 'limit' => 3, 'files' => [$long], 'snapshots' => [$cut], 'boundaries' => [['id' => $cut, 'name' => $long]]],
            StableId::typedAll(['project_id' => $long, 'limit' => 3, 'files' => [$long], 'snapshots' => [$long], 'boundaries' => [['id' => $long, 'name' => $long]]]),
        );
    }
}
