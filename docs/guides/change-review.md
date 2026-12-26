# Reviewing a change

Four graph tools answer "what does this change put at risk?" at different widths.
Start with `review_diff`. Reach for `changed_files_impact` when you want its
impact part on its own, and for `test_impact` and `change_impact` when you want
the tests or the Git history. They rest on the graph described in
[the graph and its evidence](../concepts/graph-and-evidence.md).

| Tool                   | CLI                    | Answers                                                      |
| ---------------------- | ---------------------- | ------------------------------------------------------------ |
| `review_diff`          | `review-diff`          | Impact, rules, budgets and cycles for a change, in one call. |
| `changed_files_impact` | `changed-files-impact` | What a set of changed files, or your working tree, touches.  |
| `test_impact`          | `test-impact`          | Which test files statically exercise the change.             |
| `file_history`         | `file-history`         | File activity and historical co-change leads.                |
| `change_impact`        | `change-impact`        | Static blast radius weighted by recent Git churn.            |

Every Git-reading tool here runs `git` read-only in the scanned root: optional
locks disabled, argument-array process execution, hooks never invoked, a hard
timeout, and stdout/stderr byte caps. None modifies the worktree, index, refs,
or repository configuration. See the
[HTTP threat model](../operate/http-threat-model.md#git-subprocesses) for
the exact hardening.

![The Branch tab: a detached checkout nine commits ahead of main, 63 things to look at, new dependencies across boundaries first and then the hubs that grew, and what it changed by boundary with its lines and its dependents](../images/claude-code/branch.png)

In Claude Code, the pane's Branch tab gives this review for the branch you are
on, against main, at a glance.

## Review diff

`review_diff` is a one-call architectural review of a change set: it composes
`changed_files_impact`, `check_architecture`, `quality_gate`, and
`dependency_cycles` into a single result, scoping the policy violations and
cycles it returns to the components the change actually touches. Use it when
you want a single answer instead of chaining four separate calls.

Unlike `changed_files_impact`, `review_diff` has no `working_tree` flag: an
empty `files` list _is_ the working-tree default, so there is no flag/argument
combination that can silently do the wrong thing. Passing `files` together
with `base_ref` is rejected.

```sh
knossos review-diff project_... --json                       # the working tree
knossos review-diff project_... src/Checkout.php --json      # an explicit set
knossos review-diff project_... --base-ref=origin/main --json
```

The MCP forms take the same three shapes: `{}` for the working tree, `files`
for an explicit set, `base_ref` for a Git range.

### Policies and budgets default to `knossos.json`

If `policies` or `budgets` are omitted, `review_diff` reads the `policies` and
`quality_budgets` keys of the project's `knossos.json` (or `.jsonc`) at query
time: no separate
`check_architecture`/`quality_gate` call is needed to exercise the project's
own declared rules. Pass either explicitly (as with `check_architecture` and
`quality_gate`) to override the file, including passing `[]`/`{}` to opt out.
The CLI accepts `--policies=FILE` and `--budgets=FILE`, read the same way as
`check-architecture` and `quality-gate`.

### Time budget

`timeout_ms` (default 15000, at most 30000) bounds the whole review, not each
part of it. The change's impact has a fifth of it (at least 1000 ms, at most
5000 ms), the policy checks and the cycle scan have what is left (at most 5000
ms each), and the quality gate runs last with the rest. The gate checks the time between its
phases (the baseline's figures, the active graph's, the test findings, the
policy check). Once the budget is spent it stops, and its section reports
`status: 'truncated'` with `reason: 'time_limit'`. A truncated gate has no
`passed` field: it never reports a pass it did not finish. No gate phase is
cut short, so a call can overrun `timeout_ms` by up to one phase (about 2 s on
this repository). The change's impact is one walk outward from all the
changed components at once, every dependant within `max_depth` and every edge
into each, however many: only its share of the budget can cut it. On this
repository a 26-file change (523 components, about 1,900 dependants) is read
whole in about 1.7 s. When the share runs out first, the walk stops and the
`change` section reports `status: 'truncated'`, with `time_limit` among its
`truncation_reasons`, not `evaluated`. `limit` plays no part in this: it caps
only how many impacted components are listed.

The baseline's gate figures are computed from its archive once and kept, since
a retained archive never changes. The first review against a new baseline
decodes the archive unless the figures are already kept. After each scan, the
previous scan becomes the default baseline, and the warmer the scan starts in
the background computes its figures within seconds
([`limits.warm_metrics`](../get-started/project-configuration.md#limits)).
A review that runs before the warmer is done, or with warming off, decodes the
archive itself. Later reviews read the kept figures. On this repository (about
38,000 components and 156,000 dependencies) a review takes about 10 s when it
decodes the archive and about 6.5 s when it reads the kept figures. The gate also counts
boundary violations from the policy section's whole-project check, so the
project is checked once rather than twice.

### Result shape

Each of the four sections carries its own `status`, `'evaluated'` or
`'not_evaluated'` (with a `reason` in the latter case): a review with partial
signal beats an error, so a missing config file, an unreadable project root,
or the absence of a retained baseline snapshot degrades the affected section
instead of failing the whole call. Every section but the gate can also be
`'truncated'`, with `truncation_reasons` naming the bounds that cut its
reading, and the gate can be `'truncated'` too (see
[Time budget](#time-budget)). A truncated section never reads as finished:

- `change`: `changed_files`, `unresolved_files`, `direct_components`,
  `impacted_components`, `impacted_total`, `git`, and `truncation_reasons`.
  The changed files map to their direct components as in
  `changed_files_impact`, but what depends on them is read by one walk from
  all of them at once rather than one walk each. The impacted set it finds
  is the one those walks find together: a component is within `max_depth` of
  the change exactly when the walk from some changed component reaches it.
  Two things differ from `changed_files_impact`'s list. A direct component is
  never listed as another's dependant, since the walk starts from all of them;
  and where two paths of the same length and confidence reach a dependant,
  `via` names the one this walk met first, which can be another one.
  `impacted_total` counts the impacted set, direct components apart, and
  `impacted_components` lists its first `limit`, nearest first, then by name.
  The policy and cycle sections match the direct components and the whole
  impacted set, not only the listed part, so a list cut at `limit` leaves the
  section `evaluated`. `truncation_reasons` names what cut the reading
  itself, and the section is `truncated` when anything did: its share of the
  budget ran out (`time_limit`), or Git or the files named more than are read
  (`changed_file_limit`, `direct_component_limit`). The policy and cycle
  sections then cover part of the change.
- `policy_check`: `policies_evaluated`; `total_violations`, the whole
  project's violation count; `touching_violation_count`, the exact number of
  violations whose source or target is a direct or impacted component of the
  change, or a `file` component (a shell script or another file no worker
  reads) whose path is one of the changed files; and
  `violations_touching_change`, the first 100 of those. The touching ones come
  from a check scoped to the change's components, not from the first page of
  the whole project's. `truncation_reasons` names what cut either check
  (`time_limit`, `edge_limit`); the section is then `truncated` and both
  counts are lower bounds, never `evaluated` on a check that did not finish.
  A violation list cut at 100 is not one of them: the counts stay exact.
  `not_evaluated` when no policies are declared or supplied.
- `quality_gate`: `passed`, `checks`, `baseline_snapshot` and `baseline`,
  computed against the most recently retained non-active snapshot unless
  `baseline_snapshot` is given explicitly. `baseline` names that snapshot, its
  `source` (`previous_scan` or `argument`), `captured_at` and `age_seconds`.
  The previous scan is often minutes old, so a pass means no regression since
  that scan, not since `base_ref`: `base_ref` only chooses the changed files.
  When `base_ref` is given and the gate used the previous scan, a warning says
  so; pass `baseline_snapshot` with a scan of that ref to gate against it.
  `not_evaluated` when no budgets are declared or supplied, or when no retained
  baseline snapshot exists yet. `truncated` (with `reason: 'time_limit'`,
  `baseline_snapshot` and `baseline`, and no `passed` or `checks`) when the
  time budget ran out before the gate finished. The `new_definite_test_findings` budget counts
  stale-double findings the baseline did not have, and is `indeterminate` when
  the baseline predates stored test findings.
- `cycles_touching_change`: `cycles`, the subset of `dependency_cycles`'s
  cycles with at least one member among the change's direct or impacted
  components or its changed `file` components, matched on every member
  (`member_ids`), largest first and at most 100 of them; and `cycles_total`,
  how many touching cycles there are, the ones past the 100 included. A list
  cut at 100 leaves the section `evaluated` and `cycles_total` exact.
  `truncated`, with `truncation_reasons` naming what cut the search
  (`time_limit`, `node_limit`, `edge_limit`), when the search stopped before
  it finished: a touching cycle may then be missing, and there is no
  `cycles_total`, since a graph read cut short can split one cycle into
  several and its count would bound nothing. `not_evaluated` (with a reason,
  and no `cycles_total`) if the cycle scan itself fails.

`bounds` mirrors `changed_files_impact`'s bounds with `cycle_scan_limit`
added, except that its `timeout_ms` is the review's whole budget, not the
change's share, and it leaves out the change's `truncation_reasons`, which
the `change` section carries. The envelope's evidence, warnings, and truncation flag are the union of
the underlying calls': evidence from `change`, the policy check (when
evaluated, the scoped check's evidence for the violations touching the change),
the quality gate (when evaluated), and the cycle scan (when evaluated), capped
at the first 100 rows; a section that degrades to `not_evaluated` contributes
no evidence.

Results are static and conservative, subject to the same caveats as the
underlying tools: impact is a blast-radius estimate that guarantees nothing; change
frequency signals are absent here (see `change_impact` for those); and a
truncated cycle or edge scan may under-report.

## Changed-file impact

`changed_files_impact` maps a bounded set of changed project-relative files to
their indexed components and then performs conservative reverse static impact
analysis. It separates direct components, impacted dependants, known entry
points, and unresolved paths.

In Claude Code you can see this without a call: the pane's Changes tab lists
every file changed since the session began, with the files that depend on it
and the tests that reach it.

![The Changes tab after a turn edited hooks/lib/paths.ts: the file with its 20 dependents, the tests that reach it nearest first with the command to run them, and its detail with the diff since the session began](../images/claude-code/changes-diff.png)

Pass explicit paths when a client already has a change set:

```json
{
    "project_id": "project_...",
    "files": ["src/Checkout.php", "frontend/src/cart.ts"],
    "max_depth": 4,
    "limit": 100
}
```

Or explicitly opt into a read-only Git working-tree query:

```json
{
    "project_id": "project_...",
    "working_tree": true,
    "base_ref": "main"
}
```

CLI equivalents are:

```sh
knossos changed-files-impact project_... src/Checkout.php --json
knossos changed-files-impact project_... --working-tree --base-ref=main --json
```

The Git adapter resolves a supplied base ref to a commit, detects renames, and
includes untracked files, with or without a base ref. Deleted and
old rename paths can still resolve when they exist in the active indexed
snapshot.

`timeout_ms` bounds the whole call, Git included: Git has what is left of it
as its own timeout. The impact of each direct component is read in turn, and
the deadline is checked before each one as well as inside it. Once it is spent
the call stops: the summary and a warning say
`Stopped at time_limit after N of M direct components were read in full`, and
the impacted components listed are those the components read reach, nearest
first. `truncated` is then true. A file that declares many components (up to
1,000 are read) is where this matters.

`bounds.truncation_reasons` names every bound that cut the answer, as
`test_impact`'s does, and is empty when nothing did: `changed_file_limit` when
Git listed more files than are read, `direct_component_limit` when the files
declare more than 1,000 components, `time_limit` when the budget ran out, and
`result_limit` when an analysis or the impacted list was cut at `limit`.
`review_diff` reads the change's dependants by one walk instead, every one
within `max_depth`, since its policy and cycle sections match the whole
impacted set; there `limit` cuts only the list (see
[Result shape](#result-shape)).

Results are static and conservative. Dynamic dispatch may be absent, unresolved
paths are returned explicitly, and truncation means the reported set may be incomplete.

## Test impact

`test_impact` finds the test files that statically reach the changed code,
ranked by distance. It maps the changed files to their components the way
`changed_files_impact` does, then runs a search of its own: a reverse
breadth-first walk over every dependant, production and test alike, that keeps
only the components classified `quality.test_module`. Production dependants
cost a visit but never a place in the answer, so a test behind a hub with
hundreds of callers is still found. Use it to run the relevant tests first in an
edit-test loop; it is a lower bound, so keep running the full suite:
data-driven tests, fixtures, and glob-only discovery are invisible to the
graph.

The walk follows a `launches` edge, so a test that starts a script or a worker
process is found through the code that names it. A launch hop does not count
toward `max_depth`, which goes up to 12.

```sh
knossos test-impact project_... src/Checkout.php --json
knossos test-impact project_... --working-tree --base-ref=main --json
```

The MCP form takes the same `files` / `working_tree` + `base_ref` inputs as
`changed_files_impact`.

`test_files` is a list of `{path, distance, via}`, sorted by distance then
path:

- `distance` is the shortest static hop count from a changed component to a
  component classified `quality.test_module` in that file; `0` means the test
  file itself was in the changed set.
- `via` names up to three of the test components (classes/functions) in that
  file responsible for the reachability, sorted and de-duplicated.

`test_files_via_wiring` has the same shape and holds the test files that reach
the change only through a composition root: a method, function or class that
constructs or injects at least six classes and makes fewer calls into the
project than half that, such as a container's wiring method. Such a test
builds the application rather than using the change, so it is listed after the
direct ones. A file with any test that reaches the change some other way is
only in `test_files`, and a change to the composition root itself reaches its
tests directly.

`changed_files` and `unresolved_files` mirror `changed_files_impact`'s
fields. `bounds` reports the limits and what the search did:

- `max_files`, `max_direct_components`, `limit` and `max_depth`: the change
  set and answer limits, as in `changed_files_impact`, and `timeout_ms`, the
  time budget the call ran with (both tools report it).
- `max_visited` (50,000 components) and `max_edges` (500,000 relationships):
  the search's own bounds. `timeout_ms` bounds the whole request, and on a
  graph of a few hundred thousand relationships it is the bound met first.
- `visited_nodes` and `edges_examined`: how far the search went.
- `test_files_found` and `test_files_via_wiring_found`: how many test files
  of each kind the search reached before `limit` cut the lists. One `limit`
  covers both, the direct files first.
- `truncation_reasons`: every bound that cut the answer, in the order met:
  `changed_file_limit`, `direct_component_limit`, `visit_limit`,
  `edge_limit`, `time_limit`, `result_limit` or `depth_horizon`.

When the search was cut, the summary says so and names the reasons, because
test files beyond that bound are not listed. When only `limit` cut the list,
the summary says how many of how many test files you are seeing. Reaching
`max_depth` is the horizon you asked for, not a cut, but when the walk stops
there with dependants still unread, `depth_horizon` joins `truncation_reasons`
and the summary suggests a larger `max_depth`. A warning is always
attached reminding you this is a lower bound.

## Files that changed together

Run `knossos file-history . src/Order.php --days=90 --limit=10 --json` or call
`file_history` with `project_id`, `path`, `days` and `limit`. Use a file inside
the authorized project. The default window is the indexed range. Choose 1
through 3,650 days and a preview of 1 through 100 files (default 20).

`data.activity` counts commits and distinct authors and gives the latest
observed change time. `data.related` ranks files sharing at least three
eligible commits. A pair with 6 seed commits, 5 related commits and 3 shared
commits has 8 unique commits and a score of 3/8. Ties favor more shared
commits, then relative path. A co-change suggests where to look. It establishes
no dependency, coverage, ownership or cause.

Check `data.history` for the generation, requested and covered days, cutoff,
exclusions and reasons. Pair counts exclude commits touching over 50 eligible
files and confirmed formatting edits. Activity includes both. Unclassified
edits remain eligible. Only complete coverage supports an observed zero.
If the request exceeds the indexed window, counts cover only that window.
Follow the `related` continuation action for hidden rows. A replacement
generation requires a new query.

## Git change signals and time-aware impact

![The Churn tab: a scatter of commits in the last 30 days against dependents, and the churn hotspots ranked by commits times dependents](../images/claude-code/churn.png)

In the pane, the Churn tab plots the files that change often against how much
depends on them.

`change_impact` starts with the same bounded reverse static dependency analysis
as `impact_analysis`, then reads recent Git history for the impacted components'
indexed files.

Inputs include `since_days`, `max_commits`, static `max_depth` and relationship
filters, a result `limit`, and `timeout_ms`. The ranking gives three points per
commit, one per distinct author and a bounded weight for proximity to the
target. Each file carries counts and its latest observed commit time. The
[local history index](../operate/watch-mode.md#local-git-history) follows
unambiguous renames and separates deleted and recreated files. These signals
help prioritize review. They cannot establish risk or ownership.

Read `data.git.state`, `generation`, `head`, `requested_days`, `covered_days`,
`max_commits` and `reasons` alongside graph freshness. A current generation
may still have limited coverage. Counts describe only the observed commits.
A file with no observations has null change weights unless the query covered
the entire window. A generated or ignored file has null counts and the reason
`history_excluded`. Eligible files in the same ranking keep their own counts.
When history is unavailable the ranking uses static
proximity alone and retains the structural evidence.

If `git.reason` is `unmatched_target` or `ambiguous_target`, the symbol did
not resolve to one component. The tool skips history and returns an empty
`risk_ranking`.

For a history-backed CLI result requested by path, each `continue_result`
action keeps that path as its `project_id` argument. Pass the target and
cursor to `knossos continue-result` from the same directory. Replacing the
path with a bare project ID requires a configured grant.
