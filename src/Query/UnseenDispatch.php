<?php

declare(strict_types=1);

namespace Knossos\Query;

use PDO;

/**
 * The methods code outside the graph calls, each with the stand-ins whose
 * reach reaches it: a Rust type's impl of a trait outside the project
 * ({@see ExternalTraitImpls}), an object literal handed out as a declared
 * type ({@see ObjectLiteralContracts}), an anonymous PHP class's override
 * of a vendor supertype's member ({@see AnonymousVendorOverrides}) and a PHP
 * magic method the runtime calls on an instance ({@see MagicMethods}). The
 * dispatch runs where the graph holds no edge to the method, so the method
 * is reached as its stand-in is. Beside the supertype and constructor
 * rules, this is the one list of why a method no code names counts as
 * reached. {@see UntestedQueryService} reads it
 * forward from the tests, {@see TestReachSearch} backward from a change.
 * Read once per project for the life of an instance.
 */
final class UnseenDispatch
{
    /** Ids per seeded read, well under SQLite's 999-variable floor. */
    private const CHUNK = 500;

    /** @var array<string, array<string, list<string>>> project id => {@see self::of()} */
    private array $read = [];

    /** @var array<string, array<string, list<string>>> project id => method id => stand-ins, for the ids {@see self::ofMethods()} was asked */
    private array $asked = [];

    private readonly ExternalTraitImpls $traitImpls;

    public function __construct(private readonly PDO $pdo)
    {
        $this->traitImpls = new ExternalTraitImpls($pdo);
    }

    /**
     * Each such method of the project, with its stand-ins. Read on first ask
     * and kept for the instance: for a walk over the whole project.
     *
     * @return array<string, list<string>> method id => stand-in ids
     */
    public function of(string $projectId): array
    {
        return $this->read[$projectId] ??= $this->traitImpls->of($projectId)
            + ObjectLiteralContracts::of($this->pdo, $projectId)
            + AnonymousVendorOverrides::of($this->pdo, $projectId)
            + MagicMethods::of($this->pdo, $projectId);
    }

    /**
     * The same for some nodes only, each read from its own `contains` edge
     * and kept for the instance: for a walk that meets a few nodes, which
     * must not read the whole project's edges for them.
     *
     * @param list<string> $ids
     * @return array<string, list<string>> method id => stand-in ids, for the ids that are such methods
     */
    public function ofMethods(string $projectId, array $ids, ?RequestBudget $budget = null): array
    {
        $known = $this->asked[$projectId] ?? [];
        $new = array_values(array_filter(array_unique($ids), static fn(string $id): bool => !isset($known[$id])));
        if ($new !== []) {
            $found = array_intersect_key($this->traitImpls->of($projectId, $budget), array_flip($new));
            foreach (array_chunk($new, self::CHUNK) as $chunk) {
                if ($budget !== null && $budget->stopReason() !== null) {
                    return [];
                }
                $found += $this->seeded($projectId, $chunk, $budget);
            }
            if ($budget !== null && $budget->stopReason() !== null) {
                return [];
            }
            foreach ($new as $id) {
                $known[$id] = $found[$id] ?? [];
            }
            $this->asked[$projectId] = $known;
        }

        return array_filter(array_intersect_key($known, array_flip($ids)), static fn(array $stands): bool => $stands !== []);
    }

    /**
     * The stand-ins of the methods among `$ids`, by what holds each: an
     * object literal, an anonymous PHP class, or a PHP class or enum for a
     * magic method.
     *
     * @param list<string> $ids
     * @return array<string, list<string>>
     */
    private function seeded(string $projectId, array $ids, ?RequestBudget $budget = null): array
    {
        $statement = $this->pdo->prepare(
            'SELECT e.target_id, e.source_id, h.kind, h.language, h.canonical_name, m.canonical_name FROM edges e INDEXED BY edges_project_target_idx '
            . "JOIN nodes h ON h.id = e.source_id JOIN nodes m ON m.id = e.target_id WHERE e.project_id = ? AND e.kind = 'contains' AND m.kind = 'method' "
            . 'AND e.target_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
        );
        $statement->execute([$projectId, ...$ids]);
        $objects = [];
        $anonymous = [];
        $magic = [];
        foreach ($statement->fetchAll(PDO::FETCH_NUM) as [$method, $holder, $kind, $language, $holderName, $name]) {
            if ($kind === 'object') {
                $objects[(string) $holder] = true;
            } elseif ($language === 'php' && in_array($kind, ['class', 'enum'], true)) {
                if ($kind === 'class' && str_starts_with((string) $holderName, '{anonymous}@')) {
                    $anonymous[(string) $holder] = true;
                }
                if (MagicMethods::isMagic((string) $name)) {
                    $magic[(string) $method] = [(string) $holder, (string) $name];
                }
            }
        }

        if ($budget !== null && $budget->stopReason() !== null) {
            return [];
        }
        $found = ObjectLiteralContracts::of($this->pdo, $projectId, array_map('strval', array_keys($objects)), $budget);
        if ($budget !== null && $budget->stopReason() !== null) {
            return [];
        }
        return $found + AnonymousVendorOverrides::of($this->pdo, $projectId, array_map('strval', array_keys($anonymous)), $budget)
            + MagicMethods::forMethods($this->pdo, $projectId, $magic, $budget);
    }
}
