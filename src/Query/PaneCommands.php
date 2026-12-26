<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Notes\NotesFile;
use Knossos\Notes\NotesTransferService;
use Knossos\Query\Verdict\SessionVerdictService;
use Knossos\Roots\AllowedRoots;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ScanProgress;
use PDO;

/**
 * Every command the Claude Code mod calls, as one table: each one's options,
 * the positionals it takes, and how it is answered. {@see \Knossos\Cli\Command\BriefCommand}
 * is only the wrapper that finds the database and prints the answer.
 *
 * `turn-brief`, `rescan`, `dashboard`, `dashboard-stored`, `component-detail`, `file-detail`,
 * `session-changes`, `boundary-couplings`, `graph-search`, `file-context`
 * and `branch-diff` are the briefs and details the hooks and the pane read;
 * the architecture pane's reads that look past one component's detail, and
 * its writes, are `churn` (the files changed most that much depends on),
 * `blast-radius` (a component's dependents in rings), `path-between` (the
 * routes from one component to another), `annotate` (a note on a
 * component, previewed unless `execute` says to record it), and the Notes
 * tab's `notes`, `note-adopt`, `note-move`, `note-check` and `note-confirm`
 * ({@see NotesService}), and its `notes-export` and `notes-import`, which
 * write or read a project's notes file ({@see NotesTransferService}).
 *
 * A write that meets a scan's lock answers `error` with
 * {@see \Knossos\Store\SqliteBusy::CODE}, so the pane can tell it from a
 * fault and keep what the person typed.
 *
 * Each answers for the project owning a path; the command around it has
 * already checked that the database exists. `annotate` writes only when
 * `execute` is given, which the pane passes only after the person confirmed
 * the preview in it; `turn-brief` and `rescan` write only by scanning a
 * project that already exists, except that `rescan` makes the first scan of a
 * path that is exactly an allowed root.
 */
final readonly class PaneCommands
{
    /** The command reads a path, the working directory when none is given. */
    private const PATH = 'path';

    /** The command reads a file's own path, which it requires: the working directory is no file. */
    private const FILE = 'file';

    /** `[path] <name>`: a single positional is the name, read in the working directory. */
    private const NAMED = 'named';

    /**
     * @param PDO $pdo an existing, migrated graph database
     * @param string $databasePath where that database lives, for the commands that scan into it
     * @param string $installationRoot where Knossos is installed, for the scanner workers a scan starts
     */
    public function __construct(
        private PDO $pdo,
        private string $databasePath = '',
        private string $installationRoot = '',
    ) {}

    /**
     * Every command answered here.
     *
     * @return list<string>
     */
    public static function commands(): array
    {
        return array_keys(self::table());
    }

    /**
     * The options `$command` takes, beside `db` and `json`.
     *
     * @return list<string>
     */
    public static function options(string $command): array
    {
        return self::command($command)['options'];
    }

    /**
     * The path `$command` reads and, for `component-detail`, the component
     * name. One positional more than a command takes is refused, not ignored.
     *
     * @param list<string> $positionals
     * @return array{0: string, 1: string}
     */
    public static function target(string $command, array $positionals): array
    {
        $shape = self::command($command)['target'];
        if (count($positionals) > ($shape === self::NAMED ? 2 : 1)) {
            throw new InvalidArgumentException('Too many arguments.');
        }

        return match ($shape) {
            self::FILE => [$positionals[0] ?? throw new InvalidArgumentException('A file path is required.'), ''],
            self::NAMED => [
                count($positionals) > 1 ? $positionals[0] : (string) getcwd(),
                $positionals[count($positionals) - 1] ?? throw new InvalidArgumentException('A component name is required.'),
            ],
            default => [(string) ($positionals[0] ?? getcwd()), ''],
        };
    }

    /**
     * The answer to `$command` for the project owning `$path`. `$single`
     * reads an option's one value (null when absent); `$flag` whether a
     * flag was given. `$more` carries what only some commands read: the
     * component `name` {@see self::target()} returned, every value of a
     * repeated option (`values`), an integer option within bounds
     * (`integer`), and the policies a file holds (`policies`).
     *
     * @param Closure(string): ?string $single
     * @param Closure(string): bool $flag
     * @param array{name?: string, history_path?: string, values?: Closure(string): list<string>, integer?: Closure(string, int, int, int): int, policies?: Closure(string): list<array<string, mixed>>} $more
     * @return array<string, mixed>
     */
    public function answer(string $command, string $path, Closure $single, Closure $flag, array $more = []): array
    {
        $required = static fn(string $name): string => $single($name) ?? throw new InvalidArgumentException(sprintf('--%s is required.', $name));

        $payload = (self::command($command)['answer'])($this, $path, $single, $flag, $required, $more);

        return PaneCoverage::project($command, $payload, $this->pdo);
    }

    /**
     * One command's row, refusing a name that is none.
     *
     * @return array{options: list<string>, target: string, answer: Closure(self, string, Closure(string): ?string, Closure(string): bool, Closure(string): string, array<string, mixed>): array<string, mixed>}
     */
    private static function command(string $command): array
    {
        return self::table()[$command] ?? throw new InvalidArgumentException(sprintf('Unknown pane command %s.', $command));
    }

    /**
     * Every command, built once: its options, positional shape and answer.
     *
     * @return array<string, array{options: list<string>, target: string, answer: Closure(self, string, Closure(string): ?string, Closure(string): bool, Closure(string): string, array<string, mixed>): array<string, mixed>}>
     */
    private static function table(): array
    {
        /** @var array<string, array{options: list<string>, target: string, answer: Closure(self, string, Closure(string): ?string, Closure(string): bool, Closure(string): string, array<string, mixed>): array<string, mixed>}>|null $table */
        static $table = null;

        return $table ??= [...self::briefs(), ...self::paneReads()];
    }

    /**
     * The briefs and details the hooks and the pane read.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function briefs(): array
    {
        return [
            'turn-brief' => ['options' => ['files', 'policies', 'no-policies', 'since', 'reuse-scan'], 'target' => self::PATH, 'answer' => static function (self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array {
                $policiesFile = $single('policies');

                return (new TurnBriefService($p->pdo, $p->databasePath, $p->installationRoot))->brief(
                    $path,
                    ($more['values'])('files'),
                    $policiesFile === null ? null : ($more['policies'])($policiesFile),
                    !$flag('no-policies'),
                    $single('since'),
                    $flag('reuse-scan'),
                );
            }],
            'rescan' => ['options' => ['progress'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag): array => (new RescanService($p->pdo, $p->databasePath, $p->installationRoot))->rescan($path, $flag('progress') ? ScanProgress::toStream(STDERR) : null)],
            'pane-page' => ['options' => ['cursor', 'history'], 'target' => self::PATH, 'answer' => static function (self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array {
                $grant = $flag('history') ? ($more['history_path'] ?? '') : null;
                return (new PanePages($p->pdo, $p->databasePath, $grant))->resume($path, $required('cursor'));
            }],
            'dashboard' => ['options' => ['fan-in-threshold', 'boundaries', 'progress'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array => ($flag('progress') ? DashboardService::patient($p->pdo, ReadProgress::toStream(STDERR)) : new DashboardService($p->pdo))->dashboard(
                $path,
                ...self::dashboardOptions($more),
                pages: new PanePages($p->pdo, $p->databasePath),
            )],
            'dashboard-stored' => ['options' => ['fan-in-threshold', 'boundaries'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array => (new DashboardService($p->pdo))->stored(
                $path,
                ...self::dashboardOptions($more),
            )],
            'component-detail' => ['options' => [], 'target' => self::NAMED, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array => (new ComponentDetailService($p->pdo))->detail($path, (string) ($more['name'] ?? ''))],
            'file-detail' => ['options' => ['history-file'], 'target' => self::FILE, 'answer' => static function (self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array {
                $service = new FileDetailService($p->pdo);
                $file = $single('history-file');
                if ($file === null) {
                    return $service->detail($path);
                }
                $grant = $more['history_path'] ?? '';
                return $service->withHistory($path, $file, $p->testQueries($grant)->fileHistoryQueries, new PanePages($p->pdo, $p->databasePath, $grant));
            }],
            'file-context' => ['options' => [], 'target' => self::FILE, 'answer' => static fn(self $p, string $path): array => (new FileContextService($p->pdo, services: $p->testQueries()))->pane($path)],
            'session-changes' => ['options' => ['since', 'working-tree'], 'target' => self::PATH, 'answer' => static function (self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array {
                $since = $single('since');
                $working = $flag('working-tree');
                if (($since === null) === !$working) {
                    throw new InvalidArgumentException('Exactly one of --since and --working-tree is required.');
                }

                $session = new SessionChangesService($p->pdo, services: $p->testQueries($more['history_path'] ?? ''));
                return $working ? $session->workingChanges($path) : $session->changes($path, (string) $since);
            }],
            // Keeps what the session began with on its first call, which is the one thing it writes.
            'session-verdict' => ['options' => ['since', 'rev'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new SessionVerdictService($p->pdo, $p->testQueries()))->verdict($path, $required('since'), $single('rev'))],
            'boundary-couplings' => ['options' => ['from', 'to'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new BoundaryCouplingsService($p->pdo))->couplings($path, $required('from'), $required('to'))],
            'graph-search' => ['options' => ['query'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single): array => (new GraphSearchService($p->pdo))->search($path, $single('query') ?? '')],
            'branch-diff' => ['options' => [], 'target' => self::PATH, 'answer' => static fn(self $p, string $path): array => (new BranchDiffService($p->pdo))->diff($path)],
        ];
    }

    /** A file argument cannot grant access to its entire parent repository. */
    private function testQueries(string $grant = ''): QueryServices
    {
        $roots = new AllowedRoots([...AllowedRoots::fromEnvironment(), $grant], $this->databasePath === '' ? null : AllowedRoots::defaultConfigPath($this->databasePath));
        return QueryServices::wire($this->pdo, historyIndex: RuntimeFactory::historyIndex($this->pdo, $roots));
    }

    /**
     * The fan-in threshold and the boundary axes a dashboard is asked for.
     *
     * @param array<string, mixed> $more
     * @return array{int, int}
     */
    private static function dashboardOptions(array $more): array
    {
        return [
            ($more['integer'])('fan-in-threshold', 20, 1, 100_000),
            ($more['integer'])('boundaries', DashboardService::BOUNDARY_AXES, 1, BoundaryMatrix::AXES),
        ];
    }

    /**
     * The architecture pane's wider reads, and its notes.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function paneReads(): array
    {
        return [
            'churn' => ['options' => [], 'target' => self::PATH, 'answer' => static function (self $p, string $path, Closure $single, Closure $flag, Closure $required, array $more): array {
                $grant = $more['history_path'] ?? (realpath($path) ?: '');
                $roots = new AllowedRoots([...AllowedRoots::fromEnvironment(), $grant], $p->databasePath === '' ? null : AllowedRoots::defaultConfigPath($p->databasePath));
                return (new ChurnService($p->pdo, RuntimeFactory::historyIndex($p->pdo, $roots)))->churn($path);
            }],
            'blast-radius' => ['options' => ['component'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new BlastRadiusService($p->pdo))->rings($path, $required('component'))],
            'path-between' => ['options' => ['from', 'to'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new PathBetweenService($p->pdo))->routes($path, $required('from'), $required('to'))],
            'annotate' => ['options' => ['component', 'kind', 'value', 'remove', 'author', 'execute'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => $p->annotate($path, $required('component'), $single('kind') ?? 'note', $single('value') ?? '', $flag('remove'), $flag('execute'), $single('author') ?? 'user')],
            'notes' => ['options' => ['filter', 'text'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single): array => (new NotesService($p->pdo))->notes($path, $single('filter') ?? 'all', $single('text') ?? '')],
            'note-adopt' => ['options' => ['component', 'value', 'execute'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new NotesService($p->pdo))->adopt($path, $required('component'), $single('value'), $flag('execute'))],
            'note-move' => ['options' => ['component', 'to', 'kind', 'author', 'execute'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new NotesService($p->pdo))->move($path, $required('component'), $required('to'), $single('kind') ?? 'note', $single('author') ?? 'user', $flag('execute'))],
            'note-check' => ['options' => ['component', 'value', 'remove', 'execute'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new NotesService($p->pdo))->check($path, $required('component'), $single('value') ?? '', $flag('remove'), $flag('execute'))],
            'note-confirm' => ['options' => ['component', 'execute'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag, Closure $required): array => (new NotesService($p->pdo))->confirm($path, $required('component'), execute: $flag('execute'))],
            'notes-export' => ['options' => ['file'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single): array => $p->notesTransfer($path, static function (NotesTransferService $transfer, array $project) use ($single): array {
                $result = $transfer->export($project['id'], $project['root'], $single('file') ?? $project['root'] . '/' . NotesFile::DEFAULT_NAME);

                return ['status' => 'ok', 'executed' => true, 'file' => $result['file'], 'total' => $result['total'], 'replaced' => $result['replaced']];
            })],
            // `expect` is the hash the preview answered: what `y` imports is the file the person saw.
            'notes-import' => ['options' => ['file', 'execute', 'expect'], 'target' => self::PATH, 'answer' => static fn(self $p, string $path, Closure $single, Closure $flag): array => $p->notesTransfer($path, static function (NotesTransferService $transfer, array $project) use ($single, $flag): array {
                $result = $transfer->import($project['id'], $single('file') ?? $project['root'] . '/' . NotesFile::DEFAULT_NAME, $flag('execute'), $project['root'], $single('expect'));

                return [
                    'status' => 'ok',
                    'executed' => $result['executed'],
                    'file' => $result['file'],
                    'sha256' => $result['sha256'],
                    // The pane shows where the file came from, not who exported it.
                    'origin' => ['exported_at' => $result['origin']['exported_at'], 'root' => $result['origin']['root']],
                    'total' => $result['total'],
                    'new' => $result['new'],
                    'replaced' => $result['replaced'],
                    'kept' => $result['kept'],
                    'unmatched' => $result['unmatched'],
                    'stale' => $result['stale'],
                ];
            })],
        ];
    }

    /**
     * A notes-file transfer for the project owning `$path`. A refusal (a
     * missing or invalid file) and a file that cannot be written are `refused`
     * with why, since the pane shows that reason; a lock collision is the busy
     * answer; `unscanned` comes from the project lookup.
     *
     * @param Closure(NotesTransferService, array{id: string, root: string, snapshot_id: string}): array<string, mixed> $run
     * @return array<string, mixed>
     */
    private function notesTransfer(string $path, Closure $run): array
    {
        return PaneProject::answer($this->pdo, $path, [], function (array $project) use ($run): array {
            try {
                return $run(new NotesTransferService($this->pdo), $project);
            } catch (InvalidArgumentException $refused) {
                return ['status' => 'refused', 'reason' => $refused->getMessage()];
            } catch (\Throwable $failed) {
                // An unwritable file is the person's to fix (a read-only folder),
                // so the pane shows its reason rather than a bare error.
                if (str_starts_with($failed->getMessage(), 'NOTES_FILE_WRITE_FAILED')) {
                    return ['status' => 'refused', 'reason' => $failed->getMessage()];
                }

                return NotesService::busy($failed);
            }
        });
    }

    /**
     * A note on a component, previewed (nothing written) unless `$execute`:
     * what would be recorded or removed and what was there before, or, with
     * `$execute`, what now is. A request knossos refuses (an ambiguous name,
     * a kind it does not know, a value too long) is `refused` with why. A
     * note written here is the person's (`user`); a remove takes `$author`'s
     * note, the person's unless the pane names the model's.
     *
     * @return array<string, mixed>
     */
    private function annotate(string $path, string $component, string $kind, string $value, bool $remove, bool $execute, string $author): array
    {
        return PaneProject::answer($this->pdo, $path, ['project_id' => null, 'snapshot_id' => null], function (array $project, array $envelope) use ($component, $kind, $value, $remove, $execute, $author): array {
            // A scanned answer has always led with the project, then the path.
            $envelope = ['project_id' => $project['id'], 'snapshot_id' => $project['snapshot_id']] + $envelope;

            return $this->annotateIn($project['id'], $envelope, $component, $kind, $value, $remove, $execute, $author);
        });
    }

    /**
     * The note request of annotate() against the scanned project `$id`, its
     * answer ending in `$envelope`.
     *
     * @param array<string, mixed> $envelope
     *
     * @return array<string, mixed>
     */
    private function annotateIn(string $id, array $envelope, string $component, string $kind, string $value, bool $remove, bool $execute, string $author): array
    {
        try {
            if (!$remove && $author !== 'user') {
                throw new InvalidArgumentException('A note written here is the person\'s: only a remove names an author.');
            }
            $annotations = QueryServices::wire($this->pdo)->annotationQueries;
            NotesService::assertNamesItself($annotations, $id, $component);
            // The pane is where a person writes: what they record is theirs.
            // Only a remove names another author, to take away a model's note.
            $result = $remove
                ? $annotations->removeAnnotation($id, $component, $kind, $value, $execute, $author)
                : $annotations->upsertAnnotation($id, $component, $kind, $value, $execute, 'user');
        } catch (InvalidArgumentException $refused) {
            return ['status' => 'refused', 'reason' => $refused->getMessage()] + $envelope;
        } catch (\Throwable $failed) {
            return NotesService::busy($failed) + $envelope;
        }
        $data = $result->data;

        return [
            'status' => 'ok',
            'component' => (string) $data['component'],
            'kind' => (string) $data['kind'],
            'action' => (string) $data['action'],
            'executed' => (bool) $data['executed'],
            'value' => $remove ? null : $value,
            'previous' => is_array($data['previous'] ?? null) ? (string) $data['previous']['value'] : null,
            'warnings' => array_values(array_filter($result->warnings, static fn(string $w): bool => !str_starts_with($w, 'Set execute=true'))),
        ] + $envelope;
    }
}
