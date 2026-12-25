<?php

declare(strict_types=1);

namespace Knossos\Cli\Command;

use InvalidArgumentException;
use Knossos\Cli\CliCommand;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\ProjectReference;
use Knossos\Mcp\QueryAdmission;
use Knossos\Mcp\ResponseOptions;
use Knossos\Mcp\ResultEnricher;
use Knossos\Mcp\ToolArgumentPreflight;
use Knossos\Mcp\ToolArgumentSpec;
use Knossos\Mcp\ToolBindings;
use Knossos\Query\CreationBrief\CreationBriefRenderer;
use Knossos\Query\TestRelevance;
use Knossos\Result\AnalyticalProjection;
use Knossos\Result\BudgetedResult;
use Knossos\Result\ResultEnvelope;

/**
 * Every read-only query as a CLI command.
 *
 * One command class for all of them because they share option parsing, envelope
 * rendering, and the `--json` contract; splitting them would duplicate that three
 * dozen times.
 *
 * Each command is the MCP tool of the same name in snake case, and is built
 * from that tool's row in {@see ToolBindings}: its positionals and options
 * become the tool's arguments, which are then read, preflighted and passed
 * to the service exactly as an MCP call's are. So the CLI refuses what the
 * tool refuses (a bound, a length, a list too long, an enum) with the same
 * message, except that an integer option keeps its own `--name must be
 * between` wording.
 */
final class QueryCommand implements CliCommand
{
    private const COMMANDS = [
        'continue-result', 'list-projects', 'list-snapshots', 'snapshot-diff', 'quality-gate', 'architecture-trends',
        'find-component', 'inspect-component', 'list-usages', 'architecture-summary', 'file-metrics', 'untested-code', 'explain-flow', 'impact-analysis',
        'dependency-cycles', 'architecture-health', 'check-architecture', 'suggest-location', 'file-history', 'change-impact',
        'changed-files-impact', 'test-impact', 'review-diff', 'architecture-context', 'export-diagram', 'export-agent-brief', 'list-boundaries',
        'search-architecture', 'annotate-component', 'list-annotations', 'creation-brief', 'audit-tests', 'list-test-rules',
        'verify-test-doubles', 'check-fixtures', 'synthesize-mock',
    ];

    /**
     * @param resource|null $errors where a text-mode warning goes, STDERR by default; tests pass their own,
     *                              since a byte on the real STDERR stops a mutation run (see CliErrorRenderer)
     */
    public function __construct(private $errors = null) {}

    /** {@inheritDoc} */
    public function supports(string $command): bool
    {
        return in_array($command, self::COMMANDS, true);
    }

    /**
     * The options only the CLI has, beside the tool's own: `--out` writes the
     * brief to a file, with no tool argument behind it.
     */
    private const CLI_OPTIONS = ['export-agent-brief' => ['out']];

    /** {@inheritDoc} */
    public function allowedOptions(string $command): array
    {
        return ['db', 'json', ...array_keys(self::optionArguments($command))];
    }

    /**
     * The tool argument each of `$command`'s own options sets, null for a
     * CLI-only one; the tool is the command's name in snake case. Read from
     * the tool's binding, so an argument added to a tool is an option here
     * at once, and QueryCommandContractTest holds the two to the schema.
     *
     * @return array<string, string|null>
     */
    public static function optionArguments(string $command): array
    {
        // Unreachable through the router, which asks only for supported
        // commands: a new command without an entry fails its first test
        // instead of borrowing another command's list.
        if (!in_array($command, self::COMMANDS, true)) {
            throw new \LogicException(sprintf('No option allowlist for %s.', $command));
        }

        return [...ToolBindings::options(self::tool($command)), ...array_fill_keys(self::CLI_OPTIONS[$command] ?? [], null)];
    }

    /** {@inheritDoc} */
    public function run(string $command, array $positionals, array $options, CliCommandContext $context): int
    {
        $admitted = hrtime(true);
        $tool = self::tool($command);
        $response = $context->options->response($command, $options);
        $timeout = isset($options['timeout-ms']) ? $this->option(ToolArgumentSpec::for($tool), 'timeout_ms', 'timeout-ms', $options, $context) : null;
        $early = QueryAdmission::early($tool, $timeout, $admitted, static fn(): int => hrtime(true));
        // Report incomplete invocations before locating or migrating a graph.
        foreach (ToolBindings::positionals($tool) as $at => ['missing' => $missing]) {
            if ($missing !== null && !isset($positionals[$at])) {
                throw new InvalidArgumentException($missing);
            }
        }
        try {
            if (isset(ToolBindings::arguments($tool)['project_id'], $positionals[0])) {
                $context = $context->forTarget($positionals[0], $options, $early);
            } elseif ($tool === 'list_projects' && isset($options['path'])) {
                $path = (string) $context->options->single($options, 'path');
                if ($path !== trim($path) || !str_starts_with($path, '/')) {
                    throw new InvalidArgumentException('Supply the exact absolute worktree directory.');
                }
                $context = $context->forTarget($path, $options, $early, allowEmpty: true);
            }
            $work = fn(): ResultEnvelope => $this->query($command, $tool, $positionals, $options, $context, $admitted, $response);
            $result = $early === null ? $work() : $early->run($context->database($early), $work);
        } catch (\PDOException $error) {
            $result = $early?->contention($error) ?? throw $error;
        }
        if ($result->answer?->reasons === ['time_limit'] && !isset($result->meta['result_bytes'])) {
            $recovery = ['kind' => 'guidance', 'args' => [], 'why' => 'Retry the original command with a larger --timeout-ms.'];
            $result = BudgetedResult::fit($result->with(nextSteps: [$recovery]), $response->maxBytes ?? ResponseOptions::DEFAULT_BYTES, $response->profile, $early);
        }
        return $this->render($command, $result, $options, $context);
    }

    /**
     * Resolve the project and apply the graph-sized deadline under the admission lock wait.
     * @param list<string> $positionals
     * @param array<string, list<string>> $options
     */
    private function query(string $command, string $tool, array $positionals, array $options, CliCommandContext $context, int $admitted, ResponseOptions $response): ResultEnvelope
    {
        $arguments = $this->arguments($tool, $positionals, $options, $context);
        $values = ToolBindings::read($tool, $arguments, $response);
        ToolArgumentPreflight::check($tool, $arguments);
        $path = in_array($command, ['file-history', 'change-impact', 'test-impact', 'list-usages', 'architecture-context', 'continue-result'], true) && $positionals[0] !== $arguments['project_id'] ? $positionals[0] : null;
        $queries = $context->queries($command, $path);
        $budget = QueryAdmission::budget($tool, $queries, $values, $admitted);
        $result = ToolBindings::call($tool, $queries, $values, $budget, $response);
        if ($tool === 'continue_result') {
            return $result;
        }
        if ($tool === 'export_agent_brief' && !$context->options->flag($options, 'json')) {
            return BudgetedResult::fit($result, $response->maxBytes ?? ResponseOptions::DEFAULT_BYTES, $response->profile);
        }
        if ($result->answer === null && (!in_array($tool, ['export_agent_brief', 'export_diagram'], true) || !$context->options->flag($options, 'json'))) {
            return $result;
        }
        $enricher = new ResultEnricher($queries->services()->stalenessProbe);
        $scope = array_intersect_key($values, $arguments) + $response->explicit;
        // Human renderers and the complete SARIF artifact need the original data.
        if (!$context->options->flag($options, 'json') || isset($result->data['sarif'])) {
            return $enricher->enrich($result, $tool, 'full', arguments: $scope, budget: $budget);
        }
        return $enricher->enrich($result, $tool, $response->profile, $response->maxBytes, arguments: $scope, budget: $budget, effective: $values);
    }

    /**
     * The MCP-shaped arguments the command line names: the positionals
     * first, in order (a project resolved to its id, as given), then each
     * option the command was given, parsed as its argument is declared. An
     * absent option is left out, so it takes the tool's default.
     *
     * @param list<string> $positionals @param array<string, list<string>> $options
     * @return array<string, mixed>
     */
    private function arguments(string $tool, array $positionals, array $options, CliCommandContext $context): array
    {
        $arguments = [];
        foreach (ToolBindings::positionals($tool) as $at => ['argument' => $argument, 'rest' => $rest]) {
            if ($rest) {
                $arguments[$argument] = array_slice($positionals, $at);
            } elseif (isset($positionals[$at])) {
                $arguments[$argument] = $argument === 'project_id'
                    ? (new ProjectReference($context->database(), $context->databasePath()))->resolve($positionals[$at])['id']
                    : $positionals[$at];
            }
        }
        $spec = ToolArgumentSpec::for($tool);
        foreach (ToolBindings::options($tool) as $option => $argument) {
            if ($argument === 'response_profile' || $argument === 'max_bytes') {
                continue;
            }
            $value = $this->option($spec, $argument, $option, $options, $context);
            if ($value !== null) {
                $arguments[$argument] = $value;
            }
        }

        return $arguments;
    }

    /**
     * One option as the value its argument's schema declares, null when it
     * was not given: an integer within the advertised bounds, a flag, the
     * values of a repeatable option for a list of strings, the contents of a
     * file for policies (a list of objects) or budgets (an object).
     *
     * @param array<string, list<string>> $options
     */
    private function option(ToolArgumentSpec $spec, string $argument, string $option, array $options, CliCommandContext $context): mixed
    {
        $type = $spec->type($argument);
        if ($type === 'object' || $type === 'array' && $spec->itemType($argument) !== 'string') {
            $file = $context->options->single($options, $option);
            if ($file === null && $spec->isRequired($argument)) {
                throw new InvalidArgumentException(sprintf('--%s=FILE is required.', $option));
            }

            return $file === null ? null : ($type === 'object' ? $context->input->jsonObject($file) : $context->input->policies($file));
        }
        if (!isset($options[$option])) {
            return null;
        }

        return match ($type) {
            // The option is given, so no default applies: an argument without one (a walk tool's timeout_ms) reads the same.
            'integer' => $context->options->integer($options, $option, ...$spec->range($argument), default: 0),
            // `--no-values` sets `include_values` false: a `no-` option says the opposite of its argument.
            'boolean' => str_starts_with($option, 'no-') ? !$context->options->flag($options, $option) : $context->options->flag($options, $option, $spec->booleanDefault($argument)),
            'array' => $context->options->values($options, $option),
            default => $context->options->single($options, $option),
        };
    }

    /**
     * Print the result and pick the exit code. Most commands print the
     * summary; a few print the artefact they produce, and the two gates
     * exit non-zero when they fail.
     *
     * @param array<string, list<string>> $options
     */
    private function render(string $command, ResultEnvelope $result, array $options, CliCommandContext $context): int
    {
        $json = $context->options->flag($options, 'json');
        if ($result->answer?->reasons === ['continuation_unavailable'] || $result->answer?->reasons === ['response_budget'] || $result->answer?->reasons === ['missing_graph'] || ($result->data === [] && $result->answer?->reasons === ['time_limit'])) {
            $context->output($result->jsonSerialize(), $json, $result->summary);
            return $result->answer->reasons === ['time_limit'] && !in_array($command, ['check-architecture', 'quality-gate'], true)
                ? CliCommand::EXIT_OK : CliCommand::EXIT_ERROR;
        }
        $text = match ($command) {
            'continue-result' => $result->summary . PHP_EOL . json_encode($result->data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'list-projects' => self::projectLines($result),
            'file-history' => self::historyLines($result),
            'test-impact' => $json ? '' : self::testLines($result),
            'list-usages', 'suggest-location', 'architecture-context', 'change-impact' => $json ? '' : self::relevanceLines($result),
            'untested-code' => self::untestedLines($result),
            'audit-tests' => self::auditLines($result),
            'list-test-rules' => self::ruleLines($result),
            'verify-test-doubles' => self::doubleLines($result),
            'check-fixtures' => self::fixtureLines($result),
            'synthesize-mock' => rtrim($result->data['template'], "\n"),
            'creation-brief' => $json ? '' : CreationBriefRenderer::lines($result->data, $result->staleness),
            'architecture-trends' => $result->data['release_notes']['markdown'] ?? $result->summary,
            'export-diagram' => $result->data['diagram'],
            'export-agent-brief' => self::writeBrief($result, $context->options->single($options, 'out')),
            'quality-gate' => self::gateLines($result),
            default => $result->summary,
        };
        if ($command !== 'synthesize-mock' && $command !== 'creation-brief') {
            $text = AnalyticalProjection::prefix($result->staleness['state'] ?? null) . $text;
        }
        $context->output($result->jsonSerialize(), $json, $text);
        if ($command === 'creation-brief' && !$json) {
            // The brief may be partial (an unreadable knossos.json); the envelope says why, the text did not.
            foreach ($result->warnings as $warning) {
                fwrite(is_resource($this->errors) ? $this->errors : STDERR, 'warning: ' . $warning . PHP_EOL);
            }
        }

        return match ($command) {
            'quality-gate' => $result->data['passed'] ? CliCommand::EXIT_OK : CliCommand::EXIT_GATE_FAILED,
            // Exit non-zero when declared-policy violations exist so the "check"
            // command can gate CI on its own result, mirroring quality-gate. The
            // authoritative count is the (possibly larger) bounds.violation_count.
            'check-architecture' => ($result->data['bounds']['violation_count'] ?? count($result->data['violations'])) > 0 ? CliCommand::EXIT_GATE_FAILED : CliCommand::EXIT_OK,
            default => CliCommand::EXIT_OK,
        };
    }

    /** quality-gate's text: the summary, then one line per new cycle naming its members. */
    private static function gateLines(ResultEnvelope $result): string
    {
        $lines = [$result->summary];
        foreach ($result->data['new_cycle_members'] ?? [] as $cycle) {
            $members = array_map(static fn(array $member): string => $member['canonical_name'] . ($member['path'] === null ? '' : sprintf(' (%s:%s)', $member['path'], $member['line'] ?? '?')), $cycle['members']);
            $more = $cycle['size'] - count($members);
            $lines[] = sprintf('New cycle of %d: %s%s', $cycle['size'], implode(', ', $members), $more > 0 ? sprintf(', and %d more', $more) : '');
        }
        foreach ($result->data['new_god_class_members'] ?? [] as $class) {
            $lines[] = sprintf('New god class %s (%s:%d): %d lines, %d methods, uses %d classes', $class['component'], $class['path'] ?? '?', $class['line'], $class['lines'], $class['methods'], $class['fan_out']);
        }

        return implode("\n", $lines);
    }

    /** Explain structural observations, placement and the separate risk ordering. */
    private static function relevanceLines(ResultEnvelope $result): string
    {
        $data = $result->data;
        $lines = [$result->summary];
        $quote = static fn(string $text): string => json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach ($data['usages'] ?? [] as $row) {
            $lines[] = sprintf('%s:%s  %s  %s  %s  %s', $quote($row['path'] ?? '?'), $row['start_line'] ?? '?', $row['reason_code'], $row['confidence'], $quote($row['source']['canonical_name']), $quote($row['occurrence_id'])) . self::pairText($row);
        }
        $locations = $data['context']['sections']['locations']['content']['data'] ?? $data;
        foreach ($locations['candidates'] ?? [] as $row) {
            if (isset($row['boundary']['name'])) {
                $lines[] = sprintf('%s  %s  %s  score %s', $quote($row['boundary']['name']), $row['reason_code'], $row['confidence'], $row['score']) . self::pairText($row);
            }
        }
        foreach ($data['context']['sections']['change_impact']['content']['data']['impacted_components'] ?? [] as $row) {
            $lines[] = sprintf('%s  structural  %s  distance %d', $quote($row['node']['canonical_name']), $row['path_confidence'], $row['distance']) . self::pairText($row);
        }
        foreach ($data['historical_suggestions'] ?? [] as $row) {
            $lines[] = 'Co-change only  ' . $quote($row['path']) . self::pairText($row);
        }
        if (isset($data['ordering']['formula'])) {
            $lines[] = 'Risk score = ' . $data['ordering']['formula'] . '. ' . $data['ordering']['context_only'];
        }
        foreach ($data['risk_ranking'] ?? [] as $row) {
            $signals = $row['change_signals'];
            $lines[] = sprintf(
                '%s  risk %d  %s  commits %s  authors %s  proximity %d  fan-in %s  latest %s',
                $quote($row['component']['canonical_name']),
                $row['score'],
                $row['path_confidence'],
                $signals['commit_count'] ?? '?',
                $signals['author_count'] ?? '?',
                $row['factors']['static_proximity_weight'],
                $row['fan_in'] ?? '?',
                $quote($signals['last_changed_at'] ?? '?'),
            );
        }
        return implode(PHP_EOL, $lines);
    }

    /**
     * The pair counts and limitations used by a structural tie-break.
     * @param array<string,mixed> $row
     */
    private static function pairText(array $row): string
    {
        if (!isset($row['shared_commits'])) {
            return '';
        }
        return sprintf(
            '  %d/%d shared with %s over %d days%s',
            $row['shared_commits'],
            $row['union_commits'],
            json_encode($row['seed_path'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            $row['covered_days'],
            $row['history_reasons'] === [] ? '' : ' (' . implode(', ', $row['history_reasons']) . ')',
        );
    }

    /** Explain each recommendation at the same location used by the structured answer. */
    private static function testLines(ResultEnvelope $result): string
    {
        $lines = [$result->summary, ...TestRelevance::rankingWarnings($result)];
        $quote = static fn(string $text): string => json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        foreach (['test_files', 'test_files_via_wiring'] as $list) {
            foreach ($result->data[$list] ?? [] as $row) {
                $line = sprintf(
                    '%s:%s  %s  %s  %s  distance %d',
                    $quote($row['path']),
                    $row['start_line'] ?? '?',
                    $row['reason_code'],
                    $quote($row['test']),
                    $row['path_confidence'],
                    $row['distance'],
                );
                $lines[] = $line . self::pairText($row);
            }
        }
        return implode(PHP_EOL, $lines);
    }

    /** Activity includes bulk and formatting edits. Each score uses only the eligible counts. */
    private static function historyLines(ResultEnvelope $result): string
    {
        $lines = [$result->summary];
        $reasons = $result->answer->reasons ?? [];
        if ($reasons !== []) {
            $lines[] = implode(', ', $reasons);
        }
        $quoted = static fn(string $path): string => json_encode($path, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $activity = $result->data['activity'] ?? [];
        if (isset($activity['commit_count'])) {
            $quantity = static fn(int $n, string $unit): string => "$n $unit" . ($n === 1 ? '' : 's');
            $lines[] = sprintf('%s  %s  latest %s', $quoted($result->data['path']), $quantity($activity['author_count'], 'author'), $activity['last_changed_at'] ?? 'unknown');
            $excluded = $result->data['history']['exclusions'];
            $lines[] = sprintf(
                'Excluded %s and %s. %s.',
                $quantity($excluded['bulk_commits'], 'bulk commit'),
                $quantity($excluded['formatting_edits'], 'formatting edit'),
                $quantity($excluded['unclassified_edits'], 'unclassified edit'),
            );
        }
        foreach ($result->data['related'] ?? [] as $row) {
            $lines[] = sprintf('%s  %d/%d shared (%.3f)  %d seed, %d related', $quoted($row['path']), $row['shared_commits'], $row['union_commits'], $row['score'], $row['seed_commits'], $row['related_commits']);
        }
        return implode(PHP_EOL, $lines);
    }

    /** untested-code's text: one line per file or component, then the summary. */
    private static function untestedLines(ResultEnvelope $result): string
    {
        $lines = [];
        foreach ($result->data['files'] ?? [] as $file) {
            $lines[] = sprintf('%6d lines  %s', $file['line_count'], $file['path']);
        }
        foreach ($result->data['components'] ?? [] as $component) {
            $lines[] = sprintf('%-9s %s  %s:%s%s', $component['kind'], $component['canonical_name'], $component['path'], $component['line'] ?? '?', $component['no_inbound_edge'] ? '  (no inbound edge)' : '');
        }
        $lines[] = $result->summary;

        return implode("\n", $lines);
    }

    /**
     * audit-tests' text: one line per finding, then what could not be judged
     * (a language's note, a timeout's warning), then the summary.
     */
    private static function auditLines(ResultEnvelope $result): string
    {
        $lines = [];
        foreach ($result->data['items'] as $item) {
            $lines[] = sprintf('%s:%s  %s %s  %s', $item['file'] ?? '?', $item['line'] ?? '?', $item['category'], $item['confidence'], $item['message']);
        }
        foreach ($result->data['summary']['by_language'] as $language => $counts) {
            foreach ($counts['notes'] ?? [] as $note) {
                $lines[] = $language . ': ' . $note;
            }
        }
        array_push($lines, ...$result->warnings);
        $lines[] = $result->summary;

        return implode("\n", $lines);
    }

    /** check-fixtures' text: audit-tests' lines, with each fixture file not checked and why before the summary. */
    private static function fixtureLines(ResultEnvelope $result): string
    {
        $lines = explode("\n", self::auditLines($result));
        $summary = array_pop($lines);
        foreach ($result->data['unmatched'] as $unmatched) {
            $best = $unmatched['best'];
            $lines[] = sprintf('unmatched: %s%s', $unmatched['file'], $best === null ? '' : sprintf(' (nearest %s, score %d)', $best['type'], $best['score']));
        }
        foreach ($result->data['unparsable'] as $unparsable) {
            $lines[] = sprintf('unparsable: %s (%s)', $unparsable['file'], $unparsable['reason']);
        }
        if ($result->data['skipped'] > 0) {
            $lines[] = sprintf('skipped: %d', $result->data['skipped']);
        }
        $lines[] = $summary;

        return implode("\n", $lines);
    }

    /** verify-test-doubles' text: one line per double, naming its findings, then the summary. */
    private static function doubleLines(ResultEnvelope $result): string
    {
        $lines = [];
        foreach ($result->data['doubles'] as $double) {
            $findings = array_map(static fn(array $item): string => $item['category'] . ' ' . $item['confidence'], $double['findings']);
            $lines[] = sprintf('%s:%s  %s  %s%s', $double['file'] ?? '?', $double['line'] ?? '?', $double['double'], $double['valid'] ? 'valid' : 'invalid', $findings === [] ? '' : '  ' . implode(', ', $findings));
        }
        array_push($lines, ...$result->warnings);
        $lines[] = $result->summary;

        return implode("\n", $lines);
    }

    /** list-test-rules' text: one line per rule, then where to suppress a finding, then the summary. */
    private static function ruleLines(ResultEnvelope $result): string
    {
        $lines = [];
        foreach ($result->data['rules'] as $rule) {
            $lines[] = implode('  ', [$rule['id'], $rule['category'], $rule['tier'], implode(',', $rule['confidences']), implode(',', $rule['sub_rules']), $rule['description']]);
        }
        $lines[] = 'Suppress a finding with ' . $result->data['suppression'] . '.';
        $lines[] = $result->summary;

        return implode("\n", $lines);
    }

    /** list-projects' text: the summary, then one line per project. */
    private static function projectLines(ResultEnvelope $result): string
    {
        $text = $result->summary;
        $selection = $result->data['selection'] ?? null;
        if ($selection !== null) {
            $text .= "\nSelection: " . $selection;
            if ($selection === 'ancestor') {
                $text .= '. Confirm this parent project matches the active worktree before using it.';
            }
            foreach ($result->nextSteps as $step) {
                if ($step['kind'] === 'guidance' && $step['why'] !== $result->summary) {
                    $text .= "\n" . $step['why'];
                }
            }
        }
        foreach ($result->data['projects'] as $project) {
            $text .= sprintf(
                "\n%s  %s  %s  files=%d nodes=%d edges=%d%s",
                $project['id'],
                $project['name'],
                $project['freshness'],
                $project['counts']['files'],
                $project['counts']['nodes'],
                $project['counts']['edges'],
                isset($project['root']) ? '  root=' . $project['root'] : '',
            );
        }

        return $text;
    }

    /** The brief's markdown, written to `$out` first when one was named. */
    private static function writeBrief(ResultEnvelope $result, ?string $out): string
    {
        if ($out !== null && file_put_contents($out, $result->data['markdown']) === false) {
            throw new InvalidArgumentException(sprintf('Unable to write brief to %s.', $out));
        }

        return $result->data['markdown'];
    }

    /** The tool `$command` mirrors: the command's name in snake case. */
    private static function tool(string $command): string
    {
        return str_replace('-', '_', $command);
    }
}
