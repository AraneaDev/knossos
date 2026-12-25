<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Notes;

use Knossos\Notes\NotesFile;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** The notes file codec: what it writes, what it reads back, and what it refuses. */
final class NotesFileTest extends KnossosTestCase
{
    private const ORIGIN = ['exported_at' => '2026-11-05T10:00:00Z', 'root' => '/work/app', 'project_id' => 'p1', 'knossos_version' => '0.43.0'];

    /** @return array<string, mixed> a file body that decodes cleanly */
    private function validFile(): array
    {
        return [
            'format' => 'knossos-notes',
            'version' => 1,
            'origin' => self::ORIGIN,
            'notes' => [[
                'canonical_name' => 'App\\Foo', 'kind' => 'note', 'author' => 'user', 'value' => 'v',
                'basis' => [], 'created_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-02T00:00:00Z',
            ]],
        ];
    }

    /** Both rows come back identical, basis and timestamps included. */
    #[Group('notes')]
    public function testRoundTripKeepsEveryColumn(): void
    {
        $rows = [
            ['canonical_name' => 'App\\Foo', 'kind' => 'note', 'author' => 'user', 'value' => 'keep/slashes', 'basis_json' => '[]', 'created_at' => '2026-01-01T00:00:00Z', 'updated_at' => '2026-01-02T00:00:00Z'],
            ['canonical_name' => 'App\\Bar', 'kind' => 'confirmed_dead', 'author' => 'model', 'value' => 'unused', 'basis_json' => '[{"path":"src/Bar.php","line":3}]', 'created_at' => '2026-02-01T00:00:00Z', 'updated_at' => '2026-02-03T00:00:00Z'],
        ];

        $decoded = NotesFile::decode(NotesFile::encode(self::ORIGIN, $rows));

        assertSame(self::ORIGIN, $decoded['origin']);
        assertSame($rows, $decoded['rows']);
    }

    #[Group('notes')]
    public function testRejectsMalformedContainersAtEachLevel(): void
    {
        $file = $this->validFile();
        $row = $file['notes'][0];
        foreach ([
            'origin is missing' => ['origin' => null],
            'notes must be a list' => ['notes' => ['first' => $row]],
            'notes[0] must be an object' => ['notes' => [false]],
            'notes[0].basis must be an array' => ['notes' => [['basis' => '[]'] + $row]],
        ] as $message => $change) {
            $input = json_encode($change + $file, JSON_THROW_ON_ERROR);
            $error = self::captureThrown(static fn() => NotesFile::decode($input), \InvalidArgumentException::class);
            self::assertSame("NOTES_FILE_INVALID: $message.", $error->getMessage());
        }
    }

    /** Two notes on one key are refused, naming the key. */
    #[Group('notes')]
    public function testRefusesDuplicateKeys(): void
    {
        $file = $this->validFile();
        $file['notes'][] = $file['notes'][0];

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('NOTES_FILE_INVALID: duplicate note App\\Foo/note/user');

        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** A project with no annotations still writes a valid file. */
    #[Group('notes')]
    public function testEmptyNotesRoundTrip(): void
    {
        $decoded = NotesFile::decode(NotesFile::encode(self::ORIGIN, []));

        assertSame([], $decoded['rows']);
    }

    /** Text that is not JSON is refused. */
    #[Group('notes')]
    public function testRefusesNonJson(): void
    {
        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode('not json');
    }

    /** Another tool's JSON file is refused. */
    #[Group('notes')]
    public function testRefusesWrongFormat(): void
    {
        $file = $this->validFile();
        $file['format'] = 'something-else';

        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** A kind outside the vocabulary is refused. */
    #[Group('notes')]
    public function testRefusesUnknownKind(): void
    {
        $file = $this->validFile();
        $file['notes'][0]['kind'] = 'bogus';

        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** An author outside the vocabulary is refused. */
    #[Group('notes')]
    public function testRefusesUnknownAuthor(): void
    {
        $file = $this->validFile();
        $file['notes'][0]['author'] = 'robot';

        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** A row missing a column is refused. */
    #[Group('notes')]
    public function testRefusesMissingUpdatedAt(): void
    {
        $file = $this->validFile();
        unset($file['notes'][0]['updated_at']);

        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** A non-string origin field is refused. */
    #[Group('notes')]
    public function testRefusesIllTypedOrigin(): void
    {
        $file = $this->validFile();
        $file['origin']['root'] = 5;

        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** A file from a newer Knossos is refused with its own code. */
    #[Group('notes')]
    public function testRefusesNewerVersion(): void
    {
        $file = $this->validFile();
        $file['version'] = 2;

        $this->expectExceptionMessageMatches('/^NOTES_FILE_VERSION:/');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** @return list<array{string, string}> a field and a value that is not a UTC timestamp */
    public static function badTimestamps(): array
    {
        return [['created_at', '2026-01-01'], ['updated_at', 'yesterday'], ['updated_at', '2026-01-02 00:00:00'], ['created_at', '2026-01-01T00:00:00+02:00'], ['updated_at', "2026-01-02T00:00:00Z\n"]];
    }

    /** A timestamp that is not YYYY-MM-DDTHH:MM:SSZ is refused, naming the note and field. */
    #[Group('notes')]
    #[\PHPUnit\Framework\Attributes\DataProvider('badTimestamps')]
    public function testRefusesBadTimestampFormat(string $field, string $value): void
    {
        $file = $this->validFile();
        $file['notes'][0][$field] = $value;

        $this->expectExceptionMessageMatches("/^NOTES_FILE_INVALID: note 0 {$field} /");
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR));
    }

    /** An updated_at more than a day ahead of now is refused; within the skew it is accepted. */
    #[Group('notes')]
    public function testRefusesFarFutureUpdatedAt(): void
    {
        $now = new \DateTimeImmutable('2026-11-05T12:00:00Z');
        $file = $this->validFile();
        $file['notes'][0]['updated_at'] = '2026-11-06T11:59:59Z';
        self::assertCount(1, NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR), $now)['rows']);

        $file['notes'][0]['updated_at'] = '2099-01-01T00:00:00Z';
        $this->expectExceptionMessageMatches('/^NOTES_FILE_INVALID: note 0 updated_at /');
        NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR), $now);
    }

    /** The future bound is taken in UTC whatever zone "now" is given in. */
    #[Group('notes')]
    public function testFutureBoundIsInUtc(): void
    {
        // 2026-11-05 12:00 in UTC-10 is 22:00 UTC, so the bound is 2026-11-06T22:00:00Z.
        $now = new \DateTimeImmutable('2026-11-05T12:00:00', new \DateTimeZone('Pacific/Honolulu'));
        $file = $this->validFile();
        $file['notes'][0]['updated_at'] = '2026-11-06T21:00:00Z';

        self::assertCount(1, NotesFile::decode(json_encode($file, JSON_THROW_ON_ERROR), $now)['rows']);
    }
}
