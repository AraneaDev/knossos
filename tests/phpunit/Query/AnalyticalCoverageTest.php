<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Git\GitWorkingTreeProvider;
use Knossos\Query\QueryServices;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;
use PhpParser\PrettyPrinter\Standard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

#[Group('query')]
final class AnalyticalCoverageTest extends KnossosTestCase
{
    /** @return iterable<string, array{string, list<string>, string}> */
    public static function changes(): iterable
    {
        foreach (['changedFilesImpact', 'testImpact'] as $name) {
            yield "$name empty diff" => [$name, [], 'complete'];
            yield "$name unknown" => [$name, ['unknown.php'], 'inconclusive'];
            yield "$name mixed" => [$name, ['unknown.php', 'src/Checkout.php'], 'partial'];
        }
    }

    /** @param list<string> $files */
    #[DataProvider('changes')]
    public function testChanges(string $name, array $files, string $state): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $git = new class implements GitWorkingTreeProvider {
            public function changes(string $projectRoot, ?string $baseRef, int $maxFiles, int $timeoutMs): array
            {
                return ['paths' => [], 'renames' => [], 'truncated' => false];
            }
        };
        $result = QueryServices::wire($pdo, gitWorkingTree: $git)->changeQueries->$name($ids['project'], $files, $files === []);
        self::assertSame($state, $result->answer?->state);
        self::assertSame($files === [] ? [] : ['unknown.php'], $result->data['unresolved_files']);
        if ($state === 'inconclusive') {
            self::assertStringNotContainsString('0 test', $result->summary);
        }
    }

    public function testRequestedMissingBaseline(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $review = QueryServices::wire($pdo)->reviewQueries->reviewDiff($ids['project'], files: ['src/Checkout.php'], policies: [], budgets: ['new_cycles' => 0]);
        self::assertSame('partial', $review->answer?->state);
        self::assertSame(['state' => 'inconclusive', 'reasons' => ['missing_baseline']], $review->data['quality_gate']['answer']);
        self::assertSame('not_evaluated', $review->data['policy_check']['answer']['state']);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function walks(): iterable
    {
        foreach (['findComponent', 'inspectComponent', 'listUsages', 'searchArchitecture', 'explainFlow', 'dependencyCycles', 'impactAnalysis'] as $name) {
            yield "$name resolved" => [$name, true];
            yield "$name missing or bounded" => [$name, false];
        }
    }

    #[DataProvider('walks')]
    public function testWalks(string $name, bool $resolved): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $project = $ids['project'];
        $symbol = $resolved ? 'Checkout' : 'Missing';
        $services = QueryServices::wire($pdo);
        $result = match ($name) {
            'explainFlow' => $services->flowQueries->explainFlow($project, $symbol, 'InvoiceService'),
            'impactAnalysis' => $services->impactQueries->impactAnalysis($project, $symbol, byFile: false),
            'dependencyCycles' => $services->cycleQueries->dependencyCycles($project, maxNodes: $resolved ? 10 : 1),
            default => $services->componentQueries->$name($project, $symbol),
        };
        $listing = in_array($name, ['findComponent', 'searchArchitecture'], true);
        self::assertSame($resolved || $listing ? 'complete' : 'inconclusive', $result->answer?->state);
        self::assertNotEmpty($result->presentation);
    }


    /** @return iterable<string, array{string, bool}> */
    public static function checks(): iterable
    {
        foreach (['health', 'policy', 'untested', 'audit'] as $name) {
            yield "$name evaluated" => [$name, true];
            yield "$name unfinished" => [$name, false];
        }
    }

    #[DataProvider('checks')]
    public function testChecks(string $name, bool $finished): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        foreach (['checkout', 'invoice'] as $key) {
            $boundary = StableId::boundary($project, $key, 'explicit');
            $boundaries[$key] = $boundary;
            $repository->saveBoundary($boundary, $project, $key, ['path_prefix' => "src/$key"], 'explicit', $ids['scan']);
            $repository->saveBoundaryMembership($boundary, $project, $ids[$key], $ids['scan']);
        }
        if ($name === 'untested') {
            $repository->saveClassification(StableId::classification($project, $ids['checkout'], 'quality.test_module', 'core.test.modules.v1'), $project, $ids['checkout'], 'quality.test_module', 'derived', 'probable', 'core.test.modules.v1', $ids['file'], 3, 18, [], $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $ticks = 0;
        $clock = static function () use (&$ticks, $finished): int {
            return $finished ? 0 : ++$ticks * 100_000_000_000;
        };
        $services = QueryServices::wire($pdo, $clock);
        $result = match ($name) {
            'policy' => $services->policyQueries->checkArchitecture($project, [['id' => 'deny', 'from_boundary' => $boundaries['checkout'], 'deny_targets' => [$boundaries['invoice']], 'edge_kinds' => ['calls']]]),
            'untested' => $services->untestedQueries->untested($project, maxNodes: $finished ? 10 : 1),
            'health' => $services->healthQueries->architectureHealth($project, maxNodes: $finished ? 10 : 1),
            default => $services->testFidelityQueries->auditTests($project, tier: 'all'),
        };
        self::assertNotNull($result->answer);
        self::assertSame($finished, $result->answer->state === 'complete');
        self::assertNotEmpty($result->presentation);
        if ($name === 'health' || $name === 'audit') {
            self::assertArrayHasKey('sections', $result->data);
        }
    }


    /** @return iterable<int, array{string, string, string}> */
    public static function listings(): iterable
    {
        yield ['catalogQueries', 'listProjects', 'projects'];
        yield ['catalogQueries', 'listSnapshots', 'snapshots'];
        yield ['summaryQueries', 'architectureSummary', 'node_kinds'];
        yield ['summaryQueries', 'listBoundaries', 'boundaries'];
        yield ['diagnosticsQueries', 'listDiagnostics', 'diagnostics'];
        yield ['fileMetricsQueries', 'fileMetrics', 'files'];
        yield ['annotationQueries', 'listAnnotations', 'annotations'];
        yield ['testFidelityQueries', 'listTestRules', 'rules'];
        yield ['doublesOfSymbol', 'verify', 'doubles'];
        yield ['mockSynthesis', 'synthesize', 'members'];
        yield ['fixtureChecks', 'check', 'items'];
        yield ['gateQueries', 'architectureTrends', 'series'];
        yield ['creationBriefQueries', 'creationBrief', 'gates'];
    }

    #[DataProvider('listings')]
    public function testListings(string $service, string $method, string $list): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $pdo->prepare('UPDATE projects SET root_realpath = ?')->execute([self::repositoryRoot() . '/tests/Fixtures/turn-brief']);
        $pdo->exec("UPDATE nodes SET attributes_json = json_object('scanner_local_id', id)");
        $args = match ($method) {
            'listProjects' => [1, 0, false],
            'listTestRules' => [],
            'verify', 'synthesize' => [$ids['project'], 'Checkout'],
            'creationBrief' => [$ids['project'], 'src/New.php'],
            default => [$ids['project']],
        };
        $result = QueryServices::wire($pdo)->$service->$method(...$args);
        self::assertNotNull($result->answer);
        self::assertSame(count($result->data[$list]), $result->presentation[$list]['shown']);
    }

    public function testContextBudgetAndUnavailableSource(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $services = QueryServices::wire($pdo);
        $project = $ids['project'];
        $context = $services->contextQueries->architectureContext($project, files: ['src/Checkout.php'], maxBytes: 4000);
        self::assertSame('complete', $context->answer?->state);
        $source = $services->contextQueries->architectureContext($project, files: ['src/Checkout.php'], includeSource: true);
        self::assertSame(['source_unavailable'], $source->answer?->reasons);
        self::assertSame('inconclusive', $services->fileContextQueries->fileContext($project, 'absent.php')->answer?->state);
    }

    public function testLocationRankingAndUnavailableBoundaries(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $repository->completeScan($ids['project'], $ids['scan']);
        $queries = QueryServices::wire($pdo)->locationQueries;
        self::assertSame('inconclusive', $queries->suggestLocation($ids['project'], 'Checkout')->answer?->state);
        foreach (['Checkout', 'Invoice'] as $name) {
            $boundary = StableId::boundary($ids['project'], $name, 'explicit');
            $repository->saveBoundary($boundary, $ids['project'], $name, ['path_prefix' => "src/$name"], 'explicit', $ids['scan']);
            $repository->saveBoundaryMembership($boundary, $ids['project'], $ids[strtolower($name)], $ids['scan']);
        }
        $rank = $queries->suggestLocation($ids['project'], 'Checkout', limit: 1);
        self::assertSame('complete', $rank->answer?->state);
        self::assertTrue($rank->presentation['candidates']['more']);
        self::assertSame('partial', $queries->suggestLocation($ids['project'], 'Checkout', maxMembers: 1)->answer?->state);
    }

    public function testDiffCountsAndFindings(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $repository->completeScan($project, $ids['scan']);
        $repository->archiveActiveSnapshot($project, hash('sha256', '{}'), 5);
        $next = StableId::scan($project, 'diff-next');
        $repository->createScan($next, $project, 'incremental', hash('sha256', 'scanner-next'));
        foreach (['A', 'B'] as $name) {
            $repository->saveBoundary(StableId::boundary($project, $name, 'explicit'), $project, $name, ['path_prefix' => "src/$name"], 'explicit', $next);
        }
        $repository->completeScan($project, $next);
        $diff = QueryServices::wire($pdo)->diffQueries->snapshotDiff($project, $ids['scan'], maxChanges: 1);
        self::assertSame(2, $diff->presentation['changes.boundaries.added']['found'] ?? null);
        self::assertSame('complete', $diff->data['sections']['changes']['state']);
        self::assertSame('not_evaluated', $diff->data['sections']['test_findings']['state']);
    }

    public function testAllAnalyticalConstructorsSupplyExplicitCoverage(): void
    {
        $checked = 0;
        $root = self::repositoryRoot() . '/src/Query';
        foreach ([...glob("$root/*.php") ?: [], ...glob("$root/*/*.php") ?: []] as $path) {
            if (in_array(basename($path), ['AgentBriefService.php', 'DiagramExportService.php', 'GroupMarks.php'], true)) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (!str_contains($source, 'ResultEnvelope') && !str_contains($source, 'ResultFactory')) {
                continue;
            }
            [$count, $problems] = self::checkCoverage($source, basename($path) === 'AnnotationService.php');
            $checked += $count;
            self::assertSame([], $problems, $path);
        }
        self::assertGreaterThan(0, $checked);
    }

    public function testCoverageCheckRejectsBypassesAndDisplayDependentVerdicts(): void
    {
        $source = <<<'PHP'
            <?php
            use Knossos\Result\ResultEnvelope;
            use Knossos\Result\ResultFactory as Factory;
            new ResultEnvelope('p', 's', 'sum', []);
            Factory::operation('p', 's', 'sum', []);
            Factory::analysis('p', 's', 'sum', [], answer:
                $truncated ? Answer::partial('limit') : Answer::complete());
            new ResultEnvelope('p', 's', 'sum', [], answer: $preview->any() ? $a : $b);
            Factory::analysis('p', 's', 'sum', [], truncated: $truncated, answer: $answer);
            PHP;
        self::assertSame([5, [
            4 => 'Missing explicit answer',
            5 => 'Operation in analytical query',
            6 => 'Display-dependent answer',
            8 => 'Display-dependent answer',
        ]], self::checkCoverage($source));
    }

    /** @return array{int, array<int, string>} Number of result producers and problems by source line. */
    private static function checkCoverage(string $source, bool $annotations = false): array
    {
        $nodes = (new ParserFactory())->createForHostVersion()->parse($source) ?? [];
        $nodes = (new NodeTraverser(new NameResolver()))->traverse($nodes);
        $finder = new NodeFinder();
        $start = 0;
        if ($annotations) {
            $listing = $finder->findFirst($nodes, static fn(Node $node): bool => $node instanceof Node\Stmt\ClassMethod && $node->name->toString() === 'listAnnotations');
            self::assertNotNull($listing);
            $start = $listing->getStartLine();
        }
        $checked = 0;
        $problems = [];
        foreach ($finder->findInstanceOf($nodes, Node\Expr\CallLike::class) as $call) {
            if ($call->getStartLine() < $start) {
                continue;
            }
            if ($call instanceof Node\Expr\StaticCall && $call->class instanceof Node\Name && $call->class->toString() === 'Knossos\Result\ResultFactory') {
                ++$checked;
                if (!$call->name instanceof Node\Identifier || $call->name->toString() !== 'analysis') {
                    $problems[$call->getStartLine()] = 'Operation in analytical query';
                    continue;
                }
            } elseif ($call instanceof Node\Expr\New_ && $call->class instanceof Node\Name && $call->class->toString() === 'Knossos\Result\ResultEnvelope') {
                ++$checked;
            } else {
                continue;
            }
            $answer = null;
            foreach ($call->getArgs() as $argument) {
                if ($argument->name?->toString() === 'answer') {
                    $answer = (new Standard())->prettyPrintExpr($argument->value);
                }
            }
            if ($answer === null || $answer === 'null') {
                $problems[$call->getStartLine()] = 'Missing explicit answer';
            } elseif (preg_match('/truncated\b|->any\(\)/i', $answer)) {
                $problems[$call->getStartLine()] = 'Display-dependent answer';
            }
        }
        return [$checked, $problems];
    }

    public function testAmbiguityAndTraversalLimitsSurviveOneRowPreviews(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        foreach (['Sales', 'Orders'] as $name) {
            $canonical = "$name\\Ledger";
            $node = StableId::symbol($project, 'php', 'class', $canonical);
            $repository->saveNode($node, $project, 'php', 'class', $canonical, 'Ledger', null, $ids['file'], 3, 18, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
            $repository->saveEdge(StableId::edge($project, 'calls', $node, $ids['checkout'], 'call'), $project, 'calls', $node, $ids['checkout'], $ids['file'], 3, 3, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $services = QueryServices::wire($pdo);
        foreach ([
            $services->componentQueries->inspectComponent($project, 'Ledger'),
            $services->componentQueries->listUsages($project, 'Ledger'),
            $services->flowQueries->explainFlow($project, 'Ledger', 'Checkout'),
            $services->impactQueries->impactAnalysis($project, 'Ledger', byFile: false),
        ] as $result) {
            self::assertSame(['ambiguous_target'], $result->answer?->reasons);
        }
        $listing = $services->componentQueries->findComponent($project, 'Ledger', 1);
        self::assertTrue($listing->data['ambiguous']);
        self::assertSame('complete', $listing->answer?->state);
        $walk = $services->impactQueries->impactAnalysis($project, 'Checkout', limit: 1, byFile: false);
        self::assertSame('partial', $walk->answer?->state);
        self::assertSame(['result_limit'], $walk->answer->reasons);
        self::assertSame(['found' => 2, 'shown' => 1, 'more' => true], $walk->presentation['dependants']);
        $horizon = $services->impactQueries->impactAnalysis($project, 'InvoiceService', maxDepth: 1, byFile: false);
        self::assertSame(['depth_horizon'], $horizon->answer?->reasons);
        self::assertFalse($horizon->presentation['dependants']['more']);
    }


    /** @return iterable<string, array{bool}> */
    public static function directComponents(): iterable
    {
        yield 'one walk' => [false];
        yield 'overlapping walks' => [true];
    }

    #[DataProvider('directComponents')]
    public function testMergedWalkCountsOverlappingOverflowOnce(bool $both): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $pdo->exec('DELETE FROM edges');
        if (!$both) {
            $pdo->prepare('UPDATE nodes SET file_id = NULL WHERE id = ?')->execute([$ids['invoice']]);
        }
        foreach (['Sales', 'Orders'] as $name) {
            $id = StableId::symbol($project, 'php', 'class', $name);
            $repository->saveNode($id, $project, 'php', 'class', $name, $name, null, null, null, null, 'ast', 'certain', [], 'php:file:src/Other.php', $ids['scan']);
            foreach ([$ids['checkout'], $ids['invoice']] as $target) {
                $repository->saveEdge(StableId::edge($project, 'calls', $id, $target, 'call'), $project, 'calls', $id, $target, $ids['file'], 3, 3, 'ast', 'certain', [], 'php:file:src/Other.php', $ids['scan']);
            }
        }
        $repository->completeScan($project, $ids['scan']);
        $result = QueryServices::wire($pdo)->changeQueries->changedFilesImpact($project, files: ['src/Checkout.php'], limit: 1);
        self::assertSame(['found' => 2, 'shown' => 1, 'more' => true], $result->presentation['impacted_components']);
        self::assertSame('partial', $result->answer?->state);
    }

    public function testUnresolvedChangeDoesNotDiscardProjectPolicyCount(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        foreach (['checkout', 'invoice'] as $key) {
            $boundary = StableId::boundary($project, $key, 'explicit');
            $boundaries[$key] = $boundary;
            $repository->saveBoundary($boundary, $project, $key, ['path_prefix' => "src/$key"], 'explicit', $ids['scan']);
            $repository->saveBoundaryMembership($boundary, $project, $ids[$key], $ids['scan']);
        }
        $repository->completeScan($project, $ids['scan']);
        $policy = ['id' => 'deny', 'from_boundary' => $boundaries['checkout'], 'deny_targets' => [$boundaries['invoice']], 'edge_kinds' => ['calls']];
        $review = QueryServices::wire($pdo)->reviewQueries->reviewDiff($project, files: ['missing.php'], policies: [$policy], budgets: []);
        $check = $review->data['policy_check'];
        self::assertSame('complete', $check['sections']['total_violations']['state']);
        self::assertSame('inconclusive', $check['sections']['touching_violation_count']['state']);
        self::assertSame('partial', $check['answer']['state']);
        self::assertSame('partial', $review->answer?->state);
    }

}
