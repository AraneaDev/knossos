<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Store\SqliteTransactions;
use RuntimeException;

/**
 * Agent write-backs: durable annotations keyed by canonical name so they
 * survive rescans (node ids do not). Writes follow the repo's
 * preview-unless-execute convention.
 */
final readonly class AnnotationService extends AbstractArchitectureQueryService
{
    public const KINDS = ['intended_boundary', 'confirmed_dead', 'false_positive', 'intentional', 'intended_length', 'note', self::CHECK];

    /**
     * A person's request, written from the pane, that the model look at a
     * component's note again; its value is the reason, possibly empty. The
     * model's next note on that component clears it, and the model never
     * writes one.
     */
    public const CHECK = 'check';

    /**
     * Who wrote an annotation: a person, through the pane (`user`), or an
     * agent (`model`). A write touches only its own author's note, so a model
     * never changes or removes what a person recorded.
     */
    public const AUTHORS = ['user', 'model'];
    /**
     * Rest a model note on its files as they are now, previewing unless
     * executing: the note was looked at and is still true. Only its basis
     * changes; its text, its date and the person's {@see self::CHECK} on the
     * component stay as they were. A component with no model note of `$kind`
     * is refused.
     */
    public function confirmAnnotation(string $projectId, string $component, string $kind = 'note', bool $execute = false): ResultEnvelope
    {
        $stored = $this->pdo->prepare("SELECT basis_json FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = 'model'");
        $stored->execute(['project' => $projectId, 'name' => $component, 'kind' => $kind]);
        $basis = $stored->fetchColumn();
        if ($basis === false) {
            throw new InvalidArgumentException(sprintf('%s holds no model %s to confirm.', $component, $kind));
        }
        $target = $this->target($projectId, $component, $kind, '', 'model');
        $fresh = $this->confirmedBasis($projectId, $component, (string) $basis);
        if ($fresh === []) {
            throw new InvalidArgumentException(sprintf('%s rests on no file, so there is nothing to confirm its note against.', $component));
        }
        if (!$execute) {
            return $this->preview($projectId, $target, $kind, 'confirm', ['value' => (string) ($target['existing']['value'] ?? '')]);
        }
        $this->pdo->prepare("UPDATE annotations SET basis_json = :basis WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = 'model'")
            ->execute(['basis' => json_encode($fresh, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'project' => $projectId, 'name' => $component, 'kind' => $kind]);

        return $this->executed($projectId, $target, $kind, 'confirm', 'Confirmed', $this->fetch($projectId, $component, $kind, 'model'));
    }

    /**
     * The files a confirmed note rests on, hashed as they are now: the
     * component's own, and each file it cited that the scan or the disk still
     * holds, up to {@see self::MAX_EVIDENCE_PATHS} of those. A cited file gone
     * from both was looked past by the person who confirmed it.
     *
     * @return list<array{path: string, hash: string, span?: array{start: int, end: int, hash: string}}>
     */
    private function confirmedBasis(string $projectId, string $component, string $stored): array
    {
        $own = array_column($this->basis($projectId, $component, []), 'path');
        $root = (string) $this->project($projectId)['root_realpath'];
        $scanned = $this->pdo->prepare('SELECT 1 FROM files WHERE project_id = :project AND relative_path = :path');
        $cited = [];
        foreach (json_decode($stored, true) ?: [] as $entry) {
            $path = is_array($entry) ? ($entry['path'] ?? null) : null;
            if (!is_string($path) || in_array($path, $own, true) || in_array($path, $cited, true)) {
                continue;
            }
            $scanned->execute(['project' => $projectId, 'path' => $path]);
            if ($scanned->fetchColumn() !== false || ProjectFileHash::current($root, $path) !== null) {
                $cited[] = $path;
            }
        }

        return $this->basis($projectId, $component, array_slice($cited, 0, self::MAX_EVIDENCE_PATHS));
    }

    /**
     * Record or replace a durable annotation, previewing unless executing.
     *
     * A model note is not replaced by different text unless `$replace` says
     * so: two agent sessions writing on one component made the second erase
     * the first's finding without a word. Text that keeps the old note (an
     * extension) and the same text (a confirmation) need no flag, and a
     * person's own note, edited in the pane, is replaced as before. The
     * refusal hands back the stored note so the caller can merge it.
     *
     * A model note that is written clears the person's {@see self::CHECK} on
     * the component in the same transaction: the request was to look again,
     * and this is the look.
     *
     * @param list<string> $evidencePaths files besides the component's own that a model note rests on
     * @param bool $replace replace a model note whose text this one does not keep
     */
    public function upsertAnnotation(string $projectId, string $component, string $kind, string $value = '', bool $execute = false, string $author = 'model', array $evidencePaths = [], bool $replace = false): ResultEnvelope
    {
        if ($kind === self::CHECK && $author !== 'user') {
            throw new InvalidArgumentException('check is written by the person, from the pane.');
        }
        $target = $this->target($projectId, $component, $kind, $value, $author);
        $basis = $author === 'model' ? $this->basis($projectId, $target['canonical'], $evidencePaths) : [];
        $kept = self::wouldLose($target['existing'], $value, $author) && !$replace;
        if ($kept) {
            $target['warnings'][] = sprintf(
                'A different model note is stored here (written %s); pass replace: true to replace it, or include its text to extend it.',
                substr((string) $target['existing']['updated_at'], 0, 10),
            );
        }
        if (!$execute) {
            return $this->preview($projectId, $target, $kind, 'upsert', ['value' => $value]);
        }
        if ($kept) {
            return ResultFactory::operation(
                $projectId,
                $target['project']['active_scan_id'],
                sprintf('Nothing written: %s already holds a different model %s; pass replace: true to replace it, or include its text to extend it.', $target['canonical'], $kind),
                ['component' => $target['canonical'], 'kind' => $kind, 'action' => 'refused', 'executed' => false, 'previous' => $target['existing'], 'annotation' => null],
                [],
                $target['warnings'],
            );
        }
        $statement = $this->pdo->prepare(
            'INSERT INTO annotations(project_id, canonical_name, kind, value, author, basis_json, created_at, updated_at) ' .
            'VALUES (:project, :name, :kind, :value, :author, :basis, :now, :now) ' .
            // Re-recording refreshes the basis: it is how a stale note is confirmed.
            'ON CONFLICT(project_id, canonical_name, kind, author) DO UPDATE SET value = excluded.value, basis_json = excluded.basis_json, updated_at = excluded.updated_at',
        );
        $write = fn() => $statement->execute(['project' => $projectId, 'name' => $target['canonical'], 'kind' => $kind, 'value' => $value, 'author' => $author, 'basis' => json_encode($basis, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
        if ($author === 'model' && $kind === 'note') {
            (new SqliteTransactions($this->pdo))->run(function () use ($write, $projectId, $target): void {
                $write();
                $this->pdo->prepare("DELETE FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = 'user'")
                    ->execute(['project' => $projectId, 'name' => $target['canonical'], 'kind' => self::CHECK]);
            });
        } else {
            $write();
        }

        $replaced = self::wouldLose($target['existing'], $value, $author);

        return $this->executed($projectId, $target, $kind, 'upsert', $replaced ? 'Replaced the previous' : 'Recorded', $this->fetch($projectId, $target['canonical'], $kind, $author));
    }

    /**
     * Whether writing `$value` would lose a model note's text: one is stored
     * and the new text neither equals nor contains it.
     *
     * @param array<string, mixed>|null $existing
     */
    private static function wouldLose(?array $existing, string $value, string $author): bool
    {
        if ($author !== 'model' || $existing === null) {
            return false;
        }
        $old = trim((string) $existing['value']);

        return $old !== '' && !str_contains($value, $old);
    }

    /**
     * Remove a durable annotation, previewing unless executing.
     *
     * A value a caller passes along is checked as an upsert's would be and
     * otherwise ignored: the write tools take one value argument for both
     * actions, and an over-long one is refused whichever action it came with.
     */
    public function removeAnnotation(string $projectId, string $component, string $kind, string $value = '', bool $execute = false, string $author = 'model'): ResultEnvelope
    {
        $target = $this->target($projectId, $component, $kind, $value, $author);
        // A note stored under the name as written, before path names were
        // normalised (`./src/a.php`), comes off under that name.
        if ($target['existing'] === null && $target['canonical'] !== $component && ($raw = $this->fetch($projectId, $component, $kind, $author)) !== null) {
            $target['canonical'] = $component;
            $target['existing'] = $raw;
        }
        // Nothing of this author's to remove: say so, in the preview as well,
        // and name the other author's note left standing, so the caller does
        // not take it for gone or try again.
        $nothing = null;
        if ($target['existing'] === null) {
            $nothing = sprintf('%s has no %s annotation by the %s.', $target['canonical'], $kind, $author);
            $other = $author === 'model' ? 'user' : 'model';
            if ($this->fetch($projectId, $target['canonical'], $kind, $other) !== null) {
                $target['warnings'][] = $other === 'user'
                    ? sprintf('A %s annotation by the user remains; only the pane removes it.', $kind)
                    : sprintf('A %s annotation by the model remains.', $kind);
            }
        }
        if (!$execute) {
            return $this->preview($projectId, $target, $kind, 'remove', null, $nothing === null ? null : 'Preview: nothing to remove: ' . $nothing);
        }
        // The person's check request goes with the last note on its component: left, it would ask about nothing.
        (new SqliteTransactions($this->pdo))->run(function () use ($projectId, $target, $kind, $author): void {
            $this->pdo->prepare('DELETE FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = :author')
                ->execute(['project' => $projectId, 'name' => $target['canonical'], 'kind' => $kind, 'author' => $author]);
            if ($kind !== self::CHECK) {
                $this->pdo->prepare(
                    "DELETE FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :check AND author = 'user' " .
                    'AND NOT EXISTS (SELECT 1 FROM annotations o WHERE o.project_id = :project AND o.canonical_name = :name AND o.kind <> :check)',
                )->execute(['project' => $projectId, 'name' => $target['canonical'], 'check' => self::CHECK]);
            }
        });

        return $this->executed($projectId, $target, $kind, 'remove', 'Removed', null, $nothing === null ? null : 'Nothing removed: ' . $nothing);
    }

    /**
     * `$author`'s `$kind` note on `$component` moved to `$to`, previewing
     * unless executing: the stored row copied there, then removed here,
     * together, both by their exact names. The note keeps its text, what it
     * was written against and its date, so a model note reads stale where it
     * lands when its component's code there differs from what it was written
     * against, and fresh when it does not. A model note takes the person's
     * {@see self::CHECK} on `$component` with it, in the same transaction:
     * the request is about that note, and a move is no look. A check already
     * on `$to` is kept and the moved one dropped. Refused, before anything is written, when `$component` holds
     * no such note, when `$to` is a name the graph does not hold either, or
     * already holds a note of that kind by that author. An agent moves only
     * its own (`model`) notes; the pane moves either author's.
     */
    public function moveAnnotation(string $projectId, string $component, string $to, string $kind = 'note', bool $execute = false, string $author = 'model'): ResultEnvelope
    {
        $project = $this->project($projectId);
        $value = (new SqliteTransactions($this->pdo))->run(function () use ($projectId, $component, $to, $kind, $author, $execute): string {
            $source = $this->pdo->prepare('SELECT value, basis_json, created_at FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = :author');
            $source->execute(['project' => $projectId, 'name' => $component, 'kind' => $kind, 'author' => $author]);
            $row = $source->fetch(\PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new InvalidArgumentException(sprintf('%s has no %s by the %s to move.', $component, $kind, $author));
            }
            $present = $this->pdo->prepare('SELECT 1 FROM nodes WHERE project_id = :project AND canonical_name = :name LIMIT 1');
            $present->execute(['project' => $projectId, 'name' => $to]);
            if ($present->fetchColumn() === false) {
                throw new InvalidArgumentException(sprintf('%s is not in the graph either: pick a component it holds.', $to));
            }
            if ($this->fetch($projectId, $to, $kind, $author) !== null) {
                throw new InvalidArgumentException(sprintf('%s already holds a %s by the %s: edit or remove that one first.', $to, $kind, $author));
            }
            if (!$execute) {
                return (string) $row['value'];
            }
            $this->pdo->prepare(
                'INSERT INTO annotations(project_id, canonical_name, kind, value, author, basis_json, created_at, updated_at) ' .
                'VALUES (:project, :to, :kind, :value, :author, :basis, :created, :now)',
            )->execute(['project' => $projectId, 'to' => $to, 'kind' => $kind, 'value' => $row['value'], 'author' => $author, 'basis' => $row['basis_json'], 'created' => $row['created_at'], 'now' => gmdate('Y-m-d\TH:i:s\Z')]);
            $removed = $this->pdo->prepare('DELETE FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = :author');
            $removed->execute(['project' => $projectId, 'name' => $component, 'kind' => $kind, 'author' => $author]);
            if ($removed->rowCount() !== 1) {
                throw new RuntimeException(sprintf('The note on %s changed while it was moved; nothing was moved.', $component));
            }
            if ($author === 'model') {
                // The person's request to look at the model's note again goes with it; one already on `$to` is kept, and this one goes.
                $this->pdo->prepare("UPDATE OR IGNORE annotations SET canonical_name = :to WHERE project_id = :project AND canonical_name = :name AND kind = :check AND author = 'user'")
                    ->execute(['to' => $to, 'project' => $projectId, 'name' => $component, 'check' => self::CHECK]);
                $this->pdo->prepare("DELETE FROM annotations WHERE project_id = :project AND canonical_name = :name AND kind = :check AND author = 'user'")
                    ->execute(['project' => $projectId, 'name' => $component, 'check' => self::CHECK]);
            }

            return (string) $row['value'];
        });

        return ResultFactory::operation(
            $projectId,
            $project['active_scan_id'],
            $execute
                ? sprintf('Moved %s annotation by the %s from %s to %s; confirm it once you checked it still holds there.', $kind, $author, $component, $to)
                : sprintf('Preview only, nothing written: would move %s annotation by the %s from %s to %s; pass execute to move it.', $kind, $author, $component, $to),
            ['component' => $component, 'to' => $to, 'kind' => $kind, 'author' => $author, 'action' => 'move', 'executed' => $execute, 'value' => $value, 'annotation' => $execute ? $this->fetch($projectId, $to, $kind, $author) : null],
            [],
            $execute ? [] : ['Set execute=true to apply the change.'],
        );
    }

    /** How many files a model note may cite besides its component's own. */
    public const MAX_EVIDENCE_PATHS = 5;

    /**
     * The files a model note rests on, with the content hash each has now:
     * the component's own file first, then each cited path, once each. A
     * cited path the project's scan does not hold is refused, so a note never
     * rests on a file no reader can check. A component's own file also
     * records the lines it spans there and their hash, when it is declared
     * there ({@see ComponentSpan::DECLARATION_KINDS}) and the disk holds the
     * file the scan read.
     *
     * @param list<string> $evidencePaths
     * @return list<array{path: string, hash: string, span?: array{start: int, end: int, hash: string}}>
     */
    private function basis(string $projectId, string $canonical, array $evidencePaths): array
    {
        if (count($evidencePaths) > self::MAX_EVIDENCE_PATHS) {
            throw new InvalidArgumentException(sprintf('evidence_paths takes at most %d paths.', self::MAX_EVIDENCE_PATHS));
        }
        // Every file the name is declared in (a class and an interface of the
        // same name can live apart), so a change to any of them is seen.
        // Each with the lines the name spans there, so an edit elsewhere in the file leaves the note standing.
        $own = $this->pdo->prepare(
            'SELECT f.relative_path, f.content_hash, MIN(n.start_line) AS start_line, MAX(n.end_line) AS end_line, ' . ComponentSpan::declaredOnly('n') . ' AS declared ' .
            'FROM nodes n JOIN files f ON f.id = n.file_id ' .
            'WHERE n.project_id = :project AND n.canonical_name = :name GROUP BY f.relative_path, f.content_hash ORDER BY f.relative_path LIMIT ' . self::MAX_EVIDENCE_PATHS,
        );
        $own->execute(['project' => $projectId, 'name' => $canonical]);
        $root = (string) $this->project($projectId)['root_realpath'];
        $basis = [];
        $spans = [];
        foreach ($own->fetchAll() as $row) {
            $path = (string) $row['relative_path'];
            $basis[$path] = (string) $row['content_hash'];
            // A module or package stands for its whole file, so it records no span.
            $span = (int) $row['declared'] === 1 ? self::span($root, $path, $basis[$path], $row['start_line'], $row['end_line']) : null;
            if ($span !== null) {
                $spans[$path] = $span;
            }
        }
        if ($basis === []) {
            // A file component (NamedFiles): the note rests on the file it names, hashed from disk.
            try {
                $named = ProjectRelativePath::of($root, $canonical);
                if (is_file($root . '/' . $named)) {
                    $basis[$named] = ProjectFileHash::of($root, $named);
                }
            } catch (InvalidArgumentException) {
                // A symbol name, not a path.
            }
        }
        $cited = $this->pdo->prepare('SELECT content_hash FROM files WHERE project_id = :project AND relative_path = :path');
        foreach ($evidencePaths as $written) {
            // Read as file_context reads a path: relative, `./`-led, or absolute under the root.
            try {
                $path = ProjectRelativePath::of($root, $written);
            } catch (InvalidArgumentException) {
                throw new InvalidArgumentException(sprintf('evidence path %s is outside the project.', $written));
            }
            if (isset($basis[$path])) {
                continue;
            }
            $cited->execute(['project' => $projectId, 'path' => $path]);
            $hash = $cited->fetchColumn();
            // A file no scan reads (a CI script, a shell tool) is hashed from disk.
            $basis[$path] = is_string($hash) ? $hash : ProjectFileHash::of($root, $path);
        }

        return array_map(static fn(string $path, string $hash): array => ['path' => $path, 'hash' => $hash] + (isset($spans[$path]) ? ['span' => $spans[$path]] : []), array_keys($basis), array_values($basis));
    }

    /**
     * The lines a component spans in its file and their hash, or null when
     * the scan gave it no lines or the disk no longer holds what the scan read.
     *
     * @return array{start: int, end: int, hash: string}|null
     */
    private static function span(string $root, string $path, string $scannedHash, mixed $start, mixed $end): ?array
    {
        if (!is_numeric($start) || !is_numeric($end) || (int) $start < 1 || (int) $end < (int) $start) {
            return null;
        }
        $contents = ComponentSpan::scannedContents($root, $path, $scannedHash);

        return $contents === null ? null : ['start' => (int) $start, 'end' => (int) $end, 'hash' => ComponentSpan::hash($contents, (int) $start, (int) $end)];
    }

    /**
     * Check a write's arguments and resolve the component it names: the
     * project, the canonical name the annotation is keyed by, the warnings
     * about that name, and the annotation already stored under it.
     *
     * @return array{project: array<string, mixed>, canonical: string, warnings: list<string>, existing: ?array<string, mixed>}
     */
    private function target(string $projectId, string $component, string $kind, string $value, string $author): array
    {
        $project = $this->project($projectId);
        if (!in_array($author, self::AUTHORS, true)) {
            throw new InvalidArgumentException('author must be one of: ' . implode(', ', self::AUTHORS) . '.');
        }
        if (!in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind must be one of: ' . implode(', ', self::KINDS) . '.');
        }
        if (trim($component) === '') {
            throw new InvalidArgumentException('component must not be empty.');
        }
        $component = self::projectPath($component);
        if ($component === '') {
            throw new InvalidArgumentException('component must not be empty.');
        }
        // Characters, as the schema's maxLength counts them, not bytes.
        if (mb_strlen($value) > 2000) {
            throw new InvalidArgumentException('value must not exceed 2000 characters.');
        }
        // Exact matches only: a prefix match once turned `App\Invoice` into
        // `App\InvoiceService` and wrote the annotation on the wrong component.
        $matches = $this->resolveExact($projectId, $component);
        $warnings = [];
        // A short name ending exactly one component, from a segment boundary
        // (`Tile::is_selectable`), is that component; one ending several is
        // refused below with them. A suffix, unlike a prefix, cannot run past
        // a segment into another name. A project file is never shortened.
        if ($matches === [] && !$this->scannedFile($projectId, $component) && !ProjectFile::exists((string) $project['root_realpath'], $component)) {
            $matches = $this->resolveSuffix($projectId, $component);
            if (count($matches) === 1) {
                $warnings[] = sprintf('%s resolved to %s, the one component whose name ends with it.', $component, $matches[0]['canonical_name']);
            }
        }
        if (count($matches) > 1) {
            $names = array_slice(array_column($matches, 'canonical_name'), 0, 5);
            throw new InvalidArgumentException('Component is ambiguous; use a canonical name. Candidates: ' . implode(', ', $names) . '.');
        }
        $canonical = $matches === [] ? $component : (string) $matches[0]['canonical_name'];
        // A file a worker scans: the note lives on the file itself, which is no component and needs none.
        $onScannedFile = $matches === [] && $this->scannedFile($projectId, $component);
        if ($matches === [] && !$onScannedFile && ProjectFile::exists((string) $project['root_realpath'], $component)) {
            // A noted project file becomes a file component on the next scan
            // (NamedFiles), so "not found" would send the caller looking for a typo.
            $warnings[] = sprintf('%s is a project file, not a component yet: the annotation is kept, and the file becomes a file component on the next scan.', $component);
        } elseif ($matches === [] && !$onScannedFile) {
            $warning = 'Component not found in the current graph; the annotation is kept anyway (dynamic or upcoming symbol?).';
            $near = array_slice(array_column($this->resolve($projectId, $component), 'canonical_name'), 0, 5);
            $warnings[] = $near === [] ? $warning : $warning . ' Did you mean: ' . implode(', ', $near) . '?';
        }

        return ['project' => $project, 'canonical' => $canonical, 'warnings' => $warnings, 'existing' => $this->fetch($projectId, $canonical, $kind, $author)];
    }

    /** Whether the active scan holds `$path` as a file: a note on it lives on the file. */
    private function scannedFile(string $projectId, string $path): bool
    {
        $file = $this->pdo->prepare('SELECT 1 FROM files WHERE project_id = :project AND relative_path = :path');
        $file->execute(['project' => $projectId, 'path' => $path]);

        return $file->fetchColumn() !== false;
    }

    /**
     * What a write would do, without doing it.
     *
     * @param array{project: array<string, mixed>, canonical: string, warnings: list<string>, existing: ?array<string, mixed>} $target
     * @param array<string, mixed>|null $annotation the annotation the write would leave
     */
    private function preview(string $projectId, array $target, string $kind, string $action, ?array $annotation, ?string $summary = null): ResultEnvelope
    {
        return ResultFactory::operation(
            $projectId,
            $target['project']['active_scan_id'],
            $summary ?? sprintf('Preview only, nothing written: would %s %s annotation on %s; pass execute to write it.', $action, $kind, $target['canonical']),
            ['component' => $target['canonical'], 'kind' => $kind, 'action' => $action, 'executed' => false, 'previous' => $target['existing'], 'annotation' => $annotation],
            [],
            [...$target['warnings'], 'Set execute=true to apply the change.'],
        );
    }

    /**
     * What a write did.
     *
     * @param array{project: array<string, mixed>, canonical: string, warnings: list<string>, existing: ?array<string, mixed>} $target
     * @param array<string, mixed>|null $annotation the annotation stored now
     */
    private function executed(string $projectId, array $target, string $kind, string $action, string $verb, ?array $annotation, ?string $summary = null): ResultEnvelope
    {
        return ResultFactory::operation(
            $projectId,
            $target['project']['active_scan_id'],
            $summary ?? sprintf('%s %s annotation on %s.', $verb, $kind, $target['canonical']),
            ['component' => $target['canonical'], 'kind' => $kind, 'action' => $action, 'executed' => true, 'previous' => $target['existing'], 'annotation' => $annotation],
            [],
            $target['warnings'],
        );
    }

    /**
     * Annotations recorded for a project, optionally filtered.
     *
     * Each row's `component_status` says whether its component is `present` in
     * the active graph or `missing`: notes are keyed by name, so a rename or a move leaves a note
     * on a name nothing carries any more, and only its author can move it. A
     * missing row's `suggested_component` names where its component went, when
     * exactly one component added since matches it ({@see NoteMoveSuggestions}),
     * else null; an agent moves its own note there with {@see self::moveAnnotation()}.
     * `stale` and `stale_reason` say whether a model annotation's files changed
     * since it was written ({@see AnnotationNotes}); a person's never is.
     */
    public function listAnnotations(string $projectId, ?string $component = null, ?string $kind = null, int $limit = 100, int $offset = 0): ResultEnvelope
    {
        $project = $this->project($projectId);
        self::assertLimit($limit);
        if ($offset < 0 || $offset > 100_000) {
            throw new InvalidArgumentException('offset must be between 0 and 100000.');
        }
        if ($kind !== null && !in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind must be one of: ' . implode(', ', self::KINDS) . '.');
        }
        $sql = 'SELECT a.canonical_name, a.kind, a.value, a.author, a.created_at, a.updated_at, a.basis_json, ' .
            // A note on a scanned file is on the file, present while the scan holds it.
            'CASE WHEN EXISTS (SELECT 1 FROM nodes n WHERE n.project_id = a.project_id AND n.canonical_name = a.canonical_name) ' .
            "OR EXISTS (SELECT 1 FROM files f WHERE f.project_id = a.project_id AND f.relative_path = a.canonical_name) THEN 'present' ELSE 'missing' END AS component_status " .
            'FROM annotations a WHERE a.project_id = :project';
        $parameters = ['project' => $projectId];
        if ($component !== null) {
            $sql .= ' AND a.canonical_name = :name';
            $parameters['name'] = self::projectPath($component);
        }
        if ($kind !== null) {
            $sql .= ' AND a.kind = :kind';
            $parameters['kind'] = $kind;
        }
        // A person's note before a model's on the same component and kind.
        $sql .= " ORDER BY a.canonical_name, a.kind, CASE a.author WHEN 'user' THEN 0 ELSE 1 END LIMIT :limit OFFSET :offset";
        $statement = $this->pdo->prepare($sql);
        foreach ($parameters as $key => $parameterValue) {
            $statement->bindValue(':' . $key, $parameterValue);
        }
        $statement->bindValue(':limit', $limit + 1, \PDO::PARAM_INT);
        $statement->bindValue(':offset', $offset, \PDO::PARAM_INT);
        $statement->execute();
        $rows = $statement->fetchAll();
        [$rows, $truncated] = Page::cut($observed = $rows, $limit);
        $reasons = (new AnnotationNotes($this->pdo))->staleness($projectId, $rows);
        $missingNames = array_values(array_map(static fn(array $row): string => (string) $row['canonical_name'], array_filter($rows, static fn(array $row): bool => $row['component_status'] === 'missing')));
        $suggested = (new NoteMoveSuggestions($this->pdo))->forMissing($projectId, $missingNames);
        foreach ($rows as $index => $row) {
            unset($row['basis_json']);
            $rows[$index] = $row + ['stale' => $reasons[$index] !== null, 'stale_reason' => $reasons[$index]]
                + ($row['component_status'] === 'missing' ? ['suggested_component' => $suggested[(string) $row['canonical_name']] ?? null] : []);
        }

        $missing = count(array_filter($rows, static fn(array $row): bool => $row['component_status'] === 'missing'));

        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            sprintf('Found %d annotation%s', count($rows), count($rows) === 1 ? '' : 's')
                . ($missing === 0 ? '.' : sprintf(', %d on a component the graph no longer has.', $missing)),
            ['annotations' => $rows, 'pagination' => ['offset' => $offset, 'next_offset' => $truncated ? $offset + $limit : null]],
            evidence: [],
            warnings: [],
            truncated: $truncated,
            answer: Answer::complete(),
            ranked: ['annotations' => $observed],
            presentation: QueryCoverage::lists(['annotations' => $rows], ['annotations' => count($rows) + (int) $truncated]),
            bounds: ['limit' => $limit, 'offset' => $offset],
        );
    }

    /**
     * A path-shaped name the way the scan stores paths: `./src/a.php` and
     * `src/./a.php` name `src/a.php`, so they hold its note rather than one
     * no scan ever matches. A class name (it holds a backslash) is left alone.
     */
    private static function projectPath(string $component): string
    {
        if (!str_contains($component, '/') || str_contains($component, '\\')) {
            return $component;
        }
        $segments = array_values(array_filter(explode('/', $component), static fn(string $segment): bool => $segment !== '.'));

        // `./` alone names nothing: it comes back empty and is refused as an empty component.
        return trim(implode('/', $segments), '/') === '' ? '' : implode('/', $segments);
    }

    /**
     * The stored annotation rows behind a listing.
     *
     * @return array<string, mixed>|null
     */
    private function fetch(string $projectId, string $canonical, string $kind, string $author): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT canonical_name, kind, value, author, created_at, updated_at FROM annotations ' .
            'WHERE project_id = :project AND canonical_name = :name AND kind = :kind AND author = :author',
        );
        $statement->execute(['project' => $projectId, 'name' => $canonical, 'kind' => $kind, 'author' => $author]);
        $row = $statement->fetch();
        return $row === false ? null : $row;
    }
}
