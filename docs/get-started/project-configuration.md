# Project configuration

A `knossos.json` in the root of a project tells Knossos what to skip, where the
boundaries are, which rules to check and how much a scan may spend. Every scan
reads it, from the CLI, the MCP server or the watcher. You need one when the
defaults scan too much, or when you want [boundaries and policies](../guides/architecture-rules.md)
that belong to the repository and not to whoever scans it.

You can write it by hand, change it [from the command line](#from-the-command-line),
or use [the Config tab](../claude-code/pane/config.md) in the pane.

Use either `knossos.json` or `knossos.jsonc`. Keeping both is an error.
JSONC accepts comments and trailing commas without changing string contents.

## A minimal file

```json
{
    "$schema": "./schemas/project-config-v1.schema.json",
    "version": 1
}
```

`version` is required and must be `1`. The `$schema` line gives editors
completion; the schema is
[`project-config-v1.schema.json`](../../schemas/project-config-v1.schema.json).

This repository's own [`knossos.json`](../../knossos.json) is a worked example
with ignores, boundaries and deny policies.

## From the command line

`knossos config` lists every setting with the value that holds now, its default
and what it does. It also changes one setting at a time:

```bash
knossos config --set=limits.max_files --value=20000
knossos config --set=limits.max_files --value=20000 --execute
knossos config --unset=limits.max_files --execute
```

Without `--execute` it only shows what would change. The rest of the file keeps
its order and layout, and a change that would leave the file invalid is refused.
Gates, enrichers, web roots and a `knossos.jsonc` are changed in the file itself.
In Claude Code and in the browser, [the Config tab](../claude-code/pane/config.md)
does the same.

## Settings

Unknown keys are an error. These are the keys:

| Key                         | Shape                           | What it does                                                           |
| --------------------------- | ------------------------------- | ---------------------------------------------------------------------- |
| `ignores`                   | up to 100 strings               | Relative patterns to skip, on top of the built-in exclusions.          |
| `history`                   | object                          | [Local Git history](../operate/watch-mode.md#local-git-history).       |
| `limits`                    | object                          | Discovery and worker bounds, below.                                    |
| `boundaries`                | up to 50 objects                | Named groups of components, by path or by PHP namespace.               |
| `frameworks`                | up to 20 strings                | Hints for static analysis of a supported framework.                    |
| `snapshot_retention`        | integer, 0 to 20                | How many historical snapshots to keep.                                 |
| `policies`                  | up to 50 objects                | Architecture rules between boundaries.                                 |
| `quality_budgets`           | object of integers, 0 to 100000 | Allowed regressions for the quality gate.                              |
| `dead_code_suppressions`    | up to 200 strings               | Components to leave out of the dead-code candidates.                   |
| `diagnostic_suppressions`   | up to 200 objects               | Diagnostics not to report, by `code` and optionally `path`.            |
| `test_finding_suppressions` | up to 200 objects               | Test-fidelity findings not to report, by `rule` and optionally `path`. |
| `god_class_limits`          | object of integers              | When a class carries too much.                                         |
| `god_class_suppressions`    | up to 200 objects               | God classes to accept, by `component`, each with a `reason`.           |
| `web_roots`                 | object, up to 50 entries        | URL prefixes a web server maps to project folders.                     |
| `enrichers`                 | up to 32 names                  | Installed enrichers whose facts this project wants.                    |
| `gates`                     | up to 20 objects                | Commands the project runs before a commit.                             |

### Ignores

Patterns are relative to the project root. Absolute paths and parent traversal
(`..`) are rejected, and a pattern is at most 500 bytes. The built-in
exclusions come in two groups.

These apply anywhere in the tree, before your patterns, and a `!` pattern
cannot re-include them:

- dependency and tool directories: `vendor`, `node_modules`, `.next`, `.nuxt`,
  `.venv`, `venv`, `__pycache__`, `.tox`, `.mypy_cache`, `.pytest_cache`,
  `.pnpm-store`, `.yarn`, `.stryker-tmp`, `.worktrees`, Claude Code's
  `.claude/worktrees`, and the VCS and IDE folders `.git` and `.idea`;
- Knossos's own namespace: `.knossos` and anything starting with `.knossos-`,
  such as `.knossos-src` and `.knossos-ci`;
- Laravel IDE Helper stubs (`_ide_helper*`), the VitePress `.vitepress/cache`
  and `.vitepress/dist` directories, and the Laravel paths `public/build`,
  `storage/framework`, `storage/attachments`, `storage/debugbar` and
  `storage/logs` at the project root;
- minified bundles (`*.min.js`, `*.min.mjs`, `*.min.cjs`), and JavaScript
  compiled beside its source: a `.js` ending with a `sourceMappingURL` comment
  next to a same-named `.ts`.

Build output, `build`, `dist`, `coverage` and `site`, is skipped only directly
under the project root or directly under a manifest root. A manifest root is a
directory holding one of these files, matched by name without regard to case:

- `composer.json`
- `package.json`
- `pyproject.toml`
- `Cargo.toml`
- `requirements.txt`, or `requirements-` followed by any name and `.txt`, such
  as `requirements-dev.txt`
- `tsconfig.json`, or `tsconfig.` followed by any name and `.json`, such as
  `tsconfig.app.json`
- `jsconfig.json`, or `jsconfig.` followed by any name and `.json`

A directory of that name anywhere else, such as `src/build` or `apps/site` when
`apps` holds no manifest, is scanned. Each skipped directory is reported as an
`info` diagnostic, `DISCOVERY_BUILD_OUTPUT_SKIPPED`, unless your own patterns
or a `.gitignore` already leave it out. The diagnostic names the pattern that
re-includes only that directory, such as `"!/packages/a/dist"`. Your patterns
decide after this rule, so a `!` pattern re-includes build output: `"!/dist"`
scans the one at the root, and `"!dist"` scans every anchored `dist`.

The configuration file itself cannot be ignored. Its scan settings are part of
the scanner configuration fingerprint: changing `ignores`, `frameworks`,
`limits.max_files` or `limits.max_file_bytes` invalidates the cached
contributions, so the next scan reads every file again. The other settings
reuse every cached file.

Some settings are frozen at scan time: `ignores`, `snapshot_retention`,
`dead_code_suppressions` and `diagnostic_suppressions` take effect when the next scan runs, and until then
the graph answers as the last scan left it. Others are read on every call:
`policies`, `quality_budgets`, `test_finding_suppressions`, `god_class_limits`,
`god_class_suppressions`, `limits.refresh_budget_ms`,
`limits.walk_timeout_ms` and `limits.watch_scan_timeout_ms` apply to the next query without a scan.
Editing `knossos.json` in any way makes the graph stale, so a query that
refreshes picks up the frozen settings too.

### Limits

| Key                     | Range                         | Meaning                                                  |
| ----------------------- | ----------------------------- | -------------------------------------------------------- |
| `max_files`             | 1 to 100,000                  | Files discovered per scan.                               |
| `max_file_bytes`        | 1 to 100,000,000              | Size of the largest file a worker reads.                 |
| `worker_timeout_ms`     | 1,000 to 120,000 (30,000)     | How long a worker may stay silent during one request.    |
| `worker_memory_mb`      | 64 to 65,536                  | Heap cap for a language worker.                          |
| `language_concurrency`  | 1 to 8 (2)                    | How many languages' workers a scan runs at once.         |
| `watch_scan_timeout_ms` | 10,000 to 3,600,000 (300,000) | How long one scan of the shared watcher may run.         |
| `refresh_budget_ms`     | 0 to 600,000 (5,000)          | How long `refresh_if_stale` may rescan inside one query. |
| `warm_metrics`          | true or false (true)          | Whether a scan starts the metrics warmer when it ends.   |
| `walk_timeout_ms`       | 1,000 to 60,000 (scaled)      | Time budget of a graph walk called without `timeout_ms`. |

Every file a worker reports and every heartbeat restarts the `worker_timeout_ms`
wait, and no request runs longer than 120,000 milliseconds. The PHP, Python and
Rust workers show life between files only, so for them the limit applies to
each file: one file that takes longer to parse fails the scan with
`WORKER_TIMEOUT`. The TypeScript worker sends a heartbeat every 5 seconds for
the whole request, because it builds a program before it reports any file, so
for it only the 120,000 millisecond cap applies.
When a worker hits its heap cap, the scan error names `limits.worker_memory_mb`
as the fix.

`language_concurrency` lets a project in several languages parse them side by
side: by default two workers run at once, so a TypeScript front end and a
Python back end take as long as the slower of the two rather than both. Each
worker running at once holds its own heap, so on a machine short of memory set
it to 1 (or pass `--language-concurrency=1`) to run them one after another.

A large Python scan gets up to four workers of its own, each holding about
100 MB. Knossos starts an extra one only while the machine, or the container's
memory cap, keeps 2 GB free beside it, and stops it when that no longer holds.
Where free memory cannot be read, which is anywhere but Linux, there is one.
`language_concurrency` set to 1 turns the extra workers off too.

`watch_scan_timeout_ms` bounds each scan of the [shared
watcher](../operate/watch-mode.md#shared-mode) the Claude Code mod starts. It
is a project key rather than a flag because the mod's hooks start that watcher.
A scan past the limit is stopped and retried, and the watcher stops after 3
timeouts in a row. The watcher reads the value before each scan.

`refresh_budget_ms` caps the rescan a query runs when the graph is stale and
the call asked for `refresh_if_stale`, which is the default. Knossos estimates
the rescan from the project's recent scans: the median duration of the last 10,
spread over the files in the graph, plus the fixed cost of the fastest recent
incremental scan. A drift whose estimate is over the budget is not rescanned;
the query answers from the last graph with a warning naming the estimate. Raise
the budget when your client waits longer than 5 seconds for a tool call, or set
it to 0 to keep every rescan out of queries. Queries read the value when they
run.

`walk_timeout_ms` is the time budget of the graph walk tools
(`dependency_cycles`, `check_architecture`, `impact_analysis`,
`architecture_health` and the other tools whose `timeout_ms` scales with the
graph) when a call leaves `timeout_ms` out. Without it the budget is 1,000
milliseconds plus 1 per 50 edges, at most 5,000, and for `dependency_cycles`
and `check_architecture`, which read the whole graph, 1 per 25 edges, at most
20,000. A walk that runs out of time
says so first in its summary (`Incomplete: checked 62,104 of 216,000 edges
before time_limit`), so raise this on a graph that large. A call that passes
`timeout_ms` (up to 60,000) still wins. Queries read the value when they run.

`warm_metrics` controls the warmer that every scan which publishes a new
snapshot starts in the background. The warmer computes what the pane's next
dashboard, `architecture_health` and the next `review_diff` would otherwise
compute while you wait:

- the trend point of the new graph;
- the answer to `architecture_health` with its default options;
- the quality-gate figures of the snapshot before it, the default baseline;
- the trend figures of retained snapshots that have none yet, newest first.

It runs at a lower priority, one per project, and for at most 120 seconds.
When another scan replaces the snapshot it started for, it finishes the item in
hand and moves on to the newer snapshot within the same 120 seconds, and the
newer scan's own warmer exits at once. Set
`warm_metrics` to `false` to keep it from starting for this project, or set
`KNOSSOS_NO_WARM=1` in the environment to turn it off everywhere. Each scan
reads the value when it ends. Importing a graph bundle publishes a snapshot
without starting the warmer; its figures are computed by the next dashboard
read or the next scan that publishes.

### Boundaries

```json
{
    "boundaries": [
        { "name": "core", "path_prefix": "src" },
        { "name": "billing", "namespace_prefix": "App\\Billing" }
    ]
}
```

Each boundary has a unique `name` and exactly one of `path_prefix` (project
relative) or `namespace_prefix`. Policies refer to boundaries by name.

### Frameworks

`laravel`, `livewire`, `symfony`, `django`, `fastapi`, `flask`, `nextjs`, `nestjs`, `react`,
`vue`, `axum`, `actix` and `rocket`. Any other value fails the scan.

A hint matters only where a framework is otherwise detected from a manifest:

| Hint                               | Effect                                                                                                        |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------- |
| `laravel`, `symfony`               | Turns on the PHP worker's Laravel or Symfony facts when `composer.json` does not require the framework.       |
| `livewire`                         | Turns on the PHP worker's Livewire facts and rules when `composer.json` does not require `livewire/livewire`. |
| `axum`, `actix`, `rocket`          | Turns on the Rust worker's routes for that framework when `Cargo.toml` does not depend on it.                 |
| `django`, `fastapi`, `flask`       | None today: the Python worker recognises these per file, from what each file imports.                         |
| `nextjs`, `nestjs`, `react`, `vue` | None today: the TypeScript worker recognises these per file, from imports, decorators and the file layout.    |

A scan that names a hint without effect warns `FRAMEWORK_HINT_NO_EFFECT:
Framework hints have no effect yet: react. Knossos detects those frameworks
from imports and manifests.`, listing each such hint, and
`configuration.framework_hints` still echoes every hint given. Changing any hint still counts as a change to the scan
settings, so cached results are rebuilt.

### Policies

A policy has an `id`, a `from_boundary`, and at least one of `allow_targets` or
`deny_targets`, each a list of boundary names. An optional `edge_kinds` list
limits it to some relationship kinds. [Architecture rules](../guides/architecture-rules.md)
explains how they are checked.

### Quality budgets

The supported keys are `new_cycles`, `boundary_violations`, `error_diagnostics`,
`warning_diagnostics`, `hub_degree_growth`, `unreferenced_candidates`,
`public_surface_changes`, `new_definite_test_findings` and `new_god_classes`.
Each is a count the
quality gate tolerates against a baseline snapshot. See
[change review](../guides/change-review.md).

### Dead-code suppressions

Each entry is a canonical name, matched exactly or, with a trailing `*`, as a
prefix. To say why, write it as an object with a `component` and a `reason`; both
forms can stand in one list:

```json
{
    "version": 1,
    "dead_code_suppressions": [
        "App\\Legacy\\Exporter",
        {
            "component": "App\\Plugins\\*",
            "reason": "loaded by name at runtime"
        }
    ]
}
```

Knossos 2.5.3 and older accept names only, and refuse a file with an object in
this list. Matching components are omitted from the `architecture_health` dead-code
candidates, and `bounds.suppressed_candidates` reports how many were. A bare
`"*"` suppresses every candidate in the project, so do not commit it. To mark
one component as a false positive without editing the file, use
[an annotation](../agents/agent-integration.md#component-annotations).

### God class limits

A class is a [god class](../guides/structure-analysis.md#god-classes) when it
reaches at least `reached` of the three limits. These are the defaults, and a
key you leave out keeps its default:

```json
{
    "version": 1,
    "god_class_limits": {
        "lines": 500,
        "methods": 20,
        "fan_out": 15,
        "reached": 2
    },
    "god_class_suppressions": [
        {
            "component": "App\\Cpu\\OpcodeTable",
            "reason": "One method per opcode, by design."
        }
    ]
}
```

`fan_out` counts the other classes a class uses. `component` is a canonical
name, matched exactly or, with a trailing `*`, as a prefix, and every entry
needs a `reason`. Accepted classes are left out of the lists and the quality
gate, and `bounds.god_classes.suppressed` counts them.

### Web roots

An HTML page names a script by URL, and the page cannot say which folder the
server serves that URL from. Discovery works it out when exactly one scanned
file fits (see
[dead-code candidates](../guides/dead-code-candidates.md#how-an-html-pages-scripts-are-resolved)).
When it cannot, name the mapping:

```json
{
    "version": 1,
    "web_roots": {
        "/static/": "web/public/"
    }
}
```

Each key is a URL path prefix that starts and ends with `/`. Each value is a
project-relative folder that ends with `/` and does not climb out of the
project. A root URL in a page that starts with a key resolves under its folder,
so `/static/app.mjs` names `web/public/app.mjs`. When two keys match, the
longer one wins. A mapped URL whose file is not in the scan is reported as a
warning; it is never looked for anywhere else.

`web_roots` is new in Knossos 0.33.0. An older Knossos rejects a configuration
that uses it with `PROJECT_CONFIG_UNKNOWN_KEY`.

### Enrichers

```json
{
    "version": 1,
    "enrichers": ["acme-rest"]
}
```

Each entry names an enricher that the installation defines in
`enrichers.json`, beside `roots.json` in the data directory, with
`knossos enricher add` or by hand (see
[External enrichers](../reference/enrichers.md#registering-an-enricher)). A name starts with
a lowercase letter and holds lowercase letters, digits, `_` and `-`, up to 64
characters. A path, a command line or an uppercase name is rejected: the
project requests an enricher by name, and never carries a command to run.

### Gates

```json
{
    "version": 1,
    "gates": [
        { "name": "cs", "command": "vendor/bin/php-cs-fixer fix" },
        {
            "name": "docs",
            "command": "npx prettier --check docs",
            "applies_to": ["docs/*"]
        }
    ]
}
```

A gate is a command you run before a commit. `name` is 1 to 40 lowercase
letters, digits and hyphens, and unique in the file. `command` is 1 to 300
characters, quoted as written and never run by Knossos. `applies_to` is an
optional list of up to 10 globs over project-relative paths. A gate without it
covers every path. A `*` crosses `/`, so `src/*` matches `src/Query/A.php`.
The order of the list is kept.

## Precedence

Values resolve in this order:

1. An explicit CLI or MCP scan argument.
2. The checked-in configuration.
3. The built-in default.

`--snapshot-retention=0` overrides a configured value, and an explicit empty
`boundaries` list in an MCP scan disables the configured boundaries for that
scan. Omitted arguments inherit the file.

A scan result reports the configuration source, the precedence rule, the
framework hints, the policy count, the reviewed quality budgets, and the
effective worker timeout and stream limits. It never copies absolute project
roots into that metadata.

## Validation

A configuration that breaks a rule fails before discovery, with a stable
diagnostic prefix:

| Prefix                               | Cause                                                                                         |
| ------------------------------------ | --------------------------------------------------------------------------------------------- |
| `PROJECT_CONFIG_AMBIGUOUS`           | Both `knossos.json` and `knossos.jsonc` exist.                                                |
| `PROJECT_CONFIG_UNKNOWN_KEY`         | A key outside the lists above, at any level.                                                  |
| `PROJECT_CONFIG_VERSION_UNSUPPORTED` | `version` is missing or not `1`.                                                              |
| `PROJECT_CONFIG_INVALID`             | A value out of range, an unsupported framework, a malformed boundary, policy or budget.       |
| `PROJECT_CONFIG_UNSAFE`              | A path matcher that is absolute or climbs out of the project, or a file over 1,000,000 bytes. |
| `PROJECT_CONFIG_UNREADABLE`          | The file exists and cannot be read.                                                           |

The file is never executed.

## Diagnostic suppressions

A diagnostic that is wrong for your project, such as a deprecation your own
compiler does not report, can be put aside. Each entry names its `code`, and
optionally the `path` of the file it is reported on, exactly or as a prefix
with a trailing `*`, and a `reason`:

```json
{
    "version": 1,
    "diagnostic_suppressions": [
        { "code": "TS5101", "reason": "our tsc 5.9 does not deprecate it" },
        { "code": "TS2688", "path": "examples/*" }
    ]
}
```

`list_diagnostics` leaves the matching diagnostics out of its list and its
`total`, and counts them in `suppressed`.

## Test-finding suppressions

A test-fidelity finding that is wrong for your project, such as a double that
stubs a member on purpose, can be put aside. Each entry names its `rule`, and
optionally the `path` of the test double's file, and a `reason`. A `rule` is a
category (`GHOST_MEMBER`), a category and sub-rule (`GHOST_MEMBER/missing_member`)
or a full rule id (`test.fidelity.ghost_member.v1`), matched case-sensitively. A
`path` is a plain prefix of the project-relative file, with no globbing:

```json
{
    "version": 1,
    "test_finding_suppressions": [
        {
            "rule": "GHOST_MEMBER/missing_member",
            "path": "tests/legacy/",
            "reason": "generated stubs"
        },
        { "rule": "TAUTOLOGY" }
    ]
}
```

`audit_tests` leaves the matching findings out of its items, its `total` and its
`by_language` counts. The file is read on every call, so an edit applies without
a scan.

The same entries put aside on-request findings, which `audit_tests` computes
only when asked (`tier: "on_request"` or `"all"`) and `check_fixtures` lists.
For `OVER_MOCKING`, a finding about a whole test file, and `STALE_SINCE`, `path`
is a prefix of the test file; for `FIXTURE_DRIFT` it is a prefix of the fixture
file. An entry is the only way to silence an on-request finding: each one is
computed live from the current graph and files on every call, so there is no
stored finding to acknowledge or mark as reviewed. `list_test_rules` lists every rule id, category and sub-rule an
entry can name.
