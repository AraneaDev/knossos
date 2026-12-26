# Agent integration

Three surfaces are for coding agents more than for people: a paste-ready
orientation brief, a bounded evidence bundle for one task, and durable
annotations an agent writes back to the graph. Use them when you want an agent
oriented before it greps, and when you want it to remember a judgment between
sessions.

Two related surfaces have their own pages: the brief injected at the start of a
Claude Code session ([session brief](../claude-code/session-brief.md)), and the
skill that decides which questions reach these tools at all
([the routing skill](../claude-code/skill.md)).

## Choose a worktree

For PHP, Python, JavaScript, TypeScript and Rust, start with `list_projects`
and the active directory's absolute `path`. Use an exact match, confirm an
ancestor and ask which checkout to use on ambiguity. A similar name is
insufficient. For a missing graph, ask before scanning an allowed checkout.
Read its `/brief` resource for freshness and constraints. Without MCP, use
the same data directory and worktree from the CLI.

```sh
knossos list-projects --path="$PWD" --json
knossos session-brief "$PWD"
knossos verify-test-doubles "$PWD" 'App\Price' --json
# After the edit and an authorized scan
knossos audit-tests "$PWD" --json
```

If a client or worker is missing, continue with source inspection and
authorized local tests. Treat stale findings as snapshot evidence. If a
continuation expires, restart the original bounded query and keep its new
pages separate.

## Agent tools

| Tool                   | CLI                    | Answers                                                   |
| ---------------------- | ---------------------- | --------------------------------------------------------- |
| `export_agent_brief`   | `export-agent-brief`   | Markdown orientation to paste into a memory file.         |
| `architecture_context` | `architecture-context` | A bounded evidence bundle for one coding task.            |
| `annotate_component`   | `annotate-component`   | Record a durable judgment on a component.                 |
| `list_annotations`     | `list-annotations`     | Read those judgments back.                                |
| `audit_tests`          | `audit-tests`          | Stale mocks and assertions that cannot fail.              |
| `verify_test_doubles`  | `verify-test-doubles`  | The doubles of one symbol, and whether each still fits.   |
| `synthesize_mock`      | `synthesize-mock`      | A mock template for a symbol, in the project's framework. |
| `check_fixtures`       | `check-fixtures`       | Fixtures that no longer fit the type they hold.           |
| `list_test_rules`      | `list-test-rules`      | The test rules a finding or a suppression can name.       |

`audit_tests` is the one tool of the table that checks the agent's own work
rather than orienting it: it lists test doubles that no longer match the code
they replace and assertions that cannot fail, each with a stable `key`. An agent
that has renamed a member calls it before trusting a green suite. A finding that
is intended can be silenced with `test_finding_suppressions` in `knossos.json`
([project configuration](../get-started/project-configuration.md)), with no rescan.

The other four test tools belong at fixed points of a change:

- **Before editing a doubled symbol**, resolve the owning type with
  `find_component`. Pass its canonical name as `symbol` to `verify_test_doubles`
  before changing a signature.
  It lists every double that stands in for it, with file, line and framework,
  so the agent knows which tests to update with the change, and which doubles
  already no longer fit.
- **When writing a new double**, call `synthesize_mock` instead of writing one
  from memory. The template is built from the symbol's real signatures, in the
  framework the project's own doubles use. Members it could not render from a
  full signature are listed under `omitted`, and `complete: false` says the
  template needs a look before it is trusted. `complete: true` says only that no
  member was left out: a parameter or return the source gives no type is still
  rendered with a placeholder value, and each member lists those parts under its
  `unknown`, so check them before relying on the values.
- **After changing a type that fixtures hold**, such as a DTO renamed or given a
  field, call `check_fixtures`. It reads the JSON and YAML fixtures that match
  the type and lists each missing, unknown or mistyped key, and each value that
  is no case of its enum, at its own line.
- **Before a review**, `audit_tests` with `tier: "all"` adds what the scan does
  not store: over-mocked test files and, with `scope: "git-diff"`, doubles whose
  target changed while their test did not. That scope narrows the stored
  findings to the diff, but `OVER_MOCKING` and `FIXTURE_DRIFT` still cover the
  whole project.

Each on-request finding (`OVER_MOCKING`, `STALE_SINCE`, `FIXTURE_DRIFT`) is a
`warning`, never `definite`: it rests on a ratio, a changed file or a match by
name and shape, not on a contract the code breaks. `verify_test_doubles` lists
the stored findings of each double as `audit_tests` does, definite ones
included. `list_test_rules` names every rule, so an agent can write a
suppression for one it has judged intended.

The server also exposes two MCP surfaces with no CLI equivalent: per-project
resources at `knossos://<project_id>/summary`, `/boundaries` and `/brief` (the
first two JSON, the last a compact Markdown session brief), and the
`orient` and `review_diff` prompts. `resources/list` returns 100 projects per
page, oldest first; pass its `nextCursor` back as `cursor` to read the next
page. A project scanned, added or removed between pages does not shift the
others. Every field of every tool is in
[the MCP tool reference](../reference/mcp-tools.md).

## Migrating analytical answers to version 2

Read `schema_version` before consuming a CLI JSON answer, MCP tool result or
JSON resource. Commands that manage scans or write notes keep their native
status. The pane uses its own `pane_format: 2` and retains command `status`.

| Earlier field                                               | Version 2                                        | How to use it                                                                             |
| ----------------------------------------------------------- | ------------------------------------------------ | ----------------------------------------------------------------------------------------- |
| `truncated`, `partial`, `complete`                          | `answer.state` and `answer.reasons`              | Check whether the search finished. Read the local answer for each section or gate check.  |
| `bounds.truncation_reasons`                                 | `answer.reasons`, `bounds`                       | Use reasons for stopped work and bounds for the limits applied.                           |
| List cut flags and evidence previews                        | `presentation.<list>.found`, `shown`, `more`     | Look up the dotted path relative to `data`, or `evidence`. A hidden row is already known. |
| `staleness`, `added_files_truncated`                        | `freshness`, `freshness.added_files_lower_bound` | Qualify stale and unverified claims as snapshot only in the first line.                   |
| `next_steps`                                                | `actions`                                        | Dispatch a query by `kind`, `tool` and `args`. Review a CLI `command` before running it.  |
| CLI top-level lists for diagnostics, policies and dead code | `data`                                           | Read the tool payload inside the envelope.                                                |

Consider two excerpts from test impact answers. The first search finished and
the preview shows one of three known test files.

```json
{
    "schema_version": 2,
    "answer": { "state": "complete", "reasons": [] },
    "freshness": { "state": "fresh" },
    "presentation": { "test_files": { "found": 3, "shown": 1, "more": true } }
}
```

The second search reached its depth limit. All three known files are visible.
Report **at least three** and check deeper callers before drawing conclusions.

```json
{
    "schema_version": 2,
    "answer": { "state": "partial", "reasons": ["depth_horizon"] },
    "freshness": { "state": "fresh" },
    "presentation": { "test_files": { "found": 3, "shown": 3, "more": false } }
}
```

An inconclusive result cannot establish an absence. Resolve missing paths or
ambiguous symbols, keep the same project and filters, then repeat the query.
For a missing graph, scan the authorized root. A complete zero applies only
to the resolved static scope. See the [response contract](../reference/response-envelopes.md).

## Profiles and Show more

Choose `response_profile` in MCP or `--response-profile` on the CLI. Minimal,
standard (the default) and detailed target an estimated 500, 1500 and 4000
tokens respectively. The limits apply to compact UTF-8 bytes per result
(2000, 6000 and 16000). Full uses up to 100000 bytes. Use `max_bytes` or
`--max-bytes` to lower a ceiling to at least 2000 bytes.

When `presentation` says a list has more rows, use the matching section's
`continue_result` action with its original `project_id` and opaque `cursor`,
or run `knossos continue-result <project-id> <cursor> --json`. Append
`data.rows` only at `data.offset` for that project, snapshot and section.
Repeat with the returned cursor. Retrying a cursor returns the same offset.

In the pane, TUI or web dashboard, open **Hubs** and press **g** or select
**Show more**. The pane reads retained hub and hotspot rankings separately.
The displayed component list merges both rankings and keeps your selection
when sorting. Counts refer to each ranking before filtering and merging.
A page never expands the search. Handles expire after ten minutes and can be
evicted earlier under the 32 MiB project quota. If one ranking expires, use
**Show more** to finish any available pages of the other ranking first.
After expiry or a snapshot change, **Restart** starts a fresh dashboard read.
When storage is unavailable, **Bounded rerun** repeats the original read.
Press **b** to activate either explicitly.

## Reading file history

Open a file with **o** in the pane, TUI or web dashboard. For example, use
**8** for **Churn**, then **o** for the selected file. **Historical leads**
shows activity and five co-edits per page. Press **g** for the next page.
Reopen the file to restart after expiry or a new history publication.
Dependency counts and the **o** target always come from the graph.

For the same evidence use `file_history` or
`knossos file-history <project-root> <file> --json`. Keep the exact path and
project from the response when continuing. The activity count includes bulk
commits. A pair needs at least three eligible shared commits. The seed and
other counts are each file's eligible commits. Divide the shared count by
their union to compare pairs. Check the observed window, exclusions and
limitations before interpreting a quiet file. Missing history leaves activity
unknown. Co-edits alone establish no dependency, test coverage or policy
violation.

If history is absent or stale and indexing is enabled, run
`knossos history-refresh . --foreground --json` from the scanned project root.
Repeat a bounded run marked `building`, then reopen **Churn**. When indexing
is disabled or the checkout is shallow, rely on the graph and report that
limitation. See [history settings](../operate/watch-mode.md).

For test selection, read the structural reason and source location first.
Keep wiring-only tests separate. If history cannot break a structural tie,
`test_impact` and `file_context` explain the fallback to path order in
`warnings`. Turn and session briefs use `test_ranking_warning`. This leaves
the graph verdict and test counts unchanged. A successful history search
with no eligible pairs uses path order silently.

The workflow probe reports top-five recall
as distinct relevant tests among the first five structural rows divided by
the number of labeled relevant tests. It reports empty labels separately from
unlabeled queries and gives neither a numeric score.

## Refreshing a stale graph

Most read tools accept `refresh_if_stale`, which defaults to `true`. A call that
lands on a stale graph rescans before it answers, so the agent skips the round
trip of reading a staleness banner, calling `scan_project` and asking again.
A tool's entry in [the MCP tool reference](../reference/mcp-tools.md) says
whether it takes the argument. `architecture_context` does not, and passing it
there is rejected as an unknown argument.

The rescan runs only when it fits inside the call you are already waiting on. A
project whose own scan history estimates more than a 5000 ms budget gets the
stored graph and a warning that names `scan_project` as the next step. Set
`KNOSSOS_AUTO_REFRESH=0` on the server process to turn the default off
everywhere; only the literal `0` does. An explicit `refresh_if_stale` argument
wins over both the default and the switch, so `false` returns the stored graph
as stored. The budget and the warning's shape are in
[response envelopes](../reference/response-envelopes.md#refreshing-a-stale-graph).

A rescan writes Knossos's own graph and starts language workers, so these tools
carry `readOnlyHint: false` and a client that confirms write tools will confirm
here. Pass `refresh_if_stale: false` for a call that is read-only. The
annotation details are in
[response envelopes](../reference/response-envelopes.md#refreshing-a-stale-graph).

## Select the active checkout

Call `list_projects` with `path` set to the absolute active worktree directory
on the server. It resolves symlinks, checks current grants and returns at most
one project before pagination. `selection` is `exact` for the scanned directory
or `ancestor` for the nearest scanned parent inside the same Git checkout.
Confirm that parent before proceeding. Request `include_roots: true` only if
you need the path. For `ambiguous`, ask which worktree to use and retry with
that path. For `missing`, offer `scan_project` on the confirmed root with
permission. A denied path needs an existing authorized directory.
The local `knossos list-projects --path=DIR` command shows the selection
and recovery guidance in plain text. If a scan is already running, wait for
it to finish and read the brief again.

Without `path`, the catalogue is offline inventory. It can include graphs
outside current grants and cannot establish the active project by name.
Use the selected ID to read `knossos://{project_id}/brief` for freshness,
constraints and next steps. Outside the grants, live checks are unavailable.
Without MCP, use `knossos session-brief <path>` with local filesystem authority.
Continue with local files if the worker or graph is unavailable.

## Agent brief

`export_agent_brief` renders a compact, deterministic markdown orientation
brief from the graph, sized to paste into a `CLAUDE.md` or `AGENTS.md`
section. A future agent session starts oriented on the codebase with zero tool
calls, because the essentials sit in the project's own memory file.

### What it renders

Sections are appended in a fixed priority order:

1. **Head**: project name, the scan's timestamp, file, component and
   relationship counts, and the language mix. Always included.
2. **Boundaries**: the ten largest explicit or inferred boundaries by member
   count.
3. **Entry points**: up to twelve routes, commands and controller or command
   components, where execution starts. Test-role components are excluded,
   because a command stub in a test file is no way into the system. The
   [session brief](../claude-code/session-brief.md) asks the same question of
   the same graph, with the same predicate.
4. **Key hubs (most depended-on)**: the five highest-degree components from
   `architecture_health`'s filtered hub ranking. Test-role and external or
   unresolved components are left out, so the ranking can be trusted at a
   glance.
5. **Framework signals**: the detected framework roles among Laravel, Livewire,
   Symfony, Django, FastAPI, Flask, Next.js, NestJS, React and Vue.
6. **Closing pointer**: a one-line reminder to rescan, and which live tools to
   call next (`scan_project`, then `architecture_summary`, `impact_analysis` or
   `explain_flow`). Always included.

A section with no data is skipped silently and is not reported as omitted.

### Budget and omitted sections

`max_bytes` (2000–100000) can lower the profile ceiling, which defaults to 6000 bytes. Sections are appended in the order above while they fit. A section that
would push the brief over budget is dropped whole, never cut mid-list, and its
name lands in `omitted_sections`. The head caps its language list at five
entries and folds the rest into a `+N more` suffix. When even the head and the
closing pointer exceed `max_bytes`, every section is omitted and the head is
truncated, so the pointer back to the live tools is never lost.

The response `data` shape is:

```json
{
    "markdown": "# Fixture Shop: architecture brief\n...",
    "omitted_sections": ["framework_signals"],
    "max_bytes": 4000
}
```

### Invocations

```sh
knossos export-agent-brief project_... --max-bytes=4000 --out=AGENTS.md
```

`--out=FILE` writes the markdown to a file, and `--json` prints the full
envelope instead. The MCP form takes `project_id`, `response_profile`, `max_bytes` and
`refresh_if_stale`.

Run it after a scan and paste the result, or write it with `--out`, into the
project's memory file. The brief reflects the last scan and no later edit, so
regenerate it after significant structural changes. For anything current, call
the live tools its closing line names.

## Architecture context

`architecture_context` loads just enough context for one coding task in a single
call. It assembles a deterministic, bounded bundle of the project summary,
likely location, explicit changed-file impact and a few component dossiers,
without executing target-project code.

Supply a task description (up to 2000 characters), up to 50 changed files, or
both:

```json
{
    "project_id": "project_...",
    "task_description": "add checkout refund support",
    "files": ["src/Checkout.php"],
    "response_profile": "full",
    "max_bytes": 30000
}
```

The equivalent CLI command is:

```sh
knossos architecture-context project_... src/Checkout.php \
  --task="add checkout refund support" --response-profile=full --max-bytes=30000 --json
```

The [profile ceiling](../reference/response-envelopes.md#response-profiles) defaults to 6000 bytes. The budget is split across
the summary, location, impact and dossier sections. Each section reports
whether it was `included`, `truncated`, `not_requested` or `omitted` to protect
the total, and the response reports the serialized size and the allocation.

Ranking is static and deterministic. The bundle is evidence for navigation and
review, and no proof of runtime behavior; dynamic dispatch and generated code
can stay unresolved.

### Source snippets

Set `include_source: true`, or `--include-source` on the CLI, to inline a code
window of at most 40 lines for each included dossier's primary evidence
location, as a sibling `snippet` key. A snippet is either
`{status: 'included', path, start_line, end_line, code}` or
`{status: 'unavailable', reason}`. The reasons are `no_line_evidence`,
`outside_project_root_or_missing`, `missing_or_oversized`, `unreadable` and
`stale_line_evidence`, the last when the recorded line range no longer exists.

Snippets are read from the working tree at query time and come from no scan,
so they drift from the graph's evidence when you have edited since. They count
against the dossier section's budget, so a large section can still be truncated
under `max_bytes`.

This is the one query path that reads project source. It uses the scan's root
guard and degrades to `unavailable` where a scan would fail, and it never needs
write access.

## Creation brief

`creation_brief` (CLI: `knossos creation-brief <path|project-id> <file>`) says
what a file about to be created should look like. It takes a project and a path
that need not exist, relative to the project root or absolute under it, and
reads only what the last scan stored, so the same graph gives the same answer
and git is never run.

`data` holds `placement` (the most specific declared boundary the path lands
in, and the boundaries that one or any declared boundary containing it may not
use), `neighbours` (at most three existing files to copy
from), `conventions` (each with the number of files that follow it, shown only
when the folder has at least five files of that kind and four in five follow it,
nine in ten for a type the files use or inject), `test` (the path the folder's
own pattern expects for the new file's test, with how many of the folder's files
have theirs there, when three in five do), `goes_with` (the files that changed
in four in five of the commits that added a file there), `gates` (the checks in
`knossos.json` that apply to the path, with their commands), `notes` (how many
notes sit on the neighbours and the boundary) and a `signature` that ignores
counts and neighbours. A folder with fewer than five files of the path's
extension and role learns from the nearest folder, its own or an ancestor,
whose whole subtree holds five: `basis` has `subtree: true` and the brief reads
`here (across <folder> and below)`, or `here (across the project)` for the
root. Across a subtree only the suffix and the file-name case are stated: what
a folder's own files share in declaration kinds, modifiers, used and injected
types and line counts does not carry over to a new folder. Without a
`knossos.json` that can be read, placement and gates are empty and a warning
carries the loader's message. The CLI prints the brief as text, at most 14
lines and 1,200 characters, or the envelope with `--json`. The text is cut
from the bottom, with two lines kept through the cut: on a stale graph, the first line starts with
`Snapshot only (stale). The graph is behind` with the files changed since, and,
when the gate commands do not fit, the gate names with a pointer to the `gates`
list in `knossos.json`. A path that names a directory, the project root
included, is refused, and a companion whose file has been deleted is not named.

### Before creating a file

Call `creation_brief` before you write a new file. For a PHP file in
`src/Query/` of this repository it prints the following, with the last line shortened:

```text
knossos · new file in ns:Query
may not use: ns:Cli, ns:Mcp, php-worker, python-worker, rust-worker, tests, tooling, typescript-worker
like: src/Query/ArchitectureContextService.php, src/Query/AgentBriefService.php, src/Query/ReviewDiffService.php
here: 97 of 99 one class per file · 96 of 99 final · median 166 lines, largest 924
gates: cs · phpstan · docblocks · file-length · lint-files · reference · mutation-pins. Run: vendor/bin/php-cs-fixer fix; vendor/bin/phpstan analyse --memory-limit=1G src; ...
```

The gates come from the `gates` key of `knossos.json`: each has a `name`, a
`command` of at most 300 characters and an optional `applies_to` list of globs
(at most ten) over project-relative paths. A gate without `applies_to` covers
every path, and `*` crosses `/`, so `src/*` covers `src/Query/A.php`. A project
may declare up to 20 gates.

The session brief shows the same gates when a session starts, in every state
whose folder can be read, because they come from `knossos.json` and not from the
graph: a stale graph or a folder that was never scanned still shows them. Up to
five gates are listed with their commands. With more, the block is three lines:
the heading, every gate name in declared order, and a pointer to the `gates`
list in `knossos.json` or to `creation_brief` for one path. A project that
declares none gets one line naming the scripts found in its `composer.json` and
`package.json`.

## Component annotations

Use `annotate_component` to record a durable judgment on a component and
`list_annotations` to read it back. Annotations are the one part of the graph
that comes from a person or an agent and not from a scan. A person reads and
writes them in the pane: see [notes on components](../claude-code/pane/notes.md).
A note shows on its component's detail there, under the blast radius:

![ResultEnvelope's detail with a note recorded under Notes: every MCP answer is built here](../images/claude-code/note-on-detail.png)

Every annotation records its author. A note written in the pane is the
person's (`user`); one written through `annotate_component` or the
`annotate-component` command is the model's (`model`), since an agent can run
either. Both can annotate the same component with the same kind without
overwriting each other. A model writes, extends and removes only its own
notes, and never changes a person's. Readers list a person's notes first.

Notes come to the agent with the answers they bear on. `list_usages`,
`impact_analysis`, `explain_flow`, `find_component`, `file_context` and
`inspect_component` add `data.notes` when the components their result names
carry any: each with its component, kind, author, the date it was written,
and at most 300 characters of its text (`list_annotations` has the rest). At
most 10 come with one result: a person's first, then in the order the result
names the components, so the one asked about leads. A result naming no
annotated component has no `notes` key. Under `max_bytes`, notes are trimmed
after evidence and legends and before the findings they annotate.

A model's note is an observation of code that can change under it. Writing
it records the content hash of the component's own file and of up to 5 more
files the agent names in `evidence_paths`. When one of them has changed or is
gone, the note is `stale`, with a `stale_reason` such as `written before
documents/views.py changed`; a note no scanned file backs at all reads `rests
on no scanned file`. A note on a project file no worker reads, by its path,
rests on that file: it makes the file a `file` component at the next scan. A
note on a file a worker does scan, by its path, stays on that file. A note
that still holds is confirmed with `confirm: true` (CLI `--confirm`), which
rests it on the files as they are now and keeps its text and its
`evidence_paths`; `confirm` cannot be combined with `value`, `evidence_paths`,
`remove` or `replace`. Re-recording the note with new text confirms it too, and
removing it is the other way out. A person's note is never stale.
A note goes stale when its own component's lines change, and not when
another part of the same file does. The note records the component's line span
and a hash of the span text beside the hash of the whole file, and confirming a
note records the spans too. When the file has changed, Knossos finds the
component again by name in the active graph and compares its current span. That
reads the file from disk, and only when the disk matches the last scan. The
whole-file rule still applies to a file over 2 MB, a component no longer in the
graph, a disk file that differs from the scan, a note written before spans were
recorded, and every file cited in `evidence_paths`.

To keep one verdict on several components, pass the others in `also` (CLI
`--also=NAME`, repeated) with `kind` `false_positive`, `intentional` or `intended_length` and one
reason as `value`. Up to 50 components are marked together or not at all: a name
the graph does not hold, or a mark that is there with another reason, refuses the
group. Do this only when the person agreed with the verdict.

A note whose component is gone from the graph is `missing`. When exactly one
component of the same kind and short name was added since a retained snapshot
last held the note's component, `list_annotations` gives that row a
`suggested_component`. With no such snapshot it is `null`. Suggestions are
computed over the rows on the returned page, so a filtered listing can suggest
a component that the unfiltered one leaves out as ambiguous. To carry the note
over, pass `move_to` (CLI `--move-to`) with the component's name:

```sh
knossos annotate-component project_... App\\Gone --move-to=App\\Adapter --execute --json
```

The model's own note moves to that component and keeps its text, evidence and
created time. It keeps the basis it was written against, so it reads stale when
its component's code changed; check it and confirm it. A person's note is
never moved this way, and a person's check on the moved note moves with it.
`move_to` is refused when combined with `value`, `evidence_paths`, `remove`,
`replace` or `confirm`, and for a target that is not in the graph or is the
note's own component. The pane's `note-move` does the same.
`evidence_paths` reads a path as `file_context` does: project-relative,
`./`-led, or absolute under the project root. A file no scan reads, such as a
CI script or a shell tool, counts too: its hash is read from disk when the note
is written and again when it is shown. It must be a regular file under the
root, after following any link, and at most 2 MB. Notes sit in their own table,
keyed by canonical name and not by node id. `component` must match exactly: a
stable id, a canonical name or a display name. A name that only starts like a
component's is recorded as given, with a warning that names the components it
might have meant, so an annotation never lands on a different component.

```json
{
    "project_id": "project_...",
    "component": "App\\Checkout",
    "kind": "note",
    "value": "core flow"
}
```

The equivalent CLI command is:

```sh
knossos annotate-component project_... App\\Checkout note "core flow" --execute --json
knossos list-annotations project_... --json
```

### Kinds

`kind` is one of:

- `intended_boundary`: this component's placement is deliberate.
- `confirmed_dead`: a human or agent verified that nothing uses this component,
  beyond what static analysis can prove. `architecture_health` attaches
  `annotation: {kind, value}` to that component's dead-code candidate entry, so
  the judgment shows next to the candidate.
- `false_positive`: this component was flagged wrongly. `architecture_health`
  leaves it out of its dead-code candidates and counts it under
  `annotated_false_positives`.
- `intentional`: the finding is true and meant, such as a route parked on
  purpose or a helper only tests use by design. `architecture_health` leaves it
  out of its dead-code candidates and counts it under `annotated_intentional`.
  On one component, `false_positive` wins over `intentional`, which wins over
  `confirmed_dead`.
- `intended_length`: this function is long on purpose. The pane leaves it out of
  its long functions. It says nothing about dead code.
- `note`: a free-form remark. The [session brief](../claude-code/session-brief.md)
  lists the most recent notes at the start of a session.

`false_positive`, `intentional`, `confirmed_dead` and `note` change what another tool shows.
`intended_boundary` is recorded and listed, and no tool reads it.

A sixth kind, `check`, is the person's and only the pane writes it: a request
that you look at a component's note again, its value the reason (possibly
empty). `list_annotations` lists it and `annotate_component` refuses it. Your
next `note` on that component clears it.

### Survival across rescans

Every scan rebuilds `nodes` and everything keyed to a node id, because node ids
change between scans. Annotations are keyed by
`(project_id, canonical_name, kind)` and have no foreign key to `nodes`, so a
rescan keeps them. Removing the project cascades the cleanup.

### Preview convention

`annotate_component` previews by default, and `execute: true` applies it.
`remove: true` deletes the `(component, kind)` pair. Writing the same pair
again is an upsert: the value and `updated_at` change, `created_at` stays. The
response's `previous` field holds the annotation as it stood before the write,
or `null`, so a caller can tell an upsert from a fresh insert. A `value` is a
string of at most 2000 characters, like `task_description` on
`architecture_context`. Both limits count characters, as the schema's
`maxLength` does, so accented or CJK text gets the same room as ASCII. A
`value` is stored as given, surrounding whitespace included.

`component` resolves like in other tools: an exact canonical or display name,
or a unique name prefix. An ambiguous prefix is rejected with the candidates.
A name that matches no node is still accepted, with a "not found" warning,
because the target may be a symbol the scanner cannot see yet or one a planned
change will add.

### Reading annotations

`list_annotations` returns rows ordered by canonical name, then kind, with
`value`, `author`, `created_at` and `updated_at`. Filter by `component` (an
exact canonical name) or `kind`. `limit` (1–100, default 100) and `offset`
paginate.

### Not exported in graph bundles

`export-bundle` and `import-bundle` move a derived graph between databases, and
annotations are outside their table list. They are agent-authored state tied to
one project's history, so a bundle never carries them.
