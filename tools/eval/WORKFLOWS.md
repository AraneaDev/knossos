# Paired workflow trials

Use a local machine with Node 24+, Git, PHP 8.3+ and SQLite. Install the project dependencies in the runner and each build checkout. Keep tracked files clean and leave the checkouts unchanged for the block. Store all artifacts outside Git. From the runner checkout, prepare the original in a separate directory.

```sh
RUN=$(mktemp -d)
ORIGINAL="$RUN/original-tree"
git worktree add --detach "$ORIGINAL" dc88ad0520c4c4a68ec74a63c42d58805d0d3d14
(cd "$ORIGINAL" && composer install)
```

Keep the original tree and the value of `RUN` for later comparisons. The independent deterministic probe uses `node tools/eval/workflow-run.mjs probe --checkout "$ORIGINAL" --out "$RUN/original"`. It needs a fresh output directory and runs local subprocesses including the benchmark.

## Preview

```sh
node tools/eval/workflow-run.mjs trials --stage baseline \
  --checkout "$ORIGINAL" --out "$RUN/baseline"
```

Preview prints JSON without opening the checkouts, writing files or launching clients. The plan covers Claude and Codex, five tasks, three repeats and two conditions (60 trials). Each client alternates which condition goes first by repeat. Every trial gets read-only repository tools. Enabled conditions also get the listed graph queries. Each rename uses two fresh sessions sharing one trial budget. High effort, 600 seconds of client time and USD 1 per trial give a planned ceiling of USD 60 for one pass. Retries can incur additional charges. Model IDs and the candidate commit can be null in previews.

## Explicit local execution

Never run paid trials in CI. The CLI blocks execution when CI or GITHUB_ACTIONS is set. Only after explicit authorization for the block, append the following options to the preview command, using the full model IDs the clients report.

```sh
--claude-model "$CLAUDE_MODEL" --codex-model "$CODEX_MODEL" --execute
```

Claude Code must be on PATH with an isolated ANTHROPIC_API_KEY in the process environment. Avoid user profiles. The adapter checks the reported model and tools. These restrictions do not provide OS sandboxing. Codex requires an isolated host supplied as `deps.codexHost` or the existing `deps.desktop` adapter. Without a verified host its rows remain unavailable. Use a fresh session with an isolated profile, read-only fixture access and only the specified MCP configuration. Verify version, tools and usage. Never spawn another Codex process against an active chat.

Each completed trial atomically updates `trials.json` in the output directory. Resume with the identical invocation. The lock prevents concurrent runs. A changed plan, runner revision or build requires a new directory. The first unfinished trial starts from a new fixture even after an interrupted rename. A hard kill can leave a temporary fixture behind. Check for any surviving client before resuming.

The CLI prints counts and exits nonzero if any trial lacks a valid result. Unavailable, contaminated and other unsuccessful rows remain in the ledger with null metrics and outcomes. Use a fresh block to repeat them. Success indicates valid session data. Literal expected path counts and path plus line citations (including the post-edit mock) measure evidence coverage only. They cannot establish semantic correctness. Raw answers, transcripts, credentials and source stay out of the ledger.

## Phase 7

Preview a fresh paired block with the candidate checkout in `CANDIDATE`.

```sh
node tools/eval/workflow-run.mjs trials --stage candidate \
  --checkout "$CANDIDATE" --original "$ORIGINAL" --out "$RUN/paired"
```

Repeat the explicit opt-in only with authorization for this new block. Rotate none, original and candidate across three repeats per task and client to control for client drift (90 trials, USD 90 planned). Keep the earlier baseline separate. Check version and setting consistency before comparing complete pairs. Missing clients block readiness.

## Subscription-only execution

The API invocation above stays separate. For a subscription block use both options below in the same invocation. Never run either mode in CI. Obtain explicit owner authorization first. Use an already authenticated, isolated Claude Code Pro or Max profile provisioned specifically for this block in a private, owner-only directory named `/tmp/knossos-subscription-*`. Do not use a normal user profile, copy credentials, configure API keys, or share the directory with another process. Remove inherited Anthropic, Claude provider, OAuth and config variables. The runner rejects aliases, settings, hooks and symlinks. Keep the profile outside the output and checkout directories.

Confirm usage credits are disabled for the authorized account. Recheck if the account or billing settings change. Auth status can verify subscription type but cannot attest this setting. If uncertain, **do not execute**. The client cost estimate is a comparison budget and cannot enforce a billing cap. The profile remains local and the ledger pins a salted fingerprint of the directory, account and subscription. The runner checks identity on every resume and before each prompt. Missing account evidence or a changed account stops the block. The subscription adapter uses the directory directly with an isolated home, restricted client, disabled memory and strict tool inventory. It refuses to switch to API mode when checks fail.

```sh
node tools/eval/workflow-run.mjs trials --stage candidate \
  --checkout "$CANDIDATE" --original "$ORIGINAL" --out "$RUN/paired" \
  --claude-model "$CLAUDE_MODEL" --codex-model "$CODEX_MODEL" \
  --subscription-profile "$ISOLATED_PROFILE" --confirm-credits-off --execute
```

A local script or tmux session can capture this command's exit status. Exit 75 signals a quota pause. Leave the ledger intact. After reset and fresh confirmation, resume with the identical command. No automatic retries or account rotation occur. A paused unit, including either prompt of a rename, restarts from scratch. Completed units remain checkpointed. Exit 1 indicates an incomplete or invalid run. Check the report before deciding whether a new block is warranted. A missing supported Codex bridge still blocks validation.

## Offline comparison

Use an existing private parent directory. The report reads `original/manifest.json`, `baseline/trials.json`, `candidate/manifest.json` and `paired/trials.json`. Earlier runs provide context only. A missing candidate manifest assumes the current runner commit as the candidate. A different target requires its manifest from the same runner. Run this from the same clean revision used for trials.

```sh
node tools/eval/workflow-report.mjs --run "$RUN"
```

This offline command never starts a client. It replaces only `workflow-report.json` and `workflow-report.md`. A directory without results gives 90 unavailable units with null measurements. Exit 1 indicates blockers, including incomplete trials, unsupported clean claims, unverified answers or declines requiring investigation. The JSON includes every scheduled unit, client and graph versions, model settings and counts. Summaries show median and range by task, client and condition. Paired differences subtract the matched control from the candidate by repeat and require all three valid pairs. Unknown and inapplicable measurements stay null. Reported token totals include cache reads and creation. Keep local ledgers trusted and private. The checks detect inconsistent records but do not authenticate hand-edited evidence.

Candidate-stage prompts use the same task-specific JSON template across arms in place of the free-form baseline question. The template exposes field names and empty arrays only. Use a fresh comparison directory for this prompt revision. Keep earlier results separate. Scoring checks role-specific paths, exact invocation lines, the post-edit broken mock against the separate PHP check, recovery including the deep test and independent leaf, and structural versus historical changes. A missed required finding counts once in its category. Extra claims count against the answer. Recall uses the first five ranked behavioral tests before deduplication. Malformed answers need review. A control needs a successful repository read or search. Enabled prompts need a successful project-specific query on the verified server. Missing usage, asynchronous contamination and changed settings invalidate evidence. Three repeats cannot establish superiority. No report authorizes merge or release.

## Final readiness

Use a private run directory outside the checkout. Work from a clean full clone of the implementation tip. Keep the original probe manifest, the candidate probe with `--strict` (`manifest.json`, `rows.jsonl`, `strict.json`), and the paired ledger at the paths above. Include the baseline ledger when available. Run `tools/benchmark --report="$RUN/cost.json" --history-budgets=benchmarks/history-budgets.json` on this same revision. Regenerate the offline comparison even for a blocked run.

Refresh the three remote-tracking refs separately. Review every path from `git diff --name-status origin/main...origin/codex/agent-first-implementation` for misplaced planning material. The checker reads the three advertised heads from `origin` with `git ls-remote` and compares them with the local refs for `main`, `codex/agent-first-knossos` and `codex/agent-first-implementation`. It checks planning-only ancestry and all commits for changes under `docs/superpowers/` and `.superpowers/`, including deleted files. Missing or stale refs block the check.

Prepare two private JSON files alongside the evidence. Use copies of the original evidence files and lowercase SHA-256 digests of their exact bytes. Keep logs free of credentials. Never commit the run or report.

- `phases.json` is the ordered array of acceptance records for phases 0 through 6. Each has `phase`, full `commit`, predecessor `rollback`, `workflows` counts by verdict, `php` counts (`testcase`, `failure`, `error` after phase 0), and `digests` keyed by path relative to `archive/`. Include each `sdd/phase-N/progress.md`, the probe manifest, rows and benchmark under `agent-first/runs/candidate-SHORT/` (omit `candidate-` for phase 0), and after phase 0 the `agent-first/SHORT.junit.xml` report. SHORT is the first eight commit characters. Use the archived phase 0 manifest for `original/manifest.json`.
- `checks.json` binds `candidate` and `baseline` (full implementation and pinned original SHAs) to `digests` keyed by run-relative file name. Include `phases.json`, `original/manifest.json`, all three candidate files, `cost.json`, the trial ledgers when present, `workflow-report.json` and every gate log. Set `pathsReviewed` to true only after reviewing the file list for this revision.
- In `checks.json`, record `gates.NAME` as an object with the exact `command` and numeric `exit` code and preserve its nonempty `logs/NAME.log`. Use `phpunit` for `vendor/bin/phpunit` (optionally with `--log-junit PATH`), `typecheck` for `npm run typecheck:mod`, `vitest` for `npm run test:mod`, `format` for `npm run format:check` and `quality` for `tools/quality-container full`. Also record `migration` and `cache` with the commands that verified the major upgrade and incompatible cache rebuild. Record unavailable checks as missing.
- In that same file, set `clients.claude` and `clients.codex` to objects with `live` true and `version` matching actual client operation in the paired trials. Leave missing clients out. Use an empty `reviews` array initially. Each investigated decline needs its exact comparison blocker string in `finding`, the comparison JSON digest in `report`, an `investigation`, a `disposition` and its `reason`. Only `accepted` resolves a reviewed decline on this report. Retest changes on their new revision. Reviews cannot override unsupported clean answers or incomplete trials.

Add the following evidence to the same run. Use the private corpus and paired driver procedures below. Keep all original inputs accessible, including the clean Git snapshots, run configurations, reviews, answer keys and transcripts. Recompute the entire candidate evidence set whenever the implementation tip changes.

- Set `checks.json` field `optimizationBaseline` to `5dd769446ef2c6aba4e6700184be249b9d26375d`. The workflow and repository comparisons still use `baseline` at `dc88ad0520c4c4a68ec74a63c42d58805d0d3d14`.
- Include each file below in `digests`. Copy the frozen `workload.json` and `comparison.json` into `frozen/`. Repeat repository validation on the final candidate and place those two new reports in `final/`. Each validated workload has its own `preOptimization`, respectively the optimization baseline and the final candidate. The checker rebuilds both comparisons, checks the same manifest, keys, five targets and 33 cases, and verifies answer and scan parity.
- Compare the optimization baseline to the final candidate twice using the **frozen** workload bytes. Copy each driver's `summary.json` into its own directory, `timing/` for `801804399ae3e1492b7dcb4f0193223966cb1e5e` and `resources/` for `9ab941c14be9e44fb5b9efc4b39306aa0f9c22c0`. Under each directory include `baseline-N/` and `candidate-N/` for N from 1 through 3. Each must contain `samples.json`, `seeded.json`, `pagination.json` and every `target-ID.json`. Use regular files. The checker verifies each block's environment hash and compares settings across blocks, allowing driver instrumentation and transient cgroup names to differ while requiring matching quotas.
- Set `performanceReviews` in `checks.json` to an array. Include exactly one object per summary row flagged `regression`, including diagnostic timings. Give the `block` (`timing` or `resources`), exact `scenario`, that summary's SHA-256 in `report`, an `investigation`, the `disposition` and a `reason`. Only `accepted` resolves a regression. The checker reproduces samples and summaries. Each seeded size and scenario must have the same corpus digest in the phase 0 benchmark, `cost.json` and every paired run in both blocks. Reviews cannot override missing memory measurements, changed answers or failed budgets.

```sh
node tools/eval/readiness.mjs --run "$RUN" --candidate "$(git rev-parse HEAD)" > "$RUN/readiness.json"
```

This command writes JSON to stdout and makes no Git changes. Exit 1 means `blocked`. Inspect the blockers and input digests. The checker replays strict verdicts and reproduces the paired JSON from the ledger. Digests detect stale files. Gate commands, log provenance, manual path review and live operation depend on honest local records. Exit 0 means `ready-for-owner-review` only. Repeat ancestry and path checks before any pull request and again before merge. Stop for explicit owner approval. A successful check grants no permission to integrate, merge or release. Follow the [major upgrade and rollback instructions](../../docs/operate/updating.md).

## Private cross-repository corpus

Prepare each authorized target as a dedicated clean standalone Git snapshot outside the runner checkout. Pin the analyzer builds separately. Include a fixed Knossos target alongside other repositories. Keep the snapshots, manifest, evidence and results in a private directory outside Git. Only synthetic fixtures belong in the repository.

Use `await loadPrivateCorpus(file)` from `tools/eval/corpus.mjs` to validate a local JSON object with a nonempty `targets` array and a `gaps` array of strings describing missing coverage. Each target has these fields.

- `id` is an opaque lowercase identifier using letters, digits and dashes. Use a unique ID, absolute snapshot `path` and distinct `commit` for every target.
- `commit` is the snapshot HEAD and `parent` is a distinct ancestor available locally for incremental replay. Both are full lowercase Git SHA-1 commit IDs. A shallow snapshot must include the replay base and intervening history.
- `languages` and `features` are nonempty string arrays. Record the language mix and supported analyses. Describe `size`, `layout` and `permission` in nonempty strings and record `historyDepth` as a positive integer. Review these declarations and authorization independently.

Use trusted local Git metadata and byte-for-byte Git worktrees. Remove ignored extras when preparing dedicated snapshots. The reader rejects staged changes, modified files, untracked files, submodules and links that resolve outside the source. Use self-contained object stores without alternates. The runner copies objects and the shallow boundary into a new repository without inheriting source hooks or filters.

Call `await withSnapshot(target, scratchDir, run)` with an existing private scratch directory outside Git. The async callback receives a disposable `checkout`, a separate empty `dataRoot` and the current Git `tree` ID. Point the analyzer at these paths. Never install dependencies in targets or run their code. Call `await snapshot.verify()` between measurements. Pass `{ incremental: true }` as the fourth argument to start at the replay base, then call `await snapshot.advance()` to switch to the pinned tip with the same data root. Read `snapshot.tree` again after advancing. Return only the required evidence from the callback. The helper checks the source and copy on exit and removes both temporary directories. Discard interrupted runs and clean up their private scratch directories before repeating.

## Freeze a private workload

Use one private directory outside Git for the report. Keep its inputs there or in separate private directories outside Git. Pin the source-reviewed answer file with `keys.path` (relative to the manifest or absolute) and `keys.sha256` (lowercase SHA-256 of the exact file bytes) in the target manifest. Its `cases` array binds each unique `id` to a `target`, `commit`, `query`, source `evidence`, `expected` and `excluded` facts, `exhaustive` and `unknown` flags and `limitations`. Preserve duplicate facts. Record dynamic uncertainty separately from verified absence.

Replay from each clean analyzer checkout with the same manifest. Give each invocation an empty output directory. In `$RUN/run.json`, set `manifest`, `original` and `candidate` to the manifest and the two replay `results.json` files respectively. Paths can be absolute or relative to `$RUN`. Add a nonempty `environment` object describing hardware, OS, runtimes and settings, a nonempty `commands` array of command strings and a `limitations` array of strings. Keep credentials out of these records.

```sh
node tools/eval/corpus.mjs --manifest "$MANIFEST" --checkout "$ORIGINAL" --out "$RUN/original"
node tools/eval/corpus.mjs --manifest "$MANIFEST" --checkout "$CANDIDATE" --out "$RUN/candidate"
node tools/eval/corpus-report.mjs --run "$RUN"
```

The last command runs offline. It rechecks local Git trees, source evidence, scan identities and every scheduled dispatch. It replaces `comparison.json` and `workload.json` in the report directory. A failed input check invalidates the workload. Inspect `comparison.json` for per-repository results, regressions, parity checks, `blockers` and `reviewable` finding IDs. Original history queries can be unavailable. Missing supported answers, candidate parity differences, misses, false positives and unqualified clean claims block validation.

Investigate each reviewable finding using the original transcripts. Review is limited to legacy interface differences with identical ordered observations and final state, impact results with identical facts and an explicit depth-two horizon, and zero static usages on a known unknown with an explicit dynamic-dispatch caveat. Record one object per finding in the array `$RUN/reviews.json`. Include its exact ID as `finding`, the lowercase SHA-256 of the exact comparison file as `report`, an `investigation`, a `reason` and a `disposition`. Only use `accepted` after verifying scope. Rerun the report command. Stale, duplicate or incomplete reviews fail validation. Accepted findings stay visible.

Exit 0 and `validated: true` identify a frozen workload. Preserve both reports and all pinned files together. For profiling, check the input digests again and use `preOptimization` as the analyzer revision with the recorded environment, commands, targets and cases. The workload keeps scan, history and query durations in milliseconds and response sizes in bytes. Use fresh indexes for new runs. Exit 1 blocks profiling from this report. Correct the inputs or replay the affected builds in new directories. Local hashes detect changes but cannot authenticate review judgments or measurements. Keep the results private.

## Repeatable performance comparisons

Use a quiet Linux host with cgroup v2, procfs and the same installed runtimes and workers for the whole block. Use separate clean, pinned driver checkouts with dependencies installed, plus clean analyzer checkouts. The environment fingerprint includes the current cgroup and all visible ancestors' CPU and memory limits. Keep the validated workload, comparison, input files and target directories at their original private paths. Review permissions and ignored dependencies yourself. Preserve the manifest directory because it determines the replay project IDs. Use a new output directory outside Git for each invocation.

```sh
cd "$TIMING_DRIVER"
test "$(git rev-parse HEAD)" = 801804399ae3e1492b7dcb4f0193223966cb1e5e || exit 1
node tools/eval/performance.mjs --workload "$RUN/workload.json" \
  --baseline "$PHASE8" --out "$RUN/variation"

node tools/eval/performance.mjs --workload "$RUN/workload.json" \
  --baseline "$PHASE8" --candidate "$BUILD" --out "$RUN/paired-costs"
```

The first command establishes baseline variation. The second runs three paired repetitions in AB, BA, AB order after checking each server's tool list. For a separate comparison against the preceding optimization, specify that checkout as the baseline and add `--allow-new-baseline`. The original workflow baseline is ineligible. Every run still checks source pins, project identities, ordered responses and scan coverage against the validated build. The same driver runs both analyzers, including `tools/benchmark --analyzer=DIR` with its standard structural and history budgets.

- Cold starts use a fresh graph, history, continuation store and HOME. Keep the host page cache. Private scans disable enrichers and background warming and request two concurrent languages. The sample's `workers` field is configured concurrency. Extra per-language lanes depend on memory headroom. Observed counts are in the separate resource reports.
- First useful time spans the full tip scan, foreground history, project lookup and first validated CLI answer. Reopen measures a new CLI process listing the indexed project. The incremental control scans a fresh parent, advances to the pinned tip and refreshes history. Throughput divides indexed files by elapsed scan seconds.
- Each warm case uses one discarded warmup and five measurements per transport. CLI reads start fresh processes. MCP requests reuse a stdio session. Pane refresh measures the dashboard command through JSON decoding. The raw warmup envelope remains in the private target report. Only for the baseline arm matching the frozen pre-optimization revision, consecutive diagnostics tied on severity, path, line and code are compared in displayed message, truncation flag and source order. This replaces a scan-dependent ID tie breaker. Changed membership still fails, including ties crossing the page limit. Candidates and newer controls must return the stable order directly. Natural page timings remain in each transcript. A separate three-call synthetic PHP fixture always tests rereading a retained usages page.
- Keep `plan.json`, all arm directories including the raw target, pagination and seeded reports and `samples.json`, and `summary.json` together. The summary uses each five-read median as one sample, shows median and range across three repetitions, and subtracts matched baseline values from candidate values. The median difference is also shown relative to the baseline median. Missing observations or changed conditions invalidate comparisons. Discard interrupted or contended blocks and rerun both arms. Never run profiling, other benchmarks or tests alongside timing.
- Treat three pairs as a small sample. Flag a gain of at least 5% or a loss of at least 10% only with at least 10 ms or 1 MiB absolute change and support from two pairs. A difference within either arm's spread is uncertain. Investigate every flagged loss and review smaller changes. Timing alone cannot establish readiness. Failed budgets or changed answers block comparison.

### Separate timing and resource runs

Use the uninstrumented timing checkout at `801804399ae3e1492b7dcb4f0193223966cb1e5e` above for elapsed time, latency and throughput claims. Then run the resource driver from a separate pinned checkout with the same analyzer revisions, inputs, environment and baseline options. Run these blocks serially. Use absolute paths throughout. Check each report's `settings.driver`, `builds` and workload `sha256` before using its results.

```sh
cd "$RESOURCE_DRIVER"
test "$(git rev-parse HEAD)" = "$RESOURCE_DRIVER_SHA" || exit 1
node tools/eval/performance.mjs --workload "$RUN/workload.json" \
  --baseline "$PHASE8" --candidate "$BUILD" --out "$RUN/paired-resources"
```

Compare arms only within each block. Keep all elapsed and throughput values from the resource block diagnostic. Collector startup and reporting affect short commands, and sampling costs vary with process and thread count.

### Reading resource samples

Use Linux with PHP pcntl and Node SQLite with dbstat. The collector uses `php -n` for built-in pcntl or the default PHP configuration for dynamically loaded pcntl. The fixed driver wraps private scan and history commands, repeated CLI reads, dashboard, synthetic pagination and the repeated MCP session with `tools/benchmark.php --profile`. CLI elapsed times include wrapper startup and reporting in both arms. Raw command `elapsedMs` runs from fork through exit. Keep the driver version fixed and measure stage attribution separately. Existing seeded workloads keep their own unchanged budget measurements.

- Each target's `resources.cold`, `parent` and `incremental` records contain `scan`, `history` and the ordered raw `commands`. Read `resources["cli/" + caseId]`, `resources.dashboard` and the pagination report's `resources` in warmup-first order. The summary uses the median of five measured reads. Sequential commands in one read or refresh add CPU and I/O and take the largest simultaneous RSS.
- `cpuMs` combines user and system CPU from wait4, including children reaped by the analyzer tree. `logicalReadBytes` and `logicalWriteBytes` count characters transferred, including pipes. `readBytes` and `writeBytes` are Linux storage accounting, sensitive to filesystem caching and writeback. The collector reads its own procfs I/O counters around wait4 and discounts that read. No child is added twice. Short-lived reaped workers contribute even between sweeps. Detached or unreaped descendants can escape accounting.
- `peakRssBytes` is the maximum sum of live RSS across the analyzer and descendants in a single sweep. Wait 5 ms between sweeps. A sweep takes time and is non-atomic. Each process counts its shared pages, and brief peaks and workers may be missed. `samples` counts complete sweeps. `workers` counts distinct observed scanner processes per language using PID and start tick, `activity` counts worker observations across sweeps and `peakWorkers` counts simultaneous workers. Empty lists mean no observed workers in successful sweeps. Missing readings stay null and invalidate required comparisons.
- `resources.mcp` spans discovery, warmups, repeated reads and shutdown. Its `idle` array samples RSS in bytes after 100 ms of inactivity before and after the reads. Each sample must receive a numbered acknowledgement from the collector within five seconds before the next request or shutdown. The pagination report's `switches.idle` samples a separate stdio session at startup and after snapshot requests for synthetic projects A, B and A. These observations can show retention but cannot establish a leak.
- After the full and incremental controls finish their reads, `storage` records logical file sizes in bytes under the private HOME. `totalBytes` includes `sqliteBytes` including journals and sidecars. Within SQLite, `pageStoreBytes` counts continuation files and `cacheBytes` counts allocated graph pages for contribution and snapshot metrics tables and indexes. These subsets overlap the total.

Keep plans, paths, transcripts and timings private. For offline validation, `tools/benchmark --compare` reads a JSON object on stdin with `builds` mapping arm names to revisions, an `environment` SHA-256, a `schedule` array of unique scenario objects and the combined `samples` array. Each scheduled object specifies `scenario`, `corpus` SHA-256, `cache`, `workers` and `unit`. Each sample repeats those fields and adds `arm`, `analyzer`, `environment`, `iteration` (1 through 3) and `value`. For repeated reads, include the normalized ordered response digest as `semanticHash` in the schedule and every sample. Every warmup and measured request must agree across both arms. Use a trusted full schedule. Hashes detect inconsistent evidence but cannot authenticate local records.

## Offline compact reply experiment

Run `node tools/eval/compact.mjs` to scan disposable PHP fixtures and replay the five workflows over local MCP stdio. No model or subscription is required. Run `node_modules/.bin/vitest run tools/eval/compact.spec.mjs` to check both protocol versions.

The fixture scripts issue real queries, then repeat their decisions using only the serialized compact views and the same recorded repository reads. The replay checks request order, snapshot identity, answer equality and the existing scoring rules. A rename triggers a second scan. An unresolved input, a depth limit and a complete empty result remain distinct. The projection preserves warnings and next actions, keeps paginated auxiliary evidence and falls back to the full reply for abbreviated primary results.

Each row counts UTF-8 bytes for one JSON serialization of each structured result in `defaultBytes` and `compactBytes`. Add `extraBytes` to both totals to include shared file contents, directory listings and supplied Git history. Discovery, prompts, protocol framing, request arguments and cache behavior are outside these measurements. The experiment assumes a known project and fixed queries. It measures data retained for these fixtures. It cannot establish model accuracy, latency, subscription savings or the ability of an agent to choose those queries. Public MCP replies and live trial settings are unchanged.

The trial gateway also accepts a final optional diagnostic mode argument. `default` records response sizes and `compact` additionally projects matching text and structured copies of supported tool replies. A sidecar next to the version receipt records the allowlisted tool name and UTF-8 text bytes before and after projection. Omit the argument for the standard trial protocol. Keep these exploratory comparisons in a separate ledger from release evidence.

## Single-project experiment

For an isolated paired Claude diagnostic only, the runner can pass `{ bound: true }` in the dependencies of `runTrial`. This replaces the 13-tool gateway with `inspect_change`. The harness pins the scanned project and snapshot. The tool accepts a symbol, files or both and an optional test depth. It rejects project overrides and refresh requests. A PHP method query can issue three internal read-only queries for direct usages, test doubles and file-level test impact. One visible call therefore does not imply one graph query. The sidecar includes the internal query count and the combined source and delivered reply sizes.

The gateway checks freshness and scope on every internal reply. The client verifier requires the expected project and snapshot in the resulting evidence. These runs have a different tool inventory and must use separate experimental ledgers. The standard gateway and release comparison retain their existing contract.

For non-unique names, supply the optional `declaration` object with a repository-relative `path` and positive source `line` alongside `symbol`. The bound gateway resolves a unique component ID from declaration evidence before requesting direct calls. Missing and ambiguous declarations remain inconclusive. Ordinary functions skip type-only mock checks. An invalid optional mock target cannot erase independently verified caller evidence.

The diagnostic output may encode repeated caller and test rows as `{columns, rows}` when that saves bytes. Pair each row with its column names in order. Preserve duplicate rows since multiple invocations can share a line. Smaller wire payloads do not imply smaller prompt caches.

For a two-hop experiment, use a symbol with `caller_depth: 2` and no files. The first hop lists callers of the symbol and the second lists callers of those callers. Only certain static paths appear in `usages`. Paths containing a probable edge are returned separately as `leads` and require verification in source. Confirmed callers have priority within both limits. Rows retain the hop, canonical caller and callee, path and line. The gateway expands each ID once and caps the entire call at 12 internal requests and 100 sites. Check partial or inconclusive results against source, including unknown scan coverage.

For voluntary usage experiments, set `bound: true` and `optionalBound: true` in the paired Claude runner dependencies. Pass the same question to both conditions. Native evidence can satisfy a connected assisted session without any graph calls. Connection, scope, snapshot and successful evidence checks still apply. Read each record's `adoption` fields for availability, use and separate native and graph counts. Retain all verified pairs even when the tool was unused. Directed runs keep their existing graph requirement.

For the development-only discovery comparison, combine `traceOnly: true` with the bound optional mode. The server exposes only `trace_callers` with a required symbol and optional declaration. It always traces two hops. The client checks the selected tool inventory and verifies caller evidence for this interface. The standard gateway and directed trials are unchanged.

### Opt-in session selection

Use this experimental selector before starting a fresh session in a client
that accepts an MCP server map. Supply the scanned worktree root and the
directory containing its existing `knossos.sqlite`. Run from this checkout.

```sh
question='Who calls parse and who calls those functions?'
printf '%s' "$question" | node tools/eval/selective.mjs /path/to/project /path/to/data
```

Pass the resulting JSON as the session's MCP configuration and the original
question as its prompt. For example, in a dedicated Claude Code session with
no plugin or hook that loads Knossos separately, use the following command.

```sh
config=$(printf '%s' "$question" | node /path/to/knossos/tools/eval/selective.mjs "$PWD" /path/to/data) &&
    claude --strict-mcp-config --mcp-config "$config" -p "$question"
```

Strict mode excludes other configured MCP servers for this session. Keep
normal sessions unchanged. An empty map does not unload an existing server.
Do not persist the generated configuration or reuse it across tasks.

The selector recognizes explicit English two-hop caller questions. Direct
lookups, imports, unsupported phrasing and prompts over 8,192 UTF-16 code
units default to native search. Only eligible prompts incur an index check.
A missing, stale, unverified or mismatched index leaves the map empty. The
selector never scans, sends the question to a model or launches a client.

The single optional tool pins the worktree and snapshot. Supply `caller_file`
to restrict both hops to a repository-relative path. An ambiguous symbol
can return up to eight qualified names in `choices`. Confirm the owner
before retrying with a qualified name or declaration. Never promote a
probable lead to a confirmed call without checking the source.

The compact text reply contains caller evidence and limitations. Scan
coverage is unknown
through this lookup, so verify partial results in source. Fall back to
native search on error or version drift. Include selection and discovery
time when measuring any savings. This mode is separate from scored trials.

### Subscription Codex evidence

An isolated host can supply a pinned 64-character lowercase hexadecimal
`codexProfile` alongside the Claude profile on a subscription plan. The
host must attest that profile before each session, restrict the tools and
worktree, verify the client version, and report no API key source. Record
positive measured input, output and elapsed milliseconds. Record the
unavailable dollar amount explicitly as `null`. Omitted amounts, zero-dollar
substitutes, API fallback and identity drift invalidate the trial. API runs
still require a verified cost. Never store credentials in a report.

### Comparing the Rust coverage change

Retain the original phase 8 comparison in `frozen/`. To measure with the
same Rust scanner on both sides, supply the additional control
`80d0f273660bfa22380047e8e8398baca0433190` as `matchedBaseline` in
`checks.json`. Include its validated workload and comparison in `matched/`.
The control is a detached local child of phase 8. Its tree is
`eb1c63d0add198c168880359f14362a3354e5d6e`. Recreate it in a disposable
clone at phase 8 by taking `workers/rust` from `041ab0e3` and applying
only the three `src/` diffs from that commit with one line of context.
The author and committer are both `Knossos local comparison <local@localhost>`
at `1798112810 +0100`. Use the one-line commit message
`Offline control only: phase 8 plus matching Rust scanner and Rust response policy`.

Include the JSON returned by `coverageDelta` for the two controls in
`rust-coverage.json`. Pin all three additional input digests. The checker
rebuilds each workload, checks the reviewed changes in graph sizes, omissions
and response digests, and requires identical answer facts across controls.
Use the matched workload and control for both performance drivers. The final
candidate must match all responses and coverage counts of that control.
Report the graph changes separately from the timing and resource results.
