# Response envelopes

CLI JSON, MCP structured results and their text equivalents, and JSON resources
share the version 2 analytical contract. Scans, progress events, administrative
acknowledgements and formatted exports keep their own shapes. See the
[field migration and paired examples](../agents/agent-integration.md#migrating-analytical-answers-to-version-2).

## Envelope fields

| Field                       | Meaning                                                                                        |
| --------------------------- | ---------------------------------------------------------------------------------------------- |
| `schema_version`            | The number `2`.                                                                                |
| `project_id`, `snapshot_id` | Project and scan used for this answer. The scan id can be empty without a graph.               |
| `summary`                   | One-line claim, qualified first when stale or unverified.                                      |
| `answer`                    | Coverage of the declared search, with `state` and ordered `reasons`.                           |
| `freshness`                 | Whether the snapshot matches the checkout, independent of coverage.                            |
| `presentation`              | Dotted list paths relative to `data`, plus `evidence`. Each holds `found`, `shown` and `more`. |
| `data`                      | Tool payload, including local answers on independent sections.                                 |
| `evidence`                  | Supporting records, possibly empty.                                                            |
| `actions`                   | Suggested queries, corrections, manual steps or CLI commands.                                  |
| `bounds`                    | Optional search limits.                                                                        |
| `warnings`                  | Optional caveats.                                                                              |
| `meta`                      | Optional transport details including size and response profile.                                |

A `complete` search finished for its resolved scope. A `partial` search has
usable evidence but leaves work unresolved. An `inconclusive` search cannot
support the requested claim. Optional sections can be `not_evaluated` with
a reason. Read each section before reporting a pass. A complete static search
does not establish runtime coverage.

`found` counts known matches before display cuts. A stopped walk can only
supply a lower bound. `shown` counts the rows returned and `more` is true
exactly when known rows were withheld. An empty preview says nothing about
unexplored paths.

### `scan_project` data: `restarts`

When a file the scan has read changes or disappears before the scan is done, the
scan starts over with the files as they are then. `data.restarts` says how often
that happened, at most twice. The key is absent when it did not.

A file that changes on every attempt ends the scan with
`KNOSSOS_SCAN_SNAPSHOT_CHANGED`, and the previous graph stays in place. So does a
change when another attempt would take the scan past four minutes, or past 45
seconds for the scan at the end of a turn. A new file that no scanned file
refers to does not start the scan over: the next freshness check reports it.

### `scan_project` data: `worker_signals`

A scan that succeeds with a language missing, because its worker was ended by
a signal, carries `data.worker_signals`: an object from the scanner that was
ended (`scanner_php`, say) to the signal number. The key is absent when no
worker was signalled. `degraded_languages` still names the missing languages;
the signal says the cause was outside the scan. 9 and 15 are what a host
memory guard such as earlyoom sends, so those two usually mean low memory;
any other number is somebody else's decision or a crash. Knossos never sends
these signals to a worker during a scan.

### `scan_project` data: `degraded_reasons`

A scan that succeeds with a language missing, for any reason, carries
`data.degraded_reasons`: an object from the scanner that failed to one plain
sentence, such as `typescript scanner failed: the worker request timed out`.
The key is absent when no language was dropped. The worker's full message, its
stderr included, stays in `warnings` and in the scan's diagnostics. `knossos
rescan` returns the first of them as `degraded_reason` when no signal explains
the gap, so the pane shows the scan as failed with that reason.

## Response profiles

MCP queries use `response_profile` and CLI JSON queries use `--response-profile`.
The profile changes how much ranked evidence is shown. The `explain_flow`
filter `profile` (`--profile`) still determines which paths qualify.

| Profile              | Ceiling in UTF-8 bytes | Content                             |
| -------------------- | ---------------------: | ----------------------------------- |
| `minimal`            |                   2000 | Decision, top evidence and recovery |
| `standard` (default) |                   4000 | Short ranked lists and reasons      |
| `detailed`           |                  16000 | More rows and supporting evidence   |
| `full`               |                 100000 | Retained evidence within the cap    |

The standard ceiling stays below 4096 bytes, because some clients cut a tool
result above that and the agent then loses the list. Follow the
`continue_result` action for more rows.

Use `max_bytes` or `--max-bytes` from 2000 through 100000 to lower a ceiling.
The ceiling applies to one compact JSON result. Transport framing, duplicate
renderings and complete CLI SARIF exports are outside this measurement.
Replace `verbosity: "compact"` with `response_profile: "standard"` and
`max_chars` with `max_bytes`. To request a 30000-byte result, pass
`--response-profile=full --max-bytes=30000`.

The minimal and standard profiles compress repeated data. Minimal inspection also leaves out scanner attributes.

- **Component legend.** Each node descriptor is registered once in
  `data.component_legend`, keyed by canonical name, and every place the
  descriptor appeared becomes a plain name string. A canonical name is not
  unique, so when a second component shares one, its key is `name (kind)`, and
  `name (kind)#` plus the last eight characters of its id if that is taken too.
  A legend entry under such a key carries the component's `id`. The first
  component with a name keeps the bare name, in the order the data lists them.
  Evidence keeps its `*_id` references and gains the legend key beside each one
  (`dependant_id` gains `dependant`).
- **Lean rows.** The caller, dependant, test and relationship lists state the
  ordinary value of a field once, in `data.row_defaults`, and a row carries a
  field only when it differs. When a tool has more than one such list,
  `row_defaults` is keyed by list. `end_line` is left out when it equals
  `start_line`. `list_usages`, `impact_analysis`, `test_impact` and
  `changed_files_impact` put path and line on the row and leave the evidence list
  empty when every row has them. A component that is a method found with certainty
  has no legend entry, and a legend entry leaves out scanner ids and class members.
  `detailed` also uses this form for `list_usages` and `impact_analysis`. `full`
  keeps every field.
- **Callers by file.** `impact_analysis` groups its dependants by default, in every
  profile. `data.callers` has one row per file outside the tests, whose `callers`
  map `name:line` to the distance. A label adds the edge kind or confidence when
  it is not a certain call. `data.test_callers` counts the tests and names the
  nearest files. The walk finishes the requested depth, so `limit` does not
  apply, and `more_beyond_max_depth` says that dependants exist further out
  without making the answer partial. `by_file: false` returns `data.dependants`,
  one row per dependant with its edge.
- **Boundary legend.** The same treatment for repeated boundary objects, into
  `data.boundary_legend`. Ids that _are_ tool inputs (`boundary_…`, snapshot
  ids) are preserved wherever they are the answer.
- **Edge shortening.** A `via` edge object collapses to just its edge kind, so
  `"via": "implements"` replaces the edge id, origin, reconstructable
  `explanation` prose, and nested evidence.
- **Evidence preview.** `evidence` is capped at the first three records;
  `presentation.evidence` reports how many records were held back.

Unique cycle member names stand alone. A name shared by different members
uses the component legend. A page always contains whole cycles.

## Size budgets

`meta.result_bytes` counts the compact JSON result including its own size,
escaped characters, actions and metadata. The encoder reserves room for the
decision, summary, qualifications, snapshot identity and observed counts. It
keeps the first citation ahead of ranked rows and detailed paths. As list tails
are dropped, only referenced legend entries remain.

- `presentation` updates the visible counts. Search coverage stays unchanged.
- `meta.dropped_items` records how many items were dropped, keyed by dotted path
  (for example `dependants` or `evidence`).
- `meta.max_bytes` echoes the budget that forced list trimming.

Architecture context and Markdown briefs fit whole sections into that same
result. Context reports the encoded size of an included section in `bytes` and
the size of an omitted one in `original_bytes`. Use `meta.result_bytes` for the
total. Briefs list omitted sections in `data.omitted_sections`.

When required fields exceed the cap, the result is inconclusive with reason
`response_budget`. Retry with `--response-profile=full --max-bytes=100000` or
narrow the request. MCP omits oversized SARIF as a whole, flags it in
`meta.omitted_artifacts` and supplies the CLI export command.

## Continuation

For each retained list, use the `query` action with `tool: continue_result`
and the matching `section`. Send its `args` (`project_id` and opaque `cursor`)
to MCP, or run `knossos continue-result <project> <cursor> --json`.
Each call can choose its own response profile and byte limit.

Append `data.rows` at the zero-based `data.offset` for `data.section`.
Follow the returned action for that section until it ends. Retrying the
same cursor starts at the same offset. `data.total` counts materialized rows,
including the original prefix. Some rows carry just the stable identifiers
or citation fields needed to inspect a result. The original `answer` and
any `data.section_answer` still apply. A deeper search requires a new query.

Pages recheck project access and drift without refreshing the graph. The
local cache keeps up to 32 MiB per project for ten minutes and evicts the
oldest lists first. If storage fails, follow the bounded rerun guidance.
Restart the original query if a handle expires, the active scan changes or
the retained snapshot history changes.

## Staleness

`freshness.state` is one of four values:

| State            | Meaning                                                                     |
| ---------------- | --------------------------------------------------------------------------- |
| `fresh`          | No newer scan attempt, and no changed files since the active scan.          |
| `stale`          | A newer scan attempt exists, or files changed since the active scan.        |
| `unverified`     | Change detection was skipped: root unavailable, or too many files to check. |
| `not_applicable` | This result does not depend on a graph, or no active graph exists.          |

A known project with no active graph yields `inconclusive` with reason
`missing_graph` and an action to scan. A snapshot that differs from the one
probed is `unverified`. When scan timing is available, `scanned_at` and
`age_seconds` describe the snapshot.

In a Git repository Git names the candidate files and the hashes the scan stored
decide which of them drifted. Without Git, or when the scan recorded no usable
commit, Knossos walks the tree instead and hashes every tracked file on each
probe. When change detection ran, `freshness` also carries:

- `changed_files_since`: tracked files whose content hash differs from the one
  the scan stored. Content decides drift, so a `touch` that moves an mtime
  without changing a byte is not a change, and neither is a `git checkout` that
  restores identical content.
- `added_files_since`: entries that appeared since the scan in the directories
  holding tracked files: entries absent from the tracked-path set, that the
  scanner would have tracked, whose inode change time is later than the scan.
  The project's ignore rules apply, and so does the scanner's own idea of
  source, so a build artifact, a vendored dependency and a new README are not
  additions. A new directory is, because nothing short of descending into it
  says whether it holds source. One limit follows from the 20,000-file bound
  below rather than from the method: a new directory is only seen when its
  parent holds a tracked file, so one created in a subtree with no tracked file
  in it is invisible. When the walk stops at its ceiling the count is a floor,
  and `freshness` adds `added_files_lower_bound: true`.
- `deleted_files_since`: tracked files that no longer exist.

All three are omitted, and the state is `unverified`, above 20,000 tracked files
with no usable Git history to ask instead.

## Refreshing a stale graph

Every read tool that accepts `refresh_if_stale` defaults it to `true`. When a
call lands on a `stale` graph, the server tries a rescan before answering, so
you get a current answer without first reading a staleness banner, calling
`scan_project`, and asking again. Pass `refresh_if_stale: false` and the default
is overridden: the stored graph is served as stored, stale or not, with no
rescan attempted.

The rescan only runs when it is cheap enough to fit inside the call you are
already waiting on. `RefreshPolicy` estimates the cost from the duration the
project's own scans recorded: an overhead for the discovery, worker startup and
reconciliation any rescan pays, plus a per-file cost times the number of files
that drifted. The per-file cost is the median duration of the project's last ten
complete scans spread over the files in the graph, taking the dearer middle of
an even sample, so one slow scan does not price every refresh after it out of
reach. The overhead is the fastest of the project's last ten incremental scans,
and never less than 500 ms. That estimate is capped at the median scan only when
the drift is deletions alone, which is the one case where an old duration is a
genuine upper bound: an added file was never in those scans, and a changed file
may have grown since, so capping either against them would price work nobody
has measured. It compares that estimate against the project's
[`limits.refresh_budget_ms`](../get-started/project-configuration.md#limits),
5000 ms unless set, read from `knossos.json` when the query runs. A budget of 0
declines every refresh, an explicit `refresh_if_stale: true` included. Over
budget, or when the active scan recorded no duration to estimate against, or
when the graph is `stale` with no measured change set to cost, the refresh is
declined and the stored graph answers instead. A declined or failed
refresh adds one line to `warnings`, prefixed `refresh_if_stale:`, naming the
reason and, when relevant, pointing you at `scan_project`. A refresh that
succeeds adds no warning at all: staleness is probed again after the rescan, so
`freshness.state` on the same result already reads `fresh`, and a second
announcement would land on every call for the one case that needs no attention.
It can still read `stale` if the tree moved again while the rescan was running,
which is the honest answer rather than a stale one.

Set the environment variable `KNOSSOS_AUTO_REFRESH=0` on the server process to
turn the default back off everywhere, for every tool and every project, without
touching a single call site. An explicit `refresh_if_stale` argument still wins
over both the default and the kill switch: passing `true` refreshes even with
the kill switch set, and passing `false` never refreshes regardless of it.

`scan_project` itself is exempt: it is already the rescan, so `refresh_if_stale`
has nothing to trigger there.

Because any tool that declares `refresh_if_stale` can trigger a rescan, none of
them carry `readOnlyHint: true`: a call to one of them can write Knossos's own
graph and start language worker subprocesses, which is exactly what that
annotation promises a client does not happen. `destructiveHint: false` and
`idempotentHint: true` hold for them, since a rescan neither destroys data nor
makes the tool behave differently when repeated.

For a call a client can rely on as genuinely read-only, pass
`refresh_if_stale: false`. `KNOSSOS_AUTO_REFRESH=0` is not enough on its own: it
turns the default off, but an explicit `refresh_if_stale: true` still wins over
it, so a caller that asks for a refresh gets one on a server with the kill
switch set. The variable makes the server not refresh unasked; only the argument
makes a particular call read-only.

## Next steps

Only a `query` action can be replayed as a tool call. It names the `tool`,
the scoped `args` and either a page `section` or a reason in `why`. A higher timeout or depth requires
a new call. At the maximum, narrow the selection or inspect a component.

An `input` action asks for a correction, a `refresh` action suggests a
separate scan, and `guidance` describes a manual remedy. When space is tight,
these actions may repeat only the project and explicit refresh choice. If a
complete retry cannot fit, follow the guidance using your original arguments.
A `cli` action gives a `command` for an authorized caller to review.

Keep an explicit `refresh_if_stale: false` on follow-up reads. To check a
dependency path, follow the dependant toward its target and inspect the hop
evidence. Actions are suggestions and do not execute automatically.
