<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\TestFidelity;

use Knossos\Query\TestFidelity\MockGraphLoader;
use Knossos\Query\TestFidelity\MockValueTypes;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The Rust types a template's example may build: a struct whose field list
 * names its fields, never one whose keys serde renames, since a struct
 * literal sets fields by their Rust names.
 */
#[Group('test-fidelity')]
#[Group('rust-scanner')]
final class MockValueTypesTest extends KnossosTestCase
{
    public function testARustStructWithASerdeRenamedFieldGivesNoLiteral(): void
    {
        [$pdo, $projectId, $root] = $this->scanTempFixture('test-fidelity/fixtures/healthy');
        try {
            $lookup = (new MockValueTypes($pdo, new MockGraphLoader($pdo), $projectId, 'rust'))->lookup();
            // `rename_all = "camelCase"` and a field `rename`: closed lists of wire keys, which no literal may use.
            self::assertNull($lookup('Tracking', 'rust/src/lib.rs'));
            self::assertNull($lookup('Carton', 'rust/src/lib.rs'));
            // A struct whose keys are its field names still gives one.
            self::assertSame(['dock', 'id', 'label', 'layers', 'note'], array_keys($lookup('Pallet', 'rust/src/lib.rs')['fields'] ?? []));
        } finally {
            $this->removeTempTree($root);
        }
    }
}
