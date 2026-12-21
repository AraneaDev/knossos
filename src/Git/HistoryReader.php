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
use Knossos\Scanner\Protocol\RelativePath;
use RuntimeException;

/** A single bounded traversal of a captured revision, in child-before-parent order. */
final class HistoryReader
{
    private const MARKER = "H\x1f";
    private const ATTRIBUTES = ['linguist-generated', 'generated'];
    private readonly GitProcessRunnerInterface $runner;
    private readonly int $chunkMs;
    private readonly int $bytes;
    private int $deadline;
    private int $next;

    /** @var list<string> */
    private array $reasons = [];

    /** Resume only the identical root, range, cutoff, filters and shallow boundary. */
    public function __construct(
        private readonly ProjectConfiguration $configuration = new ProjectConfiguration(),
        int $sourceFiles = 0,
        ?GitProcessRunnerInterface $runner = null,
        private readonly int $offset = 0,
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
            if ($shallow === 'true') {
                $this->reasons[] = 'shallow';
            } elseif ($shallow !== 'false') {
                throw new RuntimeException('Unknown shallow boundary.');
            }
            [$matcher, $ignores] = $this->filters($root, $budget);
            $range = $base === null ? $head : $base . '..' . $head;
            $size = 128;
            do {
                $page = $this->page($root, $range, $since, $size, $budget);
                $included = $this->included($root, $page, $matcher, $ignores, $budget);
                foreach ($page as $record) {
                    $this->remaining($budget);
                    $filtered = $record->filtered($included);
                    ++$this->next;
                    if ($filtered->changes !== []) {
                        yield $filtered;
                    }
                }
            } while (count($page) === $size);
        } catch (GitTimeout|GitOutputLimitExceeded) {
            $this->reasons[] = 'capped';
        } catch (RuntimeException|InvalidArgumentException) {
            $this->reasons[] = 'unreadable';
        }
    }

    /**
     * Keep all reachable sides of merges, including commits behind a parent
     * with an older timestamp. Reduce the page on an output overflow, down
     * to a single indivisible commit.
     *
     * @return list<HistoryRecord>
     */
    private function page(string $root, string $range, int $since, int &$size, RequestBudget $budget): array
    {
        while (true) {
            try {
                $output = $this->git($root, $budget, [
                    'log', '--root', '--no-merges', '--full-history', '--topo-order', '--relative',
                    '--no-ext-diff', '--no-textconv', '--no-notes', '--no-color', '--no-decorate',
                    '--since-as-filter=' . gmdate('Y-m-d\TH:i:s\Z', $since),
                    '--skip=' . $this->next, '--max-count=' . $size,
                    '--format=%x00H%x1f%H%x1f%ct%x1f%ae', '-z', '--raw', '--no-abbrev',
                    '--find-renames', '--find-copies-harder', '--find-copies', $range, '--', '.',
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
            RelativePath::assertValid($path);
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
