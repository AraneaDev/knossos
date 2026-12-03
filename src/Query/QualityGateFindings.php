<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use Knossos\Store\EnrichedFacts;
use Knossos\TestFidelity\{ActiveTestFindings, SnapshotTestFindings, TestFindingSuppressions};
use PDO;

/**
 * What the quality gate reports of findings beside its graph figures: the
 * definite test findings new since the baseline, and the SARIF log of
 * everything it found.
 */
final readonly class QualityGateFindings
{
    /** @param PDO $pdo a migrated graph database */
    public function __construct(private PDO $pdo) {}

    /**
     * The definite test findings the active graph has and the baseline's
     * archive did not, as a set difference of distinct keys: a line that
     * moved keeps its key, and two doubles that say the same thing in one
     * file count once, as the archive keeps them. Read after both graphs are
     * let go, so the findings are never held beside one.
     *
     * A baseline with no record has nothing to be new against: `new` is
     * unknown (null) rather than "every key is new", unless the budget asks,
     * which then counts and fails as indeterminate (`baseline_missing`).
     *
     * @param string $root the project's folder, whose knossos.json suppresses findings
     * @return array{new: ?int, baseline_missing: bool, active: ActiveTestFindings, suppressions: TestFindingSuppressions}
     */
    public function newDefinite(string $root, string $projectId, string $baselineScan, bool $budgeted): array
    {
        // A project whose folder is gone has no knossos.json to suppress with; its stored findings still count.
        $suppressions = ActiveTestFindings::suppressionsOf($root);
        $active = new ActiveTestFindings($this->pdo, $projectId, $suppressions);
        $baselineFindings = (new SnapshotTestFindings($this->pdo))->forSnapshot($projectId, $baselineScan);
        $baselineKeys = [];
        foreach ($baselineFindings ?? [] as $finding) {
            if ($finding['confidence'] === 'definite' && !$suppressions->suppresses($finding['rule_id'], $finding['category'], $finding['sub_rule'], (string) $finding['file'])) {
                $baselineKeys[$finding['key']] = true;
            }
        }
        $new = count(array_diff_key(array_column($active->find(['confidence' => 'definite']), 'key', 'key'), $baselineKeys));

        return ['new' => $baselineFindings === null && !$budgeted ? null : $new, 'baseline_missing' => $baselineFindings === null, 'active' => $active, 'suppressions' => $suppressions];
    }

    /**
     * The gate's findings as a SARIF 2.1.0 log: the policy violations, then
     * the test findings, then the diagnostics, 200 results at most.
     *
     * @return array<string, mixed>
     */
    public function sarif(string $projectId, ?ResultEnvelope $policyResult, ActiveTestFindings $activeFindings): array
    {
        $results = [];
        $policyEvidence = $policyResult === null ? [] : $policyResult->evidence;
        foreach ($policyEvidence as $evidence) {
            $results[] = ['ruleId' => 'knossos.boundary', 'level' => 'error', 'message' => ['text' => 'Architecture boundary policy violation.'],
                'locations' => [['physicalLocation' => ['artifactLocation' => ['uri' => $evidence['path']], 'region' => ['startLine' => $evidence['start_line'] ?? 1]]]]];
        }
        foreach ($activeFindings->find(limit: max(0, 200 - count($results))) as $finding) {
            $result = ['ruleId' => $finding['rule_id'] . ($finding['sub_rule'] === '' ? '' : '/' . $finding['sub_rule']),
                'level' => $finding['confidence'] === 'definite' ? 'error' : 'warning', 'message' => ['text' => $finding['message']]];
            if ($finding['file'] !== null) {
                $result['locations'] = [['physicalLocation' => ['artifactLocation' => ['uri' => $finding['file']], 'region' => ['startLine' => $finding['line'] ?? 1]]]];
            }
            $results[] = $result;
        }
        // Read for SARIF alone, and only as many as the 200 results allow.
        // Not an enricher's diagnostics: like the budgets, the gate's findings describe the code.
        $diagnostics = $this->pdo->prepare("SELECT severity, code, message FROM diagnostics WHERE project_id = ? AND severity IN ('error', 'warning')" . EnrichedFacts::nativeCondition('diagnostics') . ' ORDER BY +id LIMIT ?');
        $diagnostics->bindValue(1, $projectId);
        $diagnostics->bindValue(2, max(0, 200 - count($results)), PDO::PARAM_INT);
        $diagnostics->execute();
        while (($diagnostic = $diagnostics->fetch(PDO::FETCH_ASSOC)) !== false) {
            $results[] = ['ruleId' => 'knossos.' . $diagnostic['code'], 'level' => $diagnostic['severity'],
                'message' => ['text' => $diagnostic['message']]];
        }

        return ['$schema' => 'https://json.schemastore.org/sarif-2.1.0.json', 'version' => '2.1.0',
            'runs' => [['tool' => ['driver' => ['name' => 'Knossos', 'informationUri' => 'https://github.com/']], 'results' => $results]]];
    }
}
