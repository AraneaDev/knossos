# Keep a graph current with watch mode

`knossos watch` scans a project once, then polls it and rescans when files
change. It reuses the contribution cache and the atomic snapshot activation of a
normal scan, so a rescan parses only what changed. It is never started
implicitly.

```sh
bin/knossos watch /absolute/project \
  --poll-ms=500 \
  --debounce-ms=300 \
  --max-queue=1000 \
  --db=/data/knossos.sqlite
```

| option          | default | range     | what it does                                                     |
| --------------- | ------: | --------- | ---------------------------------------------------------------- |
| `--poll-ms`     |   `500` | 50–60,000 | how often the tree is checked (`1000` with `--shared`)           |
| `--debounce-ms` |   `300` | 0–60,000  | how long a change waits for more before the scan starts          |
| `--max-queue`   |  `1000` | 1–10,000  | how many changed paths are queued before the next scan goes full |
| `--shared`      |     off |           | the watcher the Claude Code mod starts, see below                |

The path has to be inside an allowed root. SIGINT and SIGTERM stop the watcher
gracefully.

## What it watches

A poll fingerprints the tree the way the scanner sees it: every discovered
language file, package and compiler manifest, and checked-in Knossos
configuration, after the validated ignores apply. Between fingerprints a stat
pass checks what the last one saw, so an idle tree costs a few hundred `stat`
calls per poll instead of hashing every file. Ordinary batches request an
incremental scan, and the contribution cache decides which owners need parsing:
the changed files, and every cached file that read one of them. The graph it
leaves is the one a full scan would produce; see [what an incremental scan
reuses](troubleshooting-and-migrations.md#what-an-incremental-scan-reuses).

The watcher does not execute project code, does not follow symlinks and does not
bypass discovery limits. It polls instead of using filesystem notifications,
because those are unreliable inside containers and differ across platforms.

## Bursts and overflow

Changes are coalesced by project-relative path during the debounce window. If
the queue holds more than `--max-queue` paths, the individual paths are dropped
and the next scan is promoted to a full one. An event storm therefore costs one
full scan, not an unbounded backlog.

## Failures

A rescan that fails transiently (a worker timeout, a busy write lease, a
disappearing file, a temporary storage error) emits a retryable `error` event
and keeps the pending change set. The watcher retries with exponential backoff,
starting at `--poll-ms`, doubling per consecutive failure and capped at 30
seconds, so the failed batch is scanned again once the fault clears.

Only an engine-level fault, a defect that would recur identically, is terminal:
it emits a non-retryable `error` and then `stopped` with reason `error`.

The initial scan follows the same rules. A transient failure there is retried
the same way, and `ready` follows the first scan that succeeds; a terminal one
emits `error` and `stopped` without a `ready`. Each try, the first included,
says `scan_started` before it runs.

A shared watcher's scan that runs past its time limit (see
[shared mode](#shared-mode)) is retried too, and its `error` event carries
`code: "scan_timeout"`. After 3 timeouts in a row the watcher stops: the third
`error` is not retryable and `stopped` follows with reason `error`. A scan that
succeeds resets the count.

The plain watcher exits with `2` when it stopped with reason `error`: a
terminal failure, in the initial scan or a later one. It exits with `0` when it
was interrupted. An initial scan that keeps failing transiently, a write lease
that never frees for example, does not end the watcher: it retries with the
backoff above, up to 30 seconds apart, until you interrupt it. Earlier versions
exited with `2` at the first failure of the initial scan.

## Events and the result

Lifecycle events are one JSON object per line on standard error, and the final
result is on standard output.

| event            | when                                                                                                                                                    |
| ---------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `ready`          | the initial scan is done, or found the graph already current                                                                                            |
| `changes`        | a poll found changes and nothing was pending                                                                                                            |
| `overflow`       | the queue passed `--max-queue`; the next scan is full                                                                                                   |
| `scan_started`   | a scan begins, with its mode and the number of changes                                                                                                  |
| `scan_completed` | a scan ended, with its snapshot and the files it parsed                                                                                                 |
| `error`          | a scan or a poll failed; `retryable` says whether it will be retried, and `code` is `scan_timeout` when a shared watcher's scan ran past its time limit |
| `stopped`        | always last, with the reason: `cancelled`, `poll_limit` or `error`                                                                                      |

The result reports the poll and scan counts, incremental and full scans,
coalesced changes, queue overflows, `scan_errors`, pending work, the
`stopped_reason` the `stopped` event carried, and up to 200 of the events.

## Shared mode

`--shared` is what the [Claude Code mod](../claude-code/plugin.md) starts, and
you rarely run it by hand. It differs from the plain watcher in a few ways:

- It watches only an existing, already scanned project in an allowed root. For
  anything else it emits `refused` and stops, and it never creates a database.
- Events go to standard output, and the exit code is always `0`: every failure
  is an event.
- There is one watcher per project across every session that shares a data
  directory. The first to ask takes an advisory lock under `watch/` beside the
  database and leads. Any other watcher follows: it polls the project's active
  snapshot, which is one row and never a scan, and reports it with `following`.
  It takes over with `leading` when the leader is gone. The kernel releases the
  lock when the process ends, so a crashed watcher leaves nothing to clean up.
- The leader runs each scan in a process of its own, for at most
  `limits.watch_scan_timeout_ms` (default 300,000 milliseconds, see
  [project configuration](../get-started/project-configuration.md#limits)).
- The leader records each scan in the scan
  ledger, so a turn brief that finds its edits already scanned can still say
  what they changed. A change another writer already scanned is taken in with
  `absorbed` and no scan, and another writer's snapshot is announced as
  `snapshot`.
- It prints a `heartbeat` every 15 seconds, and stops with reason `orphaned`
  once the process that started it is gone.
- It stops with reason `updated` once an update or a rollback has replaced the
  version it runs. The pane then starts the watcher of the installed version.

### Shared events

A shared watcher prints these on standard output, the leader's own events from
the table above included. A process that takes the lead at once starts with
`ready`, and one that had to wait starts with `following`. `ready`, `leading` and
`following` carry the process's `pid`.

| event                 | who      | when                                                                                                                                                                  |
| --------------------- | -------- | --------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `refused`             | either   | the project is not scanned or not in an allowed root; its `status` says why. Nothing follows it, not even `stopped`                                                   |
| `leading`             | leader   | a follower took the lock after the leader before it went away                                                                                                         |
| `following`           | follower | another process leads; carries `owner_pid`, `snapshot_id`, `stale` and `same_process`, and is sent again when `stale` changes                                         |
| `scan_progress`       | leader   | where its scan is, the first one before `ready` included: the `stage`, `language`, `done` and `total` of a scan's `--progress`, at most twice a second within a stage |
| `leader_scanning`     | follower | the leader started a scan, seen within a poll                                                                                                                         |
| `external_scan`       | either   | another process (`scan_project`, `knossos scan`) took the project's scan lock; carries `holder_pid` and `held_seconds`                                                |
| `external_scan_ended` | either   | that process let the scan lock go                                                                                                                                     |
| `snapshot`            | either   | another writer's scan moved the active snapshot                                                                                                                       |
| `absorbed`            | leader   | changes another writer already scanned were taken in without a scan                                                                                                   |
| `heartbeat`           | either   | every 15 seconds, so a reader that waits for a line knows the watcher is still there                                                                                  |
| `stopped`             | either   | the last event of every run that was not refused; reason `cancelled`, `orphaned`, `updated`, `poll_limit` or `error`                                                  |

A follower is `stale` when the leader's own heartbeat is more than 60 seconds
old: alive, but not polling.

## Local Git history

A successful scan schedules a background history refresh. The watcher checks
at idle poll boundaries about every 15 seconds, even if source files stayed
unchanged. This picks up a new HEAD, a deepened shallow checkout, expired
commits or a changed configuration. No worker fetches from a remote.
`KNOSSOS_NO_WARM=1` suppresses background launches.

The project file `knossos.json` defaults to 365 days. Set `history.days` from
1 through 3650 or set `history.enabled` to `false` to stop indexing and hide
historical suggestions. Existing companion records remain stored.

```json
{
    "version": 1,
    "history": { "enabled": true, "days": 90 }
}
```

From the scanned project root, run `knossos history-refresh .` to schedule a
refresh. Use `knossos history-refresh . --foreground --json` to see the result
of a bounded run. A project ID requires a configured root grant. A single
writer checkpoints progress. If the result is `building`, the next refresh
continues the work. For `busy`, let the other writer finish first.

`knossos churn . --json` requests 30 days and at most 500 commits. It ranks
up to 300 frequently changed paths and shows 40 hotspots. Read `history`
for the generation, HEAD, requested and covered days and limits. A shallow
checkout, a shorter configured window or a commit cap can leave part of the
requested range unseen. In that case an empty list is inconclusive. The Churn
tab shows the same limitation. Reopen it after refreshing history.
[Change impact](../guides/change-review.md#git-change-signals-and-time-aware-impact)
reports this coverage in `data.git`. Graph freshness is independent.

The index follows unambiguous Git renames inside the project. Git checks
changed files as copy sources and can report a copy from an unchanged file
as an addition. Both start a new file history. For a rename with edits,
the index also checks unchanged copy sources and follows the move only
when both searches agree. When Git reports multiple destinations for one
source, none inherits the source's earlier activity.

Each worktree has a disposable SQLite database under `<graph-file>.history/`.
It holds commit IDs, times, path changes and local author keys for counting
distinct authors. Source, commit messages and raw author identities stay out
of the index. The index is separate from graph bundles. A move retires the
old project's index. Refresh the new root to rebuild. Preview removal with
`knossos remove-project <project-id>`. Adding `--execute` removes the project
and its history database. The empty writer lock file can remain.
