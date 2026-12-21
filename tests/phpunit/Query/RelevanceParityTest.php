<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Bundle\GraphBundleDecoder;
use Knossos\Bundle\GraphBundleService;
use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\RequestBudget;
use Knossos\Reconciliation\EdgeCollapse;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Scan\ProjectScanService;
use Knossos\Scanner\Protocol\Confidence;
use Knossos\Scanner\Protocol\EdgeFact;
use Knossos\Scanner\Protocol\Evidence;
use Knossos\Scanner\Protocol\Origin;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Co-edits may distinguish comparable observations but cannot supply a missing one. */
#[Group('query')]
final class RelevanceParityTest extends KnossosTestCase
{
    public function testHistoryCannotOverrideBoundary(): void
    {
        [$query, $id, $generation] = $this->fixture();
        $context = $query->services()->contextQueries;
        $locations = $query->services()->locationQueries->suggestLocation($id, 'invoice printer');
        self::assertNull($locations->historyGeneration);
        $missing = $context->architectureContext($id, 'invoice printer', ['Missing.php'], 100000);
        self::assertNull($missing->historyGeneration);
        self::assertArrayNotHasKey('historical_suggestions', $missing->data);
        $seeded = $context->architectureContext($id, 'invoice printer', ['Billing/Invoice.php'], 100000, deferFit: true);
        $rows = $seeded->data['context']['sections']['locations']['content']['data']['candidates'];
        self::assertSame(['Strong', 'Zulu', 'Alpha'], array_column(array_column($rows, 'boundary'), 'name'));
        self::assertSame('structural_fit', $rows[0]['reason_code']);
        self::assertSame(3, $rows[1]['shared_commits']);
        self::assertSame($generation, $seeded->historyGeneration);
        self::assertStringNotContainsString('DeliveryInvoicePrinter', json_encode($rows, JSON_THROW_ON_ERROR));
        self::assertContains('Other.php', array_column($seeded->data['historical_suggestions'], 'path'));
        self::assertNotContains('Zulu/Printer.php', array_column($seeded->data['historical_suggestions'], 'path'));
        $impact = $seeded->data['context']['sections']['change_impact']['content']['data']['impacted_components'];
        self::assertSame(['Zulu/Printer.php', 'Alpha/Printer.php'], array_column($impact, 'path'));
        self::assertSame(3, $impact[0]['shared_commits']);
        self::assertSame('structural', $impact[0]['reason_code']);
    }

    public function testContextRanksBeyondThePreview(): void
    {
        [$query, $id] = $this->fixture(static function (string $root): void {
            foreach (range(1, 50) as $i) {
                file_put_contents("$root/Middle$i.php", "<?php class Middle$i { function run() { return Invoice::total(); } }");
            }
        });
        $result = $query->services()->contextQueries->architectureContext($id, files: ['Billing/Invoice.php'], maxBytes: 100000, deferFit: true);
        $section = 'context.sections.change_impact.content.data.impacted_components';
        $change = $result->data['context']['sections']['change_impact']['content'];
        self::assertSame(['found' => 52, 'shown' => 25, 'more' => true], $result->presentation[$section]);
        self::assertSame($result->presentation[$section], $change['presentation']['impacted_components']);
        self::assertSame('Zulu/Printer.php', $change['data']['impacted_components'][0]['path']);
        self::assertSame(array_slice($result->ranked[$section], 0, 25), $change['data']['impacted_components']);
        self::assertNotContains('Zulu/Printer.php', array_column($result->data['historical_suggestions'], 'path'));
        self::assertNotContains('result_limit', $change['answer']['reasons']);
    }

    public function testIncompleteDeclarationsCannotSupplyASeed(): void
    {
        [$query, $id] = $this->fixture(static function (string $root): void {
            $classes = array_map(static fn(int $i): string => "class Extra$i {}", range(1, 1000));
            file_put_contents("$root/Billing/Invoice.php", ' ' . implode(' ', $classes), FILE_APPEND);
        });
        $context = $query->services()->contextQueries;
        foreach ([['Billing/Invoice.php'], ['Billing/Invoice.php', 'Zulu/Printer.php']] as $files) {
            $result = $context->architectureContext($id, 'invoice printer', $files, 100000, 5000, deferFit: true);
            self::assertContains('direct_component_limit', $result->answer->reasons);
            self::assertNull($result->historyGeneration);
            self::assertArrayNotHasKey('historical_suggestions', $result->data);
        }
    }

    public function testRepeatedConstructorSites(): void
    {
        [$query, $id] = $this->fixture(static function (string $root): void {
            file_put_contents("$root/Make.php", '<?php function make() { return [new Invoice(), new Invoice()]; }');
        });
        $result = $query->listUsages($id, 'Invoice', ['constructs'], limit: 1);
        self::assertSame(2, $result->data['bounds']['total_matched']);
        self::assertSame(2, $result->data['bounds']['outside_tests']);
        self::assertSame([1, 1], array_column($result->ranked['usages'], 'start_line'));
        self::assertCount(2, array_unique(array_column($result->ranked['usages'], 'occurrence_id')));
        self::assertCount(1, array_unique(array_column($result->ranked['usages'], 'edge_id')));
    }

    public function testOnlyStrictBundlesLimitUsageCountsToGraphEdges(): void
    {
        [$query, $id, , $pdo] = $this->fixture(static function (string $root): void {
            file_put_contents("$root/Make.php", '<?php function make() { return [new Invoice(), new Invoice()]; }');
        });
        $bundles = new GraphBundleService($pdo);
        foreach (['none', 'paths', 'strict'] as $mode) {
            $import = $bundles->import($bundles->export($id, $mode))->projectId;
            $strict = $mode === 'strict';
            foreach ([['Invoice::total', 'calls', 3], ['Invoice', 'constructs', 2]] as [$symbol, $kind, $sites]) {
                $result = $query->listUsages($import, $symbol, [$kind], limit: 1);
                $count = $strict ? $sites - 1 : $sites;
                self::assertSame($count, $result->data['bounds']['total_matched']);
                self::assertSame($count, $result->data['bounds']['outside_tests']);
                self::assertSame($count, $result->presentation['usages']['found']);
                self::assertSame($strict ? 'partial' : 'complete', $result->answer->state);
                if ($strict) {
                    self::assertSame(['strict_bundle_site_redaction'], $result->answer->reasons);
                    self::assertSame('graph_edges', $result->data['bounds']['count_unit']);
                    self::assertStringContainsString('graph edge', $result->summary);
                    self::assertStringContainsString('repeated', $result->summary);
                    self::assertSame([], $result->data['usages'][0]['attributes']);
                }
            }
            self::assertSame('complete', $query->listUsages($import, 'Invoice', ['extends'])->answer->state);
        }
    }

    public function testStrictUsageLimitsSurviveReexportWithoutDisclosingImportName(): void
    {
        [$query, $id, , $pdo] = $this->fixture();
        $bundles = new GraphBundleService($pdo);
        $strict = $bundles->import($bundles->export($id, 'strict'), 'Private alias')->projectId;
        self::assertSame($bundles->export($strict), $bundles->export($strict));
        foreach (['none', 'paths'] as $mode) {
            $bytes = $bundles->export($strict, $mode);
            $bundle = (new GraphBundleDecoder())->decodeAndValidate($bytes);
            self::assertSame('strict', $bundle['manifest']['redaction']);
            self::assertSame('redacted', $bundle['payload']['project_name']);
            $copy = $bundles->import($bytes)->projectId;
            self::assertSame(['strict_bundle_site_redaction'], $query->listUsages($copy, 'Invoice::total')->answer->reasons);
        }
    }

    public function testEachCallKeepsItsOwnIdentityBeforeTheCut(): void
    {
        [$query, $id, $generation, $pdo] = $this->fixture();
        $plain = ArchitectureQueryService::forDatabase($pdo)->listUsages($id, 'Invoice::total');
        self::assertSame(['Alpha/Printer.php', 'Zulu/Printer.php', 'Zulu/Printer.php'], array_column($plain->data['usages'], 'path'));
        self::assertNull($plain->historyGeneration);
        $result = $query->listUsages($id, 'Invoice::total', limit: 1);
        self::assertSame(3, $result->data['bounds']['total_matched']);
        self::assertSame(3, $result->data['bounds']['outside_tests']);
        self::assertSame('Zulu/Printer.php', $result->data['usages'][0]['path']);
        self::assertSame($generation, $result->historyGeneration);
        self::assertSame(3, $result->data['usages'][0]['shared_commits']);
        self::assertSame([1, 1], array_column($result->ranked['usages'], 'start_line'));
        self::assertCount(2, array_unique(array_column($result->ranked['usages'], 'occurrence_id')));
        self::assertCount(1, array_unique(array_column($result->ranked['usages'], 'edge_id')));
    }

    public function testUsageContinuationAndRiskText(): void
    {
        [, $id, , , $root] = $this->fixture();
        $this->withoutAmbientAllowedRoots(function () use ($root, $id): void {
            $call = function (string ...$arguments) use ($root): string {
                [$exit, $text, $error] = $this->runFixtureCommandOutput([
                    PHP_BINARY, self::repositoryRoot() . '/bin/knossos', ...$arguments, '--db=' . dirname($root) . '/graph.sqlite',
                ]);
                self::assertSame(0, $exit, $error);
                return $text;
            };
            $plain = json_decode($call('list-usages', $id, 'Invoice::total', '--limit=1', '--json'), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('Alpha/Printer.php', $plain['data']['usages'][0]['path']);
            $first = json_decode($call('list-usages', $root, 'Invoice::total', '--limit=1', '--json'), true, flags: JSON_THROW_ON_ERROR);
            $row = $first['data']['usages'][0];
            self::assertSame('Zulu/Printer.php', $row['path']);
            $args = array_column($first['actions'], null, 'section')['usages']['args'];
            self::assertSame($root, $args['project_id']);
            $page = json_decode($call('continue-result', $root, $args['cursor'], '--json'), true, flags: JSON_THROW_ON_ERROR);
            $next = $page['data']['rows'][0];
            self::assertNotSame($row['occurrence_id'], $next['occurrence_id']);
            self::assertSame(3, $next['shared_commits']);
            self::assertSame('certain', $next['confidence']);
            self::assertStringContainsString('3/3', $call('list-usages', $root, 'Invoice::total'));
            $risk = $call('change-impact', $root, 'Invoice::total');
            self::assertStringContainsString('Risk', $risk);
            self::assertStringContainsString('fan-in 2', $risk);
        });
    }

    public function testIgnoredCallerRemainsStructuralWithoutHistoricalPromotion(): void
    {
        [$query, $id, , , $root] = $this->fixture();
        file_put_contents("$root/.gitignore", "Zulu/Printer.php\n");
        $result = $query->listUsages($id, 'Invoice::total');
        self::assertSame(['Alpha/Printer.php', 'Zulu/Printer.php', 'Zulu/Printer.php'], array_column($result->data['usages'], 'path'));
        self::assertNull($result->historyGeneration);
    }

    public function testOnePositionKeepsOnlyItsStrongestObservation(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $path = 'src/Checkout.php';
        $collapse = new EdgeCollapse($ids['project'], [$path => $ids['file']]);
        foreach ([[50, Confidence::Possible], [50, Confidence::Certain], [55, Confidence::Probable]] as [$end, $confidence]) {
            $edge = new EdgeFact('calls', 'source', 'target', Origin::Ast, $confidence, new Evidence($path, 12, 12), ['_call_end' => $end]);
            $collapse->add($edge, $ids['checkout'], $ids['invoice'], 'test');
        }
        $record = array_values($collapse->records())[0];
        $repository->completeScan($ids['project'], $ids['scan']);
        $pdo->prepare("UPDATE edges SET attributes_json = ? WHERE kind = 'calls'")->execute([json_encode($record['attributes'], JSON_THROW_ON_ERROR)]);
        $query = ArchitectureQueryService::forDatabase($pdo);
        $all = $query->listUsages($ids['project'], $ids['invoice']);
        self::assertSame(['certain', 'probable'], array_column($all->data['usages'], 'confidence'));
        $certain = $query->listUsages($ids['project'], $ids['invoice'], minConfidence: 'certain');
        self::assertSame(1, $certain->data['bounds']['total_matched']);
    }

    public function testRiskReportsUnweightedContextAndWeightedContributions(): void
    {
        [$query, $id] = $this->fixture();
        $result = $query->services()->changeQueries->changeImpact($id, 'Invoice::total', 90, 500, 4, 100, [], 'possible', 1000);
        self::assertStringNotContainsString('_call_sites', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame('risk', $result->data['ordering']['mode']);
        $row = $result->data['risk_ranking'][0];
        self::assertSame(15, $row['score']);
        self::assertSame(2, $row['fan_in']);
        self::assertNotNull($row['change_signals']['last_changed_at']);
        self::assertSame($row['score'], array_sum($row['factors']));
    }

    /** @return array{ArchitectureQueryService,string,string,\PDO,string} */
    private function fixture(?\Closure $prepare = null): array
    {
        if (self::locateGit() === null) {
            self::markTestSkipped('Git unavailable.');
        }
        $root = self::scratchPath('context-ranking') . '/app';
        $boundaries = [];
        foreach (['Billing', 'Delivery', 'Strong', 'Alpha', 'Zulu'] as $name) {
            mkdir("$root/$name", 0700, true);
            $boundaries[] = ['name' => $name, 'path_prefix' => $name];
        }
        $boundaries[] = ['name' => 'Overlap', 'path_prefix' => 'Delivery'];
        file_put_contents("$root/knossos.json", json_encode(['version' => 1, 'boundaries' => $boundaries, 'policies' => [
            ['id' => 'private', 'from_boundary' => 'Delivery', 'allow_targets' => ['Delivery']],
        ]], JSON_THROW_ON_ERROR));
        $git = fn(string ...$args) => $this->runFixtureCommand(['git', '-C', $root, '-c', 'user.name=Private', '-c', 'user.email=a@example.test', '-c', 'commit.gpgsign=false', ...$args]);
        $git('init', '-q');
        foreach ([1, 2, 3] as $i) {
            file_put_contents("$root/Billing/Invoice.php", "<?php class Invoice { static function total() { return $i; } }");
            file_put_contents("$root/Zulu/Printer.php", "<?php class ZuluPrinter { function run() { return Invoice::total() + Invoice::total() + $i; } }");
            file_put_contents("$root/Delivery/Printer.php", "<?php class DeliveryInvoicePrinter { const N = $i; }");
            file_put_contents("$root/Other.php", "<?php class Other { const N = $i; }");
            $git('add', '.');
            $git('commit', '-qm', 'Private subject');
        }
        file_put_contents("$root/Alpha/Printer.php", '<?php class AlphaPrinter { function run() { return Invoice::total(); } }');
        file_put_contents("$root/Strong/Printer.php", '<?php class StrongInvoicePrinter {}');
        $prepare?->__invoke($root);
        $pdo = (new RuntimeFactory(self::repositoryRoot()))->database(dirname($root) . '/graph.sqlite');
        $id = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
        $index = RuntimeFactory::historyIndex($pdo, [$root]);
        $generation = $index->refresh($id, $root, RequestBudget::start(3000, static fn(): int => hrtime(true)));
        self::assertNotNull($generation->id);
        return [ArchitectureQueryService::forDatabase($pdo, historyIndex: $index), $id, $generation->id, $pdo, $root];
    }
}
