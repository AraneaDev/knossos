<?php

declare(strict_types=1);

namespace Knossos\Query;

/**
 * Decides which components with no inbound reference are worth reporting.
 *
 * Absence of a static edge is weak evidence on its own: reflection, dispatch
 * tables, framework conventions, and inheritance all reach code without leaving
 * one. Most of the analysis is therefore the set of exclusions that keep the
 * report honest — inherited and contract members, engine-invoked constructors,
 * suppressed names, annotated false positives — plus the queries needed to
 * establish them. This class runs the classification; the exclusions live in
 * {@see DeadCodeExclusions}, the queries in {@see DeadCodeReach}, and how a
 * kept candidate is qualified in {@see DeadCodeConfidence}.
 *
 * Split out of the graph query service that preceded ArchitectureHealthQuery,
 * where it was the largest thing in a 1,456-line file and made
 * architectureHealth a 274-line method up against the repository's own
 * 275-line budget. The health query asks it a question; how the answer is
 * qualified is this class's own concern.
 */
final readonly class DeadCodeAnalysis extends AbstractArchitectureQueryService
{
    /**
     * Node kinds an unreferenced-code candidate can be. Anything else — a route,
     * a config value, a file — is not a unit anyone deletes on this evidence.
     */
    public const CANDIDATE_KINDS = ['class', 'interface', 'trait', 'enum', 'function', 'method', 'module'];

    /**
     * Classify provisionally unreferenced components, dropping the ones nothing
     * could act on and labelling the confidence of what remains.
     *
     * The exclusions are the point: a member reached by inheritance, a contract
     * an implementation carries, a constructor the engine invokes, a name the
     * project has suppressed or annotated as a false positive — each has an
     * in-degree of zero by construction, and reporting it as dead code trains a
     * reader to ignore the whole list.
     *
     * @param array<string, array{component: array<string, mixed>, row: array<string, mixed>, roles: list<array<string, mixed>>, out_degree: int, reachability: string}> $provisional
     * @param list<string> $edgeKinds
     * @param bool $includeTests Treat test-only member reachability as live.
     *
     * @return array{candidates: list<array<string, mixed>>, excluded: array<string, int>}
     */
    public function classify(string $projectId, array $provisional, CandidateGraphFacts $facts, array $edgeKinds, int $minConfidenceRank, bool $includeTests = false, bool $includeAnnotated = false): array
    {
        $candidates = [];
        $methodNames = [];
        foreach ($provisional as $id => $candidate) {
            if ($candidate['row']['kind'] === 'method') {
                $methodNames[$id] = (string) $candidate['row']['display_name'];
            }
        }
        $inheritance = DeadCodeReach::inheritedMethodContext($this->pdo, $projectId, array_keys($methodNames), $methodNames);
        // exclusionOf() asks the in-degree of a contract's declaring type and
        // of an engine-invoked member's owner, which is that type. A used type
        // is no candidate, so its degrees were not read with the chunk, and
        // each was read alone: read them all at once instead.
        $facts->degrees(array_values(array_unique(array_filter(array_column($inheritance, 'declaring_type')))));
        $generated = GeneratedFiles::of($this->pdo, $projectId);
        $excluded = [
            'inherited' => 0,
            'contracts' => 0,
            'constructors' => 0,
            'entry_scripts' => 0,
            'type_declarations' => 0,
            'suppressed' => 0,
            'annotated_false_positives' => 0,
            'annotated_intentional' => 0,
            'test_support' => 0,
            'generated' => 0,
        ];
        $suppressions = $facts->deadCodeSuppressions();
        $annotationsByName = $facts->componentAnnotations();
        $memberReachability = DeadCodeReach::containerMemberReachability($this->pdo, $projectId, $provisional, $edgeKinds, $minConfidenceRank);
        $memberReachability += DeadCodeReach::fileMemberReachability($this->pdo, $projectId, $provisional, $memberReachability, $edgeKinds, $minConfidenceRank);
        foreach ($provisional as $id => $candidate) {
            $annotation = $annotationsByName[(string) $candidate['row']['canonical_name']]
                ?? DeadCodeExclusions::enclosingAnnotation((string) $candidate['row']['canonical_name'], $annotationsByName);
            $context = $inheritance[$id] ?? [
                'inherited' => false,
                'contracts' => [],
                'implemented' => false,
                'implementations' => [],
                'declaring_kind' => null,
                'declaring_type' => null,
                'external_ancestor' => null,
                'uncontracted_literal' => false,
            ];
            $exclusion = DeadCodeExclusions::exclusionOf($candidate['row'], array_column($candidate['roles'], 'role'), $annotation, $context, $facts, $suppressions);
            if ($exclusion !== null) {
                ++$excluded[$exclusion];
                // Asked for, what an annotation hid is listed with its note,
                // still counted under the annotation.
                $hidden = $includeAnnotated && in_array($exclusion, ['annotated_false_positives', 'annotated_intentional'], true);
                if (!$hidden) {
                    continue;
                }
            }
            // A class/module is often reached through a member call rather than
            // by a direct edge to the container. Direct in-degree alone then
            // reports the live container as dead beside its live method. Ignore
            // member references originating inside the same container: internal
            // self-use does not make an otherwise orphaned type live.
            $memberUse = $memberReachability[$id] ?? null;
            if ($memberUse !== null && ($memberUse['production'] || $includeTests)) {
                continue;
            }
            $reachability = $candidate['reachability'] ?? 'unreferenced';
            if ($memberUse !== null && $reachability === 'unreferenced') {
                $reachability = 'test_only';
            }
            // Reached only by tests and kept outside the package's source
            // roots (a `scripts/` helper the guard tests import): it is
            // tooling for the tests, not product code they alone still call.
            if ($reachability === 'test_only' && $facts->outsideSourceRoots((string) ($candidate['row']['relative_path'] ?? ''))) {
                ++$excluded['test_support'];
                continue;
            }
            // Asked last: it opens the file, and few candidates are left here.
            if ($exclusion === null && $generated->has($candidate['row']['relative_path'] ?? null)) {
                ++$excluded['generated'];
                continue;
            }
            [$confidence, $reason, $code] = DeadCodeConfidence::confidenceAndReason($candidate, $reachability, $context, $facts);
            $entry = [
                'component' => $candidate['component'],
                'reachability' => $reachability,
                'confidence' => $confidence,
                'reason' => $reason,
                'reason_code' => $code,
                'out_degree' => $candidate['out_degree'],
            ];
            if ($annotation !== null) {
                $entry['annotation'] = $annotation;
            }
            if ($exclusion !== null) {
                $entry['hidden_by_annotation'] = true;
            }
            $candidates[] = $entry;
        }

        return ['candidates' => $candidates, 'excluded' => $excluded];
    }

    /**
     * Whether nothing references a node. Absence of evidence, not proof: reflection is invisible here.
     *
     * @param array<string, mixed> $node @param list<array<string, mixed>> $roles
     */
    public function isCandidate(array $node, array $roles): bool
    {
        return self::isReportableUnit($node)
            && !ReportableComponent::isDiscoveredByConvention(array_column($roles, 'role'));
    }

    /**
     * Whether a node was kept out of the candidate set ONLY because a role marks
     * it as reached by convention — a controller, command, listener, job, entry
     * point, test, or config.
     *
     * Exists so that exclusion can be COUNTED. {@link isCandidate} runs before
     * {@link classify}, so anything it turns away never reaches the tallies
     * `classify` returns: a role-excluded node was dropped in silence, and
     * `bounds` reported a set of reasons that did not add up to the nodes
     * actually removed. `excluded_entry_scripts` looked like it covered this and
     * did not — that counter is driven by
     * {@link ReportableComponent::isExecutableScript}, which keys off a scanner's
     * `executable` ATTRIBUTE, a different signal from these ROLES. A project
     * whose entry point is marked by role rather than by attribute therefore
     * reported zero exclusions while excluding one.
     *
     * This and {@link isCandidate} are the two halves of one partition, so they
     * share {@link isReportableUnit} rather than restating its guards. Restating
     * them is what let the original bug in: a node turned away for a DIFFERENT
     * reason must not be counted here, and two copies of that test drift apart
     * the moment one of them gains a guard.
     *
     * @param array<string, mixed> $node @param list<array<string, mixed>> $roles
     */
    public function isConventionExcluded(array $node, array $roles): bool
    {
        return self::isReportableUnit($node)
            && ReportableComponent::isDiscoveredByConvention(array_column($roles, 'role'));
    }

    /**
     * Whether a node is the kind of thing this analysis reports on at all,
     * before any question of who references it.
     *
     * @param array<string, mixed> $node
     */
    private static function isReportableUnit(array $node): bool
    {
        return in_array($node['kind'], self::CANDIDATE_KINDS, true)
            && !ReportableComponent::isExternal((string) $node['kind'], $node['origin']);
    }
}
