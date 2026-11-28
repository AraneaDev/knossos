<?php

declare(strict_types=1);

namespace Knossos\TestFidelity\Rules;

use Knossos\TestFidelity\FindingCategory;
use Knossos\TestFidelity\FindingConfidence;
use Knossos\TestFidelity\TestFinding;

/**
 * A TypeScript call matcher lists a literal the member's declared parameter
 * type refuses (GS-15 (7)): `toHaveBeenCalledWith('eur', 10)` for
 * `post(amount: number, currency: string)` lists as many arguments as the
 * member takes, the wrong way round, so no call the member's callers can make
 * meets it. The arity rule reports it as `ARITY_MISMATCH/argument_type`, as
 * Nemesis does, once per matcher.
 *
 * The TypeScript worker's checker judges the fit and sends only what it
 * closes (`refused_arguments`): a plain literal other than `null` and
 * `undefined` (no asymmetric matcher, cast or spread) against a written
 * parameter type that names only project types and whose every part is a
 * primitive, with no part of the literal's own kind, of a member the project
 * declares with one signature and no type parameter; never an argument past
 * a rest parameter. So it is
 * definite. Another language is never judged, nor a negated or spread
 * matcher, nor a refusal past the member's parameters.
 */
final class ArgumentTypeCheck
{
    /** The sub-rule its findings carry. */
    public const SUB_RULE = 'argument_type';

    private function __construct() {}

    /** The first matcher listing literals its member's parameter types refuse, or null. */
    public static function finding(DriftPair $pair, SignatureShape $declared, string $ruleId): ?TestFinding
    {
        if (!str_starts_with($pair->target->localId, 'ts:')) {
            return null;
        }
        foreach ($pair->stub->calledWith as $matcher) {
            $refused = array_values(array_filter($matcher->refusedArguments, static fn(array $item): bool => $item['position'] <= count($declared->params)));
            if ($matcher->spread || $matcher->negated || $refused === []) {
                continue;
            }

            return $pair->finding(
                FindingCategory::ArityMismatch,
                FindingConfidence::Definite,
                $ruleId,
                self::SUB_RULE,
                sprintf(
                    '%s takes %s; the matcher lists %s there (%s)',
                    DriftText::clean($pair->stub->name),
                    implode(', ', array_map(static fn(array $item): string => $item['parameter'] . ': ' . $item['declared'], $refused)),
                    implode(', ', array_map(static fn(array $item): string => $item['argument'], $refused)),
                    $matcher->api,
                ),
                ['matcher' => $matcher->api, 'positions' => array_map(static fn(array $item): int => $item['position'], $refused)],
            );
        }

        return null;
    }
}
