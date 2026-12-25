<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Configuration\ProjectConfigurationLoader;

/** The budgets the quality gate accepts, whoever hands them over. */
final class QualityBudgets
{
    /**
     * The rules a budget set must meet, checked without the database.
     *
     * Public so a caller can refuse a malformed set before doing any work (the
     * MCP layer runs it before refresh_if_stale rescans); qualityGate() checks
     * through this, so the rules exist once.
     *
     * @param array<mixed> $budgets @param array<mixed> $policies
     */
    public static function validate(array $budgets, array $policies): void
    {
        if ($budgets === [] || array_diff(array_keys($budgets), ProjectConfigurationLoader::BUDGET_KEYS) !== []) {
            throw new InvalidArgumentException('budgets must contain one or more supported quality limits.');
        }
        foreach ($budgets as $name => $limit) {
            if (!is_int($limit) || $limit < 0 || $limit > 100_000) {
                throw new InvalidArgumentException(sprintf('Budget %s must be an integer between 0 and 100000.', $name));
            }
        }
        if (isset($budgets['boundary_violations']) && $policies === []) {
            throw new InvalidArgumentException('policies are required when boundary_violations is budgeted.');
        }
    }
}
