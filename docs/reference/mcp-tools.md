# MCP tool reference

This file is generated from the live `ToolService` definitions; edit the source schemas, not this file.

## `server_info`

Where this server may read and what it is. Call this first in an unfamiliar setup, or whenever a path is rejected: it returns the allowed roots, the roots file to extend to add a project, the data directory, and whether the server runs in a container (where host paths are not its paths).

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `diagnose_runtime`

Check the runtimes, scanner workers, protocol, database, and migrations. Use when a scan fails for no obvious reason. Slower than server_info because it starts each language worker.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_projects`

Find a project_id using path for the active allowed worktree. Omit path only for offline inventory, which can include unrelated or inaccessible projects.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `limit` | integer | no | minimum=1; maximum=100; default=50 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |
| `path` | string | no | minLength=1 | Absolute worktree directory or subdirectory. Ask which root to use if ambiguous. |
| `include_roots` | boolean | no | default=false | none |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `scan_project`

Build or refresh a project's architecture graph. Run this first for a new project, or when a query reports the graph is missing or stale.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `path` | string | yes | minLength=1 | Absolute path under a configured allowed root. |
| `name` | string | no | minLength=1 | none |
| `mode` | string | no | default="auto"; enum=auto, full, incremental | none |
| `max_files` | integer | no | minimum=1; maximum=100000 | none |
| `max_file_bytes` | integer | no | minimum=1; maximum=100000000 | none |
| `worker_timeout_ms` | integer | no | minimum=1000; maximum=120000 | How long a language worker may stay silent during one request, in milliseconds; every file it reports and every heartbeat restarts the wait, up to 120000 per request. Omit to use the project's knossos.json setting, or the built-in default (30000) when it is unset. |
| `snapshot_retention` | integer | no | minimum=0; maximum=20 | How many historical snapshots to keep. Omit to use the project's knossos.json setting, or the built-in default (5) when it is unset. |
| `boundaries` | array | no | maxItems=50 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_snapshots`

See a project's scan history. Use to find an older snapshot id to diff against or to check when it was last scanned.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `snapshot_diff`

Compare added, removed and changed graph facts between two scans. Read presentation for omitted rows. The test_findings section counts distinct keys and reports findings_not_recorded in sections.test_findings.reasons when a side kept none. suppressions_invalid explains configuration errors.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `from_snapshot` | string | yes | minLength=1 | none |
| `to_snapshot` | string | no | minLength=1; default="active" | none |
| `max_changes` | integer | no | minimum=1; maximum=1000; default=25 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `quality_gate`

Check architecture budgets against a baseline in CI. Use to fail a build on regressions (new cycles, boundary breaks) rather than reviewing them by hand. `new_cycle_members` names each new cycle (its size and first 20 members), one `dependency_cycles` lists too. `metrics.new_definite_test_findings` is null when the baseline kept no test findings and no budget names it; `suppressions_invalid` says why a malformed knossos.json suppressed nothing. Test findings count as distinct keys, not the dashboard's one row per finding.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `baseline_snapshot` | string | yes | minLength=1 | none |
| `budgets` | object | yes | none | none |
| `policies` | array | no | maxItems=50 | none |
| `sarif` | boolean | no | default=false | Include the whole SARIF log. If it exceeds the response budget, meta.omitted_artifacts lists sarif and actions gives the CLI export command. |
| `propose_baseline` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `architecture_trends`

See how architecture metrics moved over recent scans. Use for release notes or to spot slow structural drift. Caches each snapshot's figures in the graph database; a very large snapshot is a `partial` point with a `reason`. Every point carries `definite_test_findings` and `stale_test_findings`, null when that snapshot kept no record, counted as distinct keys rather than the dashboard's one row per finding. `suppressions_invalid` says why a malformed knossos.json suppressed nothing.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `limit` | integer | no | minimum=2; maximum=20; default=10 | none |
| `release_from` | string | no | minLength=1 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `continue_result`

Read the next retained rows for one section of the original snapshot. Use a cursor from its actions within ten minutes. Does not rescan or extend a search.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `project_id` | string | yes | minLength=1 | none |
| `cursor` | string | yes | minLength=1 | none |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `find_component`

Locate a component by name when you are unsure of its exact canonical path, or by the file that declares it. Returns ranked candidates; a function or method comes with `signature`, the line to call it by (parameters, types, return). Use before inspect_component when the name is ambiguous.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `name` | string | yes | minLength=1 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `inspect_component`

Get the full dossier for one component (its roles, boundary, containment, relationships, evidence, and for a function or method its `signature` line) in a single call. Faster than opening and cross-referencing several files by hand.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `component` | string | yes | minLength=1 | none |
| `max_relationships` | integer | no | minimum=1; maximum=100; default=25 | none |
| `max_children` | integer | no | minimum=1; maximum=100; default=25 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_usages`

List every usage site of a symbol with file:line evidence: one row per occurrence. Use for an instance method whose name several classes define: it tells them apart by type. For a method declared static or a name with one definition, grep is enough. Where impact_analysis gives the transitive set, this gives the exact call sites.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `symbol` | string | yes | minLength=1 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `limit` | integer | no | minimum=1; maximum=500; default=100 | none |
| `exclude_tests` | boolean | no | default=false | Leave out usages from test code. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `architecture_summary`

Get a one-call overview of the codebase by language, node kind, and relationship kind. Use to orient yourself in an unfamiliar project before drilling in.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=50 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `export_agent_brief`

Render a compact markdown orientation brief (boundaries, entry points, key hubs) sized for a CLAUDE.md/AGENTS.md section, so future agent sessions start pre-oriented without tool calls.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `file_metrics`

Find the largest or longest files. Use to spot refactor targets without shelling out to wc/find.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `path_contains` | string | no | minLength=1; maxLength=1000 | none |
| `language` | string | no | minLength=1; maxLength=100 | none |
| `sort_by` | string | no | default="line_count"; enum=path, line_count | none |
| `order` | string | no | default="desc"; enum=asc, desc | none |
| `limit` | integer | no | minimum=1; maximum=100; default=50 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `untested_code`

List the files, or the classes and functions, no test reaches through the graph: where a change goes out with nothing checking it. Static, so a test reaching code through a framework or a callback is not seen.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `granularity` | string | no | default="files"; enum=files, components | files lists whole files no test reaches, largest first; components lists each class, function and method. |
| `path_prefix` | string | no | minLength=1; maxLength=1000 | Only list what sits under this project-relative path. |
| `limit` | integer | no | minimum=1; maximum=100; default=50 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |
| `max_nodes` | integer | no | minimum=1; maximum=200000; default=200000 | Most components the walk from the tests visits. |
| `timeout_ms` | integer | no | minimum=1; maximum=60000; default=5000 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `creation_brief`

What a file about to be created should look like: the boundary it lands in and what that may not use, the closest existing files to copy from, the conventions most files in the folder share (each with its count), the files that usually change with a new one there, and the gates that will judge it. Call before creating a file.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `path` | string | yes | minLength=1 | The file to create, relative to the project root or absolute under it. It need not exist. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `audit_tests`

List test doubles that no longer match the code they replace and assertions that cannot fail. Use before trusting a green suite, or after changing a signature. Mark a finding as intended with a test_finding_suppressions entry in knossos.json ({rule, path, reason}).

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `path_prefix` | string | no | minLength=1 | none |
| `confidence` | string | no | enum=definite, warning | none |
| `category` | string | no | enum=GHOST_MEMBER, ARITY_MISMATCH, RETURN_DRIFT, VISIBILITY_BREACH, TAUTOLOGY, MOCKS_SUBJECT, OVER_MOCKING, STALE_SINCE, FIXTURE_DRIFT | An on-request category implies its tier. |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |
| `limit` | integer | no | minimum=1; maximum=200; default=50 | none |
| `tier` | string | no | enum=scan, on_request, all | scan (the default; all in scope git-diff): stored findings; on_request: computed now (OVER_MOCKING, STALE_SINCE, FIXTURE_DRIFT), never stored; all: both. |
| `scope` | string | no | default="all"; enum=all, git-diff | git-diff: STALE_SINCE, and stored findings narrowed to those whose file or target file changed since base_ref (staged, unstaged and untracked). OVER_MOCKING and FIXTURE_DRIFT are not narrowed: they cover the whole project. |
| `base_ref` | string | no | minLength=1; maxLength=200 | The ref scope git-diff compares the working tree with; HEAD when omitted. |
| `timeout_ms` | integer | no | minimum=1; maximum=10000; default=2000 | Bound on the on-request tier, checked between its phases (the git call, each graph read), not within one; past it the result is partial. The git call of scope git-diff is capped at 5000, and its timeout is an error. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_test_rules`

List the rules audit_tests reports, with each one's category, tier (scan or on_request), confidences and sub-rules. Use to read a finding's rule or to write a test_finding_suppressions entry.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `verify_test_doubles`

List every test double of one class, interface or trait, each with its stored findings and whether it is still valid (no definite finding). Use before changing a type that tests double.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `symbol` | string | yes | minLength=1; maxLength=500 | The canonical or display name, matched exactly; a name several types share is an error listing their canonical names. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `check_fixtures`

Check the JSON and YAML fixture files under test and fixture directories against the project type each holds records of, and list FIXTURE_DRIFT warnings: a field missing or no longer declared, a value of the wrong kind, an enum value that is no case. Use after changing a DTO, an entity or an enum.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `paths` | array | no | maxItems=50 | Project-relative fixture files or directories to check instead of every fixture; each JSON or YAML file under one is checked. |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |
| `limit` | integer | no | minimum=1; maximum=200; default=50 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `synthesize_mock`

Write a mock template of one class, interface or trait from its stored signatures, for vitest, jest, phpunit, mockery, prophecy, unittest.mock, pytest-mock, mockall or a hand-written Rust fake. Members it cannot render faithfully are listed under omitted, complete says whether the member list is whole, and each member lists its untyped parts and placeholders under unknown. Use before writing a test double.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `symbol` | string | yes | minLength=1; maxLength=500 | The canonical or display name, matched exactly; a name several types share is an error listing their canonical names. |
| `framework` | string | no | enum=vitest, jest, phpunit, mockery, prophecy, unittest.mock, pytest-mock, mockall, hand-written | The framework to write for, of the symbol's language. Omitted: the one the project's own doubles use most, else a dev dependency of the nearest manifest, else the language's default (vitest, phpunit, unittest.mock, mockall). |
| `language` | string | no | enum=php, python, rust, typescript | Settles a name several languages declare. |
| `include_values` | boolean | no | default=true | Stub each return with an example value: a zero value, a literal of a project record whose fields are known, else a marked placeholder. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `file_history`

Show indexed activity and related files with at least three eligible shared commits. Ranked by shared commits divided by commits touching either file. Historical leads alone establish no structural dependency. Check coverage and exclusions before drawing conclusions.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `path` | string | yes | minLength=1 | Existing file relative to the project root or absolute under it. Use forward slashes and preserve filename whitespace. |
| `days` | integer | no | minimum=1; maximum=3650 | Defaults to the indexed history window. Longer requests report limited coverage. |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | Maximum related files in the preview. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `file_context`

One file's architectural context in one short answer: its boundary and the declared rules that bind it, how many files depend on it (and the closest few), the tests that reach it, and its latest commits. Call it before editing a file you have not read about, instead of grepping for its callers.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `path` | string | yes | minLength=1 | The file, relative to the project root or absolute under it. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_diagnostics`

The scan diagnostics of the active graph (compiler and worker errors, warnings, notes) by file and line, with the scanner that recorded each. Filter by severity or path prefix.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `severity` | string | no | enum=error, warning, info | none |
| `path_prefix` | string | no | minLength=1 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_annotations`

List durable annotations recorded on components, each with its author (user or model) and a component_status saying whether its component is present in the active graph or missing (renamed or moved; a missing one has a suggested_component when exactly one component added since a retained snapshot last held its name matches it by kind and short name, else null; suggestions are computed over the rows on the returned page), optionally filtered by component or kind.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `component` | string | no | minLength=1 | none |
| `kind` | string | no | enum=intended_boundary, confirmed_dead, false_positive, intentional, intended_length, note, check | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `explain_flow`

Answer 'how does A reach B?' Traces evidence-backed static paths between two components, more reliable than grepping call sites across layers.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `from` | string | yes | minLength=1 | none |
| `to` | string | yes | minLength=1 | none |
| `max_depth` | integer | no | minimum=1; maximum=12; default=6 | none |
| `max_paths` | integer | no | minimum=1; maximum=20; default=5 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000; default=3000 | none |
| `both_directions` | boolean | no | default=false | When from reaches to by no route, look from to to from as well; the answer then says reversed. |
| `profile` | string | no | none | Follow only paths valid in this profile (an enricher edge attribute, such as a brand): an enricher edge tagged only with other profiles is not followed, and unprofiled edges always are. Without it, the first profiled edge a path crosses binds that path. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `impact_analysis`

Before editing a symbol, find everything that depends on it. Answers 'what breaks if I change this?' by following real static references, so it is more complete than grepping for callers. One call with max_depth names the callers of callers too, per file with line and distance.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `symbol` | string | yes | minLength=1 | none |
| `max_depth` | integer | no | minimum=1; maximum=8; default=6 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |
| `seed_members` | boolean | no | default=true | Start from a class's or module's members too, so a caller of a static method counts; each dependant found that way names the member as via_member. |
| `rings` | boolean | no | default=false | Add rings: the dependants counted one hop out, two, and three or more, tests counted apart, by path confidence. |
| `by_file` | boolean | no | default=true | Keep the default to get every caller: all of them by name and line, grouped per file, tests counted, whatever limit says. False returns raw edge records, which are cut after about ten. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `dependency_cycles`

Find circular dependencies. Use before a refactor to see which modules are tangled, instead of tracing imports by hand. Lists the largest cycles first, a page at a time: pass pagination.next_offset as offset for the next. Standard names every member of each cycle; response_profile full adds the relationships that close it.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | Skip this many cycles, largest first; bounds.cycles_total counts them all. |
| `max_nodes` | integer | no | minimum=1; maximum=200000; default=200000 | none |
| `max_edges` | integer | no | minimum=1; maximum=500000; default=500000 | none |
| `timeout_ms` | integer | no | minimum=1; maximum=60000 | Omitted: the project's limits.walk_timeout_ms (at most 60000 here), else scales with the graph, 1000 ms plus 1 per 25 edges, at most 20000. |
| `include_self_loops` | boolean | no | default=false | Include single-symbol self-recursion; excluded by default because recursion is not an architectural cycle. |
| `within_type` | boolean | no | default=false | Also list cycles whose members all sit in one class, interface, trait or enum, after the others, each marked within_type with its type; single-symbol recursion stays out. |
| `include_facades` | boolean | no | default=false | Keep the edges a re-export facade adds: re_exports edges and imports between a module and its own ancestor (a parent re-exporting its children while they import shared items back through it). Left out by default, so a real cycle between siblings stands out. |
| `include_deferred_imports` | boolean | no | default=false | Keep imports that run only when the code around them is called, such as a Python import inside a function body. Left out by default: they close no cycle when the modules load. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `architecture_health`

Rank the structural hotspots, hubs, god classes, and likely-dead code. Use to decide where cleanup or extra test coverage pays off most.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | none |
| `max_nodes` | integer | no | minimum=1; maximum=200000; default=200000 | none |
| `max_edges` | integer | no | minimum=1; maximum=500000; default=500000 | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |
| `include_external` | boolean | no | default=false | Include external/unresolved symbols (builtins, vendor targets) in hubs and hotspots. |
| `include_tests` | boolean | no | default=false | Include test-role components in hubs and hotspots. |
| `candidate_confidence` | string | no | default="possible"; enum=probable, possible | Report only dead-code candidates at this confidence or above; probable leaves out framework-invoked members. |
| `candidate_offset` | integer | no | minimum=0; maximum=100000; default=0 | Skip this many dead-code candidates, to page past the first page; pagination.next_offset says where the next page starts, also when max_bytes cut this one short. |
| `candidate_limit` | integer | no | minimum=0; maximum=1000; default=0 | How many dead-code candidates one page lists; 0 means the value of limit. At most 100, or 1000 with candidates_only. Set it to page through the candidates without paging the hubs and hotspots too. |
| `candidates_only` | boolean | no | default=false | Answer with the dead-code candidates alone, each as component, kind, path, line, reachability, confidence and reason_code, plus their tallies: no hubs, hotspots or histogram are computed or sent, and candidate_limit may go to 1000. |
| `path_prefix` | string | no | maxLength=1000 | Only list dead-code candidates under this project-relative path; the candidate counts then describe that part. |
| `include_annotated` | boolean | no | default=false | Also list the candidates a false_positive or intentional annotation hid, each with its annotation and hidden_by_annotation. |
| `include_untyped_receiver` | boolean | no | default=false | Also list the candidates whose only ground for doubt is a call by their name on a receiver the scan could not type (reason_code untyped_receiver), after every other candidate; left out by default and counted in bounds.excluded_untyped_receiver. |
| `god_class_offset` | integer | no | minimum=0; maximum=100000; default=0 | Skip this many god classes, to page past the first page of limit; bounds.god_classes.next_offset says where the next page starts. |
| `include_examples` | boolean | no | default=false | Also judge example code (examples/, example/, samples/, demo/ outside a source root, docs/**/examples/) as dead-code candidates; left out by default and counted in bounds.excluded_example_components. |
| `candidate_timeout_ms` | integer | no | minimum=1; maximum=60000; default=5000 | Time budget for finding dead-code candidates across the whole project, separate from timeout_ms, which bounds the hub walk. When it runs out, bounds.candidate_truncation_reasons holds time_limit. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `check_architecture`

Verify declared boundary rules still hold. Use to confirm a change did not introduce a forbidden cross-boundary dependency. Without `policies`, checks the ones the project declares in knossos.json.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `policies` | array | no | maxItems=50 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `max_edges` | integer | no | minimum=1; maximum=500000; default=500000 | none |
| `timeout_ms` | integer | no | minimum=1; maximum=60000 | Omitted: the project's limits.walk_timeout_ms (at most 60000 here), else scales with the graph, 1000 ms plus 1 per 25 edges, at most 20000. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `suggest_location`

Decide where new code for a feature belongs. Ranks existing boundaries by lexical and dependency fit so a new file lands in a cohesive place.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `feature_description` | string | yes | minLength=1; maxLength=2000 | none |
| `limit` | integer | no | minimum=1; maximum=20; default=5 | none |
| `max_members` | integer | no | minimum=1; maximum=50000; default=20000 | none |
| `max_edges` | integer | no | minimum=1; maximum=500000; default=500000 | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |
| `ranking_mode` | string | no | default="deterministic"; enum=deterministic, semantic_if_available | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `change_impact`

Blend static blast radius with recent Git churn to prioritize review. Use when you want impact ranked by risk, beyond the plain reachable set.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `symbol` | string | yes | minLength=1 | none |
| `since_days` | integer | no | minimum=1; maximum=3650; default=90 | none |
| `max_commits` | integer | no | minimum=1; maximum=5000; default=500 | none |
| `max_depth` | integer | no | minimum=1; maximum=8; default=4 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `changed_files_impact`

Map changed files to the components they affect, to scope review or tests to what a change touches. Pass either files, or working_tree: true (optionally with base_ref) to let Git supply them. Read answer.reasons for unfinished work and presentation for omitted rows.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `files` | array | no | maxItems=50 | Explicit changed paths (repo-relative). Mutually exclusive with working_tree. |
| `working_tree` | boolean | no | default=false | Take the change set from Git instead of files. Required to use base_ref. |
| `base_ref` | string | no | minLength=1; maxLength=200 | Git ref to diff the working tree against. Requires working_tree: true. |
| `max_depth` | integer | no | minimum=1; maximum=8; default=4 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `test_impact`

Map a change set to the test files that statically exercise it, ranked by distance. Use to run the relevant tests first in an edit-test loop; the list is a lower bound, so the full suite still has to run. A `launches` hop (a test driving a script in another process) costs no depth; when the search stops at max_depth with dependants unread, answer.reasons includes depth_horizon. Read presentation for observed and displayed test counts.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `files` | array | no | maxItems=50 | none |
| `working_tree` | boolean | no | default=false | none |
| `base_ref` | string | no | minLength=1; maxLength=200 | none |
| `max_depth` | integer | no | minimum=1; maximum=12; default=4 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000 | Omitted: the project's limits.walk_timeout_ms (at most 5000 here), else scales with the graph, 1000 ms plus 1 per 50 edges, at most 5000. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `review_diff`

One-call architectural review of a change set: blast radius, boundary-policy violations touching the change, quality-gate delta vs the last snapshot, and cycles the change participates in. Defaults to the working tree; policies/budgets default to knossos.json. The change's dependants are read by one walk from all its components; limit caps only the change.impacted_components listed, change.impacted_total counts them all (direct components apart), and the policy and cycle sections match the whole set; cycles_touching_change lists at most 100 cycles and cycles_total counts them all once its search finished. Read answer.state and answer.reasons in each section. Unfinished counts are lower bounds. An optional check without a baseline reports not_evaluated.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `base_ref` | string | no | minLength=1; maxLength=200 | none |
| `files` | array | no | maxItems=50 | none |
| `policies` | array | no | maxItems=50 | none |
| `budgets` | object | no | none | none |
| `baseline_snapshot` | string | no | minLength=1 | none |
| `max_depth` | integer | no | minimum=1; maximum=8; default=4 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=100 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `timeout_ms` | integer | no | minimum=1; maximum=30000; default=15000 | Budget for the whole review, in milliseconds. The quality gate runs last with what the other sections left; once that is spent its answer is inconclusive with reason time_limit. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `architecture_context`

Assemble a bounded, task-shaped evidence bundle (summary + likely location + impact + dossiers) for a coding task in one call. Use at the start of a task to load just-enough context cheaply.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `project_id` | string | yes | minLength=1 | none |
| `task_description` | string | no | maxLength=2000 | none |
| `files` | array | no | maxItems=50 | none |
| `timeout_ms` | integer | no | minimum=1; maximum=5000; default=1500 | none |
| `include_source` | boolean | no | default=false | Inline bounded source snippets (≤40 lines each) for the included dossiers, read from the working tree. |

Annotations: read-only `yes`; destructive `no`; idempotent `yes`; open-world `no`.

## `export_diagram`

Render the current graph as Mermaid or PlantUML source. Use to embed an up-to-date architecture diagram in docs without a renderer.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `format` | string | no | default="mermaid"; enum=mermaid, plantuml | none |
| `boundary` | string | no | minLength=1 | none |
| `edge_kinds` | array | no | maxItems=23 | none |
| `min_confidence` | string | no | default="possible"; enum=certain, probable, possible | none |
| `direction` | string | no | default="LR"; enum=LR, TB | none |
| `max_nodes` | integer | no | minimum=1; maximum=400; default=200 | none |
| `max_edges` | integer | no | minimum=1; maximum=1000; default=500 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `list_boundaries`

List the architecture boundaries and sample members. Use to learn how the codebase is partitioned before navigating it.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `source` | string | no | enum=explicit, inferred | none |
| `limit` | integer | no | minimum=1; maximum=100; default=50 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `search_architecture`

Search components by name, attribute, role, or the text of a note on them, with structured filters. Use when you know a trait of what you want but not its exact name.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `response_profile` | string | no | default="standard"; enum=minimal, standard, detailed, full | Leave this at standard: its rows already carry path and line, and continue_result pages on. Ceilings in bytes: 2000, 4000, 16000, 100000 respectively. Clients may cut a result over 4096 bytes. |
| `max_bytes` | integer | no | minimum=2000; maximum=100000 | Lower the profile ceiling for one UTF-8 result. |
| `refresh_if_stale` | boolean | no | default=true | Rescan a stale graph first when it fits the latency budget. |
| `project_id` | string | yes | minLength=1 | none |
| `query` | string | yes | minLength=1 | none |
| `kinds` | array | no | maxItems=20 | none |
| `roles` | array | no | maxItems=20 | none |
| `boundary_ids` | array | no | maxItems=20 | none |
| `confidences` | array | no | maxItems=20 | none |
| `limit` | integer | no | minimum=1; maximum=100; default=20 | none |
| `offset` | integer | no | minimum=0; maximum=100000; default=0 | none |
| `files` | boolean | no | default=false | Also list the project files whose path holds every term, and when the query names a file no component matches, what that file declares. |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `annotate_component`

Record, extend, confirm, move or remove your own (model) annotation on a component; it survives rescans and never changes a user note. false_positive and intentional remove the component from dead-code candidates; `also` marks a group at once. Preview by default; pass execute to apply.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `project_id` | string | yes | minLength=1 | none |
| `component` | string | yes | minLength=1 | none |
| `kind` | string | yes | enum=intended_boundary, confirmed_dead, false_positive, intentional, intended_length, note | none |
| `value` | string | no | maxLength=2000; default="" | none |
| `evidence_paths` | array | no | maxItems=5 | Files your note rests on besides the component's own, scanned or not (a CI script counts); it is marked stale when one changes. |
| `also` | array | no | maxItems=49 | More components for the same false_positive, intentional or intended_length mark and value, all or none. Only with the person's agreement. |
| `remove` | boolean | no | default=false | none |
| `replace` | boolean | no | default=false | Replace a different model note stored here; without it such a write is refused and the stored note returned, so you can extend it instead. |
| `confirm` | boolean | no | default=false | You checked a stale note and it still holds: rest it on its files as they are now, keeping its text and cited files. Takes no value, evidence_paths, remove or replace. |
| `move_to` | string | no | minLength=1; maxLength=1000 | Move your note from component, a name the graph lost (list_annotations says missing, often with a suggested_component), to this component, keeping its text and the basis it was written against, so it reads stale when its component's code changed; check it and confirm it. Takes no value, evidence_paths, remove, replace or confirm. |
| `execute` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `no`; idempotent `yes`; open-world `no`.

## `remove_project`

Delete a project and its stored graph. Preview by default; pass execute to actually remove. Use to clean up projects you no longer query.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `project_id` | string | yes | minLength=1 | none |
| `execute` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `yes`; idempotent `no`; open-world `no`.

## `move_project`

Carry a moved checkout's notes to the project its new root scans as, then remove the old project. Preview by default. Use when a scan warns that an orphaned project matches.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `from` | string | yes | minLength=1 | none |
| `to` | string | yes | minLength=1 | none |
| `execute` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `yes`; idempotent `no`; open-world `no`.

## `export_notes`

Write every annotation of the project at path to knossos-notes.json in its root (or file). Use to move notes to another machine, share them, or back them up.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `path` | string | yes | minLength=1 | none |
| `file` | string | no | minLength=1 | none |

Annotations: read-only `no`; destructive `no`; idempotent `no`; open-world `no`.

## `import_notes`

Import a knossos-notes.json into the project path scans as, later edit winning. Preview by default.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `path` | string | yes | minLength=1 | none |
| `file` | string | no | minLength=1 | none |
| `execute` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `yes`; idempotent `no`; open-world `no`.

## `cleanup_stale_scans`

Remove failed, cancelled, or abandoned scan records. Preview by default. Use for housekeeping when the scan history is cluttered.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `project_id` | string | yes | minLength=1 | none |
| `older_than_hours` | integer | no | minimum=1; maximum=8760; default=24 | none |
| `execute` | boolean | no | default=false | none |

Annotations: read-only `no`; destructive `yes`; idempotent `yes`; open-world `no`.

## `maintain_database`

Check integrity, or run a checkpoint, optimize, vacuum or backup of the graph store. Use for routine upkeep or before an upgrade.

| Input | Type | Required | Constraints/default | Description |
| --- | --- | --- | --- | --- |
| `action` | string | yes | enum=integrity, checkpoint, optimize, vacuum, backup | none |
| `execute` | boolean | no | default=false | none |
| `backup_name` | string | no | minLength=8; maxLength=127 | A plain filename ending in .sqlite, with no directory part; the backup is written inside the server's data directory. |

Annotations: read-only `no`; destructive `no`; idempotent `no`; open-world `no`.
