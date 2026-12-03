<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Reconciliation\NamedFiles;
use Knossos\Store\EnrichedFacts;
use Knossos\Store\GraphRepository;
use Knossos\Store\StableId;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\SyntheticGraph;
use Knossos\Tests\Phpunit\Support\WidePolicyOracle;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;

/**
 * The policy check reads each edge's ids and kind alone and fills in names,
 * kinds and evidence only for the violations it lists. Reading the wide row
 * per edge (names, attributes, evidence path) was three quarters of its time,
 * and on this repository a 1000 ms check stopped at 55k of 123k edges.
 *
 * The narrow read must report what the wide one did: the same violations in
 * the same order, the same counts and evidence, and the same bounds. The wide
 * path is kept as {@see WidePolicyOracle} and both run over one graph.
 */
#[Group('query')]
final class PolicyNarrowStreamTest extends KnossosTestCase
{
    private const KINDS = ['calls', 'imports', 'extends', 'implements', 'references'];

    /**
     * @param list<array<string, mixed>> $policies
     * @param array{min?: string, limit?: int, max_edges?: int, files?: list<string>, touching?: int, include?: bool} $options
     */
    #[DataProvider('scenarios')]
    public function testTheNarrowCheckReportsWhatTheWideOneDid(array $policies, array $options): void
    {
        [$pdo, $project, $nodes] = $this->graph();
        $touching = array_slice($nodes, 0, $options['touching'] ?? 0);
        $include = ($options['include'] ?? false) ? static fn(array $edge): bool => crc32($edge['source_id'] . $edge['target_id'] . $edge['kind']) % 3 !== 0 : null;
        $args = [$options['min'] ?? 'possible', $options['limit'] ?? 100, $options['max_edges'] ?? 500_000, $options['files'] ?? [], $touching, $include];

        $result = ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries->checkArchitecture($project, $this->resolve($policies, $project), $args[0], $args[1], $args[2], 5000, $args[3], $args[4], $args[5]);
        $expected = WidePolicyOracle::check($pdo, $project, $result->data['policies_evaluated'], ...$args);

        self::assertSame($expected['violations'], $result->data['violations']);
        self::assertSame($expected['evidence'], $result->evidence);
        $bounds = $result->data['bounds'];
        self::assertSame([$expected['edges_examined'], $expected['violation_count'], $expected['truncation_reasons']], [$bounds['edges_examined'], $bounds['violation_count'], $bounds['truncation_reasons']]);
        self::assertSame($expected['truncation_reasons'] !== [], $result->truncated);
        self::assertGreaterThan(0, $expected['edges_examined']);
    }

    /** @return iterable<string, array{0: list<array<string, mixed>>, 1: array<string, mixed>}> */
    public static function scenarios(): iterable
    {
        $mixed = [
            ['id' => 'api-not-infra', 'from_boundary' => 'Api', 'deny_targets' => ['Infra', '@external']],
            ['id' => 'domain-allow', 'from_boundary' => 'Domain', 'allow_targets' => ['Shared', '@external']],
            ['id' => 'shared-no-unplaced', 'from_boundary' => 'Shared', 'deny_targets' => ['@unassigned', 'Api'], 'edge_kinds' => ['calls', 'imports']],
            ['id' => 'api-allow-imports', 'from_boundary' => 'Api', 'allow_targets' => ['Domain'], 'edge_kinds' => ['imports', 'extends']],
        ];
        yield 'past 100 violations, counted exactly' => [$mixed, []];
        yield 'a short page' => [$mixed, ['limit' => 7]];
        yield 'the edge budget' => [$mixed, ['max_edges' => 61]];
        yield 'probable and above' => [$mixed, ['min' => 'probable']];
        yield 'one source file' => [$mixed, ['files' => ['src/Api.php']]];
        yield 'edges touching some components' => [$mixed, ['touching' => 9]];
        yield 'an include filter' => [$mixed, ['include' => true, 'limit' => 20]];
        yield 'a narrow kind' => [[['id' => 'infra-imports', 'from_boundary' => 'Infra', 'deny_targets' => ['Api', 'Domain', '@unassigned'], 'edge_kinds' => ['implements']]], []];
        yield 'external against unassigned' => [[
            ['id' => 'no-vendor', 'from_boundary' => 'Infra', 'deny_targets' => ['@external']],
            ['id' => 'only-vendor', 'from_boundary' => 'Infra', 'allow_targets' => ['@external']],
        ], ['limit' => 50]];
    }

    /** An edge to project code in no boundary, neither external nor a stand-in, is `@unassigned`: a deny of `@external` stays silent on it. */
    public function testAnUnplacedTargetIsNeverExternal(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $loose = StableId::symbol($project, 'python', 'package', 'loose');
        $repository->saveNode($loose, $project, 'python', 'package', 'loose', 'loose', null, $ids['file'], 1, 1, 'ast', 'certain', ['external' => false], 'python:file:loose/__init__.py', $ids['scan']);
        $repository->saveEdge(StableId::edge($project, 'imports', $ids['checkout'], $loose, 'loose'), $project, 'imports', $ids['checkout'], $loose, $ids['file'], 4, 4, 'ast', 'certain', [], 'php:file:src/Checkout.php', $ids['scan']);
        $backend = StableId::boundary($project, 'Backend', 'explicit');
        $repository->saveBoundary($backend, $project, 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $project, $ids['checkout'], $ids['scan']);
        $repository->completeScan($project, $ids['scan']);
        $check = static fn(string $denied): array => ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries->checkArchitecture($project, [
            ['id' => 'deny', 'from_boundary' => $backend, 'deny_targets' => [$denied]],
        ])->data;

        // Both edges (to InvoiceService and to the package) reach targets in no boundary and outside every vendor.
        self::assertSame(0, $check('@external')['bounds']['violation_count']);
        $unassigned = $check('@unassigned');
        $targets = array_map(static fn(array $v): string => $v['target']['canonical_name'], $unassigned['violations']);
        sort($targets);
        self::assertSame(['App\\InvoiceService', 'loose'], $targets);
        self::assertSame([['type' => 'denied_target', 'targets' => ['@unassigned']]], $unassigned['violations'][0]['reasons']);
    }

    /**
     * A listed violation whose edge is gone by the fill-in, as a caller's own
     * transaction can lose one, is left out of the listing rather than failing
     * the check; the count still holds it, as the stream saw it.
     */
    public function testAListedEdgeGoneBeforeTheFillInIsLeftOut(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        $backend = StableId::boundary($project, 'Backend', 'explicit');
        $repository->saveBoundary($backend, $project, 'Backend', ['path_prefix' => 'src'], 'explicit', $ids['scan']);
        $repository->saveBoundaryMembership($backend, $project, $ids['checkout'], $ids['scan']);
        $repository->completeScan($project, $ids['scan']);
        $policies = [['id' => 'no-unplaced', 'from_boundary' => $backend, 'deny_targets' => ['@unassigned']]];
        $policyQueries = ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries;
        $whole = $policyQueries->checkArchitecture($project, $policies);
        self::assertCount(1, $whole->data['violations']);
        $lost = $whole->data['violations'][0]['relationship']['id'];

        // The caller's transaction, in which the check runs: the edge goes once the stream has listed it.
        $pdo->beginTransaction();
        try {
            $result = $policyQueries->checkArchitecture($project, $policies, include: static function (array $edge) use ($pdo, $lost): bool {
                if ($edge['id'] === $lost) {
                    $pdo->prepare('DELETE FROM edges WHERE id = ?')->execute([$lost]);
                }

                return true;
            });
        } finally {
            $pdo->rollBack();
        }

        self::assertSame([], $result->data['violations']);
        self::assertSame([], $result->evidence);
        self::assertSame(1, $result->data['bounds']['violation_count']);
    }

    /**
     * 150,000 edges, every one governed by a policy, are judged inside the
     * default second: the wide read took about 2.3 s for them on a developer
     * machine and stopped short.
     *
     * The verdict is the check's own (a run that ran out of time names
     * `time_limit`), and a busy host gets three tries: the wide read never
     * fits, so a retry cannot hide a regression to it.
     *
     * Under pcov coverage, as every CI shard runs, the budget is 2000 ms. Coverage
     * nearly doubles the check (0.5 s to 0.9-1.0 s in the quality image), and
     * a throttled core there stopped at 104k edges of the default second.
     * Without coverage the wide read (1.2 s in the image, 2.3 s on SQLite
     * 3.54) fails the default second; under coverage it takes about 1.9 s, so
     * there the time alone no longer tells the two apart. What does is the
     * statements: only the fill-in reads a name, and for at most a page of
     * edges, where the wide read named both ends of every edge it streamed.
     */
    #[RunInSeparateProcess]
    #[Group('slow')]
    public function testOneHundredFiftyThousandGovernedEdgesFitTheDefaultBudget(): void
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        SyntheticGraph::seed($pdo, $ids, 15_000, 10);
        $odd = StableId::boundary($project, 'Odd', 'explicit');
        $even = StableId::boundary($project, 'Even', 'explicit');
        $insert = $pdo->prepare("INSERT INTO boundaries (id, project_id, name, matcher_json, source, last_scan_id) VALUES (?, ?, ?, '{}', 'explicit', ?)");
        $insert->execute([$odd, $project, 'Odd', $ids['scan']]);
        $insert->execute([$even, $project, 'Even', $ids['scan']]);
        $pdo->prepare('INSERT INTO boundary_memberships (boundary_id, project_id, node_id, last_scan_id) SELECT CASE CAST(substr(id, -1) AS INTEGER) % 2 WHEN 1 THEN ? ELSE ? END, project_id, id, ? FROM nodes WHERE project_id = ? AND id LIKE \'node:%\'')
            ->execute([$odd, $even, $ids['scan'], $project]);
        $repository->completeScan($project, $ids['scan']);
        $total = (int) $pdo->query("SELECT COUNT(*) FROM edges WHERE kind IN ('calls', 'imports')")->fetchColumn();
        $policies = [['id' => 'odd-not-even', 'from_boundary' => $odd, 'deny_targets' => [$even]], ['id' => 'even-not-odd', 'from_boundary' => $even, 'deny_targets' => [$odd]]];

        // Collecting, as tools/pcov-prepend.php does when this is set. pcov loaded but idle costs about a third (0.7 s), inside the second.
        $timeoutMs = extension_loaded('pcov') && (bool) ini_get('pcov.enabled') && (string) getenv('KNOSSOS_PHP_COVERAGE_DIR') !== '' ? 2000 : 1000;

        $bounds = [];
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [RecordingStatement::class]);
        RecordingStatement::drain();
        try {
            for ($try = 0; $try < 3; ++$try) {
                $bounds = ArchitectureQueryService::forDatabase($pdo)->services()->policyQueries->checkArchitecture($project, $policies, timeoutMs: $timeoutMs)->data['bounds'];
                if ($bounds['truncation_reasons'] === ['result_limit']) {
                    break;
                }
            }
        } finally {
            $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
        }
        $named = array_values(array_filter(RecordingStatement::drain(), static fn(array $run): bool => str_contains($run[0], 'canonical_name')));

        self::assertGreaterThan(145_000, $total);
        self::assertSame([$total, ['result_limit']], [$bounds['edges_examined'], $bounds['truncation_reasons']]);
        // A timing-free guard: each run read names once, for the hundred listed edges alone.
        self::assertNotSame([], $named);
        foreach ($named as [$sql, $params]) {
            self::assertStringContainsString('json_each', $sql);
            self::assertCount(100, json_decode((string) ($params[0] ?? '[]'), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    /**
     * Boundary names in policies resolved to ids, with the source spelled out where two boundaries share a name.
     *
     * @param list<array<string, mixed>> $policies
     * @return list<array<string, mixed>>
     */
    private function resolve(array $policies, string $project): array
    {
        $id = static fn(string $name): string => str_starts_with($name, '@') ? $name : StableId::boundary($project, $name, 'explicit');
        foreach ($policies as &$policy) {
            $policy['from_boundary'] = $id($policy['from_boundary']);
            foreach (['allow_targets', 'deny_targets'] as $key) {
                if (isset($policy[$key])) {
                    $policy[$key] = array_map($id, $policy[$key]);
                }
            }
        }

        return $policies;
    }

    /**
     * About 900 edges among 60 components in four boundaries (some in two, a
     * duplicate name under another source, some in none), vendor stand-ins,
     * external and internal packages, a named file whose edges carry their
     * path in the node, enricher edges and every confidence.
     *
     * @return array{0: PDO, 1: string, 2: list<string>}
     */
    private function graph(): array
    {
        [$pdo, $repository, $ids] = $this->storeFixture();
        $project = $ids['project'];
        mt_srand(57);
        $files = [];
        foreach (['src/Api.php', 'src/Domain.php', 'src/Infra.php'] as $path) {
            $files[$path] = StableId::file($project, $path);
            $repository->saveFile($files[$path], $project, $path, hash('sha256', $path), 10, 1, 'php', '0.1.0', $ids['scan']);
        }
        $boundaries = [];
        foreach ([['Api', 'explicit'], ['Domain', 'explicit'], ['Infra', 'explicit'], ['Shared', 'explicit'], ['Api', 'inferred']] as [$name, $source]) {
            $boundaries[] = $id = StableId::boundary($project, $name, $source);
            $repository->saveBoundary($id, $project, $name, ['path_prefix' => 'src/' . $name], $source, $ids['scan']);
        }
        $nodes = $this->components($repository, $ids, array_values($files), $boundaries);
        $targets = [...$nodes, ...$this->outsiders($repository, $ids)];
        $fileIds = [...array_values($files), null];
        for ($index = 0; $index < 900; ++$index) {
            $source = $nodes[mt_rand(0, count($nodes) - 1)];
            $target = $targets[mt_rand(0, count($targets) - 1)];
            $kind = self::KINDS[mt_rand(0, count(self::KINDS) - 1)];
            $file = $fileIds[mt_rand(0, 3)];
            $repository->saveEdge(
                StableId::edge($project, $kind, $source, $target, (string) $index),
                $project,
                $kind,
                $source,
                $target,
                $file,
                $index % 50 + 1,
                $index % 50 + 2,
                mt_rand(0, 9) === 0 ? EnrichedFacts::ORIGIN : 'ast',
                ['certain', 'probable', 'possible'][mt_rand(0, 2)],
                [],
                'php:file:src/Api.php',
                $ids['scan'],
            );
        }
        $repository->completeScan($project, $ids['scan']);

        return [$pdo, $project, $nodes];
    }

    /**
     * Sixty project components spread over the files, each in no, one or two boundaries, and a named file.
     *
     * @param array<string, string> $ids
     * @param list<string> $files
     * @param list<string> $boundaries
     * @return list<string>
     */
    private function components(GraphRepository $repository, array $ids, array $files, array $boundaries): array
    {
        $project = $ids['project'];
        $nodes = [];
        for ($index = 0; $index < 60; ++$index) {
            $name = sprintf('App\\C%02d', $index);
            $kind = ['class', 'function', 'method'][$index % 3];
            $nodes[] = $id = StableId::symbol($project, 'php', $kind, $name);
            $repository->saveNode($id, $project, 'php', $kind, $name, $name, null, $files[$index % 3], 1, 9, 'ast', 'certain', [], 'php:file:src/Api.php', $ids['scan']);
            foreach (array_unique([mt_rand(-2, 4), mt_rand(-6, 4)]) as $boundary) {
                if ($boundary >= 0) {
                    $repository->saveBoundaryMembership($boundaries[$boundary], $project, $id, $ids['scan']);
                }
            }
        }
        $named = StableId::symbol($project, 'shell', 'file', 'bin/run.sh');
        $repository->saveNode($named, $project, 'shell', 'file', 'bin/run.sh', 'run.sh', null, null, null, null, 'ast', 'certain', ['path' => 'bin/run.sh'], NamedFiles::OWNER, $ids['scan']);
        $repository->saveBoundaryMembership($boundaries[2], $project, $named, $ids['scan']);

        return [...$nodes, $named];
    }

    /**
     * Targets in no boundary: vendor stand-ins, an npm package marked external, and an internal package.
     *
     * @param array<string, string> $ids
     * @return list<string>
     */
    private function outsiders(GraphRepository $repository, array $ids): array
    {
        $project = $ids['project'];
        $outsiders = [];
        foreach ([['php', 'external_class', 'Vendor\\Client', []], ['php', 'external_function', 'strlen', []], ['typescript', 'package', 'react', ['external' => true]], ['python', 'package', 'tools', []], ['typescript', 'package', 'lodash', ['external' => 1]]] as [$language, $kind, $name, $attributes]) {
            $outsiders[] = $id = StableId::symbol($project, $language, $kind, $name);
            $repository->saveNode($id, $project, $language, $kind, $name, $name, null, null, null, null, 'ast', 'certain', $attributes, 'knossos.external', $ids['scan']);
        }

        return $outsiders;
    }
}
