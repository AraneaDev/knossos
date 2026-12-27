/**
 * The pane's input as the pane reads it from state, apart from drawing: what a
 * press hands back ({@link Handlers}), the input every tab draws from, and the
 * rows the selection walks. Plain TypeScript, so a host without the engine's
 * bundler can load it.
 */
import { verdictInput } from '../lib/verdict'
import { verdictStart } from './session-verdict'
import type { RenderSurface } from 'claude-code'

import { diffView } from '../lib/diff'
import { detailInput } from '../lib/views'
import { fileDetailInput } from '../lib/files'
import { couplingPair, listFor } from '../lib/pane-list'
import { paneInput } from '../lib/pane-input'
import type { Openable } from '../lib/views'
import type { PaneInput } from '../lib/pane-types'
import { huesOf } from '../lib/palette'
import { presentPythons, shownChanges } from './port'
import type { Evidence, PaneFacts, RetrySource } from '../../types'
import { paneCoverage } from '../lib/coverage'
import { formatAge } from '../lib/band'
import { validCursor, recoveryAction } from '../lib/envelopes'
import { projectOf } from './recovery'
import type { Port } from './port'
import { mod } from './state'

/**
 * What the pane's elements do: a press (a Button, by its id, from the surface
 * it came from), a keystroke or Enter in a field (by the field's id), and a
 * plain click on a link. Handed in by the hooks module, so drawing imports
 * none of the actions; each one swallows its own failure, as a handler that
 * outlives the session (a teardown under it) must.
 */
export type Handlers = {
  press: (id: string, surface?: RenderSurface, pageBinding?: string) => void
  type: (field: string, value: string) => void
  submit: (field: string, value: string) => void
}

/** Everything the pane draws, from state; null when there is no dashboard to draw. */
export async function currentInput(io: Port, terminal: boolean): Promise<PaneInput | null> {
  const d = await io.state.dashboard.read()
  if (d?.status !== 'ok') return null
  // The pane's input carries the host: the layout and the diff's words are told it here, and never read `mod` themselves.
  const host = mod.session.host === 'web' ? ('web' as const) : undefined
  const v = await io.state.view.read()
  const stored = await io.state.detail.read()
  const shown = v.inspect === null ? null : v.inspect.file ? fileDetailInput(v.inspect, stored, d.project_root, huesOf(d)) : detailInput(v.inspect, stored, d.project_root)
  // The full detail opens its diff as far as the person pressed; the panel beside a tab draws it closed.
  if (shown !== null && v.inspect !== null) shown.diff = diffView(v.inspect, await io.state.fileDiff.read(), await io.state.sessionRev.read(), await io.state.diffFold.read(), host)
  const extras = {
    git: await io.state.gitHead.read(),
    feedback: await io.state.feedback.read(),
    couplings: await io.state.couplings.read(),
    flash: await io.state.flash.read(),
    motion: await io.state.motion.read(),
    search: await io.state.search.read(),
    branch: await io.state.branch.read(),
    churn: await io.state.churn.read(),
    notes: await io.state.notes.read(),
    config: await io.state.config.read(),
    rings: await io.state.rings.read(),
    route: await io.state.route.read(),
    note: await io.state.note.read(),
    untestedOnly: await io.state.untestedOnly.read(),
    ...(host === undefined ? {} : { host }),
  }
  // The marked row's detail beside the tab: only while the pane is drawn wide.
  const peeked = mod.pane.wide ? await io.state.peek.read() : null
  const side = peeked === null ? null : peeked.shown.file === true ? fileDetailInput(peeked.shown, peeked.detail, d.project_root, huesOf(d)) : detailInput(peeked.shown, peeked.detail, d.project_root)
  if (side !== null && peeked !== null) side.diff = diffView(peeked.shown, await io.state.fileDiff.read(), await io.state.sessionRev.read(), null, host)
  const session = await shownChanges(io, d.project_root)
  const verdict = verdictInput(await io.state.sessionVerdict.read(), session, (await verdictStart(io))?.start ?? null, { whole: host === 'web', mixed: mod.session.resumed })
  const pythons = await presentPythons(io, d.project_root, Object.keys(session.tests))
  const refresh = await io.state.refresh.read()
  const now = await io.clock.now()
  const input = paneInput({ dashboard: d, brief: await io.state.brief.read(), refresh, rescan: await io.state.rescan.read(), view: v, now, terminal, detail: shown, allow: await io.state.allow.read(), session, sessionRoot: await io.state.sessionRoot.read(), pythons, live: await io.state.live.read(), extras: { ...extras, verdict }, peek: side })
  if (refresh.upgrade || input.showKeys) return input

  // Select the same subject as the visible card. A different cached read cannot offer a working retry.
  type Facts = Partial<PaneFacts> & { status?: string }
  type Cell = Evidence & { phase: string; snapshot?: string | null; answer?: Facts | null }
  const offer = (source: RetrySource, cell?: Cell | null, facts = cell?.answer): boolean => {
    if (!cell || (cell.phase !== 'done' && cell.phase !== 'idle') || (cell.project && cell.project !== projectOf(d))) return false
    if ('snapshot' in cell && cell.snapshot !== d.snapshot_id) return false
    const failed = cell.failed || !facts || facts.status === 'error'
    const id = recoveryAction(source, facts, failed)
    let caption = source === 'churn' && input.churn.limitation ? input.churn.limitation : paneCoverage(facts).caption
    if (failed && id) {
      const age = cell.fetchedAt === undefined ? 'age unknown' : formatAge(now - cell.fetchedAt) + ' old'
      const previous = cell.evidenceSnapshot && cell.evidenceSnapshot !== d.snapshot_id
      caption = facts?.status === 'ok' ? `refresh failed · ${age}${previous ? ' · previous graph' : ''}` : 'read failed'
    } else if (id === 'find') caption = facts?.status === 'ambiguous' ? 'ambiguous name' : 'not found'
    else if (id === 'refresh' && !caption) caption = 'unscanned'
    if (!caption || (!id && input.recovery)) return false
    const label = source === 'rings' ? 'Blast radius' : source[0]!.toUpperCase() + source.slice(1)
    // A list called what the read is (`couplings`, `routes`, a search's `results`) is not named twice.
    const own = ['results', source, `${source}s`].find(name => caption.startsWith(`${name} · `))
    input.coverage = label + ' · ' + (own === undefined ? caption : caption.slice(own.length + 3))
    input.recovery = id && (id !== 'refresh' || input.canRescan) ? id : undefined
    // A detail's generic freshness warning still leaves room for a more specific rings failure.
    return (id !== null && id !== 'refresh') || facts?.status !== 'ok'
  }
  const { search, route, rings, notes, couplings, churn } = extras
  const pair = couplingPair(input)
  if (v.finding) {
    if (search?.query.trim() && search.for === search.query.trim()) offer('search', search)
  } else if (v.route) {
    if (route?.from === v.route.from.name && route.to === v.route.to.name) offer('route', route)
  } else if (v.inspect) {
    if (stored?.name === v.inspect.name && stored.snapshot_id === d.snapshot_id && !!stored.file === !!v.inspect.file) {
      const detail = v.inspect.file ? stored.fileDetail : stored.detail
      const history = shown?.historical
      if (history && !stored.failed && shown?.leadCounts?.more && validCursor(history.next) && stored.fileDetail?.project_id === d.project_id && stored.fileDetail.snapshot_id === d.snapshot_id) {
        input.pageAction = 'page:history'
        input.pageBinding = JSON.stringify([projectOf(d), d.snapshot_id, history.path, history.next])
      }
      // Replaced history pages show their exact range on the card. The
      // generic preview caption would present the running offset as visible.
      const facts = history && detail?.presentation
        ? { ...detail, presentation: Object.fromEntries(Object.entries(detail.presentation).filter(([name]) => name !== 'history')) }
        : detail
      if (!offer('detail', stored, facts) && shown?.component && rings?.name === v.inspect.name) offer('rings', rings)
    }
  } else if (v.tab === 'branch') offer('branch', extras.branch)
  else if (v.tab === 'notes' && notes?.filter === (v.notesFilter ?? 'all') && notes.text === (v.notesText ?? '') && notes.version === mod.notes.version) offer('notes', notes)
  else if (v.tab === 'churn' && churn?.head === (extras.git?.rev ?? null)) offer('churn', churn)
  else if (pair && couplings?.from === pair.from && couplings.to === pair.to) offer('couplings', couplings)
  return input
}

/** The rows the selection walks on what the pane shows, from state. */
export async function currentList(io: Port): Promise<Openable[]> {
  const input = await currentInput(io, true)
  return input === null ? [] : listFor(input)
}

