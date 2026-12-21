<?php

declare(strict_types=1);

namespace Knossos\Git;

use InvalidArgumentException;
use Knossos\Configuration\ProjectConfiguration;
use Knossos\Discovery\FilesystemContentReader;
use Knossos\Discovery\GitIgnoreRules;
use Knossos\Discovery\IgnoreMatcher;
use Knossos\Discovery\SourceClassifier;
use Knossos\Query\RequestBudget;
use RuntimeException;

/** A single bounded traversal of a captured revision, in child-before-parent order. */
final class HistoryReader
{
    private const MARKER = "H\x1f";
    private const MAX_COUPLING_FILES = 50;
    private const ATTRIBUTES = ['linguist-generated', 'generated'];
    private readonly GitProcessRunnerInterface $runner;
    private readonly int $chunkMs;
    private readonly int $bytes;
    private int $deadline;
    private int $next;

    /** @var array<string,array<string|int,int>> Modified paths still present in Git's whitespace-insensitive numstat. */
    private array $substantive = [];

    /** @var list<string> */
    private array $reasons = [];

    /** Resume only the identical root, range, cutoff, filters and shallow boundary. */
    public function __construct(
        private readonly ProjectConfiguration $configuration = new ProjectConfiguration(),
        int $sourceFiles = 0,
        ?GitProcessRunnerInterface $runner = null,
        private readonly int $offset = 0,
        private readonly bool $preserveContinuity = false,
    ) {
        $limits = ProjectConfiguration::historyLimits($sourceFiles);
        $this->chunkMs = $limits['chunk_ms'];
        $this->bytes = $limits['subprocess_bytes'];
        $this->runner = $runner ?? new GitProcessRunner($this->bytes);
        $this->next = $offset;
    }

    /**
     * Coverage limitations after exhausting read().
     *
     * @return list<string>
     */
    public function reasons(): array
    {
        return $this->reasons;
    }

    /** Next raw commit offset, including commits entirely excluded by filters. */
    public function offset(): int
    {
        return $this->next;
    }

    /**
     * A staging writer must save the offset with the corresponding records.
     * Failure reasons deliberately exclude subprocess diagnostics, which may
     * contain raw identities or absolute paths.
     *
     * @return iterable<HistoryRecord>
     */
    public function read(string $root, string $head, ?string $base, int $since, RequestBudget $budget): iterable
    {
        $this->reasons = [];
        $this->next = $this->offset;
        if (!$this->configuration->historyEnabled) {
            $this->reasons[] = 'disabled';
            return;
        }

        try {
            if (!HistoryRecord::validId($head) || ($base !== null && !HistoryRecord::validId($base)) || $this->offset < 0 || $since < 0) {
                throw new RuntimeException('Invalid history range.');
            }
            $this->deadline = hrtime(true) + $this->chunkMs * 1_000_000;
            $root = realpath($root) ?: throw new RuntimeException('Missing worktree.');
            $shallow = trim($this->git($root, $budget, ['rev-parse', '--is-shallow-repository']));
            $boundaries = [];
            if ($shallow === 'true') {
                $file = rtrim($this->git($root, $budget, ['rev-parse', '--path-format=absolute', '--git-path', 'shallow']), "\n");
                $boundaries = self::boundaries($file, $this->bytes);
                $this->reasons[] = 'shallow';
            } elseif ($shallow !== 'false') {
                throw new RuntimeException('Unknown shallow boundary.');
            }
            [$matcher, $ignores] = $this->filters($root, $budget);
            $range = $base === null ? $head : $base . '..' . $head;
            // A new batch may have older, still-live parents in the published
            // prefix. A rebuild only needs transitions up to its last live row.
            $last = $this->preserveContinuity && $base === null && $since > 0
                ? $this->lastInWindow($root, $head, $since, $budget) : null;
            if ($last === '') {
                return;
            }
            $window = $this->preserveContinuity ? [] : ['--since-as-filter=' . gmdate('Y-m-d\TH:i:s\Z', $since)];
            $verify = fn(string $id): string => $this->git($root, $budget, [
                'show', '--relative', '--no-ext-diff', '--no-textconv', '--no-notes', '--no-color', '--no-decorate',
                '--format=%H', '-z', '--raw', '--no-abbrev', '--find-renames', '--find-copies-harder', '--find-copies', $id, '--', '.',
            ]);
            // Index pages must also fit a whitespace comparison and writes.
            $limit = $this->preserveContinuity ? 64 : 128;
            while (true) {
                [$size, $done] = $this->pageLimit($root, $range, $window, $boundaries, $last, $limit, $budget);
                if ($size === 0) {
                    ++$this->next;
                    if ($done) {
                        return;
                    }
                    continue;
                }
                $requested = $size;
                $page = $this->page($root, $range, $window, $size, $budget);
                if ($size < $requested) {
                    $limit = $size;
                    $done = false;
                }
                $included = $this->included($root, $page, $matcher, $ignores, $budget);
                if ($this->preserveContinuity) {
                    $this->substantive = $this->compare($root, $page, $included, $since, $budget);
                }
                foreach ($page as $record) {
                    $this->remaining($budget);
                    // Verify only the next record so earlier writes survive a timeout.
                    if ($this->preserveContinuity) {
                        $record = $record->verified($verify);
                    }
                    ++$this->next;
                    // Git emits a synthetic add for every file at a shallow root.
                    if (isset($boundaries[$record->commitId])) {
                        continue;
                    }
                    $filtered = $record->filtered($included);
                    if ($record->timestamp < $since) {
                        $filtered = $filtered->transitions();
                    }
                    if ($filtered->changes !== []) {
                        yield $filtered;
                    }
                }
                if ($done || count($page) < $size) {
                    return;
                }
            }
        } catch (GitTimeout|GitOutputLimitExceeded) {
            $this->reasons[] = 'capped';
        } catch (RuntimeException|InvalidArgumentException) {
            $this->reasons[] = 'unreadable';
        }
    }

    /** Classify only after filtering. Adds, renames and lifetime boundaries are substantive.
     * @param array{path:string,kind:string} $change
     */
    public function classification(HistoryRecord $record, array $change): int
    {
        if (count($record->changes) > self::MAX_COUPLING_FILES) {
            return CouplingIndex::BULK;
        }
        if ($change['kind'] !== 'M') {
            return CouplingIndex::ELIGIBLE;
        }
        if (!isset($this->substantive[$record->commitId])) {
            return CouplingIndex::UNCLASSIFIED;
        }
        return $this->substantive[$record->commitId][$change['path']] ?? CouplingIndex::FORMATTING;
    }

    /**
     * Compare at most one raw page of non-bulk revisions, with no patch or
     * source output. Unlike --name-only, numstat omits unchanged text under
     * -w. Trust absence only in a complete response for the expected ids.
     * @param list<HistoryRecord> $page
     * @param array<string|int,true> $included
     * @return array<string,array<string|int,int>>
     */
    private function compare(string $root, array $page, array $included, int $since, RequestBudget $budget): array
    {
        $ids = [];
        foreach ($page as $record) {
            if ($record->timestamp >= $since) {
                $filtered = $record->filtered($included);
                if (count($filtered->changes) <= self::MAX_COUPLING_FILES && in_array('M', array_column($filtered->changes, 'kind'), true)) {
                    $ids[$record->commitId] = true;
                }
            }
        }
        if (!$ids) {
            return [];
        }
        try {
            // Give the first page two thirds of the remaining read budget.
            // Later pages can resume with that allowance in a new chunk.
            $share = $this->next === $this->offset ? 2 : 1;
            $comparison = RequestBudget::start(intdiv($share * $this->remaining($budget), 3), static fn(): int => hrtime(true));
            $out = $this->git($root, $comparison, [
                'show', '--relative', '--no-ext-diff', '--no-textconv', '--no-notes', '--no-color', '--no-decorate',
                '--format=%x00H%x1f%H', '-z', '--numstat', '-w', '--no-renames', ...array_keys($ids), '--', '.',
            ]);
        } catch (RuntimeException $error) {
            // Checkpoint completed pages and retry this page with a fresh
            // allowance. A first-page timeout must still permit progress.
            if ($error instanceof GitTimeout && $this->next > $this->offset) {
                throw $error;
            }
            return [];
        }
        // An empty numstat has only the header's newline. Restore the
        // NUL framing expected by GitLogRecords, including the final id.
        // Every nonempty numstat token starts with a count or '-'.
        $out = str_replace("\0\n\0", "\0\0", $out);
        if (str_ends_with($out, "\0\n")) {
            $out = substr($out, 0, -1);
        }
        if (!str_starts_with($out, "\0" . self::MARKER) || !str_ends_with($out, "\0")) {
            return [];
        }
        $changes = [];
        foreach (GitLogRecords::parse($out, self::MARKER) as $entry) {
            $id = $entry['fields'][0];
            if (!isset($ids[$id]) || isset($changes[$id])) {
                return [];
            }
            $changes[$id] = [];
            foreach ($entry['paths'] as $line) {
                $this->remaining($budget);
                if (!preg_match('/^(\d+|-)\t(\d+|-)\t(.+)$/sD', $line, $match)) {
                    return [];
                }
                $changes[$id][$match[3]] = $match[1] === '-' ? CouplingIndex::UNCLASSIFIED : CouplingIndex::ELIGIBLE;
            }
        }
        return count($changes) === count($ids) ? $changes : [];
    }

    /** Read the same bounded shallow set for identity checks and diff exclusion.
     * @return array<string,true>
     */
    public static function boundaries(string $file, int $bytes): array
    {
        if (!is_file($file) || realpath($file) !== $file) {
            throw new RuntimeException('Invalid shallow file.');
        }
        $content = (new FilesystemContentReader())->read($file, $bytes);
        if ($content->oversized) {
            throw new GitOutputLimitExceeded('Shallow boundary exceeds budget.');
        }
        $result = [];
        foreach (explode("\n", trim($content->bytes ?? '')) as $id) {
            if (!HistoryRecord::validId($id)) {
                throw new RuntimeException('Invalid shallow boundary.');
            }
            $result[$id] = true;
        }
        return $result;
    }

    /**
     * Ask for a count and one id so neither output grows with history.
     * Keep the same path simplification and traversal order as the raw log.
     */
    private function lastInWindow(string $root, string $head, int $since, RequestBudget $budget): string
    {
        $range = ['--no-merges', '--full-history', '--topo-order', '--since-as-filter=' . gmdate('Y-m-d\TH:i:s\Z', $since), $head, '--', '.'];
        $count = trim($this->git($root, $budget, ['rev-list', '--count', ...$range]));
        if (!ctype_digit($count)) {
            throw new RuntimeException('Invalid history count.');
        }
        if ($count === '0') {
            return '';
        }
        $last = trim($this->git($root, $budget, ['rev-list', '--max-count=1', '--skip=' . ((int) $count - 1), ...$range]));
        if (!HistoryRecord::validId($last)) {
            throw new RuntimeException('Invalid history endpoint.');
        }
        return $last;
    }

    /**
     * Avoid requesting synthetic root diffs or any history beyond the final
     * live commit. A zero limit consumes one boundary without a raw diff.
     * @param list<string> $window
     * @param array<string,true> $boundaries
     * @return array{int,bool} raw page size and whether it ends the walk
     */
    private function pageLimit(string $root, string $range, array $window, array $boundaries, ?string $last, int $limit, RequestBudget $budget): array
    {
        if ($boundaries === [] && $last === null) {
            return [$limit, false];
        }
        $ids = $this->git($root, $budget, [
            'rev-list', '--no-merges', '--full-history', '--topo-order', ...$window,
            '--skip=' . $this->next, '--max-count=' . $limit, $range, '--', '.',
        ]);
        foreach (explode("\n", trim($ids)) as $i => $id) {
            if (isset($boundaries[$id])) {
                return [$i, $i === 0 && $id === $last];
            }
            if ($id === $last) {
                return [$i + 1, true];
            }
        }
        return [$limit, false];
    }

    /**
     * Keep all reachable sides of merges, including commits behind a parent
     * with an older timestamp. Reduce the page on an output overflow, down
     * to a single indivisible commit.
     *
     * @param list<string> $window
     * @return list<HistoryRecord>
     */
    private function page(string $root, string $range, array $window, int &$size, RequestBudget $budget): array
    {
        while (true) {
            try {
                $output = $this->git($root, $budget, [
                    'log', '--root', '--no-merges', '--full-history', '--topo-order', '--relative',
                    '--no-ext-diff', '--no-textconv', '--no-notes', '--no-color', '--no-decorate',
                    ...$window,
                    '--skip=' . $this->next, '--max-count=' . $size,
                    '--format=%x00H%x1f%H%x1f%ct%x1f%ae', '-z', '--raw', '--no-abbrev',
                    // The index rechecks unchanged sources only for modified renames.
                    '--find-renames', ...($this->preserveContinuity ? [] : ['--find-copies-harder']),
                    '--find-copies', $range, '--', '.',
                ]);
                break;
            } catch (GitOutputLimitExceeded $error) {
                if ($size === 1) {
                    throw $error;
                }
                $size = intdiv($size, 2);
            }
        }

        if ($output !== '' && (!str_starts_with($output, "\0" . self::MARKER) || !str_ends_with($output, "\0"))) {
            throw new RuntimeException('Incomplete Git history.');
        }
        $records = [];
        foreach (GitLogRecords::parse($output, self::MARKER) as $entry) {
            $this->remaining($budget);
            $records[] = HistoryRecord::decode($root, $entry['fields'], $entry['paths']);
        }
        return $records;
    }

    /** Apply exactly the ingestion filters to the ranked paths in bounded batches.
     * @param list<string> $paths
     * @return array<string|int,true>
     */
    public function excluded(string $root, array $paths, RequestBudget $budget): array
    {
        if (!$this->configuration->historyEnabled || $paths === []) {
            return array_fill_keys($paths, true);
        }
        $this->deadline = hrtime(true) + $this->chunkMs * 1_000_000;
        $unique = [];
        foreach ($paths as $path) {
            HistoryRecord::path($path);
            $unique[$path] = $path;
        }
        [$matcher, $ignores] = $this->filters($root, $budget);
        return array_diff_key(array_fill_keys($paths, true), $this->eligible($root, $unique, $matcher, $ignores, $budget));
    }

    /** Build the project and directory-specific matchers for one authorized read.
     * @return array{IgnoreMatcher, GitIgnoreRules}
     */
    private function filters(string $root, RequestBudget $budget): array
    {
        [$roots] = $this->listing($root, $budget);
        $matcher = new IgnoreMatcher($this->configuration->ignores, static fn(string $dir): bool => isset($roots[$dir]));
        $ignores = new GitIgnoreRules(fn(string $dir): ?string => $this->contents($root . ($dir === '' ? '' : '/' . $dir) . '/.gitignore'));
        return [$matcher, $ignores];
    }

    /**
     * Ask Git once per distinct candidate per page, bounding argv and
     * attribute output independently of the size of the log.
     *
     * @param list<HistoryRecord> $page
     * @return array<string|int, true>
     */
    private function included(string $root, array $page, IgnoreMatcher $matcher, GitIgnoreRules $ignores, RequestBudget $budget): array
    {
        $paths = [];
        foreach ($page as $record) {
            foreach ($record->changes as $change) {
                $paths[$change['path']] = $change['path'];
                if ($change['from'] !== null) {
                    $paths[$change['from']] = $change['from'];
                }
            }
        }

        return $this->eligible($root, $paths, $matcher, $ignores, $budget);
    }

    /** Bound both argv and output while sharing each attribute lookup across components.
     * @param array<string|int,string> $paths
     * @return array<string|int,true>
     */
    private function eligible(string $root, array $paths, IgnoreMatcher $matcher, GitIgnoreRules $ignores, RequestBudget $budget): array
    {
        $included = $batch = [];
        $bytes = 0;
        foreach ($paths as $path) {
            $this->remaining($budget);
            if ($matcher->matchesWithAncestors($path) || $ignores->ignoresWithAncestors($path, false)) {
                continue;
            }
            $bytes += strlen($path) + 64;
            if ($bytes > 48_000 && $batch !== []) {
                $included += $this->attributes($root, $batch, $budget);
                $bytes = strlen($path) + 64;
                $batch = [];
            }
            $batch[] = $path;
        }
        return $batch === [] ? $included : $included + $this->attributes($root, $batch, $budget);
    }

    /**
     * Validate the complete NUL-framed response before admitting any path.
     *
     * @param list<string> $paths
     * @return array<string|int, true>
     */
    private function attributes(string $root, array $paths, RequestBudget $budget): array
    {
        $tokens = explode("\0", $this->git($root, $budget, ['check-attr', '-z', ...self::ATTRIBUTES, '--', ...$paths]));
        $included = [];
        $i = 0;
        foreach ($paths as $path) {
            $generated = false;
            foreach (self::ATTRIBUTES as $attribute) {
                if (count($tokens) < $i + 3 || $tokens[$i] !== $path || $tokens[$i + 1] !== $attribute) {
                    throw new RuntimeException('Invalid Git attribute response.');
                }
                $value = strtolower($tokens[$i + 2]);
                $i += 3;
                $generated = $generated || in_array($value, ['set', 'true', 'yes', 'on', '1'], true);
            }
            if (!$generated) {
                $included[$path] = true;
            }
        }
        if (count($tokens) !== $i + 1 || $tokens[$i] !== '') {
            throw new RuntimeException('Incomplete Git attribute response.');
        }

        return $included;
    }

    /**
     * Recompute before publication and reuse. Git falls back to the index
     * for absent worktree attributes, so include stage ids as well as local
     * edits and untracked rule files. Propagate failures to prevent reuse.
     */
    public function fingerprint(string $root, RequestBudget $budget): string
    {
        return $this->configuration->historyFingerprint(function () use ($root, $budget): string {
            $this->deadline = hrtime(true) + $this->chunkMs * 1_000_000;
            $root = realpath($root) ?: throw new RuntimeException('Missing worktree.');
            $paths = explode("\n", $this->git($root, $budget, ['rev-parse', '--path-format=absolute', '--show-toplevel', '--git-common-dir']));
            if (count($paths) !== 3 || !str_starts_with($root . '/', $paths[0] . '/') || !str_starts_with($paths[1], '/')) {
                throw new RuntimeException('Invalid worktree paths.');
            }
            $files = [$paths[1] . '/info/attributes'];
            $patterns = ['*.gitattributes', '*.gitignore'];
            $prefix = '';
            for ($dir = $root; $dir !== $paths[0];) {
                $dir = dirname($dir);
                $prefix .= '../';
                $patterns[] = $prefix . '.gitattributes';
            }
            [$roots, $listing] = $this->listing($root, $budget, $patterns);
            foreach ($listing as $path) {
                $files[] = str_starts_with($path, '../')
                    ? dirname($root, substr_count($path, '../')) . '/.gitattributes'
                    : $root . '/' . $path;
            }
            $hash = hash_init('sha256');
            $ignoreCase = $this->git($root, $budget, ['config', '--type=bool', '--default=false', '--get', 'core.ignoreCase']);
            hash_update($hash, $ignoreCase . "\0" . implode("\0", array_keys($roots)) . "\0\0" . implode("\0", array_keys($listing)));
            foreach ($files as $file) {
                $this->remaining($budget);
                $contents = $this->contents($file);
                hash_update($hash, "\0" . ($contents === null ? '-' : hash('sha256', $contents)));
            }
            return hash_final($hash);
        });
    }

    /**
     * Ask Git for candidate manifests, including untracked ones. Omit
     * dependency trees using the non-overridable exclusions from discovery.
     * Keep the same byte ceiling as history pages, even in wide worktrees.
     * Only fingerprinting needs the additional attribute and ignore files.
     *
     * @param list<string> $patterns
     * @return array{array<string|int, true>, array<string, string>}
     */
    private function listing(string $root, RequestBudget $budget, array $patterns = []): array
    {
        $rules = (new IgnoreMatcher([]))->workerRules();
        $args = [
            'ls-files', '-z', '--stage', '--cached', '--others', '--',
            ':(icase)*composer.json', ':(icase)*package.json', ':(icase)*cargo.toml',
            ':(icase)*pyproject.toml', ':(icase)*requirements*.txt',
            ':(icase)*tsconfig*.json', ':(icase)*jsconfig*.json', ...$patterns,
        ];
        foreach ($rules['segments'] as $segment) {
            $args[] = ':(exclude,glob)**/' . $segment . '/**';
        }

        clearstatcache(true);
        $roots = $filters = [];
        foreach (explode("\0", $this->git($root, $budget, $args)) as $entry) {
            $this->remaining($budget);
            $path = preg_replace('/^[0-7]{6} [a-f0-9]+ [0-3]\t/', '', $entry);
            if ($path === null || $path === '') {
                continue;
            }
            $name = basename($path);
            if (in_array($name, ['.gitignore', '.gitattributes'], true)) {
                $filters[$entry] = $path;
                continue;
            }
            // An unstaged deletion still appears in the index. Match the
            // live directory listing used by TreeWalker, without following
            // symlink directories or inspecting the contents of manifests.
            $directory = dirname($path);
            if ($directory !== '.' && SourceClassifier::isManifest($name)
                && realpath($root . '/' . $directory) === $root . '/' . $directory
                && @lstat($root . '/' . $path) !== false) {
                $roots[$directory] = true;
            }
        }
        ksort($roots, SORT_STRING);
        ksort($filters, SORT_STRING);
        return [$roots, $filters];
    }

    /** Read regular filter files only, refusing indirection and partial reads. */
    private function contents(string $path): ?string
    {
        if (!is_file($path) || realpath($path) !== $path) {
            return null;
        }
        $file = (new FilesystemContentReader())->read($path, $this->bytes);
        if ($file->oversized) {
            throw new GitOutputLimitExceeded('History rules exceed budget.');
        }
        return $file->bytes ?? throw new RuntimeException('Unreadable history rules.');
    }

    /**
     * Run a hardened Git command with repository-independent attributes.
     *
     * @param non-empty-list<string> $args
     */
    private function git(string $root, RequestBudget $budget, array $args): string
    {
        $ms = $this->remaining($budget);
        $git = GitCommand::checked($root, $ms);
        // Only the filter listing needs expansion of its fixed globs.
        if ($args[0] === 'ls-files') {
            $git[] = '--no-literal-pathspecs';
        }
        return $this->runner->run([
            ...$git, '--no-replace-objects', '-c', 'core.attributesFile=/dev/null', ...$args,
        ], $ms, 'history');
    }

    /** Bound every subprocess by both the caller and the tier's chunk. */
    private function remaining(RequestBudget $budget): int
    {
        $ms = min($budget->waitMs(), GitTimeout::remaining($this->deadline, hrtime(true)));
        if ($ms < 1) {
            throw new GitTimeout('History budget spent.');
        }
        return $ms;
    }
}
