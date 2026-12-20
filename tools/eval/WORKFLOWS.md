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

Claude Code must be on PATH with an isolated ANTHROPIC_API_KEY in the process environment. Avoid user profiles. The adapter checks the reported model and tools. These restrictions do not provide OS sandboxing. Codex requires a supported isolated desktop bridge. Until one is available its rows remain unavailable. For a future handoff, use a fresh desktop session with an isolated profile, read-only fixture access and only the specified MCP configuration. Verify version, tools and usage. Never spawn another Codex process against an active chat.

Each completed trial atomically updates `trials.json` in the output directory. Resume with the identical invocation. The lock prevents concurrent runs. A changed plan, runner revision or build requires a new directory. The first unfinished trial starts from a new fixture even after an interrupted rename. A hard kill can leave a temporary fixture behind. Check for any surviving client before resuming.

The CLI prints counts and exits nonzero if any trial lacks a valid result. Unavailable, contaminated and other unsuccessful rows remain in the ledger with null metrics and outcomes. Use a fresh block to repeat them. Success indicates valid session data. Literal expected path counts and path plus line citations (including the post-edit mock) measure evidence coverage only. They cannot establish semantic correctness. Raw answers, transcripts, credentials and source stay out of the ledger.

## Phase 7

Preview a fresh paired block with the candidate checkout in `CANDIDATE`.

```sh
node tools/eval/workflow-run.mjs trials --stage candidate \
  --checkout "$CANDIDATE" --original "$ORIGINAL" --out "$RUN/paired"
```

Repeat the explicit opt-in only with authorization for this new block. Rotate none, original and candidate across three repeats per task and client to control for client drift (90 trials, USD 90 planned). Keep the earlier baseline separate. Check version and setting consistency before comparing complete pairs. Missing clients block readiness.
