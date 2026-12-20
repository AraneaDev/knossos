<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use Closure;
use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\ProjectReference;
use Knossos\Configuration\ProjectConfigurationLoader;
use Knossos\Mcp\ResponseOptions;
use Knossos\Mcp\ResultBudget;
use Knossos\Query\MissingGraph;
use Knossos\Query\QueryCoverage;
use Knossos\Query\QueryServices;
use Knossos\Query\StalenessProbe;
use Knossos\Result\AnalyticalProjection;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Store\ProjectRepository;
use Throwable;

/**
 * The lists behind the pane's counts, whole: every dead-code candidate, every
 * diagnostic, every declared policy. Each takes a path or a project id.
 */
final class ProjectListCommand implements CliCommand
{
    /** Candidates asked for per page: the most `architectureHealth` returns. */
    private const PAGE = 100;

    /**
     * The most diagnostics one listing holds. A project with more is better
     * narrowed by severity or path than printed whole, and every row held at
     * once ran a 100,000-diagnostic project out of PHP's default 128 MB.
     */
    private const LISTED = 10_000;

    /** The whole candidate search's time budget by default, across every page, in milliseconds. */
    private const CANDIDATE_TIMEOUT_MS = 60_000;

    /**
     * @param Closure(): int|null $clock nanoseconds, monotonic; the query services' own clock unless a test stands in
     */
    public function __construct(private readonly ?Closure $clock = null) {}

    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return in_array($command, ['dead-code', 'diagnostics', 'policies'], true);
    }

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        $specific = match ($command) {
            'dead-code' => ['db', 'json', 'reachability', 'candidate-timeout'],
            'diagnostics' => ['db', 'json', 'severity', 'path'],
            default => ['db', 'json'],
        };
        return [...$specific, 'response-profile', 'max-bytes'];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $response = $context->options->response($command, $options);
        $argument = $positionals[0] ?? throw new InvalidArgumentException(sprintf('Usage: knossos %s <path|project-id> [options]', $command));
        $context = $context->forTarget($argument, $options);
        $pdo = $context->database();
        $project = (new ProjectReference($pdo, $context->databasePath()))->resolve($argument);
        if ($command === 'policies') {
            return $this->policies($project['root'], $project['id'], $options, $context, $response);
        }

        // Pin both the scan identity and every page to one SQLite read snapshot.
        $own = !$pdo->inTransaction() && $pdo->beginTransaction();
        try {
            $snapshot = (new ProjectRepository($pdo))->find($project['id'], ['active_scan_id'])['active_scan_id'] ?? null;
            if (!is_string($snapshot) || $snapshot === '') {
                throw new MissingGraph($project['id']);
            }
            [$result, $lines, $incomplete] = match ($command) {
                'dead-code' => $this->deadCode($project['id'], $snapshot, $options, $context),
                'diagnostics' => $this->diagnostics($project['id'], $options, $context),
                default => throw new InvalidArgumentException(sprintf('Unknown command: %s', $command)),
            };
        } catch (MissingGraph $error) {
            $result = self::fit($error->result(), $command, $response);
            $context->output($result->jsonSerialize(), $context->options->flag($options, 'json'), $result->summary);
            return CliCommand::EXIT_ERROR;
        } finally {
            if ($own) {
                $pdo->commit();
            }
        }

        // A rescan during the read can only be seen after we release the transaction.
        $this->output($context, $options, $lines, $result, $command, $response);
        return $incomplete ? CliCommand::EXIT_INCOMPLETE : CliCommand::EXIT_OK;
    }

    /**
     * The boundaries and policies the project declares, read live.
     *
     * @param array<string, list<string>> $options
     */
    private function policies(string $root, string $projectId, array $options, CliCommandContext $context, ResponseOptions $response): int
    {
        try {
            $configuration = ProjectConfigurationLoader::load($root, [$root]);
        } catch (Throwable $error) {
            throw new InvalidArgumentException(sprintf('%s/knossos.json (or knossos.jsonc) could not be read: %s', $root, $error->getMessage()), 0, $error);
        }
        $file = $configuration->path ?? $root . '/knossos.json';
        $lines = [];
        foreach ($configuration->policies as $policy) {
            $deny = $policy['deny_targets'] ?? [];
            $allow = $policy['allow_targets'] ?? [];
            $lines[] = sprintf(
                '%s: %s%s%s',
                $policy['id'],
                $policy['from_boundary'],
                $deny === [] ? '' : ' may not depend on ' . implode(', ', $deny),
                $allow === [] ? '' : ' may depend only on ' . implode(', ', $allow),
            );
        }
        if ($lines === []) {
            $lines[] = 'No policies declared in ' . $file . '.';
        }
        $data = ['file' => $file, 'boundaries' => $configuration->boundaries, 'policies' => $configuration->policies];
        $result = new ResultEnvelope($projectId, '', sprintf('%d policies declared in %s.', count($configuration->policies), $file), $data, answer: Answer::complete(), presentation: QueryCoverage::lists($data));
        $context->output(
            self::fit($result, 'policies', $response)->jsonSerialize(),
            $context->options->flag($options, 'json'),
            implode("\n", $lines),
        );

        return CliCommand::EXIT_OK;
    }

    /**
     * Every diagnostic, paged through.
     *
     * @param array<string, list<string>> $options
     * @return array{ResultEnvelope, list<string>, bool}
     */
    private function diagnostics(string $projectId, array $options, CliCommandContext $context): array
    {
        $diagnostics = QueryServices::wire($context->database())->diagnosticsQueries;
        $severity = $context->options->single($options, 'severity');
        $prefix = $context->options->single($options, 'path');
        $items = [];
        $offset = 0;
        // Up to LISTED; past that the list stops and says how to narrow it.
        do {
            $page = $diagnostics->listDiagnostics($projectId, $severity, $prefix, 100, $offset);
            array_push($items, ...$page->data['diagnostics']);
            $offset = $page->data['pagination']['next_offset'];
        } while ($offset !== null && $offset < self::LISTED);
        $total = (int) $page->data['total'];
        $lines = array_map(
            static fn(array $d): string => sprintf('%s%s %s %s %s', $d['path'] ?? '(project)', $d['line'] === null ? '' : ':' . $d['line'], $d['code'], $d['severity'], $d['message']),
            $items,
        );
        $lines[] = sprintf('%d diagnostic%s.', count($items), count($items) === 1 ? '' : 's');
        $incomplete = count($items) < $total;
        if ($incomplete) {
            $lines[] = sprintf('Incomplete: listed the first %d of %d; narrow with --severity or --path.', count($items), $total);
        }
        $data = ['total' => $total, 'diagnostics' => $items];
        $result = new ResultEnvelope(
            $projectId,
            $page->snapshotId,
            sprintf('Listed %d of %d diagnostics.', count($items), $total),
            $data,
            answer: Answer::complete(),
            presentation: QueryCoverage::lists($data, ['diagnostics' => $total]),
            bounds: ['limit' => self::LISTED],
        );
        return [$result, $lines, $incomplete];
    }

    /**
     * Every candidate, paged through until the total is reached.
     *
     * @param array<string, list<string>> $options
     * @return array{ResultEnvelope, list<string>, bool}
     */
    private function deadCode(string $projectId, string $snapshot, array $options, CliCommandContext $context): array
    {
        $reachability = $context->options->single($options, 'reachability');
        if ($reachability !== null && !in_array($reachability, ['unreferenced', 'test-only'], true)) {
            throw new InvalidArgumentException('--reachability must be unreferenced or test-only.');
        }
        $budget = $context->options->integer($options, 'candidate-timeout', self::CANDIDATE_TIMEOUT_MS, 1, 600_000);
        $health = QueryServices::wire($context->database(), $this->clock)->healthQueries;
        // One budget for the whole list: each page searches again, so a per-page limit would multiply.
        $deadline = $this->now() + $budget * 1_000_000;
        $candidates = [];
        $offset = 0;
        $incomplete = false;
        do {
            $left = intdiv($deadline - $this->now(), 1_000_000);
            if ($left < 1) {
                $incomplete = true;
                break;
            }
            $page = $health->architectureHealth($projectId, limit: self::PAGE, candidateOffset: $offset, candidateTimeoutMs: min($left, 60_000));
            $found = $page->data['dead_code_candidates'];
            array_push($candidates, ...$found);
            $offset += self::PAGE;
            $bounds = $page->data['bounds'];
            $incomplete = in_array('time_limit', $bounds['candidate_truncation_reasons'], true);
        } while (!$incomplete && count($found) === self::PAGE && $offset < (int) $bounds['candidates_total']);
        $bounds ??= ['annotated_false_positives' => 0, 'annotated_intentional' => 0, 'suppressed_candidates' => 0, 'excluded_convention_discovered' => 0];
        if ($reachability !== null) {
            $wanted = $reachability === 'test-only' ? 'test_only' : 'unreferenced';
            $candidates = array_values(array_filter($candidates, static fn(array $c): bool => $c['reachability'] === $wanted));
        }
        $excluded = [
            'annotated_false_positives' => (int) $bounds['annotated_false_positives'],
            'annotated_intentional' => (int) $bounds['annotated_intentional'],
            'suppressed' => (int) $bounds['suppressed_candidates'],
            'convention_discovered' => (int) $bounds['excluded_convention_discovered'],
        ];
        $lines = array_map(
            static fn(array $c): string => sprintf('%-12s %-8s %-9s %s', $c['reachability'], $c['confidence'], $c['component']['kind'], $c['component']['canonical_name']),
            $candidates,
        );
        // Split by confidence so the total does not read as that much dead
        // code: a possible candidate may be reached in a way no scan sees.
        $probable = count(array_filter($candidates, static fn(array $c): bool => $c['confidence'] === 'probable'));
        $byConfidence = ['probable' => $probable, 'possible' => count($candidates) - $probable];
        // And by reachability, so code only tests call never reads as code
        // nothing calls.
        $testOnly = count(array_filter($candidates, static fn(array $c): bool => $c['reachability'] === 'test_only'));
        $byReachability = ['unreferenced' => count($candidates) - $testOnly, 'test_only' => $testOnly];
        $lines[] = sprintf(
            '%d candidate%s (%d with no inbound reference, %d reached only by tests; %d probable, %d possible); left out: %d annotated false positive%s, %d annotated intentional, %d suppressed, %d reached by convention.',
            count($candidates),
            count($candidates) === 1 ? '' : 's',
            $byReachability['unreferenced'],
            $byReachability['test_only'],
            $byConfidence['probable'],
            $byConfidence['possible'],
            $excluded['annotated_false_positives'],
            $excluded['annotated_false_positives'] === 1 ? '' : 's',
            $excluded['annotated_intentional'],
            $excluded['suppressed'],
            $excluded['convention_discovered'],
        );
        if ($incomplete) {
            $lines[] = sprintf('Incomplete: the search ran out of its %d ms before it saw every component; raise --candidate-timeout.', $budget);
        }
        $data = ['total' => count($candidates), 'by_confidence' => $byConfidence, 'by_reachability' => $byReachability, 'candidates' => $candidates, 'excluded' => $excluded];
        $answer = QueryCoverage::search($incomplete ? ['time_limit'] : [], $candidates !== []);
        $result = new ResultEnvelope(
            $projectId,
            $snapshot,
            $incomplete ? QueryCoverage::cause($answer) : end($lines),
            $data,
            answer: $answer,
            presentation: QueryCoverage::lists($data),
            bounds: ['candidate_timeout_ms' => $budget],
        );
        return [$result, $lines, $incomplete];
    }

    /**
     * Qualify a graph-backed list after all pages have been collected.
     * @param array<string, list<string>> $options
     * @param list<string> $lines
     */
    private function output(CliCommandContext $context, array $options, array $lines, ResultEnvelope $result, string $command, ResponseOptions $response): void
    {
        $freshness = (new StalenessProbe($context->database()))->snapshot($result->projectId)->forScan($result->snapshotId);
        $text = AnalyticalProjection::prefix($freshness['state'] ?? null) . implode("\n", $lines);
        $json = $context->options->flag($options, 'json');
        $result = $result->with(staleness: $freshness);
        if ($json) {
            $result = self::fit($result, $command, $response);
        }
        $context->output($result->jsonSerialize(), $json, $text);
    }

    /** These CLI-only lists already have freshness and no MCP follow-up planner. */
    private static function fit(ResultEnvelope $result, string $command, ResponseOptions $response): ResultEnvelope
    {
        return (new ResultBudget($response->profile, $result->evidenceTotal(), $response->maxBytes, null))->fit($result, $command, $response->explicit);
    }

    /** Nanoseconds on the injected clock, else the monotonic one. */
    private function now(): int
    {
        return $this->clock === null ? hrtime(true) : ($this->clock)();
    }
}
