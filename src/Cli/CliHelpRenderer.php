<?php

declare(strict_types=1);

namespace Knossos\Cli;

/**
 * The canonical `knossos help` text.
 *
 * Also the source of docs/reference/cli.md, which is generated from it and checked
 * in CI — so this text and the published reference cannot drift apart.
 */
final class CliHelpRenderer
{
    /** @var resource */
    private $stream;

    /**
     * @param resource|null $stream Destination for the help text; defaults to
     *                              the process STDOUT.
     *
     * Injectable for the same reason CliErrorRenderer's stream is: fwrite() to
     * the STDOUT constant bypasses PHP's output buffering, so a test cannot
     * capture it with ob_start(). Rendering into an in-memory stream makes the
     * emitted text assertable instead of leaving render() covered by a smoke
     * test that proves only "did not throw".
     */
    public function __construct($stream = null)
    {
        /** @var resource $target */
        $target = $stream ?? STDOUT;
        $this->stream = $target;
    }

    /** Print the canonical help text, which is also the source of the generated CLI reference. */
    public function render(): void
    {
        fwrite($this->stream, self::usage() . PHP_EOL);
    }

    /** Every section of the help, in the order it is read. */
    private static function usage(): string
    {
        return implode("\n", [self::projectUsage(), self::scanUsage(), self::analysisUsage(), self::paneUsage(), self::serverUsage()]);
    }

    /** What to try after a command that does not exist: the listed one spelled most like it, if any, and the list. */
    public static function hintFor(string $command): string
    {
        preg_match_all('/^  knossos ([a-z][a-z-]+)/m', self::usage(), $listed);
        $near = null;
        // A slip or two, and in a short word only one: anything further is another word.
        $least = min(2, intdiv(strlen($command), 3)) + 1;
        foreach (array_unique($listed[1]) as $name) {
            $distance = levenshtein(strtolower($command), $name);
            if ($distance < $least) {
                [$near, $least] = [$name, $distance];
            }
        }

        return ($near === null ? '' : sprintf('Did you mean `knossos %s`? ', $near)) . 'All commands: `knossos help`.';
    }

    /** The title, and the commands that list, inspect, move and maintain projects, their snapshots and notes. */
    private static function projectUsage(): string
    {
        return <<<'TEXT'
Knossos architecture intelligence

Analytical JSON results accept --response-profile=minimal|standard|detailed|full
(2000, 4000 default, 16000, 100000 bytes) and --max-bytes=2000..100000 to
lower the ceiling. CLI --sarif always preserves the complete artifact.

Usage:
  knossos [path] [--editor=<command>] [--theme=dark|light]
                (the pane in this terminal; needs Node 24+; a directory named like a
                 command is written ./name)
  knossos usage
  knossos version [--json]
  knossos doctor [--db=PATH] [--json] [--clients]
                 --clients checks Claude Code and Codex user registrations only.
                 An isolated server_info probe leaves live connections unverified.
  knossos repair-client <claude|codex> [--execute] [--json]
                 Preview a missing checkout launcher replacement in user settings.
                 Requires explicit data and roots paths. Close the client before
                 --execute, which saves a private backup beside the settings file.
                 Restart and confirm server_info in a fresh session.
  knossos list-projects [--path=DIR] [--limit=N] [--offset=N] [--include-roots]
                        [--db=PATH] [--json]
                        [--response-profile=PROFILE] [--max-bytes=N]
  knossos list-snapshots <path|project-id> [--limit=N] [--offset=N] [--json]
                         [--response-profile=PROFILE] [--max-bytes=N]
  knossos snapshot-diff <path|project-id> <from-snapshot> [to-snapshot]
                        [--max-changes=N] [--json]
                        [--response-profile=PROFILE] [--max-bytes=N]
  knossos quality-gate <path|project-id> <baseline-snapshot> --budgets=FILE
                       [--policies=FILE] [--sarif] [--propose-baseline] [--json]
                       [--response-profile=PROFILE] [--max-bytes=N]
  knossos architecture-trends <path|project-id> [--limit=N]
                              [--release-from=SNAPSHOT] [--json]
                              [--response-profile=PROFILE] [--max-bytes=N]
  knossos remove-project <project-id> [--execute] [--db=PATH] [--json]
  knossos move-project <old-root|project-id> <new-root> [--execute] [--db=PATH]
                       [--json]
  knossos export-notes [<folder>] [--file=PATH] [--db=PATH] [--json]
  knossos import-notes [<folder>] [--file=PATH] [--execute] [--db=PATH] [--json]
  knossos cleanup-stale-scans <project-id> [--older-than-hours=N]
                              [--execute] [--db=PATH] [--json]
  knossos maintain-database <integrity|checkpoint|optimize|vacuum|backup>
                            [--backup-name=NAME.sqlite] [--execute] [--db=PATH]
                            [--json]
TEXT;
    }

    /** The commands that scan and watch a project, move its graph as a bundle, and look up components and tests. */
    private static function scanUsage(): string
    {
        return <<<'TEXT'
  knossos scan <path> [--mode=auto|full|incremental] [--name=NAME]
                      [--boundary=NAME:path:PREFIX] [--snapshot-retention=N]
                      [--max-files=N] [--max-file-bytes=N]
                      [--worker-timeout-ms=N]
                      [--worker-memory-mb=N] [--language-concurrency=N]
                      [--no-enrichers] [--progress] [--boundaries-json=JSON]
                      [--started-by=cli|mcp|refresh] [--db=PATH] [--json]
  knossos watch <path> [--poll-ms=N] [--debounce-ms=N] [--max-queue=N]
                       [--shared] [--db=PATH] [--json]
  knossos export-bundle <project-id> --output=FILE
                        [--redaction=none|paths|strict] [--db=PATH] [--json]
  knossos import-bundle <file> [--name=NAME] [--db=PATH] [--json]
  knossos find-component <path|project-id> <name> [--limit=N] [--db=PATH] [--json]
                         [--response-profile=PROFILE] [--max-bytes=N]
  knossos inspect-component <path|project-id> <component> [--max-relationships=N]
                            [--max-children=N] [--min-confidence=LEVEL] [--json]
                            [--response-profile=PROFILE] [--max-bytes=N]
  knossos list-usages <path|project-id> <symbol> [--edge-kind=KIND]
                      [--min-confidence=LEVEL] [--limit=N] [--exclude-tests]
                      [--json]
                      [--response-profile=PROFILE] [--max-bytes=N]
  knossos architecture-summary <path|project-id> [--limit=N] [--db=PATH] [--json]
                               [--response-profile=PROFILE] [--max-bytes=N]
  knossos file-metrics <path|project-id> [--path=SUBSTR] [--language=LANG] [--sort-by=path|line_count] [--order=asc|desc] [--limit=N] [--offset=N] [--json]
                       [--response-profile=PROFILE] [--max-bytes=N]
  knossos untested-code <path|project-id> [--granularity=files|components] [--path=PREFIX]
                        [--limit=N] [--offset=N] [--max-nodes=N] [--timeout-ms=N] [--json]
                        [--response-profile=PROFILE] [--max-bytes=N]
  knossos creation-brief <path|project-id> <file> [--json]
                         [--response-profile=PROFILE] [--max-bytes=N]
  knossos audit-tests <path|project-id> [--path=PREFIX] [--confidence=definite|warning]
                      [--category=CATEGORY] [--tier=scan|on_request|all]
                      [--scope=all|git-diff] [--base-ref=REF] [--timeout-ms=N]
                      [--limit=N] [--offset=N] [--json]
                      [--response-profile=PROFILE] [--max-bytes=N]
  knossos list-test-rules [--db=PATH] [--json]
                          [--response-profile=PROFILE] [--max-bytes=N]
  knossos verify-test-doubles <path|project-id> <symbol> [--json]
                              [--response-profile=PROFILE] [--max-bytes=N]
  knossos check-fixtures <path|project-id> [PATH...] [--limit=N] [--offset=N] [--json]
                         [--response-profile=PROFILE] [--max-bytes=N]
  knossos synthesize-mock <path|project-id> <symbol> [--framework=F] [--language=L]
                          [--no-values] [--json]
                          [--response-profile=PROFILE] [--max-bytes=N]
TEXT;
    }

    /** The commands that analyse the graph: flows, impact, cycles, health, policy, placement, change and diagrams. */
    private static function analysisUsage(): string
    {
        return <<<'TEXT'
  knossos explain-flow <path|project-id> <from> <to> [--max-depth=N] [--max-paths=N]
                       [--edge-kind=KIND] [--min-confidence=LEVEL] [--timeout-ms=N]
                       [--both-directions] [--profile=NAME] [--json]
                       [--response-profile=PROFILE] [--max-bytes=N]
  knossos impact-analysis <path|project-id> <symbol> [--max-depth=N] [--limit=N]
                          [--edge-kind=KIND] [--min-confidence=LEVEL] [--timeout-ms=N]
                          [--seed-members=false] [--rings] [--by-file=false] [--json]
                          [--response-profile=PROFILE] [--max-bytes=N]
  knossos dependency-cycles <path|project-id> [--edge-kind=KIND] [--limit=N] [--offset=N]
                            [--min-confidence=LEVEL] [--max-nodes=N]
                            [--max-edges=N] [--timeout-ms=N]
                            [--include-self-loops] [--within-type]
                            [--include-facades] [--include-deferred-imports]
                            [--json]
                            [--response-profile=PROFILE] [--max-bytes=N]
  knossos architecture-health <path|project-id> [--edge-kind=KIND] [--limit=N]
                              [--min-confidence=LEVEL] [--max-nodes=N]
                              [--max-edges=N] [--timeout-ms=N] [--include-external]
                              [--include-tests] [--candidate-confidence=LEVEL]
                              [--candidate-offset=N] [--candidate-limit=N]
                              [--god-class-offset=N]
                              [--path-prefix=PATH] [--include-annotated]
                              [--include-examples] [--candidates-only]
                              [--include-untyped-receiver]
                              [--candidate-timeout=MS] [--json]
                              [--response-profile=PROFILE] [--max-bytes=N]
  knossos dead-code <path|project-id> [--reachability=unreferenced|test-only]
                    [--candidate-timeout=MS] [--db=PATH] [--json]
                    [--response-profile=PROFILE] [--max-bytes=N]
  knossos diagnostics <path|project-id> [--severity=error|warning|info]
                      [--path=PREFIX] [--db=PATH] [--json]
                      [--response-profile=PROFILE] [--max-bytes=N]
  knossos policies <path|project-id> [--db=PATH] [--json]
                   [--response-profile=PROFILE] [--max-bytes=N]
  knossos check-architecture <path|project-id> [--policies=FILE] [--limit=N]
                             [--min-confidence=LEVEL] [--max-edges=N]
                             [--timeout-ms=N] [--json]
                             [--response-profile=PROFILE] [--max-bytes=N]
  knossos suggest-location <path|project-id> <feature-description> [--limit=N]
                           [--max-members=N] [--max-edges=N]
                           [--timeout-ms=N] [--ranking-mode=MODE] [--json]
                           [--response-profile=PROFILE] [--max-bytes=N]
  knossos file-history <path|project-id> <file> [--days=N] [--limit=N] [--json]
                       [--response-profile=PROFILE] [--max-bytes=N]
  knossos change-impact <path|project-id> <symbol> [--since-days=N]
                        [--max-commits=N] [--max-depth=N] [--limit=N]
                        [--edge-kind=KIND] [--min-confidence=LEVEL]
                        [--timeout-ms=N] [--json]
                        [--response-profile=PROFILE] [--max-bytes=N]
  knossos changed-files-impact <path|project-id> [FILE...] [--working-tree]
                               [--base-ref=REF] [--max-depth=N] [--limit=N]
                               [--edge-kind=KIND] [--min-confidence=LEVEL]
                               [--timeout-ms=N] [--json]
                               [--response-profile=PROFILE] [--max-bytes=N]
  knossos continue-result <path|project-id> <cursor> [--json]
                          [--response-profile=PROFILE] [--max-bytes=N]
  knossos test-impact <path|project-id> [FILE...] [--working-tree]
                      [--base-ref=REF] [--max-depth=N] [--limit=N]
                      [--edge-kind=KIND] [--min-confidence=LEVEL]
                      [--timeout-ms=N] [--json]
                      [--response-profile=PROFILE] [--max-bytes=N]
  knossos review-diff <path|project-id> [FILE...] [--base-ref=REF]
                      [--policies=FILE] [--budgets=FILE]
                      [--baseline-snapshot=SNAPSHOT] [--max-depth=N]
                      [--limit=N] [--min-confidence=LEVEL] [--timeout-ms=N]
                      [--json]
                      [--response-profile=PROFILE] [--max-bytes=N]
  knossos architecture-context <path|project-id> [FILE...] [--task=TEXT]
                               [--timeout-ms=N]
                               [--include-source] [--json]
                               [--response-profile=PROFILE] [--max-bytes=N]
  knossos export-diagram <path|project-id> [--format=mermaid|plantuml]
                         [--boundary=ID_OR_NAME] [--edge-kind=KIND]
                         [--direction=LR|TB] [--max-nodes=N] [--max-edges=N]
                         [--min-confidence=LEVEL] [--json]
                         [--response-profile=PROFILE] [--max-bytes=N]
TEXT;
    }

    /** The commands the pane and the agent plugin call: briefs, details, notes and the plugin's install. */
    private static function paneUsage(): string
    {
        return <<<'TEXT'
  knossos export-agent-brief <path|project-id> [--out=FILE] [--json]
                             [--response-profile=PROFILE] [--max-bytes=N]
  knossos session-brief [path] [--db=FILE] [--json]
  knossos turn-brief [path] [--files=PATH]... [--policies=FILE] [--no-policies]
                     [--since=SNAPSHOT] [--reuse-scan] [--db=FILE] [--json]
  knossos rescan [path] [--progress] [--db=FILE] [--json]
  knossos dashboard [path] [--fan-in-threshold=N] [--boundaries=N] [--progress] [--db=FILE] [--json]
  knossos pane-page [path] --cursor=CURSOR [--history] [--db=FILE] [--json]
  knossos dashboard-stored [path] [--fan-in-threshold=N] [--boundaries=N] [--db=FILE] [--json]
  knossos component-detail [path] <name> [--db=FILE] [--json]
  knossos file-detail <file> [--db=FILE] [--json]
  knossos file-detail <path> --history-file=FILE [--db=FILE] [--json]
  knossos session-changes [path] (--since=SNAPSHOT | --working-tree) [--db=FILE] [--json]
  knossos session-verdict [path] --since=SNAPSHOT [--rev=SHA] [--db=FILE] [--json]
  knossos boundary-couplings [path] --from=BOUNDARY --to=BOUNDARY [--db=FILE] [--json]
  knossos graph-search [path] --query=TEXT [--db=FILE] [--json]
  knossos file-context <file> [--db=FILE] [--json]
  knossos branch-diff [path] [--db=FILE] [--json]
  knossos churn [path] [--db=FILE] [--json]
                (30 days of indexed activity, up to 500 commits. See history in
                 JSON for coverage limits independent of graph freshness.)
  knossos blast-radius [path] --component=NAME [--db=FILE] [--json]
  knossos path-between [path] --from=NAME --to=NAME [--db=FILE] [--json]
  knossos annotate [path] --component=NAME [--kind=KIND] [--value=TEXT] [--remove]
                   [--author=user|model] [--execute] [--db=FILE] [--json]
  knossos notes [path] [--filter=all|yours|model|stale|missing|flagged] [--text=TEXT]
                [--db=FILE] [--json]
  knossos note-adopt [path] --component=NAME [--value=TEXT] [--execute] [--db=FILE] [--json]
  knossos note-move [path] --component=NAME --to=NAME [--kind=KIND] [--author=user|model]
                    [--execute] [--db=FILE] [--json]
  knossos note-check [path] --component=NAME [--value=TEXT] [--remove] [--execute]
                     [--db=FILE] [--json]
  knossos note-confirm [path] --component=NAME [--execute] [--db=FILE] [--json]
  knossos notes-export [path] [--file=PATH] [--db=FILE] [--json]
  knossos notes-import [path] [--file=PATH] [--execute] [--expect=SHA256] [--db=FILE] [--json]
  knossos session-head [path] [--json]
  knossos active-scan [path] [--db=FILE] [--json]
  knossos session-diff [path] --rev=SHA --file=PATH [--json]
  knossos install-agent-plugin [--scope=user] [--data-dir=DIR] [--plugin-dir=DIR] [--bin=PATH]
                               [--no-register] [--execute] [--json]
  knossos install-agent-plugin --out=DIR --data=HOSTPATH [--image=NAME] [--json]
                (--db=PATH is accepted by both and has no effect)
TEXT;
    }

    /** The boundary, search and note commands, the server and its roots, maintenance of the install, and the Docker note. */
    private static function serverUsage(): string
    {
        return <<<'TEXT'
  knossos list-boundaries <path|project-id> [--source=explicit|inferred] [--limit=N]
                          [--offset=N] [--json]
                          [--response-profile=PROFILE] [--max-bytes=N]
  knossos search-architecture <path|project-id> <query> [--kind=KIND] [--role=ROLE]
                              [--boundary=ID] [--confidence=LEVEL] [--files] [--limit=N]
                              [--offset=N] [--json]
                              [--response-profile=PROFILE] [--max-bytes=N]
  knossos annotate-component <path|project-id> <component> <kind> [value]
                             [--remove] [--replace] [--confirm] [--move-to=NAME]
                             [--evidence=PATH]... [--also=NAME]... [--execute] [--db=PATH] [--json]
  knossos list-annotations <path|project-id> [--component=NAME] [--kind=KIND]
                           [--limit=N] [--offset=N] [--db=PATH] [--json]
                           [--response-profile=PROFILE] [--max-bytes=N]
  knossos serve [--allow-root=PATH]... [--db=PATH]
                (roots also come from KNOSSOS_ALLOWED_ROOTS and the roots
                 file beside the database, re-read on every request)
  knossos allow-root <path> [--execute] [--db=FILE] [--json]
  knossos claim <path> [--execute] [--db=FILE] [--json]
                (prints one status: added, would-add, present, ask for a folder too
                 broad to allow unasked, fixed for a container, or error with the
                 reason; every status exits 0, because the hooks that call it turn
                 a nonzero exit into silence)
  knossos record-scan-failure <path> --class=C [--signal=N] [--started-by=S] [--db=FILE]
                (for the hook wrappers: keeps a scan that was killed or timed out in
                 scan-failures.jsonl beside the database, where doctor reads it; C is
                 killed, lock, worker, other, timed-out or brief-timeout)
  knossos history-refresh <project> [--foreground] [--db=FILE] [--json]
                (schedule local Git indexing for an allowed project by id or root,
                 or run a bounded batch here with --foreground. In knossos.json,
                 history.days defaults to 365 (1–3650), history.enabled to true.)
  knossos warm-metrics <project-id> [--foreground] [--db=FILE] [--json]
                (every scan that publishes a snapshot starts this in the background:
                 it computes the trend and quality-gate figures the next dashboard
                 and review would, one warmer per project, for at most 120 s;
                 --foreground runs it here instead; off with KNOSSOS_NO_WARM=1 or
                 limits.warm_metrics false in knossos.json)
  knossos autostart <path> [--set=on|off] [--db=FILE] [--json]
  knossos self-update [--check [--quiet]] [--rollback] [--version=V] [--json]
                (an installed release only: fetches the newest release, checks it
                 against its SHA256SUMS, switches to it and keeps the previous one
                 for --rollback; --check says whether a newer one exists and exits
                 10 when it does; --quiet prints nothing and only refreshes the cached
                 answer, at most once every four hours; a source checkout is updated with git pull)
  knossos enricher list [--db=FILE] [--json]
  knossos enricher add <name> [--timeout=N] [--env=NAME=VALUE]... [--kinds=a,b]
                       [--replace] [--db=FILE] [--json] -- <command> [args...]
  knossos enricher remove <name> [--db=FILE] [--json]
  knossos config [path] [--set=KEY --value=VALUE | --unset=KEY] [--execute]
                 [--expect=HASH] [--db=FILE] [--json]
                (every setting of knossos.json with its value and what it does;
                 --set and --unset show a change, and --execute writes it)
  knossos web [path] [--port=N] [--no-open] [--editor=<command>]
                (the pane in a browser tab; runs until Ctrl-C, needs Node 24+)

Docker supplies PHP, Node, Composer, and SQLite; mount source read-only at an
allowed path and graph data read-write at /data.
TEXT;
    }
}
