import type { PageSection, PaneFacts, RetrySource, RecoveryId } from '../../types'
import type { AllowRoot, Annotate, Claim, Config, ConfigChange, BlastRadius, NoteWrite, Notes, NotesExport, NotesImport, BoundaryCouplings, BoundaryRef, BranchDiff, BranchItem, Churn, ComponentDetail, Dashboard, FanIn, FileDetail, GitHead, GraphSearch, Listed, PathBetween, Related, Rescan, ScanProgress, SessionDiff, SessionLedger, SessionRev, TurnBrief, Violation } from '../../types'
import { paneRecord, UPGRADE } from './coverage'
export { coverageCaption } from './coverage'
import { absolute } from './paths'
import { printableDeep } from './printable'
import { stalledReason } from './scan-progress'

// The envelope shapes are written once, in the plugin's contract, and re-exported
// here so the rest of the mod keeps importing them from this module.
export type { AllowRoot, Claim, BoundaryRef, ComponentDetail, Dashboard, FanIn, FileDetail, Listed, Related, Rescan, SessionLedger, TurnBrief, Violation }

// Each status set below is a contract with the core: `src/Result/PaneStatus.php` lists the same
// sets under the same names, and a test keeps the two in step. A status the set lacks makes
// `parse` answer null, and the pane drops the envelope.
// `no-binary` is the wrapper's own answer when there is nothing to run; every envelope may be it.
const BRIEF = new Set(['ok', 'not-allowed', 'missing', 'unscanned', 'scan-failed', 'error', 'no-binary'])
export const DASH = new Set(['ok', 'unscanned', 'error', 'no-binary'])

const BRIEF_ARRAYS = ['changed_files', 'added_files', 'deleted_files', 'tests']
const BRIEF_OBJECTS = ['policy']
const DASH_ARRAYS = ['hubs', 'hotspots', 'trend', 'fan_in']
const DASH_OBJECTS = ['cycles', 'freshness']
const DETAIL = new Set(['ok', 'unscanned', 'not-found', 'ambiguous', 'error', 'no-binary'])
const DETAIL_ARRAYS = ['candidates']
const DETAIL_OBJECTS = ['component']
const FILE = new Set(['ok', 'unscanned', 'not-found', 'error', 'no-binary'])
const FILE_OBJECTS = ['file']
// A read of the working tree (`--working-tree`) may answer that there is no git to read.
const LEDGER = new Set([...DASH, 'no-git'])
const LEDGER_ARRAYS = ['tests']
const LEDGER_OBJECTS = ['files']
const RESCAN = new Set(['ok', 'not-allowed', 'missing', 'unscanned', 'scan-failed', 'killed', 'timed-out', 'crashed', 'error', 'no-binary'])
// `session-head`: a commit, or no git to read one from.
const HEAD = new Set(['ok', 'no-git'])
const STORED = new Set(['ok', 'none', 'unscanned', 'no-binary'])
const ACTIVE = new Set(['ok', 'none', 'error', 'no-binary'])

const isObject = (v: unknown): boolean => typeof v === 'object' && v !== null && !Array.isArray(v)

/** The wrapper's stdout as an answer with one of `statuses`, its `arrays` and `objects` present when `ok`; null for anything else. */
export function parse(
  stdout: string,
  statuses: Set<string>,
  arrays: string[],
  objects: string[],
): Record<string, unknown> | null {
  try {
    const value: unknown = printableDeep(JSON.parse(stdout))
    if (typeof value !== 'object' || value === null) return null
    const status = (value as { status?: unknown }).status
    if (typeof status !== 'string' || !statuses.has(status)) return null
    const record = value as Record<string, unknown>
    if (status === 'ok' && !(arrays.every(k => Array.isArray(record[k])) && objects.every(k => isObject(record[k])))) {
      return null
    }
    if (['ok', 'no-snapshot', 'not-found', 'ambiguous'].includes(status) && [BRIEF, DASH, DETAIL, FILE, LEDGER, STORED, BRANCH, NOTES, CHURN, PATH].includes(statuses)) {
      return paneRecord(record, statuses === STORED)
    }
    return record
  } catch {
    return null
  }
}

/**
 * Why the wrapper refused a call (`{"status":"refused","by":"wrapper",...}`),
 * or null when `stdout` is anything else: the binary's answer, its own
 * `refused` (which names no `by`), or silence. A refusal is the mod asking
 * for something the wrapper never runs, so it is logged, then read as no data.
 */
export function wrapperRefusal(stdout: string): string | null {
  if (!stdout.startsWith('{"status":"refused"')) return null
  try {
    const value = printableDeep(JSON.parse(stdout)) as { status?: unknown; by?: unknown; reason?: unknown }
    if (value.status !== 'refused' || value.by !== 'wrapper') return null
    return typeof value.reason === 'string' && value.reason !== '' ? value.reason : 'no reason given'
  } catch {
    return null
  }
}

/** A turn brief from the wrapper's stdout; null for silence or anything unexpected. */
export function parseTurnBrief(stdout: string): TurnBrief | null {
  return parse(stdout, BRIEF, BRIEF_ARRAYS, BRIEF_OBJECTS) as TurnBrief | null
}

/** The changes since the session began from the wrapper's stdout; null for silence or anything unexpected. */
export function parseSessionLedger(stdout: string): SessionLedger | null {
  const parsed = parse(stdout, LEDGER, LEDGER_ARRAYS, LEDGER_OBJECTS) as SessionLedger | null
  return parsed === null || (parsed.status === 'ok' && typeof parsed.complete !== 'boolean') ? null : parsed
}

/** A dashboard from the wrapper's stdout; null for silence or anything unexpected. */
export function parseDashboard(stdout: string): Dashboard | null {
  return parse(stdout, DASH, DASH_ARRAYS, DASH_OBJECTS) as Dashboard | null
}

export const validCursor = (cursor: unknown): cursor is string => typeof cursor === 'string' && /^[a-f0-9]{64}$/.test(cursor)

/** Parse a format-2 page from the same trusted command as the initial preview. */
export function parsePage(stdout: string, d: Dashboard, section: PageSection, cursor: string): Dashboard | null {
  const page = parse(stdout, DASH, ['rows'], [])
  const counts = d.presentation?.[section]
  if (!page || page.status !== 'ok') return null
  if (!counts || page.cursor !== cursor || page.section !== section ||
    page.snapshot_id !== d.snapshot_id || page.project_id !== d.project_id || page.total !== counts.found ||
    page.offset !== counts.shown || counts.shown !== d[section].length) return d
  const rows = page.rows as Dashboard['hubs']
  const shown = counts.shown + rows.length
  const more = shown < counts.found
  if (!rows.length || shown > counts.found || (more ? !validCursor(page.next) || page.next === cursor : page.next !== null)) return null
  if (!rows.every(r => r && typeof r.name === 'string' && typeof r.canonical_name === 'string' && typeof r.kind === 'string' &&
    [r.in_degree, r.out_degree, r.cross_boundary_degree].every(n => Number.isSafeInteger(n) && n >= 0) &&
    (section !== 'hotspots' || ('score' in r && Number.isSafeInteger(r.score))) &&
    [r.path, r.boundary].every(s => s == null || typeof s === 'string') &&
    (r.top_dependents === undefined || (Array.isArray(r.top_dependents) && r.top_dependents.every(s => typeof s === 'string'))))) return null
  const freshness = page.freshness as PaneFacts['freshness'] | undefined
  const warn = freshness?.state === 'stale' || (freshness?.state === 'unverified' && d.freshness.state !== 'stale')
  return {
    ...d, [section]: [...d[section], ...rows],
    freshness: warn ? { ...d.freshness, state: freshness.state, age_seconds: freshness.age_seconds ?? null } : d.freshness,
    presentation: { ...d.presentation, [section]: { ...counts, shown, more } },
    pages: { ...d.pages, [section]: page.next },
    pageComplete: more ? undefined : section,
  }
}

/**
 * The stored dashboard from `dashboard-stored`: an `ok` one to open on, or
 * `none` with the project's root; null for silence or anything unexpected
 * (a knossos too old to keep one answers an error).
 */
export function parseStoredDashboard(stdout: string): Dashboard | null {
  return parse(stdout, STORED, DASH_ARRAYS, DASH_OBJECTS) as Dashboard | null
}

/** The bounds that stop a cycle search before it has seen the whole graph, rather than cut what it found. */
const SEARCH_STOPS = ['time_limit', 'node_limit', 'edge_limit']

/**
 * Whether a cycle search stopped before it had seen the whole graph, so its
 * count is not a count of the graph's cycles: one that names a bound that
 * stops the search, or a truncated one that found none (an older knossos
 * names no reasons).
 */
export function cycleSearchStopped(cycles: { count: number; truncated: boolean; truncation_reasons?: string[] }): boolean {
  return cycles.truncated && (cycles.count === 0 || (cycles.truncation_reasons ?? []).some(r => SEARCH_STOPS.includes(r)))
}

/**
 * The listed cycles between types: what the counts, the toasts and the
 * session's new cycles go by. A cycle inside one type is listed beside them
 * on the Cycles tab, and counted apart.
 */
export function betweenTypes<C extends { within_type?: boolean }>(largest: C[]): C[] {
  return largest.filter(c => c.within_type !== true)
}

/** A count as shown on the pane: "50+" when the producer stopped counting early. */
export function countLabel(n: number, truncated: boolean): string {
  return truncated ? `${n}+` : `${n}`
}

/** "used by 2: Kernel, Console": one direction of a component's relationships. */
function relatedLine(label: string, related: Related): string {
  const head = `${label} ${countLabel(related.count, related.truncated)}`
  if (related.names.length === 0) return head
  return `${head}: ${related.names.join(', ')}${related.count > related.names.length ? ' …' : ''}`
}

/** A component detail from the wrapper's stdout; null for silence or anything unexpected. */
export function parseComponentDetail(stdout: string): ComponentDetail | null {
  return parse(stdout, DETAIL, DETAIL_ARRAYS, DETAIL_OBJECTS) as ComponentDetail | null
}

/** What the pane shows for one component, by the detail's status; `name` is what was asked for. */
export function detailLines(detail: ComponentDetail, name: string): string[] {
  const c = detail.component
  if (detail.status === 'ok' && c !== null) {
    return [
      `${c.kind} ${c.name}`,
      ...(c.path === null ? [] : [`at ${c.path}${c.line === null ? '' : `:${c.line}`}`]),
      ...(c.boundaries.length === 0 ? [] : [`boundaries: ${c.boundaries.join(', ')}`]),
      relatedLine('used by', c.used_by),
      relatedLine('uses', c.uses),
    ]
  }
  if (detail.status === 'error' && detail.reason) return [detail.reason]
  if (detail.status === 'not-found') return [`No component matched "${name}".`]
  if (detail.status === 'ambiguous') return [`"${name}" names more than one component: ${detail.candidates.join(', ')}`]
  if (detail.status === 'unscanned') return ['No Knossos data for this project. Scan it with knossos scan.']
  return [`knossos could not read ${name}.`]
}

/** A file's detail from the wrapper's stdout; null for silence or anything unexpected. */
export function parseFileDetail(stdout: string, request?: { dashboard: Dashboard | null; snapshot: string | null; name: string }): FileDetail | null {
  const parsed = parse(stdout, FILE, [], FILE_OBJECTS) as FileDetail | null
  const leads = parsed?.historical
  // A scan can publish between dashboard and file reads. Reject the entire
  // enriched reply before the loader assigns it the dashboard's provenance.
  if (request && parsed && (parsed.status === 'ok' || parsed.status === 'not-found') && (leads || parsed.sections?.history)) {
    const { dashboard, name, snapshot } = request
    if (!dashboard?.project_root || !dashboard.project_id || !snapshot || dashboard.snapshot_id !== snapshot ||
      parsed.project_id !== dashboard.project_id || parsed.snapshot_id !== snapshot ||
      parsed.path !== absolute(dashboard.project_root, name) ||
      (parsed.status === 'ok' && parsed.file?.path !== name) || (leads && leads.path !== name)) return null
  }
  if (leads && (!validLeads(leads.related) || !Array.isArray(leads.history?.reasons) ||
    !leads.activity || (typeof leads.activity.last_changed_at !== 'string' && leads.activity.last_changed_at !== null) ||
    leads.related.length !== parsed?.presentation?.history?.shown || (leads.next !== null && !validCursor(leads.next)))) return null
  // The lists are drawn as they come: an `ok` without them is as unexpected as one without the file.
  const file = parsed?.status === 'ok' ? parsed.file : null
  if (file !== null && file !== undefined && !(Array.isArray(file.dependents?.items) && Array.isArray(file.components?.items))) return null
  // What it depends on came later: an answer without it, or with it misshapen, draws its dependents alone.
  if (file !== null && file !== undefined && file.uses !== undefined && !Array.isArray(file.uses?.items)) delete file.uses
  return parsed
}

/** What the pane says instead of a file's detail, by the status knossos answered with; `path` is the file asked about. */
export function fileDetailLines(detail: FileDetail, path: string): string[] {
  if (detail.status === 'error' && detail.reason) return [detail.reason]
  if (detail.status === 'not-found') return [`${path} is not in the graph: never scanned, ignored, or gone before the snapshot.`]
  if (detail.status === 'unscanned') return ['No Knossos data for this project. Scan it with knossos scan.']
  return [`knossos could not read ${path}.`]
}

/** A rescan's answer from the wrapper's stdout; null for silence or anything unexpected. */
export function parseRescan(stdout: string): Rescan | null {
  return parse(stdout, RESCAN, [], []) as Rescan | null
}

const STAGES = new Set(['discover', 'plan', 'parse', 'reconcile', 'commit', 'heartbeat', 'done', 'read'])
const count = (v: unknown): boolean => v === null || (typeof v === 'number' && Number.isInteger(v) && v >= 0)

/**
 * One line of a streamed scan (`scan --stream`) read as its progress; null
 * for anything else: the envelope that ends the stream, another line, or a
 * progress object whose fields are not what the binary writes.
 */
export function parseProgress(line: string): ScanProgress | null {
  try {
    return progressOf(printableDeep(JSON.parse(line)))
  } catch {
    return null
  }
}

/** The progress in a parsed line: a stream's own, or the live watcher's `scan_progress`; null when it holds none. */
export function progressOf(value: unknown): ScanProgress | null {
  const v = value as Record<string, unknown> | null
  if (!isObject(v) || (v!.event !== 'progress' && v!.event !== 'scan_progress') || typeof v!.stage !== 'string' || !STAGES.has(v!.stage)) return null
  const { stage, language, done, total, elapsed_ms } = v!
  if (!(language === null || typeof language === 'string') || !count(done) || !count(total) || typeof elapsed_ms !== 'number' || !(elapsed_ms >= 0)) return null
  return { stage, language, done, total, elapsed_ms, ...(typeof v!.step === 'string' ? { step: v!.step } : {}) } as ScanProgress
}

const DIFF = new Set(['ok', 'no-git', 'unknown-rev', 'error', 'no-binary'])

/** A file's change since the session began from the wrapper's stdout; null for silence, or an `ok` whose diff is not text. */
export function parseSessionDiff(stdout: string): SessionDiff | null {
  const parsed = parse(stdout, DIFF, [], []) as SessionDiff | null
  return parsed?.status === 'ok' && typeof parsed.diff !== 'string' ? null : parsed
}

/**
 * The commit the session began at from `session-head`'s stdout: its id, or
 * that there is no git history (`no-git`); null for silence or anything else.
 * `no-binary` is left to the caller.
 */
export function parseSessionRev(stdout: string): SessionRev | null {
  const parsed = parse(stdout, HEAD, [], []) as { status: string; rev?: unknown } | null
  if (parsed?.status === 'no-git') return { status: 'no-git' }
  return parsed?.status === 'ok' && typeof parsed.rev === 'string' && /^[0-9a-f]{7,64}$/.test(parsed.rev) ? { status: 'ok', rev: parsed.rev } : null
}

/**
 * Where the checkout stands, from `session-head`'s stdout: its commit and
 * branch (null on a detached head), null for a project git does not hold,
 * undefined for silence or anything unexpected (asked again later).
 */
export function parseSessionHead(stdout: string): GitHead | undefined {
  const parsed = parse(stdout, HEAD, [], []) as { status: string; rev?: unknown; branch?: unknown } | null
  if (parsed?.status === 'no-git') return null
  if (parsed?.status !== 'ok' || typeof parsed.rev !== 'string' || !/^[0-9a-f]{7,64}$/.test(parsed.rev)) return undefined
  // A branch name that carried a control character is not printed: the
  // parser has already made most of them inert, and a name with a hole in it
  // would only mislead. Tab and newline pass that parser unchanged, and either
  // one would break the line the name is drawn on, so they are refused here.
  const branch = typeof parsed.branch === 'string' && parsed.branch !== '' && !/[\t\n�]/.test(parsed.branch) ? parsed.branch : null
  return { rev: parsed.rev, branch }
}

/** Which snapshot a project's graph is at, from `active-scan`'s stdout. */
export type ActiveScan = { status: 'ok'; snapshot_id: string; finished_at: string | null } | { status: 'none' | 'error' | 'no-binary' }

/**
 * `active-scan`'s answer: the active snapshot (`ok`), no scanned project
 * (`none`), a failure (`error`), or no binary (`no-binary`); null for silence
 * or an `ok` that names no snapshot.
 */
export function parseActiveScan(stdout: string): ActiveScan | null {
  const parsed = parse(stdout, ACTIVE, [], []) as { status: ActiveScan['status']; snapshot_id?: unknown; finished_at?: unknown } | null
  if (parsed === null) return null
  if (parsed.status !== 'ok') return { status: parsed.status }
  if (typeof parsed.snapshot_id !== 'string' || parsed.snapshot_id === '') return null
  return { status: 'ok', snapshot_id: parsed.snapshot_id, finished_at: typeof parsed.finished_at === 'string' ? parsed.finished_at : null }
}

/** One heat map cell spelled out, from `boundary-couplings`' stdout; null for silence or anything unexpected. */
export function parseCouplings(stdout: string): BoundaryCouplings | null {
  const parsed = parse(stdout, DASH, ['couplings'], []) as BoundaryCouplings | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  const listed = (c: unknown): boolean => {
    const end = (e: unknown) => typeof e === 'object' && e !== null && typeof (e as Listed).canonical_name === 'string' && typeof (e as Listed).name === 'string'
    const pair = c as { source?: unknown; target?: unknown; edges?: unknown }
    return typeof c === 'object' && c !== null && end(pair.source) && end(pair.target) && typeof pair.edges === 'number'
  }
  return typeof parsed.edges === 'number' && parsed.couplings.every(listed) ? { ...parsed, truncated: parsed.truncated === true } : null
}

/** Whether `v` names a component or file the pane can open: a shown and a full name, a kind, and where it is (or null). */
const isPlaced = (v: unknown): v is BranchItem => {
  const r = v as Partial<BranchItem> | null
  return typeof v === 'object' && v !== null && typeof r?.name === 'string' && typeof r.canonical_name === 'string' && typeof r.kind === 'string'
}

/** The finder's answer from the wrapper's stdout; null for silence or anything unexpected. */
export function parseGraphSearch(stdout: string): GraphSearch | null {
  const parsed = parse(stdout, DASH, ['results'], []) as GraphSearch | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  const ok = parsed.results.every(r => isPlaced(r) && (r.type === 'component' || r.type === 'file'))
  return ok ? { ...parsed, truncated: parsed.truncated === true } : null
}

const BRANCH = new Set(['ok', 'no-snapshot', 'on-default', 'no-git', 'no-default', 'unscanned', 'error', 'no-binary'])

/** The Branch tab's comparison from the wrapper's stdout; null for silence or anything unexpected (a list item that names nothing). */
export function parseBranchDiff(stdout: string): BranchDiff | null {
  const parsed = parse(stdout, BRANCH, [], []) as BranchDiff | null
  const f = parsed?.files
  if (f !== undefined && f !== null && !(typeof f === 'object' && typeof f.count === 'number' && Array.isArray(f.items) && f.items.every(i => typeof i.path === 'string' && typeof i.added === 'number' && typeof i.deleted === 'number' && typeof i.dependents === 'number'))) return null
  const c = parsed?.comparison
  if (parsed === null || c === undefined || c === null) return parsed
  const lists = [c.crossing, c.cycles, c.hubs, c.dead_code]
  if (!lists.every(l => typeof l === 'object' && l !== null && typeof l.count === 'number' && Array.isArray(l.items))) return null
  const placed =
    c.crossing.items.every(i => isPlaced(i.source) && isPlaced(i.target)) &&
    c.cycles.items.every(i => typeof i.size === 'number' && Array.isArray(i.members) && i.members.every(isPlaced)) &&
    c.hubs.items.every(i => isPlaced(i.component) && typeof i.before === 'number' && typeof i.after === 'number') &&
    c.dead_code.items.every(isPlaced) &&
    (c.violations === null || (typeof c.violations === 'object' && Array.isArray(c.violations.items)))
  return placed ? parsed : null
}

const NOTES = new Set(['ok', 'refused', 'unscanned', 'error', 'no-binary'])

/** Whether every row of a notes group carries what the tab draws, and a suggestion it has is a name or null (`NotesService::rows`). */
const noteRows = (rows: unknown): boolean =>
  Array.isArray(rows) &&
  rows.every(r => {
    if (!isObject(r)) return false
    const row = r as Record<string, unknown>
    const suggested = row['suggested_component']
    return ['component', 'value', 'author', 'kind', 'updated_at'].every(k => typeof row[k] === 'string') && (suggested === undefined || suggested === null || typeof suggested === 'string')
  })

/** The Notes tab's notes from the wrapper's stdout; null for silence or anything unexpected (a group without its rows). */
export function parseNotes(stdout: string): Notes | null {
  const parsed = parse(stdout, NOTES, [], ['groups', 'counts']) as Notes | null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, groups: { missing: [], stale: [], rest: [] }, counts: { total: 0, missing: 0, stale: 0, flagged: 0 }, truncated: false }
  const g = parsed.groups
  const counted = ['total', 'missing', 'stale', 'flagged'].every(k => typeof (parsed.counts as Record<string, unknown>)[k] === 'number')
  return noteRows(g.missing) && noteRows(g.stale) && noteRows(g.rest) && counted ? { ...parsed, truncated: parsed.truncated === true } : null
}

const CHURN = new Set(['ok', 'no-git', 'unreadable', 'unscanned', 'error', 'no-binary'])

/** The Churn tab's hotspots from the wrapper's stdout; null for silence or anything unexpected (a file without its figures). */
export function parseChurn(stdout: string): Churn | null {
  const parsed = parse(stdout, CHURN, ['files'], []) as Churn | null
  const history = parsed?.history
  if (history !== undefined && (!history || typeof history.state !== 'string' || !Array.isArray(history.reasons) || !history.reasons.every(r => typeof r === 'string'))) return null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, files: [] }
  const ok = parsed.files.every(f => typeof f.path === 'string' && typeof f.commits === 'number' && typeof f.dependents === 'number' && typeof f.score === 'number')
  return ok ? { ...parsed, files: parsed.files.map(f => ({ ...f, boundary: f.boundary ?? null })) } : null
}

/** A component a ring or a route names: its names and kind, as a string each. */
const isNamed = (v: unknown): boolean => {
  const n = v as Record<string, unknown> | null
  return typeof n === 'object' && n !== null && typeof n.name === 'string' && typeof n.canonical_name === 'string' && typeof n.kind === 'string'
}

/** A component's blast radius from the wrapper's stdout; null for silence or anything unexpected. */
export function parseBlastRadius(stdout: string): BlastRadius | null {
  const parsed = parse(stdout, DETAIL, [], []) as BlastRadius | null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, component: null, rings: [], truncated: false }
  const rings = Array.isArray(parsed.rings) ? parsed.rings : null
  const ok = isNamed(parsed.component) && rings !== null && rings.every(r => typeof r.hop === 'number' && typeof r.count === 'number' && typeof r.tested === 'number' && Array.isArray(r.items) && r.items.every(isNamed) && Array.isArray(r.tests?.items))
  return ok ? { ...parsed, truncated: parsed.truncated === true } : null
}

const PATH = new Set(['ok', 'not-found', 'ambiguous', 'unscanned', 'error', 'no-binary'])

/** The routes between two components from the wrapper's stdout; null for silence or anything unexpected. */
export function parsePathBetween(stdout: string): PathBetween | null {
  const parsed = parse(stdout, PATH, [], []) as PathBetween | null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, from: null, to: null, reversed: false, routes: [], truncated: false }
  const routes = Array.isArray(parsed.routes) ? parsed.routes : null
  const ok = isNamed(parsed.from) && isNamed(parsed.to) && routes !== null && routes.every(r => Array.isArray(r.nodes) && r.nodes.length >= 2 && r.nodes.every(isNamed) && Array.isArray(r.hops) && r.hops.length === r.nodes.length - 1)
  return ok ? { ...parsed, reversed: parsed.reversed === true, truncated: parsed.truncated === true } : null
}

const NOTE = new Set(['ok', 'refused', 'unscanned', 'error', 'no-binary'])

/** A note's preview or record from the wrapper's stdout; null for silence or anything unexpected. */
export function parseAnnotate(stdout: string): Annotate | null {
  const parsed = parse(stdout, NOTE, [], []) as Annotate | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.component === 'string' && typeof parsed.executed === 'boolean' ? parsed : null
}

/** A note write's answer from the wrapper's stdout (note-adopt, note-move, note-check, a remove); null for silence or anything unexpected. */
export function parseNoteWrite(stdout: string): NoteWrite | null {
  const parsed = parse(stdout, NOTE, [], []) as NoteWrite | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.executed === 'boolean' ? parsed : null
}

const CONFIG = new Set(['ok', 'refused', 'error', 'no-binary'])

/** Whether `s` is a setting as `knossos config` lists it: named, explained, and with entries only as sentences. */
function isSetting(s: unknown): boolean {
  const setting = s as Record<string, unknown> | null
  if (typeof setting !== 'object' || setting === null || !['key', 'group', 'type', 'about'].every(k => typeof setting[k] === 'string')) return false
  return setting.entries === undefined || (Array.isArray(setting.entries) && setting.entries.every(e => typeof (e as { text?: unknown } | null)?.text === 'string'))
}

/** `config`'s answer from the wrapper's stdout: every setting; null for silence or anything unexpected. */
export function parseConfig(stdout: string): Config | null {
  const parsed = parse(stdout, CONFIG, ['settings'], ['groups']) as Config | null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, groups: {}, settings: [] }
  if (typeof parsed.hash !== 'string' || !parsed.settings.every(isSetting)) return null
  return { ...parsed, read_only: parsed.read_only ?? null, settings: parsed.settings.map(s => ({ ...s, read_only: s.read_only ?? null })) }
}

/** What a change to a setting does, or did, from the wrapper's stdout; null for silence or anything unexpected. */
export function parseConfigChange(stdout: string): ConfigChange | null {
  const parsed = parse(stdout, CONFIG, [], []) as ConfigChange | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.executed === 'boolean' && typeof parsed.changed === 'boolean' && typeof parsed.hash === 'string' ? parsed : null
}

/** True when every named field of `o` is a number. */
const counted = (o: object, keys: string[]): boolean => keys.every(k => typeof (o as Record<string, unknown>)[k] === 'number')

/** `notes-export`'s answer from the wrapper's stdout; null for silence or anything unexpected. */
export function parseNotesExport(stdout: string): NotesExport | null {
  const parsed = parse(stdout, NOTE, [], []) as NotesExport | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.executed === 'boolean' && counted(parsed, ['total']) && typeof parsed.file === 'string' ? parsed : null
}

/** `notes-import`'s answer from the wrapper's stdout; null for silence or anything unexpected. */
export function parseNotesImport(stdout: string): NotesImport | null {
  const parsed = parse(stdout, NOTE, [], []) as NotesImport | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.executed === 'boolean' && counted(parsed, ['total', 'new', 'replaced', 'kept', 'unmatched', 'stale']) && parsed.origin !== undefined && typeof parsed.sha256 === 'string' ? parsed : null
}

/** The code a write that met a scan's commit answers with: the pane keeps what was typed and says to retry. */
export const BUSY_CODE = 'KNOSSOS_DATABASE_BUSY'

/** What the pane says for such a write. */
export const BUSY_SAID = 'a scan is committing; try again in a moment'

/**
 * Whether a scan ended by `signal` is worth trying again: SIGKILL from the kernel and SIGTERM from a memory
 * guard such as earlyoom, or a signal nobody named. Any other signal is somebody's decision, or a crash.
 */
export function memoryGuardSignal(signal: number | null | undefined): boolean {
  return signal === undefined || signal === null || signal === 9 || signal === 15
}

/** What to say of a scan ended by `signal`: the usual cause for the two a memory guard sends, the bare fact for any other. */
function killedWording(signal: number | null | undefined): string {
  return memoryGuardSignal(signal) ? 'Stopped by the system, probably low on memory' : `Ended by signal ${signal}`
}

/** A wrapper's bound in seconds, in words: whole minutes as minutes. A wrapper that names none bounds a rescan at 5 minutes. */
function boundWording(seconds: number | undefined): string {
  const s = typeof seconds === 'number' && Number.isInteger(seconds) && seconds > 0 ? seconds : 300
  const [n, unit] = s % 60 === 0 ? [s / 60, 'minute'] : [s, 'second']
  return `${n} ${unit}${n === 1 ? '' : 's'}`
}

/** Why a rescan did not land, in a few words for the pane's header. */
export function rescanReason(rescan: Rescan | null): string {
  if (rescan === null) return 'knossos said nothing'
  if (rescan.status === 'not-allowed') return 'not an allowed root'
  if (rescan.status === 'missing') return 'the project is gone'
  if (rescan.status === 'unscanned') return 'never scanned'
  if (rescan.status === 'scan-failed') return rescan.reason ?? 'the scan failed'
  // Said by the wrapper, which saw the process end: what usually ends one, and no more than that.
  if (rescan.status === 'killed') return killedWording(rescan.signal)
  // Stopped for going quiet, not for its length: the pane that streamed it names the stage (`stalledReason`).
  if (rescan.status === 'timed-out' && rescan.stalled === true) return stalledReason(null)
  if (rescan.status === 'timed-out') return `Took longer than ${boundWording(rescan.limit_s)}`
  if (rescan.status === 'crashed') return `Knossos stopped unexpectedly (exit ${rescan.exit ?? '?'}); see knossos doctor`
  if (rescan.status === 'error' && typeof rescan.reason === 'string' && rescan.reason !== '') return rescan.reason
  return 'knossos could not run it'
}

/**
 * The allow-root answer from the wrapper's stdout: the root now granted (or
 * already present), `no-binary`, or null for silence, a preview that wrote
 * nothing, or anything unexpected.
 */
export function parseAllowRoot(stdout: string): AllowRoot | null {
  let value: unknown
  try {
    value = printableDeep(JSON.parse(stdout))
  } catch {
    return null
  }
  if (!isObject(value)) return null
  const v = value as Record<string, unknown>
  if (v.status === 'no-binary') return { status: 'no-binary' }
  if (typeof v.path !== 'string' || typeof v.added !== 'boolean' || v.preview === true) return null
  return { path: v.path, added: v.added, ...(typeof v.roots_file === 'string' ? { roots_file: v.roots_file } : {}) }
}

/** The statuses `knossos claim` answers with. */
const CLAIM_STATUSES: readonly string[] = ['added', 'would-add', 'present', 'ask', 'fixed', 'error']

/**
 * The claim answer from the wrapper's stdout: `no-binary`, or one of the
 * statuses with the root it is about and the reason it carries; null for
 * silence, a refusal from the wrapper, or anything unexpected.
 */
export function parseClaim(stdout: string): Claim | null {
  let value: unknown
  try {
    value = printableDeep(JSON.parse(stdout))
  } catch {
    return null
  }
  if (!isObject(value)) return null
  const v = value as Record<string, unknown>
  if (v.status === 'no-binary') return { status: 'no-binary' }
  if (typeof v.status !== 'string' || !CLAIM_STATUSES.includes(v.status) || typeof v.root !== 'string') return null
  return { status: v.status as Exclude<Claim['status'], 'no-binary'>, root: v.root, reason: typeof v.reason === 'string' ? v.reason : null }
}

/**
 * The autostart answer from the wrapper's stdout: whether the pane opens when
 * a session starts in the project, and the root the setting is kept for; null
 * for silence, `no-binary`, a refusal, or anything unexpected.
 */
export function parseAutostart(stdout: string): { autostart: boolean; root: string } | null {
  let value: unknown
  try {
    value = printableDeep(JSON.parse(stdout))
  } catch {
    return null
  }
  if (!isObject(value)) return null
  const v = value as Record<string, unknown>
  if (v.status !== 'ok' || typeof v.autostart !== 'boolean' || typeof v.root !== 'string') return null
  return { autostart: v.autostart, root: v.root }
}

/** Why `knossos autostart --set` could not write the setting, from the wrapper's stdout; null for any other answer. */
export function parseAutostartError(stdout: string): string | null {
  let value: unknown
  try {
    value = printableDeep(JSON.parse(stdout))
  } catch {
    return null
  }
  if (!isObject(value)) return null
  const v = value as Record<string, unknown>
  return v.status === 'error' && typeof v.reason === 'string' && v.reason !== '' ? v.reason : null
}

/** A pane action is chosen locally. Neither a command nor its arguments can come from the reply. */
export function recoveryAction(source: RetrySource, facts: (Partial<PaneFacts> & { status?: string }) | null | undefined, failed = false): RecoveryId | null {
  if (facts?.reason === UPGRADE || facts?.status === 'no-binary') return null
  if (failed || facts?.status === 'error') return `retry:${source}`
  if (facts?.status === 'not-found' || facts?.status === 'ambiguous') return 'find'
  if (facts?.status === 'unscanned' || facts?.freshness?.state === 'stale') return 'refresh'
  if ([facts?.answer, ...Object.values(facts?.sections ?? {})].some(a => a?.reasons?.includes('time_limit'))) return `retry:${source}`
  return null
}

/** One bounded page replaces the previous leads. Keep the original graph and window. */
export function parseHistoryPage(stdout: string, detail: FileDetail, cursor: string): FileDetail | null {
  const page = parse(stdout, DASH, ['rows'], [])
  const counts = detail.presentation?.history
  const historical = detail.historical
  if (!page || page.status !== 'ok' || !counts || !historical || page.section !== 'history' ||
      page.cursor !== cursor || page.snapshot_id !== detail.snapshot_id || page.project_id !== detail.project_id ||
      page.total !== counts.found || page.offset !== counts.shown) return null
  const related = page.rows as typeof historical.related
  const shown = counts.shown + related.length
  const more = shown < counts.found
  if (!related.length || shown > counts.found || !validLeads(related) ||
    (more ? !validCursor(page.next) || page.next === cursor : page.next !== null)) return null
  return {
    ...detail, historical: { ...historical, related, next: page.next as string | null },
    freshness: (page.freshness as PaneFacts['freshness'] | undefined) ?? detail.freshness,
    presentation: { ...detail.presentation, history: { ...counts, shown, more } },
  }
}

function validLeads(rows: NonNullable<FileDetail['historical']>['related']): boolean {
  return Array.isArray(rows) && rows.every(r => r && typeof r.path === 'string' &&
    [r.seed_commits, r.related_commits, r.union_commits, r.shared_commits].every(n => Number.isSafeInteger(n) && n >= 3) &&
    r.shared_commits <= Math.min(r.seed_commits, r.related_commits) && r.union_commits === r.seed_commits + r.related_commits - r.shared_commits)
}
