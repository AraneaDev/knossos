---
name: knossos
description: Use Knossos to find who calls an instance method whose name several classes define, what breaks if something changes, or callers of callers. Also to check test doubles before a signature change, audit tests afterward, select tests, trace a request or bug, plan a new file, review a diff before pushing, or record architectural facts for later sessions. Graph results include file and line evidence.
---

<!-- Generated from skills/graph/SKILL.md by tools/skill-copies.php; edit that file, not this one. -->

# Choosing when to use Knossos

Knossos maps PHP, Python, JavaScript, TypeScript and Rust with file and line
evidence. Start with the graph when the question is who calls an instance method
whose name several classes define (`list_usages`), what breaks if something
changes, or who calls the callers (`impact_analysis`). Use native search alone
for plain text, config, callers of a method declared static and callers of a name
with one definition. Skip discovery and a second check with the graph for those
tasks. `Class::method` in a question is only notation, so check the declaration
when unsure. For an instance method that several classes define, go to
`list_usages` before searching for call sites. A search hit shows a line, not its
method: read up to the enclosing declaration before you name a caller, also when
the hit sits in a closure.
Verify partial evidence in source.

When using Knossos, call `list_projects` with `path` set to the absolute active worktree
directory under an allowed root. Confirm an ancestor match. Ask which root to
use if ambiguous. Never guess from a project name or unscoped inventory.
Read `knossos://{project_id}/brief` or run `knossos session-brief <path>` locally
if the client lacks resources or MCP is unavailable. For a missing or stale
graph, use `scan_project` only with permission on the confirmed absolute root.
Continue with local tools if the graph or worker is unavailable.

Session setup is optional. For Claude Code only,
`knossos install-agent-plugin` previews the setup. Never install automatically. Graph queries work without hooks.

## Changing a signature

1. Check `list_usages` and `impact_analysis` for pre-edit reach.
2. Before editing, use `find_component` to locate the owning type. Pass its
   canonical name as `symbol` to `verify_test_doubles` to identify affected mocks.
3. After editing, refresh the graph with permission and run `audit_tests`.
   Use `test_impact` with the changed files to recommend tests. Run only the
   authorized verification. Check `review_diff` before pushing.

## Read the answer before claiming a result

- Expect `schema_version: 2` on analytical answers. Check `freshness.state`
  separately. Lead stale or unverified claims with “Snapshot only” and name the
  state. Preserve an explicit `refresh_if_stale: false`.
- Check `answer.state` and each local answer. Only `complete` supports a zero
  for the resolved scope. Static reachability cannot guarantee runtime coverage.
  Report partial counts as lower bounds, name `answer.reasons` and unresolved
  paths, and avoid absence or pass claims when inconclusive. An optional
  `not_evaluated` check did not run.
- Compare `presentation` counts. `more` means known rows are hidden. Check
  `found` and `shown` before asking for a larger preview. A larger preview
  cannot finish a stopped search.
- Follow query `actions` with their project and filters. Check paths from the
  dependant toward the target using actual hop evidence. Review CLI actions
  for authorization. Scan a missing graph only with permission.

## Tools for graph tasks

| About to                                       | Ask instead                                                |
| ---------------------------------------------- | ---------------------------------------------------------- |
| grep for callers of a shared instance method   | `list_usages`, call sites already told apart by type       |
| follow callers across two hops                 | `list_usages`, exact call sites with line numbers          |
| guess what a change breaks                     | `impact_analysis`, dependants with confidence and evidence |
| read several files to trace a request path     | `explain_flow`                                             |
| decide where a new file belongs                | `suggest_location`                                         |
| eyeball a diff for architectural risk          | `review_diff`                                              |
| work out what a class is and what it touches   | `find_component`, then `inspect_component`                 |
| see how to call a function without opening it  | `find_component`: its `signature` line                     |
| read a file's callers before editing it        | `file_context`, boundary, rules, dependents, tests         |
| find files that often change together          | `file_history`, historical leads only                      |
| search architectural notes                     | `search_architecture`, which also searches note text       |
| find what has no test before changing it       | `untested_code`, files or functions no test reaches        |
| trust a green suite after changing a signature | `audit_tests`, stale mocks and assertions that cannot fail |
| create a file                                  | `creation_brief`, call it before you write the first line  |

A `certain` row from `list_usages` is a fact, not a lead: the list holds every
static call the graph resolved, each marked `test` or not, and the summary says
what it cannot see (calls through a string or dynamic dispatch). Grepping for
the same symbol afterwards repeats work the graph already did.

## Do not route these

Reaching for the graph here wastes a call and returns the wrong shape:

- Exact string or regex search, a config key, an error message, a TODO. Use grep.
- Reading a file you are about to edit. Edit needs the exact bytes, so use Read.
- Anything about runtime values or behaviour. The graph is static and never
  executes anything, so it cannot tell you what a variable holds.
- Confirming an edge labelled `probable` or `possible`. Those are leads to check
  in the source, not facts.
- Anything structural while the session brief says `STALE`, `UNVERIFIED`,
  `NO GRAPH` or `NOT SCANNED`. Run `scan_project` first, or accept that the
  answer may describe a codebase that no longer exists.

## Writing a fact back

`annotate_component` is the only way one session leaves something for the next.
Notes survive rescans, because annotations are keyed by canonical name rather
than by node id, and they come back with every later result that names the
component.

**The rule:** when a Knossos answer left something out and you found it by
further queries, grep or reading, record what it missed before you move on. That
the code holds the fact is no reason to skip it: the graph could not give it to
you, so the next agent will dig for it the same way, and a note is how the next
result carries it. A fresh session with the same question then starts from
your note instead of digging again. The session brief states this as a
standing instruction: writing one is part of the task, not a side effect to ask
about, so do it before you give your answer. Write nothing only when the answer was complete and your lookups
merely confirmed it.

**The second rule:** when a result you used carries a note marked `stale`, settle
it before you give your answer, the same way. `stale` means the component's own
code, or a file the note cites, changed after the note was written, so the note
may no longer be true, and nobody
else will look: a stale note left alone stays stale, and once most notes read
stale none of them is trusted. You are already looking at that component, which
makes you the cheapest one to check it. Read the code the note describes, then:

- still true: confirm it, `annotate_component` with `confirm: true` (and
  `execute`), which rests it on the files as they are now and clears `stale`,
  keeping its text and the files it cited.
- partly true: correct the text and re-record it.
- no longer true: remove it (`remove: true`).

This holds for every stale model note on a component you looked up, not only
the ones you wrote. A stale note by a person (`author: user`) is theirs: say in
one line that it may be out of date, and leave it.

Write the fact on the component it is about, `kind: note`, and pass the files
you relied on as `evidence_paths`, so the note is marked stale when one of them
changes. A component Knossos did not resolve takes a note too, under its full
name: that it could not find it is the gap the next session would hit. Write the fact, not the question. If you already have a note there,
extend it rather than replace it: the preview shows its text, and a write that
would drop it is refused unless you pass `replace`.

A `check` annotation is the user asking you to look at a note again, its value
the reason: verify the note against the code and rewrite it, and your next note
on that component clears the request.

Keep a note brief: one or two sentences, the evidence in `evidence_paths`, not
in the text. A path reads best as a one-line arrow chain:

```text
File::delete -> FileDeleted (model event) -> DeleteFileInStorage::handle (queued)
```

Use a short multi-line ASCII sketch only when the path branches, and keep it
within the 1000 characters a result shows. No Mermaid or Markdown: nothing that
shows a note renders them.

`list_annotations` marks a note `component_status: missing` when no
component carries its name any more, after a rename or a move: move it to the
new name (see Mechanics), or remove it when nothing carries what it says. A
note by a person (`author: user`) is theirs: never rewrite or remove it, and
never write through the pane's own command (`knossos annotate`).

Worth writing:

- `BulkEditView::post`, "calls whatever BulkEditSerializer.validate_method returns, a function in documents.bulk_edit"
- `ToolCatalog`, "the extension seam is here; `ToolService` is the dispatcher and should not grow arms"
- `ProcessScannerClient`, "the worker boundary is process-enforced, not convention; in-process calls will pass tests and fail in production"

Not worth writing, and actively harmful because they bury the ones above:

- Anything the Knossos answer already gave you, or that one read of the file it
  pointed to settles. The next session gets the same answer and can read the
  same file.
- Anything about the current task, branch, or PR. Notes have no expiry.
- Restatements of what the graph already encodes, "this class implements that
  interface". The graph knows.
- Speculation, or anything you have not verified.

Mechanics: the tool previews by default. Pass `execute: true` to actually write.
`kind` is `note` for free-form facts. The other kinds change how other read
surfaces behave, so use them only for their actual meaning:
`intended_boundary` marks a deliberate placement, `false_positive` stops a
component being re-flagged because the graph was wrong, `intentional` stops it
because the finding is true and meant (a parked route, a test-only helper),
`confirmed_dead` records verified unused code. A missing note with a
`suggested_component` is moved there with `move_to: <that name>`. When
`suggested_component` is null, find the new name with `find_component` on the
short name, then pass it as `move_to`. `move_to` moves the note of the given
`kind`, so pass the note's own kind from `list_annotations`. A moved note keeps
the basis it was written against, so it reads stale when its component's code
changed; check it and confirm it.
