/**
 * The reads the pane and the notes draw from: the dashboard, the session's
 * stored baseline, and the reads keyed to what the pane shows
 * ({@link LOADERS}), all started through one keyed loader; settling the
 * baseline and reading where the checkout stands is session-baseline.ts's. Each
 * runs on a timer, never inside a render, and stores its answer only while
 * it is still the one wanted.
 */
import { readPage as loadPage } from './pages'
import { evidence, graphChanged, missed, projectOf, resetFinder, retryOnce, viewKey, worktree } from './recovery'
import type { Current } from './recovery'
import type { Evidence, RetrySource, BranchState, ChurnState, ComponentDetail, ConfigState, NotesFilter, NotesState, CouplingState, Dashboard, DetailState, DiffState, FileDetail, Inspected, KnossosView, RefreshState, RescanState, RingsState, RouteState } from '../../types'
import { UPGRADE } from '../lib/coverage'
import { alertKeys, freshAlerts, readAgain } from '../lib/alerts'
import type { JobState } from '../lib/band'
import { BOUNDARY_AXES } from '../lib/boundaries'
import { parseConfig } from '../lib/config-envelopes'
import { parseBlastRadius, parseBranchDiff, parseChurn, parseComponentDetail, parseCouplings, parseDashboard, parseFileDetail, parseNotes, parsePathBetween, parseSessionDiff, parseStoredDashboard } from '../lib/envelopes'
import { flashKeys } from '../lib/flash'
import { couplingPair } from '../lib/pane-list'
import { PEEK_TABS } from '../lib/layout'
import { SingleFlight } from '../lib/scheduler'
import { disable, light, wrapper } from './port'
import type { Cell, Port } from './port'
import { saveBaseline } from './baseline-store'
import { startMotion } from './motion'
import { canStream, STREAM_ARGS, streamRun } from './scan-stream'
import { openVerdict } from './session-verdict'
import { currentInput, currentList } from './input'
import { cyclesOf, mod } from './state'

/** Where the port cannot stream the read: the wrapper's own limits (30 s and 15 s) plus room for it to exit on its own. */
const DASHBOARD_TIMEOUT_MS = 35_000
/** The wrapper bounds dashboard-stored at 10 s. */
const STORED_TIMEOUT_MS = 12_000
const DETAIL_TIMEOUT_MS = 20_000
/** The wrapper bounds session-diff at 15 s. */
const DIFF_TIMEOUT_MS = 20_000
/** The wrapper bounds boundary-couplings at 15 s, and branch-diff (two whole graphs compared) at 30 s. */
const COUPLINGS_TIMEOUT_MS = 20_000
const BRANCH_TIMEOUT_MS = 35_000

/** How long the detail beside the tab waits after the marker moves before it looks the marked row up: a run of j presses is one lookup. */
const PEEK_DEBOUNCE_MS = 120

/** The wrapper bounds churn, blast-radius and path-between at 15 s. */
const CHURN_TIMEOUT_MS = 20_000
const RINGS_TIMEOUT_MS = 20_000
const ROUTE_TIMEOUT_MS = 20_000
/** The wrapper bounds the notes commands and config at 15 s. */
const NOTES_TIMEOUT_MS = 20_000
const CONFIG_TIMEOUT_MS = 20_000

/**
 * Loads the dashboard into state; false when nothing was stored. Silence, or
 * an error envelope over good figures, keeps the figures there and marks the
 * refresh failed so the pane says how old they are.
 */
/** What the dashboard asks the wrapper for: the fan-in threshold from the options and the heat map's axes. */
export const dashboardArgs = (): string[] => [`--fan-in-threshold=${mod.session.threshold}`, `--boundaries=${BOUNDARY_AXES}`]

/**
 * Puts the last dashboard read for this project on show while the session has
 * none of its own, so the pane opens on figures instead of an empty read that
 * can take half a minute. True when it did. It is a picture only: nothing is
 * toasted, lit or taken as where the session began until the real read lands
 * ({@link readDashboard}).
 */
export async function showStored(io: Port): Promise<boolean> {
  if (mod.session.disabled || (await io.state.dashboard.read()) !== null) return false
  const tree = await worktree(io)
  const stored = parseStoredDashboard(await wrapper(io, 'dashboard-stored', dashboardArgs(), STORED_TIMEOUT_MS))
  if (tree !== await worktree(io)) return false
  if (stored?.status === 'no-binary') await disable(io)
  if (stored?.status !== 'ok') return false
  const now = await io.clock.now()
  // A read that landed meanwhile is the newer one.
  const shown = await io.state.dashboard.update(d => d ?? { ...stored, stored: true })
  if (shown?.stored) graphChanged(null, shown)
  await io.state.refresh.update((r): RefreshState => ({ ...r, fetchedAt: r.fetchedAt ?? now }))
  return shown?.stored === true
}

/** The dashboard's answer, with where the read is kept in the refresh state where the port can stream it. */
async function askDashboard(io: Port): Promise<string> {
  if (!canStream(io)) return wrapper(io, 'dashboard', dashboardArgs(), DASHBOARD_TIMEOUT_MS)
  const { stdout } = await streamRun(io, 'dashboard', [...STREAM_ARGS, ...dashboardArgs()], undefined, async progress => {
    await io.state.refresh.update((r): RefreshState => (r.loading === true ? { ...r, progress } : r))
  })
  return stdout
}

export async function refreshDashboard(io: Port): Promise<boolean> {
  if (mod.session.disabled) return false
  // A request during a load coalesces into one rerun after it, so the last load to land is the newest.
  await (mod.loads.dashboardFlight ??= new SingleFlight(() => loadDashboard(io))).request()
  return mod.loads.dashboardStored
}

/** One dashboard load; records in `mod.loads.dashboardStored` whether it stored what it read. */
async function loadDashboard(io: Port, current?: Current): Promise<void> {
  mod.loads.dashboardStored = false
  if (mod.session.disabled) return
  mod.loads.dashboardTriedAt = await io.clock.now()
  // The pane with no figures says a read is on its way, not that the last one failed, while this one runs.
  await io.state.refresh.update(r => ({ ...r, loading: true }))
  try {
    await readDashboard(io, current)
  } finally {
    await io.state.refresh.update((r): RefreshState => r.loading !== true ? r : ({ fetchedAt: r.fetchedAt, failed: r.failed, ...(r.upgrade ? { upgrade: r.upgrade } : {}) }))
  }
}

/**
 * A scan that failed (the pane's rescan, the turn's brief job, the brief it
 * stored) is no longer the news once the graph moved on to a newer snapshot:
 * some scan succeeded since. Left as they were, the pane and the band said
 * "scan failed" over figures hours newer than the failure. A turn's brief
 * that failed is asked for again: cleared alone, its turn never got one.
 */
async function clearSuperseded(io: Port): Promise<void> {
  // A refused root is not: someone else's scan does not allow it, and the pane keeps offering to.
  await io.state.rescan.update((r): RescanState => (r.phase === 'failed' && (r.refusedRoot ?? null) === null ? { phase: 'idle', reason: null } : r))
  const missed = (await io.state.job.read())?.phase === 'failed'
  await io.state.job.update((j): JobState => (j?.phase === 'failed' ? { ...j, phase: 'idle' } : j))
  await io.state.brief.update(b => (b?.status === 'scan-failed' ? null : b))
  // The turn's brief that failed still holds its edits: asked again now, it finds them scanned.
  // Not while a turn has edits of its own: that turn's end asks for both.
  if (missed && !mod.turn.dirty && mod.turn.edited.size > 0) io.clock.after(0, () => void mod.scans.flight?.request())
}

/** The read itself and what it stores; a failed one counts towards how soon the pane with no figures asks again. */
async function readDashboard(io: Port, current?: Current): Promise<void> {
  // Every boundary, up to the core's cap: an older pane that draws only the heat map does not ask, and gets the twelve it can draw.
  const tree = await worktree(io)
  const stdout = await askDashboard(io)
  if (tree !== await worktree(io) || (current && !await current())) return
  const parsed = parseDashboard(stdout)
  if (parsed?.status === 'no-binary') {
    await disable(io)
    return
  }
  if (missed(parsed)) {
    mod.loads.dashboardMisses++
    // The wait before the next try runs from this answer, not from when the read began.
    mod.loads.dashboardTriedAt = await io.clock.now()
  } else mod.loads.dashboardMisses = 0
  if (parsed === null || (missed(parsed) && (await io.state.dashboard.read())?.status === 'ok')) {
    await io.state.refresh.update(r => ({ ...r, failed: true, upgrade: parsed?.reason === UPGRADE ? UPGRADE : undefined }))
    return
  }
  const now = await io.clock.now()
  const shown = await io.state.dashboard.read()
  // A stored picture is no graph this session saw: what differs from it is not news, so nothing lights up or is toasted.
  const before = shown?.stored === true ? null : shown
  // The rows the new snapshot changed light up for a moment once it lands, and the pane's motion plays.
  await light(io, flashKeys(before, parsed as Dashboard), now)
  if (shown && projectOf(shown) !== projectOf(parsed)) await resetFinder(io)
  graphChanged(shown, parsed)
  await io.state.dashboard.update(() => parsed)
  if (parsed.status === 'ok' && before?.status === 'ok' && before.snapshot_id !== parsed.snapshot_id) {
    await startMotion(io, now)
  }
  if (parsed.status === 'ok' && shown?.status === 'ok' && shown.snapshot_id !== parsed.snapshot_id) await clearSuperseded(io)
  // A cycle or a policy violation the scan brought: said once, as a toast, unless the person turned that off.
  if (mod.alerts.on) {
    // Policies read again: a later break of them is news once more.
    for (const key of readAgain(parsed as Dashboard, mod.alerts.toasted)) mod.alerts.toasted.delete(key)
    for (const alert of freshAlerts(before, parsed as Dashboard, mod.alerts.toasted)) {
      alertKeys(alert).forEach(key => mod.alerts.toasted.add(key))
      io.ui.toast(alert.text)
    }
  }
  await io.state.refresh.update((): RefreshState => ({ fetchedAt: now, failed: false }))
  mod.loads.dashboardStored = true
  // A graph for the allowed root has landed, so an allow line left from before (a reloaded pane keeps it) has nothing more to say.
  if (parsed.status === 'ok') {
    await io.state.allow.update(allow => (allow.root === parsed.project_root && (allow.phase === 'done' || allow.phase === 'running') ? { phase: 'idle', root: null, reason: null } : allow))
  }
  if (parsed.status === 'ok') mod.session.snapshot = parsed.snapshot_id ?? mod.session.snapshot
  // The session's changes are read since the first snapshot it saw, kept for when it is continued in another process.
  if (parsed.status === 'ok' && parsed.snapshot_id !== null && (await io.state.sessionStart.read()) === null) {
    await io.state.sessionStart.update(() => parsed.snapshot_id)
    await saveBaseline(io)
  }
  if (parsed.status === 'ok') await openVerdict(io)
  // The cycles as the session found them: what the note after a commit counts as new.
  if (parsed.status === 'ok' && (await io.state.startCycles.read()) === null) await io.state.startCycles.update(() => cyclesOf(parsed))
  // The pane open on a component follows the graph: a new snapshot looks it up again.
  const inspected = (await io.state.view.read()).inspect
  if (inspected !== null) await requestDetail(io, inspected)
  // And the Boundaries tab's cell: its couplings are read for the graph on show; and the Branch tab's comparison.
  await request(io, 'couplings')
  if ((await io.state.churn.read())?.answer?.history) {
    await io.state.churn.update(() => null)
    await request(io, 'churn')
  }
  await request(io, 'branch')
  await request(io, 'peek')
  await request(io, 'route')
  await request(io, 'notes')
}

/**
 * Shows one component (or, with `file`, one file) on the pane and starts its
 * lookup. The lookup runs on a timer, never inside a render: the pane draws
 * a loading line from state until the answer is stored.
 */
export async function showComponent(io: Port, shown: Inspected): Promise<void> {
  const before = mod.loads.retries.size ? await io.state.view.read() : null
  // The detail's marker starts on its first row; the tab's is kept for `b` to put back.
  await io.state.view.update(v => ({ ...v, inspect: shown, selected: 0, opened: v.inspect === null ? v.selected : v.opened, route: null, picking: null }))
  if (before && viewKey(before) !== viewKey(await io.state.view.read())) mod.loads.selection++
  if (shown.file) await io.state.detail.update(c => c?.fileDetail?.sections?.history ? null : c) // A publication can change between opens.
  await io.state.diffFold.update(() => null)
  await requestDetail(io, shown)
}

/** Whether a stored detail is the one asked for: the same name, kind and snapshot. */
const sameDetail = (state: DetailState | null, shown: Inspected, snapshot: string | null): boolean =>
  state !== null && state.name === shown.name && (state.file === true) === (shown.file === true) && state.snapshot_id === snapshot

/** Which row of which tab and graph the detail beside the tab stands for: what tells a row already looked at. */
export const peekKey = (v: KnossosView, snapshot: string | null): string => `${v.tab}\u0000${v.selected}\u0000${v.filter}\u0000${snapshot ?? ''}`

/** Where a read of the graph on show runs: its project root, or the session's root when there is no graph. */
const rootOf = (d: Dashboard | null): string | undefined => (d?.status === 'ok' ? (d.project_root ?? undefined) : undefined)

/** What one read asks the wrapper: the subcommand, its arguments and bound, and the directory it runs in (the session's root when absent). */
export type Ask = { sub: string; args: string[]; timeoutMs: number; root?: string }

/**
 * One kind of read the pane draws from: what it is a read of now (`want`,
 * null when there is nothing to read, as on a tab that shows none), whether
 * the cell already holds that or is reading it (`holds`), the cell while it
 * reads (`loading`), what it asks the wrapper (`ask`) and how the answer is
 * parsed, and the cell once the answer lands (`landed`), left as it is when
 * the cell has moved on to something else meanwhile.
 *
 * `flight` keeps a read already on its way from starting a second (the
 * component detail: its cell can move to another component and back within
 * one lookup); `debounceMs` waits that long after the last request (the
 * detail beside the tab: a run of moves is one lookup); `prepare` runs as the
 * read starts.
 */
export type Loader<S, W, P extends { status: string }> = {
  cell: (io: Port) => Cell<S | null>
  want: (io: Port, shown?: Inspected) => Promise<W | null>
  holds: (current: S | null, want: W) => boolean
  loading: (current: S | null, want: W) => S
  ask: (io: Port, want: W) => Promise<Ask>
  parse: (stdout: string, want: W, dashboard: Dashboard | null) => P | null
  landed: (current: S | null, want: W, parsed: P | null) => S | null
  flight?: { key: (want: W) => string; same: (current: S | null, want: W) => boolean }
  debounceMs?: number
  prepare?: (io: Port, want: W) => Promise<void>
}

/** A component's detail or a file's, as both the detail and the detail beside the tab look it up: a file by its path under the project root. */
async function lookup(io: Port, shown: Inspected, history = false): Promise<Ask> {
  const root = shown.file === true ? ((await io.state.dashboard.read())?.project_root ?? undefined) : undefined
  return { sub: shown.file === true ? 'file-detail' : 'component-detail', args: history && shown.file ? [shown.name, '--history'] : [shown.name], timeoutMs: DETAIL_TIMEOUT_MS, root }
}

/** A lookup's answer as a detail holds it: a file's, or a component's. */
const looked = (stdout: string, { shown, snapshot }: { shown: Inspected; snapshot: string | null }, dashboard: Dashboard | null) =>
  shown.file ? parseFileDetail(stdout, { dashboard, snapshot, name: shown.name }) : parseComponentDetail(stdout)
const answerOf = (shown: Inspected, parsed: FileDetail | ComponentDetail | null) => (shown.file === true ? { fileDetail: parsed as FileDetail | null } : { detail: parsed as ComponentDetail | null })

/** Every read the pane draws from that is keyed to what it shows, by name. Each runs on a timer, never in a render. */
export const LOADERS = {
  /** The Boundaries tab's marked heat map cell spelled out: the component pairs behind it, for this cell of this graph. */
  couplings: {
    cell: io => io.state.couplings,
    want: async io => {
      const input = await currentInput(io, true)
      const pair = input === null ? null : couplingPair(input)
      if (pair === null) return null
      const d = await io.state.dashboard.read()
      return { from: pair.from, to: pair.to, snapshot: d?.snapshot_id ?? null, root: rootOf(d) }
    },
    holds: (c, w) => c !== null && c.from === w.from && c.to === w.to && c.snapshot === w.snapshot,
    loading: (_, w): CouplingState => ({ snapshot: w.snapshot, from: w.from, to: w.to, phase: 'loading', answer: null }),
    ask: async (_, w) => ({ sub: 'boundary-couplings', args: [`--from=${w.from}`, `--to=${w.to}`], timeoutMs: COUPLINGS_TIMEOUT_MS, root: w.root }),
    parse: parseCouplings,
    landed: (c, w, parsed) => (c !== null && c.from === w.from && c.to === w.to && c.snapshot === w.snapshot ? { ...c, phase: 'done', answer: parsed } : c),
  } satisfies Loader<CouplingState, { from: string; to: string; snapshot: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parseCouplings>>>,
  /**
   * How a changed file (one opened from the session's changes) changed since
   * the session began, for this graph: a new snapshot (the file changed
   * again) reads it again. Without the session's commit there is nothing to
   * read, and the detail says why.
   */
  diff: {
    cell: io => io.state.fileDiff,
    want: async (io, shown) => {
      if (shown?.file !== true || shown.changed !== true) return null
      const rev = await io.state.sessionRev.read()
      if (rev?.status !== 'ok') return null
      const d = await io.state.dashboard.read()
      return { name: shown.name, rev: rev.rev, snapshot: d?.snapshot_id ?? null, root: rootOf(d) }
    },
    holds: (c, w) => c !== null && c.name === w.name && c.rev === w.rev && c.snapshot === w.snapshot,
    loading: (_, w): DiffState => ({ name: w.name, rev: w.rev, snapshot: w.snapshot, phase: 'loading', diff: null }),
    ask: async (_, w) => ({ sub: 'session-diff', args: [`--rev=${w.rev}`, `--file=${w.name}`], timeoutMs: DIFF_TIMEOUT_MS, root: w.root }),
    parse: parseSessionDiff,
    landed: (c, w, parsed) => (c !== null && c.name === w.name && c.rev === w.rev && c.snapshot === w.snapshot ? { ...c, phase: 'done', diff: parsed } : c),
  } satisfies Loader<DiffState, { name: string; rev: string; snapshot: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parseSessionDiff>>>,
  /** What the detail shows, a component or a file, for this snapshot; silence is asked again on the next request. */
  detail: {
    cell: io => io.state.detail,
    want: async (io, shown) => (shown === undefined ? null : { shown, snapshot: (await io.state.dashboard.read())?.snapshot_id ?? null }),
    holds: (c, w) => sameDetail(c, w.shown, w.snapshot) && c?.phase === 'done' && (w.shown.file === true ? c.fileDetail : c.detail) != null,
    loading: (_, w): DetailState => ({ snapshot_id: w.snapshot, name: w.shown.name, ...(w.shown.file === true ? { file: true } : {}), detail: null, phase: 'loading' }),
    ask: (io, w) => lookup(io, w.shown, true),
    parse: looked,
    landed: (c, w, parsed) => (sameDetail(c, w.shown, w.snapshot) ? { ...c!, ...answerOf(w.shown, parsed), phase: 'done' } : c),
    // A lookup for this name already in flight: when the detail has since moved to another name (A, then B, then A
    // again inside one lookup), its loading state is put back so the answer on its way is stored when it lands.
    flight: { key: w => `${w.snapshot ?? ''}\u0000${w.shown.file === true ? 'file' : 'component'}\u0000${w.shown.name}`, same: (c, w) => sameDetail(c, w.shown, w.snapshot) },
  } satisfies Loader<DetailState, { shown: Inspected; snapshot: string | null }, FileDetail | ComponentDetail>,
  /**
   * The marked row looked up for the detail beside the tab, while the pane is
   * drawn wide on a tab that has one: a component as its detail, a file as the
   * file's (with its change, when it is one of the session's). A row with
   * nothing to show (a boundary, a chart's bar) shows none.
   */
  peek: {
    cell: io => io.state.peek,
    want: async io => {
      if (!mod.pane.wide) return null
      const v = await io.state.view.read()
      if (v.inspect !== null || v.finding === true || v.drift === true || !PEEK_TABS.includes(v.tab)) return null
      const list = await currentList(io)
      const item = list[Math.min(Math.max(0, v.selected), Math.max(0, list.length - 1))]
      if (item === undefined || item.inert === true || item.jump !== undefined) {
        mod.loads.peekNone = peekKey(v, (await io.state.dashboard.read())?.snapshot_id ?? null)
        if ((await io.state.peek.read()) !== null) await io.state.peek.update(() => null)
        return null
      }
      mod.loads.peekNone = null
      const shown: Inspected = { name: item.canonical, label: item.name, ...(item.file === true ? { file: true } : {}), ...(item.changed === true ? { changed: true } : {}) }
      return { shown, snapshot: (await io.state.dashboard.read())?.snapshot_id ?? null }
    },
    holds: (c, w) => c !== null && c.shown.name === w.shown.name && (c.shown.file === true) === (w.shown.file === true) && c.detail.snapshot_id === w.snapshot,
    loading: (_, w) => ({ shown: w.shown, detail: { snapshot_id: w.snapshot, name: w.shown.name, ...(w.shown.file === true ? { file: true as const } : {}), detail: null, phase: 'loading' as const } }),
    ask: (io, w) => lookup(io, w.shown),
    parse: looked,
    landed: (c, w, parsed) => (c !== null && c.shown.name === w.shown.name && c.detail.snapshot_id === w.snapshot ? { shown: c.shown, detail: { ...c.detail, ...answerOf(w.shown, parsed), phase: 'done' as const } } : c),
    debounceMs: PEEK_DEBOUNCE_MS,
    // A file shows its change beside the tab too.
    prepare: (io, w) => requestDiff(io, w.shown),
  } satisfies Loader<{ shown: Inspected; detail: DetailState }, { shown: Inspected; snapshot: string | null }, FileDetail | ComponentDetail>,
  /** The branch compared with its merge base while the Branch tab is open, for this graph: the last answer stays on show meanwhile. */
  branch: {
    cell: io => io.state.branch,
    want: async io => {
      const v = await io.state.view.read()
      if (v.tab !== 'branch' || v.inspect !== null) return null
      const d = await io.state.dashboard.read()
      return d?.status === 'ok' ? { snapshot: d.snapshot_id ?? null, root: d.project_root ?? undefined } : null
    },
    holds: (c, w) => c !== null && c.snapshot === w.snapshot,
    loading: (c, w): BranchState => ({ snapshot: w.snapshot, phase: 'loading', answer: c?.answer ?? null }),
    ask: async (_, w) => ({ sub: 'branch-diff', args: [], timeoutMs: BRANCH_TIMEOUT_MS, root: w.root }),
    parse: parseBranchDiff,
    landed: (c, w, parsed) => (c !== null && c.snapshot === w.snapshot ? { snapshot: w.snapshot, phase: 'done', answer: parsed } : c),
  } satisfies Loader<BranchState, { snapshot: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parseBranchDiff>>>,
  /** Reopening the tab or refreshing the dashboard can reveal a new generation at the same HEAD. */
  churn: {
    cell: io => io.state.churn,
    want: async io => {
      const v = await io.state.view.read()
      if (v.tab !== 'churn' || v.inspect !== null || (v.route ?? null) !== null) return null
      const d = await io.state.dashboard.read()
      if (d?.status !== 'ok') return null
      return { head: (await io.state.gitHead.read())?.rev ?? null, root: d.project_root ?? undefined }
    },
    holds: (c, w) => c !== null && c.head === w.head,
    loading: (c, w): ChurnState => ({ head: w.head, phase: 'loading', answer: c?.answer?.history ? null : c?.answer ?? null }),
    ask: async (_, w) => ({ sub: 'churn', args: [], timeoutMs: CHURN_TIMEOUT_MS, root: w.root }),
    parse: parseChurn,
    landed: (c, w, parsed) => (c !== null && c.head === w.head ? { head: w.head, phase: 'done', answer: parsed } : c),
  } satisfies Loader<ChurnState, { head: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parseChurn>>>,
  /**
   * Every note while the Notes tab is open, for this graph, narrowed as the
   * view says, and read again after each note the pane writes (`version`).
   * The last answer stays on show meanwhile.
   */
  notes: {
    cell: io => io.state.notes,
    want: async io => {
      const v = await io.state.view.read()
      if (v.tab !== 'notes' || v.inspect !== null || (v.route ?? null) !== null) return null
      const d = await io.state.dashboard.read()
      if (d?.status !== 'ok') return null
      return { snapshot: d.snapshot_id ?? null, filter: v.notesFilter ?? 'all', text: v.notesText ?? '', version: mod.notes.version, root: d.project_root ?? undefined }
    },
    holds: (c, w) => c !== null && c.snapshot === w.snapshot && c.filter === w.filter && c.text === w.text && c.version === w.version,
    loading: (c, w): NotesState => ({ snapshot: w.snapshot, filter: w.filter, text: w.text, version: w.version, phase: 'loading', answer: c?.answer ?? null }),
    // The wrapper takes the filter, then the text, each at most once.
    ask: async (_, w) => ({ sub: 'notes', args: [...(w.filter === 'all' ? [] : [`--filter=${w.filter}`]), ...(w.text === '' ? [] : [`--text=${w.text}`])], timeoutMs: NOTES_TIMEOUT_MS, root: w.root }),
    parse: parseNotes,
    landed: (c, w, parsed) => (c !== null && c.snapshot === w.snapshot && c.filter === w.filter && c.text === w.text && c.version === w.version ? { ...c, phase: 'done', answer: parsed } : c),
  } satisfies Loader<NotesState, { snapshot: string | null; filter: NotesFilter; text: string; version: number; root: string | undefined }, NonNullable<ReturnType<typeof parseNotes>>>,
  /** Every setting of knossos.json while the Config tab is open, read again for each graph and after each change (`version`). */
  config: {
    cell: io => io.state.config,
    want: async io => {
      const v = await io.state.view.read()
      if (v.tab !== 'config' || v.inspect !== null || (v.route ?? null) !== null) return null
      const d = await io.state.dashboard.read()
      return d?.status === 'ok' ? { snapshot: d.snapshot_id ?? null, version: mod.config.version, root: d.project_root ?? undefined } : null
    },
    holds: (c, w) => c !== null && c.snapshot === w.snapshot && c.version === w.version,
    loading: (c, w): ConfigState => ({ snapshot: w.snapshot, version: w.version, phase: 'loading', answer: c?.answer ?? null }),
    ask: async (_, w) => ({ sub: 'config', args: [], timeoutMs: CONFIG_TIMEOUT_MS, root: w.root }),
    parse: parseConfig,
    landed: (c, w, parsed) => (c !== null && c.snapshot === w.snapshot && c.version === w.version ? { ...c, phase: 'done', answer: parsed } : c),
  } satisfies Loader<ConfigState, { snapshot: string | null; version: number; root: string | undefined }, NonNullable<ReturnType<typeof parseConfig>>>,
  /** A component's blast radius for its detail, for this graph (a file's detail has none): the last rings stay on show meanwhile. */
  rings: {
    cell: io => io.state.rings,
    want: async (io, shown) => {
      if (shown === undefined || shown.file === true) return null
      const d = await io.state.dashboard.read()
      return { name: shown.name, snapshot: d?.snapshot_id ?? null, root: rootOf(d) }
    },
    holds: (c, w) => c !== null && c.name === w.name && c.snapshot === w.snapshot,
    loading: (c, w): RingsState => ({ name: w.name, snapshot: w.snapshot, phase: 'loading', answer: c !== null && c.name === w.name ? c.answer : null }),
    ask: async (_, w) => ({ sub: 'blast-radius', args: [`--component=${w.name}`], timeoutMs: RINGS_TIMEOUT_MS, root: w.root }),
    parse: parseBlastRadius,
    landed: (c, w, parsed) => (c !== null && c.name === w.name && c.snapshot === w.snapshot ? { ...c, phase: 'done', answer: parsed } : c),
  } satisfies Loader<RingsState, { name: string; snapshot: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parseBlastRadius>>>,
  /** The route the path explorer draws between its two ends, in this graph. */
  route: {
    cell: io => io.state.route,
    want: async io => {
      const shown = (await io.state.view.read()).route ?? null
      if (shown === null) return null
      const d = await io.state.dashboard.read()
      return { from: shown.from.name, to: shown.to.name, snapshot: d?.snapshot_id ?? null, root: rootOf(d) }
    },
    holds: (c, w) => c !== null && c.from === w.from && c.to === w.to && c.snapshot === w.snapshot,
    loading: (c, w): RouteState => ({ from: w.from, to: w.to, snapshot: w.snapshot, phase: 'loading', answer: c !== null && c.from === w.from && c.to === w.to ? c.answer : null }),
    ask: async (_, w) => ({ sub: 'path-between', args: [`--from=${w.from}`, `--to=${w.to}`], timeoutMs: ROUTE_TIMEOUT_MS, root: w.root }),
    parse: parsePathBetween,
    landed: (c, w, parsed) => (c !== null && c.from === w.from && c.to === w.to && c.snapshot === w.snapshot ? { ...c, phase: 'done', answer: parsed } : c),
  } satisfies Loader<RouteState, { from: string; to: string; snapshot: string | null; root: string | undefined }, NonNullable<ReturnType<typeof parsePathBetween>>>,
}

/** The name of a read in {@link LOADERS}. */
export type LoaderKey = keyof typeof LOADERS

/** Any loader, as the keyed functions below drive it. */
type Reply = { status: string } | null
type ReadCell = Evidence & { loadingGeneration?: number; snapshot?: string | null; snapshot_id?: string | null; phase?: string; answer?: Reply; detail?: Reply; fileDetail?: Reply }
type AnyLoader = Loader<ReadCell, unknown, { status: string }>
type Section = Exclude<RetrySource, 'dashboard' | 'search'>

/** A page miss can only restart the original bounded dashboard read. */
export const readPage = (io: Port, id: string, binding?: string) => loadPage(io, id, binding, () => retryRead(io, 'dashboard'))

/** Rebuild the call from the current pane, through the same bounded loader used on first opening it. */
export async function retryRead(io: Port, key: Section | 'dashboard'): Promise<void> {
  if (key === 'dashboard') {
    return retryOnce(io, key, dashboardArgs(), async current => {
      if (mod.loads.dashboardFlight?.isRunning) return
      // Only this read belongs to the press. A trailing background refresh has its own scope.
      let guard: Current | undefined = current
      mod.loads.dashboardFlight = new SingleFlight(() => {
        const first = guard
        guard = undefined
        return loadDashboard(io, first)
      })
      await mod.loads.dashboardFlight.request()
    })
  }
  const generation = mod.loads.selection
  const loader = LOADERS[key] as unknown as AnyLoader
  const shown = (await io.state.view.read()).inspect ?? undefined
  const want = await loader.want(io, shown)
  const cell = await loader.cell(io).read()
  if (!want || cell?.phase !== 'done') return
  if (!(loader.flight?.same(cell, want) ?? loader.holds(cell, want))) return
  const ask = await loader.ask(io, want)
  const d = await io.state.dashboard.read()
  if (generation !== mod.loads.selection || (cell.project && cell.project !== projectOf(d))) return
  await retryOnce(io, key, ask.args, async current => {
    await load(io, loader, want, undefined, d, current)
  })
}

/**
 * Starts the read `key` names (for `shown`, where it reads for a shown
 * component or file) unless the mod is off, there is nothing to read, or
 * its cell already holds or is reading what is wanted. The read itself runs
 * on a timer once this has resolved, never inside a render.
 */
export async function request(io: Port, key: LoaderKey, shown?: Inspected): Promise<void> {
  if (mod.session.disabled) return
  const loader = LOADERS[key] as unknown as AnyLoader
  const want = await loader.want(io, shown)
  if (want === null) return
  const cell = loader.cell(io)
  const d = await io.state.dashboard.read()
  // Checked and set with no await between, so two presses in the same tick cannot both start one.
  const generation = mod.loads.graphGeneration
  const project = projectOf(d)
  const stamp = { project, loadingGeneration: generation }
  const flight = loader.flight && JSON.stringify([generation, project, loader.flight.key(want)])
  if (flight !== undefined) {
    if (mod.loads.fetching.has(flight)) {
      if (!loader.flight!.same(await cell.read(), want)) await cell.update(c => ({ ...loader.loading(c, want), ...stamp }))
      return
    }
    mod.loads.fetching.add(flight)
  }
  const previous = await cell.read()
  const prior = mod.loads.previousGraph
  const restored = previous?.phase === 'done' && !previous.project && prior && prior.snapshot === (previous.snapshot_id ?? previous.snapshot)
  const owner = previous?.project ?? (restored ? prior.project : null)
  const sameProject = owner === project || (!owner && !generation && previous?.phase !== 'loading')
  const currentLoad = previous?.loadingGeneration === undefined || previous.loadingGeneration === generation
  if (sameProject && currentLoad && loader.holds(previous, want)) {
    if (flight !== undefined) mod.loads.fetching.delete(flight)
    return
  }
  await cell.update(c => {
    const fresh = () => ({ ...loader.loading(!owner && !generation ? c : null, want), ...stamp })
    if (!c || !sameProject || !owner) return fresh()
    // Keep evidence for the same selection across graph revisions. The evidence's own snapshot stays unchanged.
    const revision = 'snapshot_id' in c ? { snapshot_id: d?.snapshot_id } : { snapshot: d?.snapshot_id }
    const refreshed = { ...c, ...revision }
    if (!loader.holds(refreshed, want)) return fresh()
    return { ...refreshed, ...stamp, ...(restored ? { evidenceSnapshot: prior.snapshot } : {}), phase: 'loading' }
  })
  const run = () => {
    if (generation === mod.loads.graphGeneration) void load(io, loader, want, flight, d).catch(() => undefined)
    else if (flight) mod.loads.fetching.delete(flight)
  }
  if (loader.debounceMs === undefined) {
    io.clock.after(0, run)
    return
  }
  mod.loads.timers.get(key)?.cancel()
  mod.loads.timers.set(
    key,
    io.clock.after(loader.debounceMs, () => {
      mod.loads.timers.delete(key)
      run()
    }),
  )
}

/** One read: its answer is stored only while the cell still wants it ({@link Loader}`.landed`); `no-binary` turns the mod off. */
async function load(io: Port, loader: AnyLoader, want: unknown, flight: string | undefined, d: Dashboard | null, current?: Current): Promise<void> {
  if (mod.session.disabled) return
  try {
    await loader.prepare?.(io, want)
    const ask = await loader.ask(io, want)
    const tree = await worktree(io, d)
    const parsed = loader.parse(await wrapper(io, ask.sub, ask.args, ask.timeoutMs, ask.root), want, d)
    const now = await io.clock.now()
    if (tree !== await worktree(io) || (current && !await current())) return
    if (parsed?.status === 'no-binary') return await disable(io)
    await loader.cell(io).update(c => {
      const next = loader.landed(c, want, parsed)
      if (!next || next === c) return next
      delete next.loadingGeneration
      if (!('answer' in next || 'snapshot_id' in next)) return { ...next, project: projectOf(d) }
      const previous = c?.answer ?? c?.fileDetail ?? c?.detail
      if (c && previous?.status === 'ok' && missed(parsed)) {
        const kept = { ...c, phase: 'done', failed: true }
        delete kept.loadingGeneration
        return kept
      }
      if (parsed?.status === 'ok') return { ...next, ...evidence(d, now) }
      delete next.fetchedAt
      delete next.evidenceSnapshot
      return { ...next, failed: missed(parsed), project: projectOf(d) }
    })
  } finally {
    // A lost write leaves the loading line; the next request asks again.
    if (flight !== undefined) mod.loads.fetching.delete(flight)
  }
}

/** Starts reading a changed file's diff ({@link LOADERS}`.diff`). */
export function requestDiff(io: Port, shown: Inspected): Promise<void> {
  return request(io, 'diff', shown)
}

/** Starts the reads the detail on `shown` draws from: a changed file's diff, a component's rings, and the detail itself. */
export async function requestDetail(io: Port, shown: Inspected): Promise<void> {
  if (mod.session.disabled) return
  await requestDiff(io, shown)
  await request(io, 'rings', shown)
  await request(io, 'detail', shown)
}
