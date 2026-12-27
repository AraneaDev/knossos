<?php

declare(strict_types=1);

namespace Knossos\Configuration;

/**
 * The entries of a list in `knossos.json`: each as a sentence a person reads,
 * and whether a change to the list lets more through a check than before.
 */
final class ConfigurationEntries
{
    private function __construct() {}

    /** One entry of the list `$setting` names, as a sentence. */
    public static function text(string $setting, mixed $entry): string
    {
        if (!is_array($entry)) {
            return (string) $entry;
        }

        return match ($setting) {
            'boundaries' => sprintf('%s is %s', $entry['name'] ?? '', $entry['path_prefix'] ?? $entry['namespace_prefix'] ?? ''),
            'policies' => self::policy($entry),
            'gates' => sprintf('%s runs %s%s', $entry['name'] ?? '', $entry['command'] ?? '', self::when(' for ', $entry['applies_to'] ?? [])),
            'diagnostic_suppressions' => self::suppression((string) ($entry['code'] ?? ''), $entry),
            'test_finding_suppressions' => self::suppression((string) ($entry['rule'] ?? ''), $entry),
            default => self::suppression((string) ($entry['component'] ?? ''), $entry),
        };
    }

    /**
     * Whether the list lets more through a check in `$after` than in
     * `$before`: a suppression or an ignore more, a rule gone, or a rule that
     * forbids less.
     *
     * @param list<mixed> $before
     * @param list<mixed> $after
     */
    public static function looser(string $setting, array $before, array $after): bool
    {
        if ($setting === 'policies') {
            return self::rulesLoosened($before, $after);
        }
        if ($setting === 'ignores') {
            $readAgain = static fn(mixed $pattern): bool => str_starts_with((string) $pattern, '!');

            return array_filter(self::missing($after, $before), static fn(mixed $pattern): bool => !$readAgain($pattern)) !== []
                || array_filter(self::missing($before, $after), $readAgain) !== [];
        }

        return str_ends_with($setting, '_suppressions') && self::missing(self::putAside($after), self::putAside($before)) !== [];
    }

    /**
     * What each suppression puts aside, without its reason: saying why, or
     * saying it otherwise, lets nothing more through.
     *
     * @param list<mixed> $entries
     * @return list<mixed>
     */
    private static function putAside(array $entries): array
    {
        return array_map(static function (mixed $entry): array {
            $entry = is_array($entry) ? $entry : ['component' => $entry];
            unset($entry['reason']);
            ksort($entry);

            return $entry;
        }, $entries);
    }

    /**
     * What `$from` holds that `$in` does not.
     *
     * @param list<mixed> $from
     * @param list<mixed> $in
     * @return list<mixed>
     */
    private static function missing(array $from, array $in): array
    {
        return array_values(array_filter($from, static fn(mixed $entry): bool => !in_array($entry, $in, true)));
    }

    /**
     * Whether the one rule that changed, or went, forbids less than before.
     *
     * @param list<mixed> $before
     * @param list<mixed> $after
     */
    private static function rulesLoosened(array $before, array $after): bool
    {
        // One entry changes at a time: the rule that went, beside the one that came in its place, if one did.
        $gone = self::missing($before, $after)[0] ?? null;
        $came = self::missing($after, $before)[0] ?? null;
        if (!is_array($gone)) {
            return false;
        }
        if (!is_array($came) || ($came['from_boundary'] ?? null) !== ($gone['from_boundary'] ?? null)) {
            return true;
        }
        $kinds = $came['edge_kinds'] ?? [];

        return array_diff($gone['deny_targets'] ?? [], $came['deny_targets'] ?? []) !== []
            || (isset($gone['allow_targets']) && (!isset($came['allow_targets']) || array_diff($came['allow_targets'], $gone['allow_targets']) !== []))
            || ($kinds !== [] && (($gone['edge_kinds'] ?? []) === [] || array_diff($gone['edge_kinds'], $kinds) !== []));
    }

    /**
     * A rule, with what it forbids or allows.
     *
     * @param array<string, mixed> $entry
     */
    private static function policy(array $entry): string
    {
        $says = [];
        if (isset($entry['deny_targets'])) {
            $says[] = 'may not use ' . implode(', ', (array) $entry['deny_targets']);
        }
        if (isset($entry['allow_targets'])) {
            $says[] = $entry['allow_targets'] === [] ? 'may use nothing else' : 'may only use ' . implode(', ', (array) $entry['allow_targets']);
        }

        return sprintf('%s %s%s', $entry['from_boundary'] ?? '', implode(' and ', $says), self::when(' by ', $entry['edge_kinds'] ?? []));
    }

    /**
     * What is put aside, where, and why.
     *
     * @param array<string, mixed> $entry
     */
    private static function suppression(string $what, array $entry): string
    {
        $path = (string) ($entry['path'] ?? '');
        $reason = (string) ($entry['reason'] ?? '');

        return $what . ($path === '' ? '' : ' in ' . $path) . ($reason === '' ? '' : ': ' . $reason);
    }

    /** `$word` and the list after it, or nothing for an empty list. */
    private static function when(string $word, mixed $list): string
    {
        return is_array($list) && $list !== [] ? $word . implode(', ', $list) : '';
    }
}
