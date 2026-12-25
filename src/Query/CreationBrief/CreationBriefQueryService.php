<?php

declare(strict_types=1);

namespace Knossos\Query\CreationBrief;

use InvalidArgumentException;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Configuration\ProjectGate;
use Knossos\Discovery\DiscoveryException;
use Knossos\Query\AbstractArchitectureQueryService;
use Knossos\Query\ProjectFile;
use Knossos\Query\ProjectRelativePath;
use Knossos\Query\QueryCoverage;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;
use Knossos\Scan\Conventions\PathParts;
use Knossos\Scan\Conventions\SupportThreshold;
use Knossos\Scan\Conventions\TestPathPattern;
use Knossos\Store\FolderFactsStore;

/**
 * The `creation_brief` tool: what a file about to be created should look like.
 *
 * Reads only what a scan already stored: the folder facts, the companions, the
 * graph and the project's `knossos.json`. It never runs git and never calls a
 * model, so the same graph answers with the same brief. The path need not
 * exist; it is taken as `file_context` takes one, relative to the root or
 * absolute under it, and one that leaves the root is refused.
 *
 * The conventions come from the folder the path would sit in when that folder
 * holds at least {@see Conventions::MIN_FILES} files of the path's extension and
 * role. Otherwise they come from the nearest folder, its own or an ancestor,
 * whose whole subtree holds that many ({@see SubtreeFacts}), and the brief says so.
 */
final readonly class CreationBriefQueryService extends AbstractArchitectureQueryService
{
    /** Most companions looked up on disk, so a brief stays a few reads however much is stored. */
    private const MAX_COMPANIONS_CHECKED = 5;

    /** The brief of a new file at `$path` in the project. */
    public function creationBrief(string $projectId, string $path): ResultEnvelope
    {
        $project = $this->project($projectId);
        $root = rtrim((string) $project['root_realpath'], '/');
        if (self::namesTheRoot($root, $path)) {
            throw new InvalidArgumentException(sprintf('%s names a directory; a brief is for a file.', $path));
        }
        $relative = ProjectRelativePath::of($root, $path);
        if (str_ends_with($relative, '/') || str_ends_with('/' . $relative, '/.') || ProjectFile::isDirectory($root, $relative)) {
            throw new InvalidArgumentException(sprintf('%s names a directory; a brief is for a file.', $path));
        }
        $directory = PathParts::directory($relative);
        $extension = PathParts::extension($relative);
        $facts = new FolderFactsStore($this->pdo);
        $role = (new PathRole($this->pdo, $facts))->of($projectId, $relative);

        $warnings = [];
        $readable = true;
        $configuration = new ProjectConfiguration();
        try {
            $configuration = ProjectConfigurationLoader::load($root, [$root]);
        } catch (DiscoveryException $error) {
            $readable = false;
            $warnings[] = sprintf('The project\'s knossos.json could not be read, so placement and gates are left out: %s', $error->getMessage());
        }

        $placement = $readable ? (new Placement($this->pdo))->of($projectId, $relative, $configuration->policies) : ['boundary' => null, 'may_not_use' => []];
        [$basis, $population] = $this->basis($facts, $projectId, $directory, $extension, $role);
        $candidates = $basis === null ? [] : (new NeighbourCandidates($this->pdo))->of($projectId, $basis['directory'], $extension, $role, $relative, $basis['subtree']);
        $ranked = Neighbours::ordered(PathParts::stem($relative), $candidates);
        $neighbours = array_slice($ranked, 0, Neighbours::MAX);
        $conventions = $population === null ? [] : Conventions::shown($population['files'], $population['facts'], $role);
        $expected = self::expectedTest($relative, $basis, $role, $population);
        $test = $expected === null ? null : ['path' => $expected['path'], 'files' => $expected['files'], 'of' => $expected['of']];
        $goesWith = $readable && $configuration->historyEnabled ? $this->goesWith($facts, $projectId, $root, $relative, $basis, $directory, $test['path'] ?? null) : [];
        $gates = array_values(array_map(
            static fn(ProjectGate $gate): array => ['name' => $gate->name, 'command' => $gate->command],
            array_filter($configuration->gates, static fn(ProjectGate $gate): bool => $gate->appliesTo($relative)),
        ));

        $data = [
            'path' => $relative,
            'exists' => ProjectFile::exists($root, $relative),
            'directory' => $directory,
            'extension' => $extension,
            'role' => $role,
            'placement' => $placement,
            'basis' => $basis,
            'neighbours' => $neighbours,
            'conventions' => $conventions,
            'test' => $test,
            'goes_with' => $goesWith,
            'gates' => $gates,
            'notes' => $this->notes($projectId, $neighbours, $placement['boundary']),
            'signature' => $this->signature($placement, $conventions, $gates, $expected['pattern'] ?? null, $goesWith),
        ];

        return ResultFactory::analysis(
            $projectId,
            $project['active_scan_id'],
            sprintf('New file in %s: %d conventions, %d gates.', $placement['boundary'] ?? ($directory === '' ? '.' : $directory), count($conventions), count($gates)),
            $data,
            evidence: [],
            warnings: $warnings,
            answer: QueryCoverage::search($readable ? [] : ['configuration_unavailable'], true),
            ranked: ['neighbours' => $ranked],
            presentation: QueryCoverage::lists($data, ['neighbours' => count($candidates)]) + QueryCoverage::lists($placement, prefix: 'placement.'),
        );
    }

    /**
     * The folder the conventions come from, and its population.
     *
     * The path's own folder when it holds MIN_FILES files directly; otherwise the
     * first of the folder and its ancestors whose subtree holds that many, its
     * rows merged; none when not even the project does.
     *
     * @return array{0: array{directory: string, files: int, borrowed: bool, subtree: bool}|null, 1: array{files: int, facts: array<string, mixed>}|null}
     */
    private function basis(FolderFactsStore $facts, string $projectId, string $directory, string $extension, string $role): array
    {
        $own = $facts->of($projectId, $directory, $extension, $role);
        if ($own !== null && $own['files'] >= Conventions::MIN_FILES) {
            return [['directory' => $directory, 'files' => $own['files'], 'borrowed' => false, 'subtree' => false], $own];
        }
        for ($candidate = $directory;; $candidate = PathParts::directory($candidate)) {
            $population = SubtreeFacts::merge($facts->under($projectId, $candidate, $extension, $role));
            if ($population['files'] >= Conventions::MIN_FILES) {
                return [['directory' => $candidate, 'files' => $population['files'], 'borrowed' => true, 'subtree' => true], $population];
            }
            if ($candidate === '') {
                return [null, null];
            }
        }
    }

    /**
     * Whether `$path` names the project root itself, `.` and `..` segments included.
     *
     * Read lexically, so `.`, `./` and `src/..` are refused as the directory they
     * name. A path that climbs out of the root is not the root, and is left to
     * {@see ProjectRelativePath} to refuse as outside the project.
     */
    private static function namesTheRoot(string $root, string $path): bool
    {
        $normalised = trim(str_replace('\\', '/', $path));
        if ($normalised === $root || str_starts_with($normalised, $root . '/')) {
            $normalised = substr($normalised, strlen($root));
        } elseif (str_starts_with($normalised, '/')) {
            return false;
        }
        $depth = 0;
        foreach (explode('/', $normalised) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            $depth += $segment === '..' ? -1 : 1;
            if ($depth < 0) {
                return false;
            }
        }

        return $depth === 0;
    }

    /**
     * Where the new file's test goes, when three in five of the population have theirs by one pattern.
     *
     * Only a source file has one, and only when the pattern says where it goes for
     * this file: a pattern borrowed from beyond the path's own folder that names a
     * literal test folder would put the test beside another folder's tests, which
     * is a guess, so only a `<dir>` pattern survives the borrowing.
     *
     * @param array{directory: string, files: int, borrowed: bool, subtree: bool}|null $basis
     * @param array{files: int, facts: array<string, mixed>}|null $population
     * @return array{path: string, files: int, of: int, pattern: string}|null
     */
    private static function expectedTest(string $relative, ?array $basis, string $role, ?array $population): ?array
    {
        $testPath = $population['facts']['test_path'] ?? null;
        if ($role !== 'source' || $basis === null || $population === null || $population['files'] < Conventions::MIN_FILES || !is_array($testPath) || !is_string($testPath['pattern'] ?? null) || !is_int($testPath['files'] ?? null)) {
            return null;
        }
        if ($testPath['files'] * SupportThreshold::TEST_SHARE_DENOMINATOR < $population['files'] * SupportThreshold::TEST_SHARE_NUMERATOR || ($basis['borrowed'] && !str_contains($testPath['pattern'], '<dir>'))) {
            return null;
        }
        $test = TestPathPattern::apply($testPath['pattern'], $relative);

        return $test === $relative ? null : ['path' => $test, 'files' => $testPath['files'], 'of' => $population['files'], 'pattern' => $testPath['pattern']];
    }

    /**
     * The files that nearly always change when a file is added to the folder, most commits first.
     *
     * A companion is named from four in five of the additions, though more are
     * stored, so the bar can move without a rescan. The folder's own companions
     * come first, the basis folder's when it has none. A companion whose file is
     * gone is left out, so the brief never names a path that no longer exists,
     * and so is the expected test, which has its own line.
     *
     * @param array{directory: string, files: int, borrowed: bool, subtree: bool}|null $basis
     * @return list<array{path: string, commits: int, of: int}>
     */
    private function goesWith(FolderFactsStore $facts, string $projectId, string $root, string $relative, ?array $basis, string $directory, ?string $test): array
    {
        $companions = $facts->companionsOf($projectId, $directory);
        if ($companions === [] && $basis !== null && $basis['directory'] !== $directory) {
            $companions = $facts->companionsOf($projectId, $basis['directory']);
        }
        $companions = array_filter($companions, static fn(array $c): bool => $c['commits'] * SupportThreshold::COMPANION_SHARE_DENOMINATOR >= $c['of'] * SupportThreshold::COMPANION_SHARE_NUMERATOR);
        usort($companions, static fn(array $a, array $b): int => [$b['commits'], $a['path']] <=> [$a['commits'], $b['path']]);
        $goesWith = [];
        foreach (array_slice($companions, 0, self::MAX_COMPANIONS_CHECKED) as $companion) {
            if ($companion['path'] !== $relative && $companion['path'] !== $test && ProjectFile::exists($root, $companion['path'])) {
                $goesWith[] = ['path' => $companion['path'], 'commits' => $companion['commits'], 'of' => $companion['of']];
            }
        }

        return $goesWith;
    }

    /**
     * How many notes sit on the components the neighbours declare and on the boundary.
     *
     * @param list<string> $neighbours
     */
    private function notes(string $projectId, array $neighbours, ?string $boundary): int
    {
        $marks = implode(',', array_fill(0, max(count($neighbours), 1), '?'));
        $statement = $this->pdo->prepare(
            "SELECT COUNT(*) FROM annotations a WHERE a.project_id = ? AND (a.value <> '' OR a.kind = 'check') AND (
                a.canonical_name IN (SELECT n.canonical_name FROM nodes n JOIN files f ON f.id = n.file_id WHERE f.project_id = ? AND f.relative_path IN ($marks))
                OR a.canonical_name = ?)",
        );
        $statement->execute([$projectId, $projectId, ...($neighbours === [] ? [''] : $neighbours), $boundary ?? '']);

        return (int) $statement->fetchColumn();
    }

    /**
     * A hash of what the brief says that counts and neighbours do not change.
     *
     * Gates count by name and command, conventions by id and text, the expected
     * test by its pattern, so a moved suffix or a changed command is a change.
     * The `lines` convention is left out: its text is numbers that move with
     * every file added.
     *
     * @param array{boundary: ?string, may_not_use: list<string>} $placement
     * @param list<array{id: string, text: string}> $conventions
     * @param list<array{name: string, command: string}> $gates
     * @param list<array{path: string}> $goesWith
     */
    private function signature(array $placement, array $conventions, array $gates, ?string $testPattern, array $goesWith): string
    {
        return hash('sha256', json_encode([
            $placement,
            array_map(static fn(array $convention): array => [$convention['id'], $convention['text']], array_values(array_filter($conventions, static fn(array $convention): bool => $convention['id'] !== 'lines'))),
            array_map(static fn(array $gate): array => [$gate['name'], $gate['command']], $gates),
            $testPattern,
            array_column($goesWith, 'path'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }
}
