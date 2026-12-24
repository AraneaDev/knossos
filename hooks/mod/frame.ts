/**
 * What the pane draws, before any element is: the source its tree comes from
 * (nothing, the empty state, or the pane's input) and the spinner bookkeeping
 * of the rows laid out. Plain TypeScript, so a host without the engine's
 * bundler draws from the same decisions as the hooks module.
 */
import { button } from '../lib/rows'
import { UPGRADE } from '../lib/coverage'
import { allowInput, emptyRows, noGraphOf } from '../lib/empty-state'
import { bodyRow, onMargin } from '../lib/spacing'
import { tierOf } from '../lib/table'
import { progressLabel } from '../lib/scan-progress'
import type { RescanState } from '../../types'
import type { PaneInput } from '../lib/pane-types'
import type { Row, Segment } from '../lib/types'
import { BUSY_SPIN_MS, isBusy, spun } from '../lib/motion'
import { cells } from '../lib/text'
import { currentInput } from './input'
import { startMotion } from './motion'
import type { Port } from './port'
import { mod } from './state'

/** What the pane's tree is drawn from: nothing (the mod is off), the empty state's rows, or the input of a tab or a detail. */
export type PaneSource = { kind: 'off' } | { kind: 'empty'; rows: Row[] } | { kind: 'pane'; key: 'pane' | 'detail'; input: PaneInput }

/** Why the pane's last rescan failed, for the band that has no brief to draw; null when it did not, or said nothing. */
export async function failedWhy(io: Port): Promise<string | null> {
  // A port that keeps no rescan state (a band drawn alone) has no reason to give.
  const rescan = (await io.state.rescan.read()) as RescanState | undefined
  return rescan?.phase === 'failed' ? rescan.reason : null
}

/** The pane's source for a pane `columns` wide, noting in state what the pane now shows (its text, its width, the empty state). */
export async function paneSource(io: Port, columns: number, terminal: boolean): Promise<PaneSource> {
  mod.pane.text = null
  mod.pane.emptyShown = false
  // Off (no knossos binary) closes Claude Code's pane. A page of the web host has no pane to close: it says why,
  // however late it connects.
  if (mod.session.disabled) return mod.session.host === 'web' ? { kind: 'empty', rows: emptyRows('no-binary', null, columns, 'web') } : { kind: 'off' }
  const d = await io.state.dashboard.read()
  const v = await io.state.view.read()
  // Whether the pane is wide enough for the detail beside the tab: the lookup it needs runs from the next press or tick.
  mod.pane.wide = tierOf(columns) === 'wide'
  if (d === null || d.status !== 'ok') {
    if (d?.reason === UPGRADE) return { kind: 'empty', rows: [{ key: 'upgrade', segments: [{ text: UPGRADE }] }] }
    const rescan = await io.state.rescan.read()
    const offer = allowInput(await io.state.brief.read(), rescan, await io.state.allow.read())
    mod.pane.emptyShown = true
    // Only the web's `scan it` starts a scan from the empty pane, so only there does the pane say one runs; Claude Code's is drawn as it was.
    const web = mod.session.host === 'web'
    const scanning = web && rescan.phase === 'scanning'
    const refresh = await io.state.refresh.read()
    const at = scanning ? rescan.progress : refresh.progress
    const where = at === undefined ? '' : progressLabel(at)
    const state = noGraphOf(d, refresh)
    const rows = emptyRows(state, offer, columns, web ? 'web' : undefined, scanning, rescan.phase === 'failed' ? rescan.reason : null, where)
    if (state === 'unreadable' && !offer && rescan.phase === 'idle' && !refresh.upgrade) {
      rows.push(...onMargin([bodyRow('retry', [button('retry:dashboard', 'Retry')])], tierOf(columns)))
    }
    return { kind: 'empty', rows }
  }
  const input = await currentInput(io, terminal)
  if (input === null) return { kind: 'empty', rows: [] }
  mod.pane.text = input.status.text
  return { kind: 'pane', key: v.inspect === null ? 'pane' : 'detail', input }
}

/**
 * The spinners of the pane about to be drawn. A line that says something is
 * on its way spins: drawn at the motion's frame (set here, so call it before
 * the rows are drawn), and while one shows the frames go on. Resolves to
 * that frame.
 */
export async function noteSpinners(io: Port, rows: readonly Row[]): Promise<number> {
  mod.motion.spinFrame = mod.session.disabled ? 0 : (await io.state.motion.read()).frame
  const seen = rows.some(row => row.segments.some(s => isBusy(s.text)))
  const now = await io.clock.now()
  if (seen && !mod.pane.busy) mod.pane.busySince = now
  mod.pane.busy = seen
  // Past its minute a line under way stands still: a redraw then starts no frames, or each would draw the next.
  if (mod.pane.busy && mod.motion.timer === null && now - mod.pane.busySince < BUSY_SPIN_MS) await startMotion(io, null)
  return mod.motion.spinFrame
}

/** `row` with its spinners turned to `frame`, the one the pane draws at (see {@link noteSpinners}, which also keeps the frames going while one shows). */
export function spunRow(row: Row, frame: number): Row {
  if (!row.segments.some(s => isBusy(s.text))) return row
  return { ...row, segments: row.segments.map(s => (isBusy(s.text) ? { ...s, text: spun(s.text, frame) } : s)) }
}

/** A segment no press, field or ground sets apart: plain text. */
const plain = (s: Segment): boolean => s.press === undefined && s.field === undefined

/**
 * The room each field of a row `columns` wide takes, by the field's index: a
 * field takes the blank cells laid out after it (`next` is the first
 * segment past them) and stops where the row's next drawn segment (a card's
 * frame) begins. Every host draws a field this wide.
 */
export function fieldRooms(segments: readonly Segment[], columns: number): Map<number, { room: number; next: number }> {
  const rooms = new Map<number, { room: number; next: number }>()
  let x = 0
  for (let i = 0; i < segments.length; i++) {
    const s = segments[i]!
    if (s.field === undefined) {
      x += s.hidden === true ? 0 : cells(s.text)
      continue
    }
    let next = i + 1
    while (next < segments.length && plain(segments[next]!) && segments[next]!.bg === undefined && /^ *$/.test(segments[next]!.text)) next++
    const trailing = segments.slice(next).reduce((n, t) => n + (t.hidden === true ? 0 : cells(t.text)), 0)
    const room = Math.max(1, columns - x - trailing)
    rooms.set(i, { room, next })
    x += room
    i = next - 1
  }
  return rooms
}
