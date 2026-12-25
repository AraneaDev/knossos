/**
 * The stat tiles across the top of the Overview: one figure per tile with
 * its label over it, the figure in the text colour unless it deviates
 * (cycles and diagnostics in `warning`, policy violations in `error`, drifted
 * files in the accent), how it moved since the previous snapshot beside it
 * (`+3`), and a sparkline in the accent inside the tile when it has room and
 * the series moves over five points or more.
 *
 * Pure. Medium and wide, each tile is a filled block with a coloured edge,
 * spread evenly across the pane; when they do not fit on
 * one line they wrap onto as few as hold them, the same number on each.
 * Narrow, they collapse to a summary line (`9,008 components  2 cycles ...`),
 * wrapped.
 */
import type { Block, Section } from './cards'
import { ACCENT, CARD_BG, FLASH_BG, HEADING, STATUS_COLOURS, TITLE } from './palette'
import { segmentsWidth, tinted, wrapGroups } from './rows'
import { cells, padEnd, spaces } from './text'
import type { Row, Segment } from './types'
import type { Tier } from './table'
import { sparkline } from './sparkline'
import { signed } from './marks'

/** How a figure deviates: drawn in that colour; plain when absent. */
export type StatTone = 'warn' | 'alert' | 'accent'

/**
 * One tile: its figure, its label, how it deviates, the series its trend is
 * drawn from, and the press its label carries (the drifted files' list).
 * `delta` is how the figure moved since the previous snapshot; `worse` says
 * the figure is a status (cycles, dead code, diagnostics), so a rise is drawn
 * in its warning colour and a fall in its success colour; a figure that is
 * not a status keeps its delta dim. `hue` colours the edge while it has
 * no tone. `note` is a second figure, dim after the figure and its delta
 * (`28 +6 inferred`): shown where it fits, the first thing to go when the
 * tiles are short of room, before they wrap or cut.
 */
/** `lit` while the latest scan has just moved the figure: drawn on the flash ground for a moment. */
export type Stat = { key: string; label: string; value: string; hue?: string; tone?: StatTone; trend?: number[]; press?: string; delta?: number; worse?: 'up'; lit?: true; note?: string }

/** A trend is drawn only with this many points, and only when it moves. */
export const TREND_MIN_POINTS = 5
/** The most points a tile's sparkline draws, the newest. */
const TREND_MAX_POINTS = 20
/** The bare cells between two tiles. */
const DIVIDER = 2
/** The cells a tile's text stands in from its edge, and what it keeps free at its right. */
const PAD = 3
const PAD_END = 1

/** Whether a series is worth drawing: long enough, and not flat. */
export const moves = (values: number[] | undefined): values is number[] =>
  values !== undefined && values.length >= TREND_MIN_POINTS && Math.min(...values) !== Math.max(...values)

const toneInk = (tone: StatTone): string => (tone === 'accent' ? ACCENT : STATUS_COLOURS[tone])

/** A tile's figure as a segment: bold, in its tone's colour, else the text colour. */
function figure(stat: Stat): Segment {
  return { text: stat.value, bold: true, color: stat.tone === undefined ? HEADING : toneInk(stat.tone), ...(stat.lit === true ? { bg: FLASH_BG } : {}) }
}

/** A tile's label: dim, or a pressable when it lists something. */
function label(stat: Stat, width: number, words = stat.label): Segment {
  return stat.press === undefined ? { text: padEnd(words, width), dim: true } : { text: words, dim: true, press: { id: stat.press, label: stat.label } }
}

/**
 * How a figure moved since the previous snapshot, as a signed number:
 * `+3`, `−2`, or `±0`. Coloured only for a status (see {@link Stat}); empty
 * when the dashboard says nothing.
 */
export function deltaSegment(stat: Pick<Stat, 'delta' | 'worse'>): Segment | null {
  const d = stat.delta
  if (d === undefined) return null
  const text = signed(d)
  if (d === 0 || stat.worse !== 'up') return { text, dim: true }
  return { text, color: d > 0 ? STATUS_COLOURS.warn : STATUS_COLOURS.ok }
}

/** A figure and its delta, a space apart. */
function figureWidth(stat: Stat): number {
  const delta = deltaSegment(stat)
  return cells(stat.value) + (delta === null ? 0 : 1 + cells(delta.text))
}

/** The cells a tile's note takes after its figure and delta, a space before it; none without one. */
const noteWidth = (stat: Stat): number => (stat.note === undefined ? 0 : 1 + cells(stat.note))

/** The fewest cells a tile needs: its label, or its figure with its delta (and its note, `noted`). */
const need = (stat: Stat, noted = false): number => PAD + PAD_END + Math.max(cells(stat.label), figureWidth(stat) + (noted ? noteWidth(stat) : 0))

/**
 * How many tiles go on each line of a band `inner` wide, and how wide each
 * slot is. All on one line when every tile fits at its own width, the room
 * left shared out evenly; else as few lines as hold them with the same
 * number on each (the last may hold fewer), every slot as wide as the
 * widest tile so the lines' rules stand in columns.
 */
export function tileSlots(stats: Stat[], inner: number): { per: number; widths: number[] } {
  const n = stats.length
  // With their notes when every tile still fits on one line; else the notes go first, and each shows only where its slot has room.
  const noted = stats.map(s => need(s, true))
  const ownNoted = noted.reduce((a, b) => a + b, 0) + (n - 1) * DIVIDER
  if (ownNoted <= inner) return { per: n, widths: share(noted, inner - ownNoted) }
  const needs = stats.map(s => need(s))
  const own = needs.reduce((a, b) => a + b, 0) + (n - 1) * DIVIDER
  if (own <= inner) return { per: n, widths: share(needs, inner - own) }
  const widest = Math.max(...needs)
  for (let lines = 2; lines <= n; lines++) {
    const per = Math.ceil(n / lines)
    if (per * widest + (per - 1) * DIVIDER <= inner) return { per, widths: share(Array.from({ length: per }, () => widest), inner - per * widest - (per - 1) * DIVIDER) }
  }
  return { per: 1, widths: [Math.max(1, inner)] }
}

/** `widths` with `extra` cells shared out evenly, the first ones taking the remainder. */
function share(widths: number[], extra: number): number[] {
  const each = Math.floor(Math.max(0, extra) / widths.length)
  const rest = Math.max(0, extra) - each * widths.length
  return widths.map((w, i) => w + each + (i < rest ? 1 : 0))
}

/** A tile's figure line: the figure and its delta, its note when the slot has room for it, then its trend against the slot's right edge when there is room for five points. */
function figureLine(stat: Stat, width: number): Segment[] {
  const delta = deltaSegment(stat)
  const noted = stat.note !== undefined && figureWidth(stat) + noteWidth(stat) <= width
  const lead: Segment[] = [figure(stat), ...(delta === null ? [] : [{ text: ' ' }, delta]), ...(noted ? [{ text: ' ' }, { text: stat.note!, dim: true }] : [])]
  const used = figureWidth(stat) + (noted ? noteWidth(stat) : 0)
  const room = width - used - 1
  if (!moves(stat.trend) || room < TREND_MIN_POINTS) return [...lead, { text: spaces(width - used) }]
  const glyphs = sparkline(stat.trend.slice(-Math.min(TREND_MAX_POINTS, room)))
  return [...lead, { text: spaces(width - used - cells(glyphs)) }, { text: glyphs, color: ACCENT }]
}

/** One row of a tile `width` wide on the panel's ground, its edge in the tile's colour. */
function tileRow(stat: Stat, segments: Segment[], width: number): Segment[] {
  const edge = stat.tone === undefined ? (stat.hue ?? TITLE) : toneInk(stat.tone)
  const used = PAD + segmentsWidth(segments)
  return tinted([{ text: '▎', color: edge }, { text: spaces(PAD - 1) }, ...segments, ...(used < width ? [{ text: spaces(width - used) }] : [])], CARD_BG)
}

/**
 * The tiles `width` wide: each a filled block with its label over its
 * figure, {@link DIVIDER} cells apart, and a blank row between two lines of
 * them. With `air`, each has a blank row of its own ground around and between
 * the two.
 */
function bandRows(stats: Stat[], width: number, air: boolean): Row[] {
  const { per, widths } = tileSlots(stats, width)
  const rows: Row[] = []
  for (let start = 0, line = 0; start < stats.length; start += per, line++) {
    const tiles = stats.slice(start, start + per)
    if (line > 0) rows.push({ key: `tiles-gap-${line}`, segments: [{ text: spaces(width) }] })
    const row = (name: string, draw: (stat: Stat, room: number) => Segment[]): Row => {
      const segments = tiles.flatMap((stat, i) => [...(i === 0 ? [] : [{ text: spaces(DIVIDER) }]), ...tileRow(stat, draw(stat, widths[i]! - PAD - PAD_END), widths[i]!)])
      const used = segmentsWidth(segments)
      return { key: `tiles-${line}-${name}`, segments: used < width ? [...segments, { text: spaces(width - used) }] : segments }
    }
    const gap = (name: string): Row[] => (air ? [row(name, () => [])] : [])
    rows.push(...gap('above'), row('label', (stat, room) => [label(stat, room, stat.label.toUpperCase())]), ...gap('between'), row('value', figureLine), ...gap('below'))
  }
  return rows
}

/** The narrow summary line: each figure, then its label and its note (when the line has room for it), wrapped. */
function lineRows(stats: Stat[], width: number): Row[] {
  const groups = stats
    .map((s): Segment[] => {
      const delta = deltaSegment(s)
      const head: Segment[] = [figure(s), { text: ' ' }, label(s, cells(s.label)), ...(delta === null ? [] : [{ text: ' ' }, delta])]
      const used = head.reduce((n, seg) => n + cells(seg.text), 0)
      const note: Segment[] = s.note !== undefined && used + noteWidth(s) <= width ? [{ text: ` ${s.note}`, dim: true }] : []
      return [...head, ...note, ...(moves(s.trend) ? [{ text: ` ${sparkline(s.trend.slice(-8))}`, color: ACCENT }] : [])]
    })
  return wrapGroups('tiles-line', groups, width, 3, 0)
}

/** The tiles at `width` for `tier`: filled blocks, with `air` where there is room to spare, or the summary line when narrow. */
export function tileRows(stats: Stat[], width: number, tier: Tier, air = false): Row[] {
  if (stats.length === 0) return []
  return tier === 'narrow' ? lineRows(stats, width) : bandRows(stats, width, air)
}

/** The tiles as a block across the pane: drawn bare, since each tile is a panel of its own. Null with no figures to show. */
export function tilesBlock(stats: Stat[], tier: Tier): Block {
  return {
    key: 'tiles',
    // `inner` is the width between the pane's margins.
    make: (inner): Section | null => {
      const rows = tileRows(stats, inner, tier)
      return rows.length === 0 ? null : { key: 'tiles', title: '', bare: true, body: rows, roomy: tileRows(stats, inner, tier, true) }
    },
  }
}
