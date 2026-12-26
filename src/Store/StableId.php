<?php

declare(strict_types=1);

namespace Knossos\Store;

use InvalidArgumentException;

/**
 * Content-addressed identifiers for graph rows.
 *
 * Every id is `<kind>_<sha256 of its identity parts>`, so the same component
 * scanned twice yields the same id and a rescan can reconcile against the
 * previous graph instead of replacing it. That makes the parts load-bearing:
 * changing what goes into an id, or its order, silently orphans every existing
 * row of that kind. Empty parts are rejected, because an empty string would
 * collapse distinct entities onto one id.
 */
final class StableId
{
    /** How many characters of the hash an id keeps: 96 bits, far past any chance of two alike in one database. */
    private const HASH_LENGTH = 24;

    /** An id as versions before 2.3 made it, with the whole hash. */
    private const FULL = '/\A(?:project|file|scan|symbol|edge|boundary|classification|test_finding)_[0-9a-f]{64}\z/';

    /** The tool arguments and command options that hold text, never an id. */
    private const TEXT_FIELDS = [
        'name', 'query', 'value', 'text', 'path', 'file', 'files', 'path_prefix', 'path_contains', 'namespace_prefix',
        'feature_description', 'task_description', 'task', 'backup_name', 'evidence', 'evidence_paths', 'paths',
    ];

    private function __construct() {}

    /**
     * A project's whole hash, from which the ids of its files, symbols and boundaries are made.
     *
     * Not an id: nothing stores it, and a scan makes it from the root again.
     * Hashing it rather than the project's id keeps every one of those ids
     * the start of the id earlier versions gave the same thing, so an old
     * snapshot still names what a new one does.
     */
    public static function seed(string $identity): string
    {
        return self::full('project', [$identity]);
    }

    /** An id as it is stored now: one with the whole hash is cut, anything else is returned as it is. */
    public static function short(string $id): string
    {
        return strlen($id) > 64 && preg_match(self::FULL, $id) === 1 ? substr($id, 0, self::HASH_LENGTH - 64) : $id;
    }

    /**
     * What someone typed for `$field`, with an id in it as it is stored now.
     *
     * A field that holds a name, a path or a text keeps what was typed: a
     * function called `file_` and 64 hex digits is searched by that name.
     */
    public static function typed(string $value, string $field): string
    {
        return in_array(str_replace('-', '_', $field), self::TEXT_FIELDS, true) ? $value : self::short($value);
    }

    /**
     * The arguments of a tool call, each read by {@see self::typed()}: an entry
     * of a list by the list's field, one of an object by its own.
     *
     * @param array<array-key, mixed> $arguments
     * @return array<array-key, mixed>
     */
    public static function typedAll(array $arguments, string $list = ''): array
    {
        foreach ($arguments as $key => $value) {
            $field = is_int($key) ? $list : $key;
            $arguments[$key] = match (true) {
                is_string($value) => self::typed($value, $field),
                is_array($value) => self::typedAll($value, $field),
                default => $value,
            };
        }

        return $arguments;
    }

    /**
     * A stored row with every id in it as {@see self::short()} gives it. A
     * classification's own hashes the others, so it is made again from them.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function shortRow(array $row): array
    {
        $id = $row['id'] ?? null;
        foreach ($row as $column => $value) {
            if (is_string($value) && strlen($value) > 64) {
                $row[$column] = self::short($value);
            }
        }

        if (is_string($id) && str_starts_with($id, 'classification_') && $row['id'] !== $id) {
            $row['id'] = self::classification((string) $row['project_id'], (string) $row['node_id'], (string) $row['role'], (string) $row['rule_id']);
        }

        return $row;
    }

    /** Identity is the project's canonical root path, so one checkout is one project. */
    public static function project(string $identity): string
    {
        return self::make('project', [$identity]);
    }

    /** Scoped to the project, so the same relative path in two projects stays distinct. */
    public static function file(string $projectId, string $relativePath): string
    {
        return self::make('file', [$projectId, $relativePath]);
    }

    /**
     * @param string $nonce distinguishes repeat scans of one project; scans are
     *        events rather than content, so this is deliberately not derived from the graph
     */
    public static function scan(string $projectId, string $nonce): string
    {
        return self::make('scan', [$projectId, $nonce]);
    }

    /**
     * A declared symbol: class, method, function, and so on.
     *
     * Identity is exactly (project, language, kind, canonical name) — the same
     * tuple `nodes` enforces as UNIQUE since migration 010. Adding a
     * discriminator here without widening that index would produce two ids for
     * one row and abort the scan on the constraint.
     */
    public static function symbol(
        string $projectId,
        string $language,
        string $kind,
        string $canonicalName,
    ): string {
        return self::make('symbol', [$projectId, $language, $kind, $canonicalName]);
    }

    /**
     * A relationship between two nodes.
     *
     * @param string $evidenceIdentity distinguishes several edges of the same kind
     *        between the same pair — separate call sites are separate facts
     */
    public static function edge(
        string $projectId,
        string $kind,
        string $sourceId,
        string $targetId,
        string $evidenceIdentity,
    ): string {
        return self::make('edge', [$projectId, $kind, $sourceId, $targetId, $evidenceIdentity]);
    }

    /** Includes the rule id, so two rules assigning the same role remain separately attributable. */
    public static function classification(string $projectId, string $nodeId, string $role, string $ruleId): string
    {
        return self::make('classification', [$projectId, $nodeId, $role, $ruleId]);
    }

    /**
     * Includes the sub-rule, line and message, so one double with two missing
     * members keeps two findings while a rescan of the same code keeps the ids.
     */
    public static function testFinding(string $projectId, string $nodeId, string $ruleId, string $subRule, string $line, string $message): string
    {
        return self::make('test_finding', [$projectId, $nodeId, $ruleId, $subRule, $line, $message]);
    }

    /** Includes the source, so an inferred boundary never collides with an explicitly declared one. */
    public static function boundary(string $projectId, string $name, string $source): string
    {
        return self::make('boundary', [$projectId, $name, $source]);
    }

    /**
     * Hash the identity parts into a prefixed id, rejecting an empty part.
     *
     * @param list<string> $parts
     */
    private static function make(string $prefix, array $parts): string
    {
        return self::short(self::full($prefix, $parts));
    }

    /**
     * The prefix and the whole hash of the parts.
     *
     * @param list<string> $parts
     */
    private static function full(string $prefix, array $parts): string
    {
        foreach ($parts as $part) {
            if ($part === '') {
                throw new InvalidArgumentException(sprintf('%s ID parts must not be empty.', $prefix));
            }
        }

        $payload = json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return $prefix . '_' . hash('sha256', $payload);
    }
}
