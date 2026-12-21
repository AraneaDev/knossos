<?php

declare(strict_types=1);

namespace Knossos\Git;

use Knossos\Scanner\Protocol\RelativePath;
use RuntimeException;

/**
 * One non-merge commit's private sidecar projection. A rename counts once,
 * at its destination. Only a non-null from permits walking into an old name.
 *
 * @phpstan-type Change array{path: string, kind: string, from: ?string}
 */
final readonly class HistoryRecord
{
    /** @param list<Change> $changes */
    private function __construct(
        public string $commitId,
        public int $timestamp,
        public string $authorKey,
        public array $changes,
    ) {}

    /**
     * Decode --raw -z data. Blob ids are needed only while disambiguating
     * competing sources and destinations. Discard them and the raw email
     * before handing any record to a consumer.
     *
     * @param list<string> $fields
     * @param list<string> $tokens
     * @param null|callable(string):string $verify Full copy search for one commit
     */
    public static function decode(string $root, array $fields, array $tokens, ?callable $verify = null): self
    {
        if (count($fields) !== 3 || !self::validId($fields[0]) || !ctype_digit($fields[1]) || (string) (int) $fields[1] !== $fields[1]) {
            throw new RuntimeException('Invalid history header.');
        }
        $entries = [];
        $sources = $before = $after = [];
        for ($i = 0; $i < count($tokens); ++$i) {
            if (preg_match('/^:[0-7]{6} [0-7]{6} ([a-f0-9]+) ([a-f0-9]+) ([ADMT]|[RC][0-9]{3})$/D', $tokens[$i], $match) !== 1
                || !self::validId($match[1]) || !self::validId($match[2])) {
                throw new RuntimeException('Invalid history status.');
            }
            [, $old, $new, $status] = $match;
            $kind = $status[0];
            $from = null;
            if ($kind === 'R' || $kind === 'C') {
                $from = self::path($tokens[++$i] ?? '');
                $sources[$from] = ($sources[$from] ?? 0) + 1;
            }
            $path = self::path($tokens[++$i] ?? '');
            $before[$old] = ($before[$old] ?? 0) + 1;
            $after[$new] = ($after[$new] ?? 0) + 1;
            $entries[] = [$path, $kind, $from, $old, $new];
        }

        $confirmed = null;
        $changes = [];
        foreach ($entries as [$path, $kind, $from, $old, $new]) {
            // An unchanged template can be a better match than a deleted
            // file. Follow an edited move only when both searches agree.
            $disputed = false;
            if ($kind === 'R' && $old !== $new && $verify !== null) {
                $confirmed ??= self::renameSources($root, $fields, $verify($fields[0]));
                $disputed = ($confirmed[$path] ?? null) !== $from;
            }
            if ($kind === 'R' && $from !== null && ($disputed || $sources[$from] !== 1 || $before[$old] !== 1 || $after[$new] !== 1)) {
                $changes[$from] = ['path' => $from, 'kind' => 'D', 'from' => null];
                $kind = 'A';
            }
            $changes[$path] = ['path' => $path, 'kind' => $kind, 'from' => $kind === 'R' ? $from : null];
        }

        return new self($fields[0], (int) $fields[1], hash('sha256', $root . "\0" . $fields[2]), array_values($changes));
    }

    /**
     * Validate the single-commit response and apply the same ambiguity rules.
     * @param list<string> $fields
     * @return array<string|int,?string>
     */
    private static function renameSources(string $root, array $fields, string $output): array
    {
        $prefix = $fields[0] . "\0\n";
        if (!str_starts_with($output, $prefix) || !str_ends_with($output, "\0")) {
            throw new RuntimeException('Invalid rename comparison.');
        }
        $record = self::decode($root, $fields, explode("\0", substr($output, strlen($prefix), -1)));
        return array_column($record->changes, 'from', 'path');
    }

    /**
     * Crossing the filter boundary is a deletion or a fresh addition.
     *
     * @param array<string|int, true> $included
     */
    public function filtered(array $included): self
    {
        $changes = [];
        foreach ($this->changes as $change) {
            $from = $change['from'];
            if (isset($included[$change['path']])) {
                if ($from !== null && !isset($included[$from])) {
                    $change = ['path' => $change['path'], 'kind' => 'A', 'from' => null];
                }
                $changes[] = $change;
            } elseif ($from !== null && isset($included[$from])) {
                $changes[] = ['path' => $from, 'kind' => 'D', 'from' => null];
            }
        }

        return new self($this->commitId, $this->timestamp, $this->authorKey, $changes);
    }

    /** An expired change can close or redirect a lifetime, but cannot add activity. */
    public function transitions(): self
    {
        $changes = array_filter($this->changes, static fn(array $change): bool => in_array($change['kind'], ['A', 'D', 'C', 'R'], true));
        return new self($this->commitId, $this->timestamp, '', array_values($changes));
    }

    /** Accept only complete Git SHA-1 or SHA-256 object names. */
    public static function validId(string $id): bool
    {
        return preg_match('/^(?:[a-f0-9]{40}|[a-f0-9]{64})$/D', $id) === 1;
    }

    /** The NUL-framed sidecar preserves tabs and line breaks verbatim, outside graph ids. */
    public static function path(string $path): string
    {
        RelativePath::assertValid(str_replace(["\t", "\r", "\n"], '_', $path), 'Git path');
        return $path;
    }
}
