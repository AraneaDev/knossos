<?php

declare(strict_types=1);

namespace Knossos\Query\CreationBrief;

use Knossos\Query\SessionBriefRenderer;

/**
 * Renders a creation brief as the few lines an agent reads before it writes a file.
 *
 * A line with nothing to say is left out, and an empty brief renders as the
 * empty string, so a caller can tell "no brief" from a short one. The text is
 * cut from the bottom to 14 lines and 1,200 characters; the one line about a
 * stale graph is kept through the cut, because every other line may be wrong
 * when the graph is behind. A gates line too long to survive the cut is not
 * dropped: it falls back to the gate names and where their commands are, and
 * that line is kept through the cut as well.
 */
final class CreationBriefRenderer
{
    /** Most lines a rendering has, the stale line included. */
    public const MAX_LINES = 14;

    /** Most characters a rendering has, newlines included. */
    public const MAX_CHARACTERS = 1200;

    /** Widest a wrapped `here:` line grows, not counting its label, before it continues on the next. */
    private const WRAP = 80;

    /**
     * The brief as text.
     *
     * @param array<string, mixed> $data the `data` of a creation brief envelope
     * @param array<string, mixed>|null $staleness the envelope's staleness, when it carries one
     */
    public static function lines(array $data, ?array $staleness = null): string
    {
        $gates = is_array($data['gates'] ?? null) ? $data['gates'] : [];
        $full = $gates === [] ? null : self::oneLine(sprintf('gates: %s. Run: %s', implode(' · ', array_column($gates, 'name')), implode('; ', array_column($gates, 'command'))));
        $body = array_map(self::oneLine(...), self::body($data, $full));
        if ($body === []) {
            return '';
        }
        $caution = [];
        if (($staleness['state'] ?? null) === 'stale') {
            $caution[] = sprintf(
                'Snapshot only (stale). The graph is behind (scanned %s ago): %d changed, %d added, %d deleted since the scan',
                SessionBriefRenderer::age(is_int($staleness['age_seconds'] ?? null) ? $staleness['age_seconds'] : null),
                (int) ($staleness['changed_files_since'] ?? 0),
                (int) ($staleness['added_files_since'] ?? 0),
                (int) ($staleness['deleted_files_since'] ?? 0),
            );
        }
        if (($staleness['state'] ?? null) === 'unverified') {
            $caution[] = 'Snapshot only (unverified).';
        }
        $kept = self::cut($body, $caution);
        if ($full === null || in_array($full, $kept, true)) {
            return implode("\n", [...$caution, ...$kept]);
        }
        $short = self::oneLine(sprintf('gates: %s. Commands: the "gates" list in knossos.json', implode(' · ', array_column($gates, 'name'))));
        $tail = [$short, ...$caution];

        return implode("\n", [...$caution, ...self::cut(array_map(self::oneLine(...), self::body($data, null)), $tail), $short]);
    }

    /**
     * The lines of `$body` that fit beside `$tail`: cut from the bottom to MAX_LINES and MAX_CHARACTERS in all.
     *
     * @param list<string> $body
     * @param list<string> $tail lines kept whatever the cut, after the body
     * @return list<string>
     */
    private static function cut(array $body, array $tail): array
    {
        $body = array_slice($body, 0, max(0, self::MAX_LINES - count($tail)));
        while ($body !== [] && strlen(implode("\n", [...$body, ...$tail])) > self::MAX_CHARACTERS) {
            array_pop($body);
        }

        return $body;
    }

    /**
     * The lines of the brief before any cut, none when nothing is worth saying.
     *
     * @param array<string, mixed> $data
     * @param string|null $gatesLine the gates line to place among the others, or null to leave it out
     * @return list<string>
     */
    private static function body(array $data, ?string $gatesLine): array
    {
        $parts = self::parts($data);
        if ($parts['boundary'] === null && $parts['denied'] === [] && $parts['neighbours'] === [] && $parts['conventions'] === [] && $parts['test'] === null && $parts['goes_with'] === [] && $parts['gates'] === [] && $parts['notes'] === 0) {
            return [];
        }

        $directory = (string) ($data['directory'] ?? '');
        $lines = ['knossos · new file in ' . ($parts['boundary'] ?? ($directory === '' ? '.' : $directory))];
        if ($parts['denied'] !== []) {
            $lines[] = 'may not use: ' . implode(', ', $parts['denied']);
        }
        if ($parts['neighbours'] !== []) {
            $lines[] = 'like: ' . implode(', ', $parts['neighbours']);
        }
        if ($parts['conventions'] !== []) {
            $label = self::hereLabel(is_array($data['basis'] ?? null) ? $data['basis'] : []);
            array_push($lines, ...self::wrapped($label, array_map(self::convention(...), $parts['conventions'])));
        }
        if ($parts['test'] !== null) {
            $lines[] = sprintf('test: %s (%d of %d here have theirs there)', $parts['test']['path'], (int) ($parts['test']['files'] ?? 0), (int) ($parts['test']['of'] ?? 0));
        }
        if ($parts['goes_with'] !== []) {
            $lines[] = 'goes with: ' . implode(' · ', array_map(static fn(array $entry): string => $entry['path'] . (isset($entry['commits'], $entry['of']) ? sprintf(' (%d of %d additions)', $entry['commits'], $entry['of']) : ''), $parts['goes_with']));
        }
        if ($gatesLine !== null) {
            $lines[] = $gatesLine;
        }
        if ($parts['notes'] > 0) {
            $lines[] = sprintf('notes: %d on the neighbours and the boundary (list_annotations)', $parts['notes']);
        }

        return $lines;
    }

    /**
     * The parts of the brief's data the body reads, each empty when absent or malformed.
     *
     * @param array<string, mixed> $data
     * @return array{boundary: ?string, denied: list<string>, neighbours: list<string>, conventions: array<mixed>, test: ?array<string, mixed>, goes_with: array<mixed>, gates: array<mixed>, notes: int}
     */
    private static function parts(array $data): array
    {
        $placement = is_array($data['placement'] ?? null) ? $data['placement'] : [];

        return [
            'boundary' => is_string($placement['boundary'] ?? null) ? $placement['boundary'] : null,
            'denied' => self::strings($placement['may_not_use'] ?? null),
            'neighbours' => self::strings($data['neighbours'] ?? null),
            'conventions' => is_array($data['conventions'] ?? null) ? $data['conventions'] : [],
            'test' => is_array($data['test'] ?? null) && is_string($data['test']['path'] ?? null) ? $data['test'] : null,
            'goes_with' => is_array($data['goes_with'] ?? null) ? $data['goes_with'] : [],
            'gates' => is_array($data['gates'] ?? null) ? $data['gates'] : [],
            'notes' => is_int($data['notes'] ?? null) ? $data['notes'] : 0,
        ];
    }

    /**
     * The label of the `here` line: where the conventions were learnt when that is more than the path's own folder.
     *
     * @param array<string, mixed> $basis
     */
    private static function hereLabel(array $basis): string
    {
        if (($basis['subtree'] ?? false) !== true) {
            return 'here: ';
        }
        $directory = (string) ($basis['directory'] ?? '');

        return $directory === '' ? 'here (across the project): ' : sprintf('here (across %s and below): ', $directory);
    }

    /**
     * One convention as text: its count of the population, then what it says.
     *
     * @param array<string, mixed> $convention
     */
    private static function convention(array $convention): string
    {
        $text = (string) $convention['text'];

        return $convention['id'] === 'lines' ? $text : sprintf('%d of %d %s', $convention['files'], $convention['of'], $text);
    }

    /**
     * The items joined by a dot, broken onto indented lines when one grows past WRAP characters.
     *
     * @param list<string> $items
     * @return list<string>
     */
    private static function wrapped(string $label, array $items): array
    {
        $lines = [];
        $current = $label;
        $prefix = strlen($label);
        $fresh = true;
        foreach ($items as $item) {
            if (!$fresh && strlen($current . ' · ' . $item) - $prefix > self::WRAP) {
                $lines[] = $current;
                $current = '  ';
                $prefix = 2;
                $fresh = true;
            }
            $current .= ($fresh ? '' : ' · ') . $item;
            $fresh = false;
        }
        $lines[] = $current;

        return $lines;
    }

    /**
     * The text with every control character and Unicode line break replaced by a space.
     *
     * Paths, type names, boundary names and gate commands all come from the
     * repository, and one carrying a line break would forge a line of the brief
     * the reader takes for Knossos's own. Every line passes through here, so a
     * line of the brief is always one line of the output and the 14-line cap
     * counts real lines.
     */
    private static function oneLine(string $text): string
    {
        // Matched as bytes, so a string that is not valid UTF-8 is still cleaned rather than dropped.
        return (string) preg_replace('/[\x00-\x1F\x7F]|\xC2\x85|\xE2\x80[\xA8\xA9]/', ' ', $text);
    }

    /**
     * The strings of a list, or none for anything else.
     *
     * @return list<string>
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_string')) : [];
    }
}
