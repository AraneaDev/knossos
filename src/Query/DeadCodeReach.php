<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Scanner\Protocol\ConfidenceRank;
use Knossos\Store\ChunkedInQuery;
use Knossos\Store\EdgeQueries;
use Knossos\Store\SharedNodeKinds;
use Knossos\Store\SnapshotFacts;
use PDO;

/**
 * The reads that show how a dead-code candidate is reached with no edge to it
 * of its own: dispatch through a method's ancestors or subtypes, an object
 * literal handed on as a value, and a container reached through its members
 * or through what its file declares.
 *
 * Split out of {@see DeadCodeAnalysis}, which owns the verdict; these are
 * the database questions that verdict needs answered. Static, taking the
 * connection, as {@see InheritanceGraph::load()} and {@see EdgeWalk::reach()} do.
 */
final class DeadCodeReach
{
    /** Bound on the walk up a declaration's `contains` chain, as {@see InheritanceGraph} bounds its ancestor walk. */
    private const MAX_CONTAINS_DEPTH = 20;

    /**
     * Resolve, for candidate methods, how dispatch could reach them without
     * leaving a direct inbound edge — in either direction of the hierarchy.
     *
     * Upwards: an ancestor of the containing type declares a same-named member,
     * so the ancestor carries the contract and the override is reached through
     * it; or the hierarchy leaves an external type whose members static
     * analysis cannot see.
     *
     * Downwards: an internal type implements or extends the containing type and
     * declares a same-named member, so this is the declaration and the
     * implementation is what call sites reach. An edge lands on the declaration
     * only when a receiver is typed as the contract; iterating an untyped array
     * of implementations types nothing, which is why a heavily used interface
     * method can carry an in-degree of zero.
     *
     * @param list<string> $methodIds
     * @param array<string, string> $methodNames method node id => display_name
     * An object literal handed around as a value with no type at all is the
     * third way: the code it is handed to calls its methods unseen.
     *
     * @return array<string, array{inherited: bool, contracts?: list<string>, implemented: bool, implementations: list<string>, declaring_kind: ?string, declaring_type: ?string, external_ancestor: ?string, uncontracted_literal: bool}>
     */
    public static function inheritedMethodContext(PDO $pdo, string $projectId, array $methodIds, array $methodNames): array
    {
        if ($methodIds === []) {
            return [];
        }
        $classOfMethod = [];
        $kindOfClass = [];
        foreach (ChunkedInQuery::rows(
            $pdo,
            "SELECT e.source_id, e.target_id, n.kind FROM edges e JOIN nodes n ON n.id = e.source_id WHERE e.project_id = ? AND e.kind = 'contains' AND " . SnapshotFacts::nativeSql('edges', 'e') . ' AND e.target_id IN (%s)',
            $methodIds,
            [$projectId],
        ) as $row) {
            $classOfMethod[$row['target_id']] = $row['source_id'];
            $kindOfClass[$row['source_id']] = (string) $row['kind'];
        }
        $classIds = array_values(array_unique(array_values($classOfMethod)));
        $graph = InheritanceGraph::load($pdo, $projectId, $classIds);
        $handedBindings = self::referencedBindings($pdo, $projectId, array_keys(array_filter($kindOfClass, static fn(string $kind): bool => $kind === 'variable')));

        $result = [];
        foreach ($methodIds as $methodId) {
            $classId = $classOfMethod[$methodId] ?? null;
            $ancestors = $classId === null ? [] : $graph->closureOf($classId);
            sort($ancestors, SORT_STRING);
            [$inherited, $externalAncestor] = self::ancestorEvidence($graph, $ancestors, $methodNames[$methodId]);
            if (!$inherited && $classId !== null) {
                $inherited = $graph->isInheritedViaSubtype($classId, $methodNames[$methodId]);
            }
            // A hook a framework base calls by name: the base is vendor code,
            // so the member it would declare is never in the graph to match.
            if (!$inherited) {
                $inherited = FrameworkHookMethods::isHook(self::externalAncestorNames($graph, $ancestors), $methodNames[$methodId]);
            }
            $result[$methodId] = [
                'inherited' => $inherited,
                'contracts' => $classId === null ? [] : self::contractMembers($graph, $ancestors, $methodNames[$methodId], $methodId),
                'implemented' => $classId !== null
                    && $graph->isImplementedBySubtype($classId, $methodNames[$methodId]),
                'implementations' => $classId === null ? [] : $graph->implementingMembers($classId, $methodNames[$methodId]),
                'declaring_kind' => $classId === null ? null : ($kindOfClass[$classId] ?? null),
                'declaring_type' => $classId,
                'external_ancestor' => $externalAncestor,
                // An object literal passed, returned or nested as a value,
                // with no type naming its methods: whatever receives it may
                // call them, and no scan of this project sees that call. A
                // binding holding one goes the same way once it is handed on.
                'uncontracted_literal' => $classId !== null
                    && (($kindOfClass[$classId] ?? null) === 'object' || isset($handedBindings[$classId]))
                    && $ancestors === [],
            ];
        }
        return $result;
    }

    /**
     * The members of the project's own ancestors among `$ancestors` that a
     * method named `$name` fulfils: an interface's or trait's declaration, a
     * base class's method it overrides. Empty when only an external type, a
     * framework hook or a subtype's contract makes the method inherited.
     *
     * @param list<string> $ancestors
     * @return list<string>
     */
    private static function contractMembers(InheritanceGraph $graph, array $ancestors, string $name, string $methodId): array
    {
        $members = [];
        foreach ($ancestors as $ancestorId) {
            if ($graph->isExternal($ancestorId)) {
                continue;
            }
            foreach ($graph->memberIds($ancestorId, $name) as $member) {
                if ($member !== $methodId) {
                    $members[] = $member;
                }
            }
        }

        return $members;
    }

    /**
     * The canonical names of the external types among `$ancestors`.
     *
     * @param list<string> $ancestors
     * @return list<string>
     */
    private static function externalAncestorNames(InheritanceGraph $graph, array $ancestors): array
    {
        $names = [];
        foreach ($ancestors as $ancestorId) {
            $name = $graph->meta($ancestorId)['canonical_name'] ?? null;
            if (is_string($name) && $graph->isExternal($ancestorId)) {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * What a method's ancestors, in id order, say about it: whether one
     * declares a member of the same name, and the first external ancestor met
     * before that one, whose members are not statically visible.
     *
     * @param list<string> $ancestors
     * @return array{0: bool, 1: ?string}
     */
    private static function ancestorEvidence(InheritanceGraph $graph, array $ancestors, string $name): array
    {
        $externalAncestor = null;
        foreach ($ancestors as $ancestorId) {
            if ($graph->isExternal($ancestorId)) {
                $meta = $graph->meta($ancestorId);
                // A base whose hooks are known hides nothing else: its hooks
                // were excluded as inherited before this verdict is read.
                if (FrameworkHookMethods::isKnownBase((string) ($meta['canonical_name'] ?? ''))) {
                    continue;
                }
                $externalAncestor ??= $meta === null ? 'an unresolved type' : (string) $meta['display_name'];
                continue;
            }
            if (isset($graph->memberNames($ancestorId)[$name])) {
                return [true, $externalAncestor];
            }
        }

        return [false, $externalAncestor];
    }

    /**
     * The bindings among `$bindingIds` something outside them reads as a value.
     *
     * A method reading its own binding (`const r = { m() { return r; } }`)
     * hands the object to nobody, so a read from the binding or from a member
     * it contains does not count.
     *
     * @param list<string> $bindingIds
     * @return array<string, true>
     */
    private static function referencedBindings(PDO $pdo, string $projectId, array $bindingIds): array
    {
        $reads = [];
        foreach (ChunkedInQuery::rows(
            $pdo,
            "SELECT source_id, target_id FROM edges WHERE project_id = ? AND kind = 'references' AND " . SnapshotFacts::nativeSql('edges', 'edges') . ' AND target_id IN (%s)',
            $bindingIds,
            [$projectId],
        ) as $row) {
            $reads[] = [(string) $row['source_id'], (string) $row['target_id']];
        }
        // Each reader's enclosing declarations, up the `contains` chain.
        // The last container read is the one a declaration has.
        $parentOf = array_map(
            static fn(array $parents): string => $parents[count($parents) - 1],
            EdgeWalk::reach($pdo, $projectId, ['contains'], Direction::Incoming, array_column($reads, 0), self::MAX_CONTAINS_DEPTH),
        );
        $referenced = [];
        foreach ($reads as [$source, $binding]) {
            $inside = false;
            for ($id = $source, $steps = 0; $id !== null && $steps <= self::MAX_CONTAINS_DEPTH; $id = $parentOf[$id] ?? null, ++$steps) {
                if ($id === $binding) {
                    $inside = true;
                    break;
                }
            }
            if (!$inside) {
                $referenced[$binding] = true;
            }
        }

        return $referenced;
    }

    /**
     * Whether a provisional container is reached through one of its members.
     *
     * The health walk measures inbound degree on the target node itself. A
     * call to `Service::run` increments the method's degree, not the class's,
     * even though the class is the unit that owns the executable member. This
     * query lifts that evidence to the container while excluding calls from
     * the container's own member subtree, which only prove internal self-use.
     *
     * @param array<string, array{row: array<string, mixed>}> $provisional
     * @param list<string> $edgeKinds
     * @return array<string, array{any: bool, production: bool}>
     */
    public static function containerMemberReachability(PDO $pdo, string $projectId, array $provisional, array $edgeKinds, int $minConfidenceRank): array
    {
        $containerIds = [];
        foreach ($provisional as $id => $candidate) {
            if (in_array($candidate['row']['kind'], ['class', 'interface', 'trait', 'enum', 'module'], true)) {
                $containerIds[] = (string) $id;
            }
        }
        if ($containerIds === []) {
            return [];
        }

        $reachability = [];
        $testRole = $pdo->quote(ReportableComponent::TEST_ROLE);
        // The join order and the indexes are fixed (`CROSS JOIN` keeps
        // `members` outside): without planner statistics, which a freshly
        // scanned store has none of, SQLite put the edge table outside and
        // walked every edge of the project for each member, so a project
        // of 25,000 containers took half a second per chunk. The container
        // list is the `%s` the chunked query fills in.
        $sql = 'WITH RECURSIVE members(container_id, member_id) AS (' .
            'SELECT source_id, target_id FROM edges INDEXED BY edges_project_source_idx WHERE project_id = ? AND kind = \'contains\' AND source_id IN (%s) ' .
            'UNION ' .
            'SELECT members.container_id, child.target_id FROM members CROSS JOIN edges child INDEXED BY edges_project_source_idx ON child.project_id = ? AND child.kind = \'contains\' AND child.source_id = members.member_id' .
            ') ' .
            'SELECT members.container_id, COUNT(*) AS any_reference, ' .
            'MAX(CASE WHEN NOT EXISTS (SELECT 1 FROM classifications c WHERE c.node_id = usage.source_id AND c.role = ' . $testRole . ') THEN 1 ELSE 0 END) AS production_reference ' .
            'FROM members CROSS JOIN edges usage INDEXED BY edges_project_target_idx ON usage.project_id = ? AND usage.target_id = members.member_id ' .
            'AND ' . EdgeQueries::kindFilteredIn('usage.kind', $edgeKinds) . ' AND ' . SnapshotFacts::nativeSql('edges', 'usage') . ' ' .
            'AND ' . ConfidenceRank::atLeast('usage.confidence') . ' ' .
            'WHERE usage.source_id <> members.container_id ' .
            'AND NOT EXISTS (SELECT 1 FROM members internal WHERE internal.container_id = members.container_id AND internal.member_id = usage.source_id) ' .
            'GROUP BY members.container_id';
        foreach (ChunkedInQuery::rows($pdo, $sql, $containerIds, [$projectId], [$projectId, $projectId, ...$edgeKinds, $minConfidenceRank]) as $row) {
            $reachability[(string) $row['container_id']] = [
                'any' => (int) $row['any_reference'] > 0,
                'production' => (int) $row['production_reference'] > 0,
            ];
        }

        return $reachability;
    }

    /**
     * For each module candidate whose own members nothing reaches, whether
     * something outside its file reaches a declaration the file makes for a
     * container elsewhere: a Rust file holding only `impl Parent { .. }` for
     * its parent's type contains nothing, though the methods it adds are
     * called. A module is used when what its file declares is.
     * A name from outside the project is filed under the first file to use
     * it and declared by none, so another file's use of it does not count.
     *
     * @param array<string, array<string, mixed>> $provisional
     * @param array<string, array{any: bool, production: bool}> $known
     * @param list<string> $edgeKinds
     * @return array<string, array{any: bool, production: bool}>
     */
    public static function fileMemberReachability(PDO $pdo, string $projectId, array $provisional, array $known, array $edgeKinds, int $minConfidenceRank): array
    {
        $statement = null;
        $reachability = [];
        foreach ($provisional as $id => $candidate) {
            $path = $candidate['row']['relative_path'] ?? null;
            if ($candidate['row']['kind'] !== 'module' || isset($known[$id]) || !is_string($path)) {
                continue;
            }
            $statement ??= $pdo->prepare(
                'SELECT COUNT(*) AS any_reference, '
                . 'MAX(CASE WHEN NOT EXISTS (SELECT 1 FROM classifications c WHERE c.node_id = usage.source_id AND c.role = ?) THEN 1 ELSE 0 END) AS production_reference '
                // File, then its nodes, then each node's inbound edges, named: left to choose, SQLite read
                // the project's inbound edges seeking the project alone, about a second per module.
                . 'FROM files f CROSS JOIN nodes n INDEXED BY nodes_file_idx ON n.file_id = f.id AND n.project_id = f.project_id '
                . 'CROSS JOIN edges usage INDEXED BY edges_project_target_idx ON usage.project_id = n.project_id AND usage.target_id = n.id '
                . 'AND ' . EdgeQueries::kindFilteredIn('usage.kind', $edgeKinds) . ' AND ' . SnapshotFacts::nativeSql('edges', 'usage') . ' '
                . 'AND ' . ConfidenceRank::atLeast('usage.confidence') . ' '
                . 'LEFT JOIN nodes source ON source.id = usage.source_id '
                . 'WHERE f.project_id = ? AND f.relative_path = ? AND n.id <> ? AND ' . SharedNodeKinds::ownedByFileSql('n.kind') . ' '
                . 'AND (source.file_id IS NULL OR source.file_id <> f.id)',
            );
            $statement->execute([ReportableComponent::TEST_ROLE, ...$edgeKinds, $minConfidenceRank, $projectId, $path, (string) $id]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();
            if (is_array($row) && (int) $row['any_reference'] > 0) {
                $reachability[(string) $id] = ['any' => true, 'production' => (int) $row['production_reference'] > 0];
            }
        }

        return $reachability;
    }
}
