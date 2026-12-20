<?php

declare(strict_types=1);

namespace Knossos\Query;

use Closure;
use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Store\EdgeQueries;
use Knossos\Store\SharedNodeKinds;
use PDO;
use Throwable;

/**
 * Rank existing boundaries by name and member matches and by cohesion.
 * If optional semantic ranking fails, retain the deterministic scores
 * and report the missing signal.
 */
final readonly class LocationSuggestionService extends AbstractArchitectureQueryService
{
    public function __construct(PDO $pdo, ?Closure $clock, private ?SemanticRanker $semanticRanker = null, ?RequestBudget $budget = null)
    {
        parent::__construct($pdo, $clock, $budget);
    }

    /** Rank where a described feature would fit the existing structure. */
    public function suggestLocation(string $projectId, string $featureDescription, int $limit = 5, int $maxMembers = 20_000, int $maxEdges = QueryBounds::MAX_EDGES, int $timeoutMs = 1000, string $rankingMode = 'deterministic'): ResultEnvelope
    {
        $project = $this->project($projectId);
        $tokens = $this->assertArguments($featureDescription, $limit, $maxMembers, $maxEdges, $timeoutMs, $rankingMode);
        $deadline = $this->deadline($timeoutMs);
        $truncation = new Truncation();

        $boundaryRows = $this->boundaryRows($projectId, $truncation);
        if ($boundaryRows === []) {
            return $this->noBoundariesResult($projectId, $project, $featureDescription, $tokens, $rankingMode, $limit, $maxMembers, $maxEdges, $timeoutMs);
        }
        [$memberRows, $membersByBoundary, $boundariesByNode, $roles] = $this->members($projectId, $maxMembers, $deadline, $truncation);
        [$edgesExamined, $cohesion] = $this->cohesion($projectId, array_column($boundaryRows, 'id'), $boundariesByNode, $maxEdges, $deadline, $truncation);
        $candidates = $this->rank($boundaryRows, $membersByBoundary, $roles, $tokens, $cohesion, $deadline, $truncation);
        $ranking = $this->applySemanticRanking($candidates, $featureDescription, $rankingMode, $deadline);

        return $this->result(
            $projectId,
            $project,
            $featureDescription,
            $tokens,
            $ranking,
            $candidates,
            $membersByBoundary,
            ['limit' => $limit, 'max_members' => $maxMembers, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs],
            count($memberRows),
            $edgesExamined,
            $truncation,
        );
    }

    /**
     * Reject an unusable request, and return the description's ranking tokens.
     *
     * @return list<string>
     */
    private function assertArguments(string $featureDescription, int $limit, int $maxMembers, int $maxEdges, int $timeoutMs, string $rankingMode): array
    {
        // A length guard only. Whitespace-only input is left to the token check
        // below: trimming here reported "   " as needing "between 1 and 2000
        // characters", which it already has, where the token check says what
        // is actually wrong with it. Characters, as the schema counts them.
        if ($featureDescription === '' || mb_strlen($featureDescription) > 2000) {
            throw new InvalidArgumentException('feature_description must contain between 1 and 2000 characters.');
        }
        if ($limit < 1 || $limit > 20) {
            throw new InvalidArgumentException('limit must be between 1 and 20.');
        }
        if ($maxMembers < 1 || $maxMembers > 50_000) {
            throw new InvalidArgumentException('max_members must be between 1 and 50000.');
        }
        if ($maxEdges < 1 || $maxEdges > QueryBounds::MAX_EDGES) {
            throw new InvalidArgumentException(sprintf('max_edges must be between 1 and %d.', QueryBounds::MAX_EDGES));
        }
        if ($timeoutMs < 1 || $timeoutMs > 5000) {
            throw new InvalidArgumentException('timeout_ms must be between 1 and 5000.');
        }
        if (!in_array($rankingMode, ['deterministic', 'semantic_if_available'], true)) {
            throw new InvalidArgumentException('ranking_mode must be deterministic or semantic_if_available.');
        }
        $tokens = $this->featureTokens($featureDescription);
        if ($tokens === []) {
            throw new InvalidArgumentException('feature_description must contain at least one meaningful letter or number token.');
        }

        return $tokens;
    }

    /**
     * The project's boundaries, which are what a suggestion ranks between.
     *
     * @return list<array<string, mixed>>
     */
    private function boundaryRows(string $projectId, Truncation $truncation): array
    {
        $boundaryStatement = $this->pdo->prepare(
            'SELECT id, name, source, matcher_json FROM boundaries WHERE project_id = :project ORDER BY source, name, id LIMIT 1001',
        );
        $boundaryStatement->execute(['project' => $projectId]);
        $boundaryRows = $boundaryStatement->fetchAll();
        if (count($boundaryRows) > 1000) {
            $truncation->add('boundary_limit');
        }

        return array_slice($boundaryRows, 0, 1000);
    }

    /**
     * Boundary members, indexed both ways, with the roles ranking scores against.
     *
     * `max_members` is shared out across the boundaries ({@see self::quotas()}),
     * so a cap leaves every boundary scored on some of its members rather than
     * the first boundaries by id on all of theirs and the rest on none. Each
     * boundary's share is read from the membership key (boundary, node): the
     * first members by node id, the same ones whatever order a scan wrote
     * them in, with no sort. They are then put in name order here: the read sorted every
     * membership by name in SQL with the node's file joined, a second of the
     * default budget on this repository, before the first row came back.
     *
     * Bounded by the deadline as well, checked as the rows arrive: a fetchAll()
     * of up to 50,000 rows finished before the deadline was first consulted.
     *
     * @return array{0: list<array<string, mixed>>, 1: array<string, list<array<string, mixed>>>, 2: array<string, list<string>>, 3: array<string, list<array<string, mixed>>>}
     */
    private function members(string $projectId, int $maxMembers, int $deadline, Truncation $truncation): array
    {
        $countStatement = $this->pdo->prepare('SELECT boundary_id, COUNT(*) FROM boundary_memberships INDEXED BY boundary_memberships_project_boundary_idx WHERE project_id = ? GROUP BY boundary_id ORDER BY boundary_id');
        $countStatement->execute([$projectId]);
        $counts = array_map(intval(...), $countStatement->fetchAll(PDO::FETCH_KEY_PAIR));
        if (array_sum($counts) > $maxMembers) {
            $truncation->add('member_limit');
        }
        $memberStatement = $this->pdo->prepare(
            'SELECT bm.boundary_id, n.id, n.kind, n.canonical_name, n.display_name, n.start_line, n.end_line ' .
            'FROM boundary_memberships bm INDEXED BY sqlite_autoindex_boundary_memberships_1 JOIN nodes n ON n.id = bm.node_id ' .
            'WHERE bm.boundary_id = ? AND bm.project_id = ? ORDER BY bm.node_id LIMIT ?',
        );
        $membersByBoundary = [];
        foreach (self::quotas($counts, $maxMembers) as $boundaryId => $quota) {
            if ($quota === 0) {
                continue;
            }
            $memberStatement->bindValue(1, (string) $boundaryId);
            $memberStatement->bindValue(2, $projectId);
            $memberStatement->bindValue(3, $quota, PDO::PARAM_INT);
            $memberStatement->execute();
            $members = [];
            $reasons = $this->streamBounded($memberStatement, $quota, $deadline, static function (array $row) use (&$members): bool {
                $members[] = $row;

                return true;
            });
            // The name order the ranking reads members in: its first matches, its first hundred names.
            usort($members, static fn(array $a, array $b): int => strcmp((string) $a['canonical_name'], (string) $b['canonical_name']) ?: strcmp((string) $a['id'], (string) $b['id']));
            if ($members !== []) {
                $membersByBoundary[(string) $boundaryId] = $members;
            }
            if ($reasons !== []) {
                $truncation->add(...$reasons);
                break;
            }
        }
        $memberRows = $membersByBoundary === [] ? [] : array_merge(...array_values($membersByBoundary));
        $boundariesByNode = [];
        foreach ($memberRows as $member) {
            $boundariesByNode[$member['id']][] = $member['boundary_id'];
        }
        $roles = $this->roles(array_values(array_unique(array_column($memberRows, 'id'))));

        return [$memberRows, $membersByBoundary, $boundariesByNode, $roles];
    }

    /**
     * How many of each boundary's members to score: all of them when the
     * project's memberships fit `$maxMembers`; else an even share each, a
     * boundary smaller than its share passing what it leaves to the others,
     * and a share that does not divide evenly going one each to the first
     * boundaries by id.
     *
     * @param array<string, int> $counts each boundary's member count, by boundary id in order
     * @return array<string, int>
     */
    private static function quotas(array $counts, int $maxMembers): array
    {
        if (array_sum($counts) <= $maxMembers) {
            return $counts;
        }
        $quotas = array_map(static fn(int $count): int => 0, $counts);
        $open = $counts;
        $left = $maxMembers;
        while ($left > 0 && $open !== []) {
            $share = intdiv($left, count($open));
            foreach ($open as $boundaryId => $count) {
                $take = $share === 0 ? 1 : min($share, $count - $quotas[$boundaryId]);
                $quotas[$boundaryId] += $take;
                $left -= $take;
                if ($quotas[$boundaryId] === $count) {
                    unset($open[$boundaryId]);
                }
                if ($left === 0) {
                    break;
                }
            }
        }

        return $quotas;
    }

    /**
     * The file each of these members is declared in, for its evidence: read
     * for the few members a page cites, not joined to every member read.
     *
     * @param list<string> $nodeIds
     * @return array<string, string>
     */
    private function memberPaths(array $nodeIds): array
    {
        if ($nodeIds === []) {
            return [];
        }
        $statement = $this->pdo->prepare(
            'SELECT n.id, f.relative_path FROM nodes n INDEXED BY sqlite_autoindex_nodes_1 JOIN files f ON f.id = n.file_id ' .
            'WHERE n.id IN (SELECT value FROM json_each(?)) AND ' . SharedNodeKinds::ownedByFileSql('n.kind'),
        );
        $statement->execute([json_encode($nodeIds, JSON_THROW_ON_ERROR)]);

        return array_map(strval(...), $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /**
     * How self-contained each boundary is: edges wholly inside it against edges touching it.
     *
     * Only dependency relationships count ({@see self::IMPACT_EDGE_KINDS}).
     * `contains` links every declaration to its own members, so counting it
     * scored a boundary on how many declarations it held. The edges are
     * streamed and counted as they arrive, never held.
     *
     * @param list<string> $boundaryIds
     * @param array<string, list<string>> $boundariesByNode
     *
     * @return array{0: int, 1: array<string, array{internal: int, incident: int}>} edges examined, and the counters per boundary
     */
    private function cohesion(string $projectId, array $boundaryIds, array $boundariesByNode, int $maxEdges, int $deadline, Truncation $truncation): array
    {
        $edgeStatement = $this->pdo->prepare(
            'SELECT source_id, target_id FROM edges ' . EdgeQueries::sourceOrderHint($this->pdo, $projectId, self::IMPACT_EDGE_KINDS) .
            ' WHERE project_id = ? AND ' . EdgeQueries::kindIn('kind', self::IMPACT_EDGE_KINDS) . ' ORDER BY source_id, target_id, id LIMIT ?',
        );
        $position = 0;
        foreach ([$projectId, ...self::IMPACT_EDGE_KINDS] as $value) {
            $edgeStatement->bindValue(++$position, $value);
        }
        $edgeStatement->bindValue(++$position, $maxEdges + 1, PDO::PARAM_INT);
        $edgeStatement->execute();
        $cohesion = [];
        foreach ($boundaryIds as $boundaryId) {
            $cohesion[$boundaryId] = ['internal' => 0, 'incident' => 0];
        }
        $examined = 0;
        $reasons = $this->streamBounded($edgeStatement, $maxEdges, $deadline, static function (array $edge) use (&$examined, &$cohesion, $boundariesByNode): bool {
            ++$examined;
            $sourceBoundaries = $boundariesByNode[$edge['source_id']] ?? [];
            $targetBoundaries = $boundariesByNode[$edge['target_id']] ?? [];
            foreach (array_values(array_unique([...$sourceBoundaries, ...$targetBoundaries])) as $boundaryId) {
                if (!isset($cohesion[$boundaryId])) {
                    // A membership can name a boundary beyond the boundary cap,
                    // which is not a candidate and has no counters to move.
                    continue;
                }
                ++$cohesion[$boundaryId]['incident'];
                if (in_array($boundaryId, $sourceBoundaries, true) && in_array($boundaryId, $targetBoundaries, true)) {
                    ++$cohesion[$boundaryId]['internal'];
                }
            }

            return true;
        }, 'edge_limit');
        $truncation->add(...$reasons);

        return [$examined, $cohesion];
    }

    /**
     * Score every boundary against the description's tokens, until the deadline.
     *
     * @param list<array<string, mixed>> $boundaryRows
     * @param array<string, list<array<string, mixed>>> $membersByBoundary
     * @param array<string, list<array<string, mixed>>> $roles
     * @param list<string> $tokens
     * @param array<string, array{internal: int, incident: int}> $cohesion
     *
     * @return list<array<string, mixed>>
     */
    private function rank(array $boundaryRows, array $membersByBoundary, array $roles, array $tokens, array $cohesion, int $deadline, Truncation $truncation): array
    {
        $candidates = [];
        $matcher = new LocationTokenMatcher($tokens);
        foreach ($boundaryRows as $boundary) {
            if ($this->now() > $deadline) {
                $truncation->add('time_limit');
                break;
            }
            $candidates[] = self::scoreBoundary($boundary, $membersByBoundary[$boundary['id']] ?? [], $roles, $matcher, $cohesion[$boundary['id']]);
        }

        return $candidates;
    }

    /**
     * One boundary's candidate: its score, the factors behind it, and the members that matched.
     *
     * @param array<string, mixed> $boundary
     * @param list<array<string, mixed>> $members
     * @param array<string, list<array<string, mixed>>> $roles
     * @param array{internal: int, incident: int} $cohesion
     *
     * @return array<string, mixed>
     */
    private static function scoreBoundary(array $boundary, array $members, array $roles, LocationTokenMatcher $matcher, array $cohesion): array
    {
        $matchedTokens = [];
        $related = [];
        $memberScore = $roleScore = 0;
        $nameMatches = $matcher->matching($boundary['name']);
        $nameScore = 12 * count($nameMatches);
        foreach ($nameMatches as $token) {
            $matchedTokens[$token] = true;
        }
        foreach ($members as $member) {
            $memberMatches = $matcher->matching($member['canonical_name'] . ' ' . $member['display_name']);
            $roleMatches = [];
            foreach ($roles[$member['id']] ?? [] as $role) {
                array_push($roleMatches, ...$matcher->matching($role['role']));
            }
            foreach ([...$memberMatches, ...$roleMatches] as $token) {
                $matchedTokens[$token] = true;
            }
            if ($memberMatches !== [] || $roleMatches !== []) {
                $memberScore += 4 * count(array_unique($memberMatches));
                $roleScore += 2 * count(array_unique($roleMatches));
                $related[] = [
                    'id' => $member['id'], 'kind' => $member['kind'], 'canonical_name' => $member['canonical_name'],
                    'matched_tokens' => array_values(array_unique([...$memberMatches, ...$roleMatches])),
                ];
            }
        }
        $incident = $cohesion['incident'];
        $ratio = $incident === 0 ? 0.0 : $cohesion['internal'] / $incident;
        $cohesionScore = round($ratio * 10, 3);
        // Density, not total: a summed member score grows with boundary
        // size, so the widest boundary won every ranking however diluted
        // its match was. What a location suggestion is asking is which
        // boundary is *most about* the description, not which contains the
        // most matching members.
        $memberCount = max(1, count($members));
        $memberRelevance = round(($memberScore / $memberCount) * 10, 3);
        $roleRelevance = round(($roleScore / $memberCount) * 10, 3);
        $score = round($nameScore + $memberRelevance + $roleRelevance + $cohesionScore, 3);

        return [
            'boundary' => ['id' => $boundary['id'], 'name' => $boundary['name'], 'source' => $boundary['source'], 'matcher' => self::matcherAndAliases($boundary['matcher_json'])[0]],
            'score' => $score,
            'confidence' => count($matchedTokens) >= 2 ? 'probable' : 'possible',
            'factors' => [
                'boundary_name_relevance' => $nameScore, 'member_relevance' => $memberRelevance,
                'role_relevance' => $roleRelevance, 'internal_dependency_cohesion' => $cohesionScore,
                'matching_members' => count($related), 'boundary_members' => count($members),
                'internal_edges' => $cohesion['internal'], 'incident_edges' => $incident,
            ],
            'matched_tokens' => array_map(strval(...), array_keys($matchedTokens)),
            'related_members' => array_slice($related, 0, 5),
            '_semantic_text' => substr($boundary['name'] . ' ' . implode(' ', array_map(
                static fn(array $member): string => $member['canonical_name'] . ' ' . $member['display_name'],
                array_slice($members, 0, 100),
            )), 0, 4000),
        ];
    }

    /**
     * Re-rank with the configured semantic provider, falling back to the deterministic score.
     *
     * A provider that is missing, slow, or wrong about its own contract must not
     * cost the caller an answer, so every failure is recorded as a fallback
     * reason and the deterministic ranking stands.
     *
     * @param list<array<string, mixed>> $candidates
     *
     * @return array{requested_mode: string, applied_mode: string, provider: ?string, fallback_reason: ?string}
     */
    private function applySemanticRanking(array &$candidates, string $featureDescription, string $rankingMode, int $deadline): array
    {
        $ranking = [
            'requested_mode' => $rankingMode,
            'applied_mode' => 'deterministic',
            'provider' => null,
            'fallback_reason' => null,
        ];
        if ($rankingMode === 'semantic_if_available') {
            if ($this->semanticRanker === null) {
                $ranking['fallback_reason'] = 'provider_unavailable';
            } else {
                $ranking['provider'] = $this->semanticRanker->id();
                try {
                    $remainingMs = max(1, (int) (($deadline - $this->now()) / 1_000_000));
                    $semanticInput = array_map(static fn(array $candidate): array => [
                        'id' => $candidate['boundary']['id'], 'text' => $candidate['_semantic_text'],
                    ], $candidates);
                    $scores = $this->semanticRanker->rank($featureDescription, $semanticInput, $remainingMs);
                    if ($this->now() > $deadline) {
                        throw new InvalidArgumentException('Semantic ranker exceeded the query deadline.');
                    }
                    $expectedIds = array_column($semanticInput, 'id');
                    sort($expectedIds, SORT_STRING);
                    $actualIds = array_keys($scores);
                    sort($actualIds, SORT_STRING);
                    if ($actualIds !== $expectedIds) {
                        throw new InvalidArgumentException('Semantic ranker must score every candidate exactly once.');
                    }
                    foreach ($scores as $score) {
                        if (!is_int($score) && !is_float($score)) {
                            throw new InvalidArgumentException('Semantic scores must be numeric.');
                        }
                        if (!is_finite((float) $score) || $score < 0 || $score > 1) {
                            throw new InvalidArgumentException('Semantic scores must be finite values from 0 to 1.');
                        }
                    }
                    foreach ($candidates as &$candidate) {
                        $semanticScore = round((float) $scores[$candidate['boundary']['id']] * 20, 3);
                        $candidate['factors']['semantic_relevance'] = $semanticScore;
                        $candidate['score'] += $semanticScore;
                    }
                    unset($candidate);
                    $ranking['applied_mode'] = 'semantic';
                } catch (Throwable $error) {
                    $ranking['fallback_reason'] = 'provider_failed: ' . substr($error->getMessage(), 0, 200);
                }
            }
        }
        return $ranking;
    }

    /**
     * Sort, cap, and describe the ranking, with evidence for the members that earned it.
     *
     * @param array<string, mixed> $project
     * @param list<string> $tokens
     * @param array{requested_mode: string, applied_mode: string, provider: ?string, fallback_reason: ?string} $ranking
     * @param list<array<string, mixed>> $candidates
     * @param array<string, list<array<string, mixed>>> $membersByBoundary
     * @param array{limit: int, max_members: int, max_edges: int, timeout_ms: int} $bounds
     */
    private function result(string $projectId, array $project, string $featureDescription, array $tokens, array $ranking, array $candidates, array $membersByBoundary, array $bounds, int $membersExamined, int $edgesExamined, Truncation $truncation): ResultEnvelope
    {
        $limit = $bounds['limit'];
        foreach ($candidates as &$candidate) {
            unset($candidate['_semantic_text']);
        }
        unset($candidate);
        usort($candidates, static fn(array $a, array $b): int => ($b['score'] <=> $a['score'])
            ?: ($a['boundary']['source'] <=> $b['boundary']['source'])
            ?: ($a['boundary']['name'] <=> $b['boundary']['name'])
            ?: ($a['boundary']['id'] <=> $b['boundary']['id']));
        $found = count($candidates);
        $reasons = $truncation->reasons();
        if ($ranking['fallback_reason'] !== null) {
            $reasons[] = 'semantic_fallback';
        }
        $answer = QueryCoverage::search($reasons, $found > 0);
        [$candidates, $cut] = Page::cut($candidates, $limit);
        if ($cut) {
            $truncation->add('result_limit');
        }
        $paths = $this->memberPaths(array_values(array_unique(array_merge([], ...array_map(static fn(array $candidate): array => array_column($candidate['related_members'], 'id'), $candidates)))));
        $evidence = [];
        $presentation = QueryCoverage::lists(['tokens' => $tokens, 'candidates' => $candidates], ['candidates' => $found]);
        foreach ($candidates as $candidateIndex => $candidate) {
            $presentation += QueryCoverage::lists($candidate, ['related_members' => $candidate['factors']['matching_members']], "candidates.$candidateIndex.");
            foreach ($candidate['related_members'] as $related) {
                $member = null;
                foreach ($membersByBoundary[$candidate['boundary']['id']] ?? [] as $candidateMember) {
                    if ($candidateMember['id'] === $related['id']) {
                        $member = $candidateMember;
                        break;
                    }
                }
                if ($member !== null && isset($paths[$member['id']])) {
                    $evidence[] = [
                        'candidate_index' => $candidateIndex, 'component_id' => $member['id'], 'path' => $paths[$member['id']],
                        'start_line' => $member['start_line'], 'end_line' => $member['end_line'],
                    ];
                }
            }
        }
        $truncationReasons = $truncation->reasons();
        $warnings = ['Suggestions rank existing indexed boundaries; they do not prove a uniquely correct design location.'];
        if ($ranking['fallback_reason'] !== null) {
            $warnings[] = 'Semantic ranking was not applied; deterministic fallback: ' . $ranking['fallback_reason'];
        }
        if ($candidates === [] || count($candidates[0]['matched_tokens']) < 2) {
            $warnings[] = 'The top candidate has weak lexical evidence; treat the ranking as exploratory.';
        }
        return new ResultEnvelope(
            $projectId,
            $project['active_scan_id'],
            ($answer->state === 'inconclusive' ? QueryCoverage::cause($answer) . ' ' : '') . sprintf('Ranked %d existing architecture location candidate%s.', count($candidates), count($candidates) === 1 ? '' : 's')
                . ($truncationReasons === [] ? '' : sprintf(' The ranking was truncated (%s).', implode(', ', $truncationReasons)))
                . (in_array('member_limit', $truncationReasons, true) ? sprintf(' member_limit is a bound of its own, not the time budget: the project has more boundary members than max_members (%d, up to 50000), so that many were scored, shared evenly across the boundaries.', $bounds['max_members']) : ''),
            [
                'feature_description' => $featureDescription, 'tokens' => $tokens, 'ranking' => $ranking, 'candidates' => $candidates,
                'bounds' => $bounds + [
                    'members_examined' => $membersExamined,
                    'edges_examined' => $edgesExamined, 'truncation_reasons' => $truncationReasons,
                ],
            ],
            $evidence,
            $warnings,
            $truncation->any(),
            answer: $answer,
            presentation: $presentation,
            bounds: $bounds,
        );
    }

    /** The answer when a project has no boundaries to rank between yet. */
    private function noBoundariesResult(string $projectId, array $project, string $featureDescription, array $tokens, string $rankingMode, int $limit, int $maxMembers, int $maxEdges, int $timeoutMs): ResultEnvelope
    {
        return new ResultEnvelope(
            $projectId,
            $project['active_scan_id'],
            'No architecture boundaries are available for location ranking.',
            ['feature_description' => $featureDescription, 'tokens' => $tokens, 'ranking' => [
                // No candidates means no ranking was attempted, so no provider
                // can have been unavailable for it.
                'requested_mode' => $rankingMode, 'applied_mode' => 'deterministic', 'provider' => null,
                'fallback_reason' => null,
            ], 'candidates' => [], 'bounds' => [
                // Same shape the ranked response reports, so a consumer reading
                // bounds does not have to branch on whether anything ranked.
                'limit' => $limit, 'max_members' => $maxMembers, 'max_edges' => $maxEdges,
                'timeout_ms' => $timeoutMs, 'members_examined' => 0, 'edges_examined' => 0,
                'truncation_reasons' => [],
            ]],
            [],
            ['Scan or configure boundaries before requesting a location suggestion.'],
            answer: Answer::inconclusive('no_boundaries'),
            presentation: QueryCoverage::lists(['tokens' => $tokens, 'candidates' => []]),
            bounds: ['limit' => $limit, 'max_members' => $maxMembers, 'max_edges' => $maxEdges, 'timeout_ms' => $timeoutMs],
        );
    }

    /**
     * Tokenise a feature description into the terms ranking scores against.
     *
     * @return list<string>
     */
    private function featureTokens(string $description): array
    {
        // `mb_strtolower`, matching LocationTokenMatcher::words(): ASCII-only lowering left
        // an accented query token in a case no indexed word is ever written in,
        // so it could never match the identifier it names.
        $parts = preg_split('/[^\pL\pN]+/u', mb_strtolower($description), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($parts)) {
            return [];
        }
        $stopWords = [
            'a', 'an', 'and', 'are', 'as', 'at', 'be', 'by', 'can', 'for', 'from', 'has',
            'have', 'in', 'into', 'is', 'it', 'its', 'of', 'on', 'or', 'our', 'so', 'that',
            'the', 'their', 'this', 'to', 'via', 'we', 'will', 'with',
            'add', 'build', 'create', 'implement', 'make', 'new', 'feature', 'support',
        ];
        $tokens = [];
        foreach ($parts as $part) {
            if (mb_strlen($part) < 3 || in_array($part, $stopWords, true)) {
                continue;
            }
            $tokens[$part] = true;
        }
        if ($tokens === []) {
            // A description made entirely of stop words or short tokens still
            // deserves ranking; fall back to the permissive pre-filter set.
            foreach ($parts as $part) {
                if (mb_strlen($part) >= 2) {
                    $tokens[$part] = true;
                }
            }
        }
        // PHP turns a numeric string key into an int, so a description mentioning
        // "2024" would yield a token the declared list<string> does not allow.
        return array_map(strval(...), array_keys($tokens));
    }
}
