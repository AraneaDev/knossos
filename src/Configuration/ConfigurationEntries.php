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
     * `$before`: a suppression or an ignore more, unless one before already
     * covered it; a rule gone, or one that forbids less; a boundary that a
     * rule names standing for another place, which the rule then no longer
     * covers.
     *
     * @param list<mixed> $before
     * @param list<mixed> $after
     * @param list<mixed> $rules the policies, for a boundary
     */
    public static function looser(string $setting, array $before, array $after, array $rules = []): bool
    {
        if ($setting === 'policies') {
            return self::rulesLoosened($before, $after);
        }
        if ($setting === 'boundaries') {
            return self::ruledPlaceMoved($before, $after, $rules);
        }
        if ($setting === 'ignores') {
            $readAgain = static fn(mixed $pattern): bool => str_starts_with((string) $pattern, '!');

            return self::uncovered(array_filter($after, static fn(mixed $pattern): bool => !$readAgain($pattern)), $before, self::ignoreCovers(...))
                || array_filter(self::missing($before, $after), $readAgain) !== [];
        }

        return str_ends_with($setting, '_suppressions') && self::uncovered($after, $before, self::suppressionCovers(...));
    }

    /**
     * Whether an entry of `$after` puts aside what none of `$before` did.
     *
     * @param array<mixed> $after
     * @param list<mixed> $before
     * @param callable(mixed, mixed): bool $covers whether the first puts aside all the second does
     */
    private static function uncovered(array $after, array $before, callable $covers): bool
    {
        foreach ($after as $entry) {
            if (array_filter($before, static fn(mixed $old): bool => $covers($old, $entry)) === []) {
                return true;
            }
        }

        return false;
    }

    /** Whether the ignore `$old` leaves out all that `$new` does: the same pattern, or a folder it lies in. */
    private static function ignoreCovers(mixed $old, mixed $new): bool
    {
        return $old === $new || (strpbrk((string) $old, '*?[!') === false && str_starts_with((string) $new, rtrim((string) $old, '/') . '/'));
    }

    /**
     * Whether the suppression `$old` puts aside all that `$new` does. The
     * reason is no part of it: saying why lets nothing more through.
     */
    private static function suppressionCovers(mixed $old, mixed $new): bool
    {
        $old = is_array($old) ? $old : ['component' => $old];
        $new = is_array($new) ? $new : ['component' => $new];
        $name = (string) ($old['component'] ?? '');
        $sameName = $name === ($new['component'] ?? '') || (str_ends_with($name, '*') && str_starts_with((string) ($new['component'] ?? ''), substr($name, 0, -1)));

        return $sameName
            && ($old['code'] ?? null) === ($new['code'] ?? null)
            && ($old['rule'] ?? null) === ($new['rule'] ?? null)
            && (($old['path'] ?? '') === '' || $old['path'] === ($new['path'] ?? ''));
    }

    /**
     * Whether a boundary one of `$rules` names stands for another place than before.
     *
     * @param list<mixed> $before
     * @param list<mixed> $after
     * @param list<mixed> $rules
     */
    private static function ruledPlaceMoved(array $before, array $after, array $rules): bool
    {
        $named = [];
        foreach ($rules as $rule) {
            $named = [...$named, $rule['from_boundary'] ?? '', ...($rule['deny_targets'] ?? []), ...($rule['allow_targets'] ?? [])];
        }
        $places = static fn(array $entries): array => array_map(
            static fn(array $entry): string => json_encode([$entry['name'] ?? '', $entry['path_prefix'] ?? '', $entry['namespace_prefix'] ?? ''], JSON_THROW_ON_ERROR),
            array_filter($entries, static fn(mixed $entry): bool => is_array($entry) && in_array($entry['name'] ?? '', $named, true)),
        );

        return array_diff($places($before), $places($after)) !== [];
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
