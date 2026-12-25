/**
 * A row's colours resolved for the Claude Code pane: the keys its segments
 * name become the colours of an {@link InkSet}, once, before any element is
 * made. Pure.
 */
import { inkOf } from './inks'
import type { InkSet } from './inks'
import { HEADING, SECONDARY } from './palette'
import { pressLabel } from './rows'
import type { Row, Segment } from './types'

/** A segment ready to draw. `face` is what a pressable shows in the house colours: its words alone, as Claude Code draws its key and the colon before them. */
export type Inked = Segment & { face?: Segment }

/** `s` in the house colours: every text has a colour of the set, as the terminal's own may not read on a panel. */
function branded(s: Segment, set: 'dark' | 'light'): Inked {
  const { color, dim, bg, ...rest } = s
  const plain: Inked = { ...rest, color: inkOf(color ?? (dim ? SECONDARY : HEADING), set)!, ...(bg === undefined ? {} : { bg: inkOf(bg, set)! }) }
  if (s.press === undefined || s.hidden === true) return plain
  return { ...plain, face: { text: pressLabel(s), color: plain.color!, ...(s.bold === true ? { bold: true } : {}) } }
}

/** `s` in Claude Code's own colours: only a ground of the pane's own needs a theme key, and a stripe has none. */
function themed(s: Segment): Segment {
  if (s.bg === undefined) return s
  const { bg, ...rest } = s
  const ground = inkOf(bg, 'claude')
  return ground === undefined ? rest : { ...rest, bg: ground }
}

/** `row` with its segments' colours those of `set`. Its `tint` keeps its name: the drawing asks which row is marked. */
export const inkedRow = (row: Row, set: InkSet): Row => ({ ...row, segments: row.segments.map(s => (set === 'claude' ? themed(s) : branded(s, set))) })
