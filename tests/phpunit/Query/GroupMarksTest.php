<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use InvalidArgumentException;
use Knossos\Query\QueryServices;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** A verdict on a list is kept for all of it or none of it. */
#[Group('query')]
final class GroupMarksTest extends KnossosTestCase
{
    /** @return array{0: PDO, 1: string, 2: QueryServices, 3: list<string>} */
    private function scanned(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $names = $pdo->query("SELECT canonical_name FROM nodes WHERE origin = 'ast' ORDER BY canonical_name LIMIT 2")->fetchAll(PDO::FETCH_COLUMN);

        return [$pdo, $ids['project'], QueryServices::wire($pdo), $names];
    }

    private static function stored(PDO $pdo): array
    {
        return $pdo->query('SELECT canonical_name, kind, value, author FROM annotations ORDER BY canonical_name')->fetchAll(PDO::FETCH_NUM);
    }

    public function testAGroupIsMarkedInOneCallAndPreviewedByDefault(): void
    {
        [$pdo, $project, $services, $names] = $this->scanned();

        $preview = $services->groupMarks->mark($project, $names, 'false_positive', 'called by name', false);
        assertSame(false, $preview->data['executed']);
        assertSame([], self::stored($pdo));

        $done = $services->groupMarks->mark($project, [...$names, $names[0]], 'false_positive', 'called by name', true);
        assertSame($names, $done->data['components']);
        assertSame(array_map(static fn(string $name): array => [$name, 'false_positive', 'called by name', 'model'], $names), self::stored($pdo));
        // The same verdict again changes nothing.
        $services->groupMarks->mark($project, $names, 'false_positive', 'called by name', true);
        assertSame(2, count(self::stored($pdo)));
    }

    public function testANameOutsideTheGraphKeepsTheWholeGroupOut(): void
    {
        [$pdo, $project, $services, $names] = $this->scanned();
        try {
            $services->groupMarks->mark($project, [$names[0], 'App\\Nowhere'], 'intentional', '', true);
            self::fail('refused');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString('App\\Nowhere is not in the graph', $error->getMessage());
        }
        assertSame([], self::stored($pdo));
    }

    public function testAnotherReasonAlreadyThereIsNotReplaced(): void
    {
        [$pdo, $project, $services, $names] = $this->scanned();
        $services->annotationQueries->upsertAnnotation($project, $names[1], 'intentional', 'kept for the partner', execute: true);
        try {
            $services->groupMarks->mark($project, $names, 'intentional', 'parked', true);
            self::fail('refused');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($names[1] . ' already has this mark', $error->getMessage());
        }
        assertSame([[$names[1], 'intentional', 'kept for the partner', 'model']], self::stored($pdo));
    }

    public function testAReasonStoredWhileTheGroupWaitsForTheLockKeepsTheWholeGroupOut(): void
    {
        [$file, $project, $names] = $this->scannedFile();
        // Stores another session's reason right before the group takes the write lock.
        $pdo = new class ($file, $project, $names[1]) extends PDO {
            public function __construct(private string $file, private string $project, private string $name)
            {
                parent::__construct('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            }

            public function exec(string $statement): int|false
            {
                if (str_starts_with($statement, 'BEGIN')) {
                    QueryServices::wire(new PDO('sqlite:' . $this->file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]))
                        ->annotationQueries->upsertAnnotation($this->project, $this->name, 'intentional', 'kept for the partner', execute: true);
                }

                return parent::exec($statement);
            }
        };
        try {
            QueryServices::wire($pdo)->groupMarks->mark($project, $names, 'intentional', 'parked', true);
            self::fail('refused');
        } catch (InvalidArgumentException $error) {
            self::assertStringContainsString($names[1] . ' already has this mark', $error->getMessage());
        }
        assertSame([[$names[1], 'intentional', 'kept for the partner', 'model']], self::stored($pdo));
    }

    /** @return array{0: string, 1: string, 2: list<string>} the same graph in a file two connections can open */
    private function scannedFile(): array
    {
        [$pdo, $project, , $names] = $this->scanned();
        $file = $this->scratchPath('marks');
        $pdo->exec('VACUUM INTO ' . $pdo->quote($file));

        return [$file, $project, $names];
    }

    public function testAPersonsConfirmedDeadStaysAndTheAnswerSaysSo(): void
    {
        [, $project, $services, $names] = $this->scanned();
        $services->annotationQueries->upsertAnnotation($project, $names[1], 'confirmed_dead', '', execute: true, author: 'user');
        $done = $services->groupMarks->mark($project, $names, 'false_positive', 'called by name', true);
        assertSame([$names[1] . ' stays listed: a person confirmed it dead, and that mark wins.'], $done->warnings);
    }

    public function testANoteIsAboutOneComponent(): void
    {
        [, $project, $services, $names] = $this->scanned();
        $this->expectException(InvalidArgumentException::class);
        $services->groupMarks->mark($project, $names, 'note', 'x', true);
    }
}
