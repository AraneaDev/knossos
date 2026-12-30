# Property, fuzz, differential, and mutation testing

Knossos complements example-based tests with deterministic adversarial checks
for trust boundaries and incremental correctness. They run without target-code
execution, network access, or nondeterministic fuzz seeds.

## Property and fuzz corpus

The standard test suite includes fixed-seed generated cases for:

- normalized relative paths, traversal, absolute paths, separators, null bytes,
  and malformed segments;
- JSONC comments, escaped comment-like strings, and trailing commas;
- invalid checked-in configuration and scanner contributions with stable error
  families;
- JSON-RPC request shapes and bounded responses;
- stable ID determinism, domain separation, and collision checks; and
- seeded edit sequences over a PHP, TypeScript, Python and Rust project, where
  the graph after each incremental scan must equal the graph of a full scan of
  the same files. A language whose runtime or worker is missing is left out.

Run only these checks with:

```sh
vendor/bin/phpunit --group=property
vendor/bin/phpunit --group=mutation-critical
```

Seeds and case counts are checked in. A failure can therefore be reproduced by
running the same command, while additions to a discovered corpus become normal
reviewable regression cases.

The seeded edit sequences run one seed by default, the one whose twelve steps
reach every kind of edit, because each step scans the project twice through
every worker. `KNOSSOS_PROPERTY_SEEDS_FULL=1` runs all three seeds; the weekly
`Mutation` workflow's `property-seeds` job sets it:

```sh
KNOSSOS_PROPERTY_SEEDS_FULL=1 vendor/bin/phpunit --group=property
```

## Mutation score

[Infection](https://infection.github.io/) mutates all of `src` and judges each
mutant against the PHPUnit suite.

Mutation testing is **not** part of `tools/quality` or the Quality workflow: a
full-src run takes hours, which is too slow to gate a push. It runs in the
`Mutation` workflow, on a schedule (07:00 UTC every Monday) and on demand from
the Actions tab (`workflow_dispatch`). The workflow splits `src` into
shards that run side by side, with the slowest file in a shard of its own, and
an `msi-gate` job runs `tools/mutation-gate` on the aggregate of the shard logs. It fails when
a shard log is missing, so a smaller tree is never reported as a pass; when MSI
is below `minMsi` or covered MSI is below `minCoveredMsi`, also when timed-out
mutants do not count as detected; and when the tested, ignored or skipped mutant
count moved more than the tolerance in
`tools/mutation-population.json` since the last full run, because a score over
fewer mutants can clear a floor while measuring less of the code. Update that
file in the same commit as the floor, from the same run. To run it locally:

```sh
php -d pcov.enabled=1 vendor/bin/infection --no-interaction --no-progress --threads=4
```

Scope it while iterating with `--filter=src/Mcp` (or any path) to keep the
feedback loop short. To check only what your change touched, run
`tools/mutation-diff [base-ref] [min-msi]`: it mutates the added and modified
lines of your working tree against `origin/main` by default (it refuses while a
file under `src/` is untracked; `git add -N` it), and holds them to 85%, above the
tree's floor, because new work should be better tested than the historic
average. Inside the quality image, where there is no git, pass the changed files
as `KNOSSOS_MUTATION_FILES=src/A.php,src/B.php tools/mutation-diff '' [min-msi]`.
It is in no profile and no workflow.

The floor is defined by `minMsi` and `minCoveredMsi` in `infection.json5`, both
**63%**. It is a ratchet, not a target: raise it whenever tests improve. A
mutant that escapes while its line is covered is executed by the suite and just
not asserted against, so the headroom is in assertions.

The same engine backs Chaos-MCP's `audit_code_resilience` tool, so a green run
means that tool works against this repository too.

Exclude a mutant only when it is non-viable or proven equivalent, after first
changing the code so it does not exist; a killable mutant stays counted however
costly it is to kill ([ADR 0005](../adr/0005-mutant-exclusions.md)). Lowering the
floor requires the surviving mutant report, a risk explanation, and explicit
review.

### Why `failOnWarning` is not optional

Infection writes a PHPUnit config per mutant and sets `stopOnDefect="true"` in
it, so the suite halts as soon as a mutant proves itself killed. That is only
sound while a defect also means a non-zero exit code. A PHP warning is a defect
for `stopOnDefect`, but under `failOnWarning="false"` it is not a failure, so a
mutant that makes an early test warn (`foreach (null)` from a negated
`is_array()` guard is the usual shape) stops the run with **exit 0**, and
Infection records it as escaped without ever reaching the test that asserts the
mutated behaviour.

Without it, that exact mutation in `ProjectDiscoverer` halted after 86 of 1,858
tests and was reported escaped, while run to completion it fails
`ProjectDiscovererTest` five times over. Nine of the file's ten reported
survivors were phantoms of this kind.

Scores are only ever depressed by this, never inflated, which makes it
expensive: it sends you off writing tests for mutants
the suite already kills. `phpunit.xml` therefore sets `failOnWarning="true"`,
and `tests/phpunit/FailOnWarningTest.php` keeps it that way. A surviving mutant
you cannot reproduce by hand is a signal to check this before writing a test
for it.

## Rust worker mutants

[cargo-mutants](https://mutants.rs/) mutates the Rust worker and judges each
mutant against its `cargo test` suite. Its settings live in
`workers/rust/.cargo/mutants.toml`: a timeout of three times the unmutated test
run, and one exclusion, the heartbeat's clock check, which no test can observe
without waiting out real seconds. The worker has no logging code to exclude.
Like Infection, it is in no `tools/quality` profile. The weekly `Mutation`
workflow's `cargo-mutants` job runs every mutant in four round-robin shards and
uploads each shard's `mutants.out`; it reports and does not gate, because the
Rust worker has no floor yet.

Locally, mutate only what your change touched. Write the diff relative to the
crate, because cargo-mutants matches its paths against `src/...` and a plain
`git diff` names them from the repository root, which matches nothing. Keep
TMPDIR off `/tmp`, a small tmpfs, since cargo-mutants copies the crate into it
for every build, and share one `CARGO_TARGET_DIR` across worktrees so each run
reuses the dependency builds. Set `KNOSSOS_REPOSITORY` to the checkout: the
copy cargo-mutants builds holds the crate alone, and the tests that read the
repository's `tests/Fixtures` find it through that variable. Without it the
unmutated baseline fails and no mutant is judged. The weekly job sets it to
the workspace.

```sh
cd workers/rust
git diff --relative origin/main > $HOME/.cache/knossos-rust.diff
KNOSSOS_REPOSITORY=$(git rev-parse --show-toplevel) \
TMPDIR=$HOME/.cache/knossos-tmp \
CARGO_TARGET_DIR=$HOME/.cache/knossos-cargo-target \
  cargo mutants --in-diff $HOME/.cache/knossos-rust.diff
```

Run it while no PHPUnit run is going: both lean on every core, and a mutant
that times out under that load reads as a missed one.
