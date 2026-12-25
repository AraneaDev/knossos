# Live updates

How the pane and the band keep up with the code: the live watcher, the drifted
files, the toasts for new cycles and violations, and what the pane shows before
there is a graph.

## Drifted files

When files changed since the snapshot, the `drifted` tile counts them and `d`
lists them under the tabs, on any tab: each marked `+` added or `−` deleted,
with its boundary, the first twenty by path and how many more. `o` opens a
file's detail as the snapshot holds it, `e` opens the file. `d` again, or a
tab, hides them.

```text
DRIFTED SINCE THE SNAPSHOT                                 3
▎  hooks/lib/changes.ts                            hooks
 + hooks/lib/files.ts
   src/Query/DashboardService.php                  core
```

## Toasts for new cycles and violations

When a scan brings a dependency cycle or a policy violation the graph did not
hold before, the mod says so in a toast, once per cycle or violation a
session:

```text
knossos: a new dependency cycle of 3: Router → Handler → Store → Router
knossos: a new policy violation (domain-isolation): Order → Db
```

A toast compares two snapshots of the same project, never the first graph a
session sees. A scan that brings more than three says the rest as one line:
`knossos: and 4 more new cycles or violations; the Issues and Cycles tabs list
them`. When the graph before the scan listed fewer cycles or violations than it
counted, only the count that grew is said. The `notifications` setting turns
these off.

## The first figures

The pane opens on the last dashboard that was read for the project, so a large
project is on screen at once. Its age and drift are checked as it opens. The
session's own read runs behind it and the watcher starts straight away; the
header names the step the read is at (`stale 4h · reading hubs and cycles 1/5`)
until the new figures replace the old. Nothing is toasted or lit up by that
change, since the stored figures are no graph this session saw. The
watcher's first scan says where it is in the same place (`scanning · python
812/2042 · stale 4h`), and so does every later one. After a scan, whoever ran
it, the stored dashboard is renewed in the background.

While nothing changed since the last full read, a refresh reuses that read and
only checks the age, the drift and the notes again. A new scan, a note or mark, an edit to
`knossos.json` or `maintainability-budgets.json`, and an update of Knossos each
make the next refresh a full read.

## No graph yet

A project whose dashboard was never read has nothing stored to open on. With no
figures to draw, the pane says which of three things is the case:

| heading                     | meaning                                                                                                                       |
| --------------------------- | ----------------------------------------------------------------------------------------------------------------------------- |
| `Reading the graph…`        | a load is on its way, the first one or one after a load that failed                                                           |
| `Could not read the graph`  | knossos did not answer, or answered with an error, and no load is on its way; it asks again after 2, 5, then every 15 seconds |
| `No architecture graph yet` | knossos answered that it never scanned this project                                                                           |

A knossos that is still starting with the session often misses the first load.
The pane keeps saying `Reading the graph…` while it asks again, so a cold start
never reads as an error. While the read runs, the line below it names the step
it is at (`Now: fan-in 2/5.`). Here, and on every other line that says something is
on its way (a blast radius, a branch comparison, a search, a note being
recorded), a spinner turns until the answer lands.

Only the last offers `q: ask Claude to scan it`. Your press submits:

```text
Scan this project with Knossos (scan_project), then give me a short summary of its architecture.
```

The press checks again before it sends anything, so a habitual `q` during a
slow first load sends nothing. The pane looks for the graph again at the end
of every turn until it finds one.

Opening the pane with `/knossos`, or running `knossos` in the folder, allows
the project's toplevel and scans it, so most projects never reach this offer. A
folder that is too broad to allow unasked (the filesystem root, your home folder
or a folder above it) is left alone, and so is a setup where a container's paths
are not the host's. A roots file that cannot be read or written shows the
reason. In those cases, and when a session merely started in a folder that is
not allowed, the pane offers `a: allow root` instead. That only asks: it shows the root it would allow, with `y: allow` and
`n: cancel`. Only `y` runs `knossos allow-root <root> --execute`, against the
roots file the installation names, and then scans that root at once. For a
project nobody has scanned yet that scan is its first one and creates it; the
allow line shows where it is (`<root> allowed · scanning · python 812/2042`),
then the header says done or why it failed. It is the only time the
pane's rescan creates a project, and only for a path that is exactly an allowed
root. A grant that fails says why and can be asked again. When the plugin was
installed with no roots file baked in, it says to reinstall with
`knossos install-agent-plugin --execute`.

## The live watcher

Once a session has the dashboard of an allowed, scanned project, the mod starts
`knossos watch <project> --shared` and keeps it for the session's life. The
watcher polls the project and rescans what changed, whoever changed it. Each
scan it finishes reloads the pane.

- **One watcher per project.** Sessions that share a data directory share one
  watcher per project. The first leads; the others follow, scan nothing, and
  reload their panes when the leader's scan moves the graph. A crashed leader
  never blocks the project: the next follower takes over. The details are in
  [watch mode](../../operate/watch-mode.md#shared-mode).
- **Only an existing project.** It watches only a scanned project inside an
  allowed root, and never creates a database.
- **Stopping.** The watcher ends with the session and with a reload of the
  mod, and stops itself once the process that started it is gone. One that
  ends on its own is started again after 30 seconds, then 60, then 90, and
  after that every 10 minutes; the count starts over once a watcher comes up
  and leads or follows, and when a session starts. Until it is back, the pill
  says `watch stopped · retry in 8m`, with the last error the watcher gave
  beside it. A container install runs the watcher in a
  container of its own, attached to the docker client, so it stops when the
  client is stopped or goes away.
- **Without a watcher.** While no watcher runs (switched off, refused, or
  stopped until its next try), the pane asks `knossos active-scan` every 15
  seconds which snapshot the graph is at, and reloads when a scan run
  elsewhere moved it: a `knossos scan` from a shell or another session
  reaches the pane within seconds. A newer snapshot also clears a `scan
failed` it superseded, in the pane and in the band.
- **Stuck scans.** Each scan may run five minutes. Past that it is stopped,
  and killed three seconds later. A follower reports the leader as stuck when
  its heartbeat is more than a minute old.
- **The turn's brief.** The brief after a turn still runs. With a watcher
  running it waits for the watcher to take in the turn's last edits, then
  reads them from the graph instead of scanning again.

Between scans the watcher compares file stats instead of hashing every file,
and fingerprints the whole tree once a minute or when a stat moved. Each scan
runs in a process of its own, so the memory it peaks at goes back when it ends.
