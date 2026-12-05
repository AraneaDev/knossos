<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * A Rust module whose items include a macro invocation (`shape!(Options, ..)`
 * expanding to `impl Shape for Options`) holds code the scan never sees: the
 * module is reached through what the macro generates, never by a path. On
 * one workspace three such modules read as unreferenced while every type
 * they implemented a trait for was in use.
 */
final class MacroItemsDeadCodeTest extends KnossosTestCase
{
    #[Group('query')]
    public function testAModuleInvokingAMacroAtItemLevelIsOnlyPossiblyDead(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        foreach ([['crate::schema::workbench', ['item_macros' => true]], ['crate::schema::plain', []]] as [$canonical, $attributes]) {
            $id = StableId::symbol($ids['project'], 'rust', 'module', $canonical);
            $repository->saveNode($id, $ids['project'], 'rust', 'module', $canonical, $canonical, null, $ids['file'], 1, 1, 'ast', 'certain', $attributes, 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->completeScan($ids['project'], $ids['scan']);

        $data = ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($ids['project'], limit: 100)->data;
        $byName = [];
        foreach ($data['dead_code_candidates'] as $candidate) {
            $byName[$candidate['component']['canonical_name']] = $candidate;
        }

        assertSame('possible', $byName['crate::schema::workbench']['confidence'] ?? null);
        assertSame('macro_items', $byName['crate::schema::workbench']['reason_code'] ?? null);
        assertSame(true, str_contains($byName['crate::schema::workbench']['reason'], 'macro'));
        assertSame('probable', $byName['crate::schema::plain']['confidence'] ?? null);
        assertSame('unreferenced', $byName['crate::schema::plain']['reason_code'] ?? null);
    }
}
