<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\LongFunctions;
use Knossos\Query\QueryServices;
use Knossos\Query\ReportableComponent;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** Which functions are too long, by their own lines. */
#[Group('query')]
final class LongFunctionsTest extends KnossosTestCase
{
    private PDO $pdo;

    private string $project;

    private string $scan;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        [$this->project, $this->scan] = [$ids['project'], $ids['scan']];
    }

    /** Stores one function, copying what the test does not care about from a stored file and node. */
    private function store(string $path, string $name, int $start, int $end, string $kind = 'function'): void
    {
        $this->copy('files', ['id' => 'file:' . $path, 'relative_path' => $path], 'relative_path = ' . $this->pdo->quote($path));
        $this->copy('nodes', ['id' => 'node:' . $name, 'canonical_name' => $name, 'display_name' => $name, 'kind' => $kind, 'origin' => 'ast', 'file_id' => 'file:' . $path, 'parent_id' => null, 'start_line' => $start, 'end_line' => $end], '0');
    }

    /** @param array<string, mixed> $values */
    private function copy(string $table, array $values, string $unless): void
    {
        if ($this->pdo->query("SELECT 1 FROM {$table} WHERE {$unless}")->fetchColumn() !== false) {
            return;
        }
        $row = $values + $this->pdo->query("SELECT * FROM {$table} WHERE project_id = " . $this->pdo->quote($this->project) . ' LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $columns = array_keys($row);
        $this->pdo->prepare("INSERT INTO {$table}(" . implode(',', $columns) . ') VALUES (:' . implode(',:', $columns) . ')')->execute($row);
    }

    /** @return array<string, int> own lines by name, in the order listed */
    private function listed(): array
    {
        return array_column((new LongFunctions($this->pdo))->of($this->project)['items'], 'lines', 'component');
    }

    public function testAFunctionIsListedFromItsLimitOnInEveryLanguage(): void
    {
        $this->store('src/a.rs', 'a::at', 1, 150);
        $this->store('src/a.rs', 'a::over', 200, 350);
        $this->store('src/b.py', 'b.longer', 1, 400, 'method');
        assertSame(['b.longer' => 400, 'a::over' => 151], $this->listed());
    }

    public function testTheLinesOfFunctionsInsideAreNotItsOwnAndCountOnce(): void
    {
        $this->store('src/a.ts', 'src/a.ts#factory', 1, 400);
        $this->store('src/a.ts', 'src/a.ts#inner', 11, 110);
        $this->store('src/a.ts', 'src/a.ts#deeper', 20, 50);
        $this->store('src/a.ts', 'src/a.ts#overlapping', 101, 120);
        assertSame(['src/a.ts#factory' => 290], $this->listed());
    }

    public function testTwoFunctionsOverTheSameLinesAreListedOnceAsTheInnerOne(): void
    {
        $this->store('src/a.ts', 'src/a.ts#make.{object}@1:1::run', 1, 200);
        $this->store('src/a.ts', 'src/a.ts#make', 1, 200);
        assertSame(['src/a.ts#make.{object}@1:1::run' => 200], $this->listed());
    }

    public function testAUiComponentIsAllowedMoreAndTheOneFurthestOverItsLimitIsFirst(): void
    {
        $this->store('src/Page.tsx', 'src/Page.tsx#Small', 1, 300);
        $this->store('src/Page.tsx', 'src/Page.tsx#Page', 400, 799);
        $this->store('src/Page.tsx', 'src/Page.tsx#helper', 1000, 1299);
        // 300 of 150 is twice the limit, 400 of 300 is not.
        assertSame(['src/Page.tsx#helper' => 300, 'src/Page.tsx#Page' => 400], $this->listed());
    }

    public function testCodeRunByHandAndTestsAreLeftOut(): void
    {
        $this->store('scripts/import.ts', 'scripts/import.ts#main', 1, 500);
        $this->store('api/database/Seeders/Users.php', 'Users::run', 1, 500, 'method');
        $this->store('src/seed-demo.ts', 'src/seed-demo.ts#main', 1, 500);
        $this->store('src/seedling.ts', 'src/seedling.ts#grow', 1, 500);
        $this->store('src/a.rs', 'a::tested', 1, 500);
        $this->pdo->prepare('INSERT INTO classifications(node_id, role, project_id, confidence, origin, attributes_json, last_scan_id, rule_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute(['node:a::tested', ReportableComponent::TEST_ROLE, $this->project, 'certain', 'derived', '{}', $this->scan, 'test']);
        $this->store('src/SeedUsers.ts', 'src/SeedUsers.ts#run', 1, 500);
        // A product's own folder of tools is no script.
        $this->store('src/tools/search.ts', 'src/tools/search.ts#search', 1, 500);
        assertSame(['src/seedling.ts#grow' => 500, 'src/tools/search.ts#search' => 500], $this->listed());
    }

    public function testAMarkedFunctionLeavesTheListWithoutAScan(): void
    {
        $this->store('src/a.rs', 'a::one', 1, 500);
        $this->store('src/a.rs', 'a::two', 600, 1000);
        QueryServices::wire($this->pdo)->groupMarks->mark($this->project, ['a::one'], 'intended_length', 'a table of cases', true);
        assertSame(['a::two' => 401], $this->listed());
        // A mark about its use says nothing about its length.
        QueryServices::wire($this->pdo)->groupMarks->mark($this->project, ['a::two'], 'intentional', 'parked', true);
        assertSame(['a::two' => 401], $this->listed());
    }

    public function testTheTotalCountsWhatTheListLeavesOut(): void
    {
        for ($i = 0; $i < LongFunctions::LISTED + 2; ++$i) {
            $this->store('src/a.rs', "a::f{$i}", 1000 * $i + 1, 1000 * $i + 200);
        }
        $long = (new LongFunctions($this->pdo))->of($this->project);
        assertSame([LongFunctions::LISTED + 2, LongFunctions::LISTED], [$long['total'], count($long['items'])]);
        assertSame(['component' => 'a::f0', 'path' => 'src/a.rs', 'line' => 1, 'lines' => 200, 'limit' => LongFunctions::LINES], $long['items'][0]);
    }
}
