/**
 * The pane's Boundaries tab: a heat map of how much each boundary depends on
 * each other one, then each boundary's components and its dependencies in
 * and out.
 *
 * Pure, like the rest of the layout. The heat map is one hue: the accent, in
 * four steps from few dependencies to many, never a colour per boundary, so
 * the eye reads quantity and nothing else. Every surface can draw it as
 * glyphs (a shade from `░` to `█` in the accent, a faint `·` for none); its
 * rows carry `raster: 'heat'` and each cell a background step, so the
 * terminal draws the same grid as one `Raster` of solid cells instead. The
 * one other colour is `error`: a pair a declared policy forbids.
 *
 * Axes are abbreviated to one letter each (A, B, C, ...); the row labels and
 * the table below the map spell each letter out, so they are the legend.
 *
 * The map grows with the room it has: row labels are written out in full
 * once they fit, and when the pane has width and rows to spare each cell
 * scales up as a square, two glyphs wide for every row tall.
 */
import type { Dashboard } from '../../types'
import { ACCENT, boundaryColour, boundaryCounts, boundaryLabel, FAINT, HEADING, huesOf, NO_HUES, SELECTED_BG, STATUS_COLOURS } from './palette'
import type { Hues } from './palette'
import { HEAT_KEYS } from './raster'
import { blank, button, clip, segmentsWidth, wrapGroups } from './rows'
import { numberWidth, tableHead, tableRow, tableSpec } from './table'
import { SWATCH } from './chips'
import { cells, displayName, fit, grouped, padEnd, placeSegments, spaces } from './text'
import { placeText } from './paths'
import { atBody, bodyIndent, bodyLine, gutter, GUTTER, labelledRows, moreText } from './spacing'
import type { Fact } from './spacing'
import type { Row, Segment } from './types'
import type { TableSpec, Tier } from './table'
import { NOTE_ROOM, noteOf, windowedTable } from './cards'
import type { Arrangement, Block, Section } from './cards'
import { pairColumns, pairDiagram, pairTargetAt } from './diagram'
import type { Openable } from './views'
import { busy } from './motion'

export type BoundaryLine = {
  /** The axis letter. */
  code: string
  name: string
  label: string
  members: number
  /** Dependencies from other boundaries into this one, and from this one out to others. */
  in: number
  out: number
}

export type BoundariesInput = {
  boundaries: BoundaryLine[]
  /** `cells[from][to]`, edges from a component of one boundary to a component of another. */
  cells: number[][]
  /** `forbidden[from][to]`: a declared policy forbids the pair. */
  forbidden: boolean[][]
  edges: string
  /** More boundaries label components than the matrix holds (a hundred). */
  more: boolean
  /**
   * How many of the boundaries that label a component are declared and how
   * many inferred, from the dashboard rather than the axes, so a matrix cut
   * at its axes still counts them all; absent from a knossos that does not
   * count the inferred ones.
   */
  counts?: { declared: number; declaredMore: boolean; inferred: number; inferredMore: boolean }
}

/** Shades for a cell's share of the busiest cell, fewest first. */
export const SHADES = ['░', '▒', '▓', '█'] as const
/** The widest a row label grows (letter, space, name) while it is cut: past it the cells get the room. */
const LABEL_MAX = 20
/** The widest a row label is written out in full, when the map has the room. */
const LABEL_FULL = 40
/** The most rows one heat cell is tall: past it the map only stretches. */
export const HEAT_SCALE_MAX = 3
/** The narrowest a row label shrinks to before the cells narrow instead. */
const LABEL_MIN = 6
/** The corner above the row labels: rows depend on columns. */
const CORNER = 'from→to'

/** The axis letter of the boundary at `index`: A to Z, then a1, b1, ... (the matrix holds up to a hundred). */
export const axisCode = (index: number): string =>
  index < 26 ? String.fromCharCode(65 + index) : `${String.fromCharCode(97 + (index % 26))}${Math.floor(index / 26)}`

/** The Boundaries tab's view model, or null when the knossos that answered sends no matrix. */
export function boundariesInput(d: Dashboard): BoundariesInput | null {
  const m = d.boundary_matrix
  if (m === undefined) return null
  const hues = huesOf(d)
  const n = m.boundaries.length
  const forbidden = m.boundaries.map(() => m.boundaries.map(() => false))
  for (const [from, to] of m.forbidden) {
    if (forbidden[from] !== undefined && to < n) forbidden[from][to] = true
  }
  const at = (from: number, to: number) => m.cells[from]?.[to] ?? 0
  const counts = boundaryCounts(d)
  return {
    boundaries: m.boundaries.map((name, i) => ({
      code: axisCode(i),
      name,
      label: boundaryLabel(name, hues),
      members: m.members[i] ?? 0,
      in: m.boundaries.reduce((sum, _, from) => sum + (from === i ? 0 : at(from, i)), 0),
      out: m.boundaries.reduce((sum, _, to) => sum + (to === i ? 0 : at(i, to)), 0),
    })),
    cells: m.boundaries.map((_, from) => m.boundaries.map((__, to) => at(from, to))),
    forbidden,
    edges: `${grouped(m.edges)}${m.truncated ? '+' : ''}`,
    more: m.boundaries_truncated,
    ...(counts === null ? {} : { counts }),
  }
}

/**
 * How many boundaries the tab lists, as its title says it: `28 declared · 6
 * inferred`, `28 declared` when no inferred boundary labels a component,
 * and `34 boundaries` when none is declared. A figure its own list cut short
 * is a floor, `+`. From a knossos that does not count the inferred ones, the
 * axes, a floor when more boundaries label components than the matrix holds.
 */
export function boundaryCountText(input: BoundariesInput): string {
  const c = input.counts
  if (c === undefined) return `${input.boundaries.length}${input.more ? '+' : ''} boundaries`
  const figure = (n: number, more: boolean) => `${grouped(n)}${more ? '+' : ''}`
  if (c.declared === 0) return `${figure(c.inferred, c.inferredMore)} ${c.inferred === 1 && !c.inferredMore ? 'boundary' : 'boundaries'}`
  const declared = `${figure(c.declared, c.declaredMore)} declared`
  return c.inferred === 0 ? declared : `${declared} · ${figure(c.inferred, c.inferredMore)} inferred`
}

/** A Boundaries card's note: its count, then `rest` (`9,214 edges`) when the top edge beside `title` has room for both in `columns`; the count alone otherwise. */
function countNote(input: BoundariesInput, title: string, rest: string, columns: number): string {
  const count = boundaryCountText(input)
  const both = `${count} · ${rest}`
  return cells(title) + cells(both) + NOTE_ROOM <= columns ? both : count
}

/**
 * A cell's shade, 1 (fewest) to 4 (most), on a log scale of the busiest
 * cell, since a boundary's dependencies on itself outnumber the rest by
 * orders of magnitude; 0 for none.
 */
export function shade(value: number, max: number): number {
  if (value <= 0 || max <= 0) return 0
  return Math.min(SHADES.length, Math.max(1, Math.ceil((Math.log1p(value) / Math.log1p(max)) * SHADES.length)))
}

/**
 * How wide the row labels and each cell are at `columns`, and how many rows
 * each cell is tall. A cell is two glyphs and a one-cell gap, about square on
 * a terminal; at `scale` 2 or 3, while whole labels still fit, it is that
 * many rows tall and twice that many glyphs wide, so it stays square. Labels
 * are written out in full when they fit beside cells of one row; else they
 * stop at {@link LABEL_MAX}, then give way to {@link LABEL_MIN} and the cells
 * narrow to 2, then 1 (no gap at width 1).
 */
export function heatSpec(input: BoundariesInput, columns: number, scale = 1): { label: number; cell: number; rows: number } {
  const n = Math.max(1, input.boundaries.length)
  const full = Math.min(LABEL_FULL, Math.max(cells(CORNER), ...input.boundaries.map(b => cells(`${b.code} ${b.label}`))))
  const need = Math.min(LABEL_MAX, full)
  const room = (cell: number) => columns - GUTTER - 1 - n * cell
  for (let rows = Math.min(HEAT_SCALE_MAX, Math.max(1, scale)); rows >= 1; rows--) {
    if (room(rows * 2 + 1) >= full) return { label: full, cell: rows * 2 + 1, rows }
  }
  // Two cells and a gap: about square on a terminal's grid.
  if (room(3) >= need) return { label: need, cell: 3, rows: 1 }
  for (const cell of [3, 2, 1]) {
    if (room(cell) >= Math.min(LABEL_MIN, need)) return { label: Math.min(need, room(cell)), cell, rows: 1 }
  }
  return { label: Math.max(1, room(1)), cell: 1, rows: 1 }
}

/** `mark` in the middle of `width` cells. */
const centred = (mark: string, width: number): string => padEnd(spaces(Math.floor((width - cells(mark)) / 2)) + mark, width)

/** How a heat cell fills its grid cell on the terminal: seven eighths high, so stacked cells keep a hairline apart. */
const TILE = '▇'

/**
 * One row of one heat cell: its glyphs and the gap after it. On the
 * terminal's grid the cell is a solid tile in its step of the accent (or
 * `error` for a forbidden pair that is crossed); a cell several rows tall is
 * filled as background in every row but its first, so its rows join into
 * one square with no seam. An empty cell's mark sits on its middle row.
 */
function heatCell(value: number, max: number, forbidden: boolean, width: number, row = 0, rows = 1, marked = false): Segment[] {
  const glyphs = width > 1 ? width - 1 : 1
  const gap: Segment[] = width > 1 ? [{ text: ' ' }] : []
  const level = shade(value, max)
  // The cell the marker is on: a solid tile in the text colour, standing out of the accent's steps whatever its own.
  if (marked && level > 0) return [{ text: '█'.repeat(glyphs), color: HEADING, bold: true, cell: row === 0 ? { glyph: TILE, fg: HEADING } : { glyph: ' ', bg: HEADING } }, ...gap]
  if (level === 0) {
    if (row !== Math.floor((rows - 1) / 2)) return [{ text: spaces(glyphs) }, ...gap]
    const mark = forbidden ? { text: centred('×', glyphs), color: STATUS_COLOURS.alert } : { text: centred('·', glyphs), color: FAINT }
    return [mark, ...gap]
  }
  const glyph = SHADES[level - 1]!.repeat(glyphs)
  const colour = forbidden ? STATUS_COLOURS.alert : HEAT_KEYS[level - 1]!
  // The tile's top row is seven eighths high from the bottom: a hairline above it parts it from the cell over it; the rows under it are filled.
  const cell = row === 0 ? { glyph: TILE, fg: colour } : { glyph: ' ', bg: colour }
  // A forbidden pair that is crossed is a violation: the error colour, however many.
  if (forbidden) return [{ text: glyph, color: STATUS_COLOURS.alert, bold: true, cell }, ...gap]
  return [{ text: glyph, color: ACCENT, cell }, ...gap]
}

/**
 * The heat map: a header of axis letters, then each boundary's cells, each a
 * `raster: 'heat'` row (`scale` rows per boundary when the room allows; its
 * label on the middle one). A boundary's letter carries its colour, so the
 * map ties to the other tabs; its name and the cells stay out of it.
 */
export function heatRows(input: BoundariesInput, columns: number, hues: Hues = NO_HUES, scale = 1, marked: HeatCell | null = null): Row[] {
  const spec = heatSpec(input, columns, scale)
  const max = Math.max(0, ...input.cells.flat())
  const head: Segment[] = [bodyIndent(), { text: padEnd(fit(CORNER, spec.label), spec.label) + ' ', dim: true }]
  // The marked cell's column letter and row label stand on the marked row's tint, so the eye finds its cross.
  const on = (seg: Segment, yes: boolean): Segment => (yes ? { ...seg, bg: SELECTED_BG } : seg)
  input.boundaries.forEach((b, i) => {
    const width = spec.cell > 1 ? spec.cell - 1 : 1
    head.push(on({ text: centred(b.code, width), color: HEADING, bold: true }, marked?.to === i), ...(spec.cell > 1 ? [{ text: ' ' }] : []))
  })
  const rows: Row[] = [{ key: 'heat-head', raster: 'heat', segments: head.filter(s => s.text !== '') }]
  const middle = Math.floor((spec.rows - 1) / 2)
  input.boundaries.forEach((b, from) => {
    for (let r = 0; r < spec.rows; r++) {
      const named = r === middle
      const segments: Segment[] = named
        ? [
            // The boundary's colour on a swatch in the gutter, where a row's mark stands; its letter and name in the text tones at the body.
            ...gutter(false, { text: SWATCH, color: boundaryColour(b.name, hues) ?? FAINT }),
            on({ text: b.code, color: HEADING, bold: true }, marked?.from === from),
            on({ text: padEnd(fit(` ${b.label}`, spec.label - cells(b.code)), spec.label - cells(b.code)) }, marked?.from === from),
            { text: ' ' },
          ]
        : [bodyIndent(spec.label + 1)]
      input.boundaries.forEach((_, to) => {
        const on = marked !== null && marked.from === from && marked.to === to
        segments.push(...heatCell(input.cells[from]?.[to] ?? 0, max, input.forbidden[from]?.[to] ?? false, spec.cell, r, spec.rows, on))
      })
      // The named row keeps the boundary's key at every scale; the rows around it are numbered.
      rows.push({ key: named ? `heat-${from}` : `heat-${from}-${r}`, raster: 'heat', segments: segments.filter(s => s.text !== '') })
    }
  })
  return rows
}

/**
 * The key under the map: the four steps, none, then the forbidden marks. Part
 * of the grid, so on the terminal its swatches are the same solid cells.
 */
function legendRows(input: BoundariesInput, columns: number): Row[] {
  const crossed = input.forbidden.some((row, from) => row.some((f, to) => f && (input.cells[from]?.[to] ?? 0) > 0))
  const steps: Segment[] = SHADES.map((s, i) => ({ text: s.repeat(2), color: ACCENT, cell: { glyph: TILE, fg: HEAT_KEYS[i]! } }))
  const groups: Segment[][] = [
    [{ text: 'fewer ', dim: true }, ...steps, { text: ' more edges', dim: true }],
    [{ text: '·', color: FAINT }, { text: ' none', dim: true }],
    [{ text: '×', color: STATUS_COLOURS.alert }, { text: ' forbidden', dim: true }],
  ]
  if (crossed) groups.push([{ text: SHADES[3].repeat(2), color: STATUS_COLOURS.alert, cell: { glyph: TILE, fg: STATUS_COLOURS.alert } }, { text: ' forbidden, crossed', dim: true }])
  return wrapGroups('heat-legend', groups, columns, 3, GUTTER).map(row => ({ ...row, raster: 'heat' }))
}

/** How the per-boundary table fits `columns`, and the names it lists. */
function perBoundarySpec(input: BoundariesInput, columns: number, tier: Tier): { spec: TableSpec; names: string[] } {
  const widths = PER_TITLES.map((t, i) => numberWidth(t, input.boundaries.map(b => perValues(b)[i] ?? 0), tier))
  const names = input.boundaries.map(b => `${b.code} ${b.label}`)
  return { spec: tableSpec(columns, names, [], widths, undefined, { tier }), names }
}

const PER_TITLES = ['comps', 'in', 'out']
const perValues = (b: BoundaryLine) => [b.members, b.in, b.out]

/** Each boundary on its own row, pressable: its letter and name, a bar of its components, then components, in and out; `limit` of them around the marked one. */
function perBoundaryRows(input: BoundariesInput, selected: number, columns: number, limit: number, tier: Tier, hues: Hues, lit: ReadonlySet<string> = new Set(), scrolled?: number): { rows: Row[]; window: { start: number; shown: number; length: number } } {
  const { spec, names } = perBoundarySpec(input, columns, tier)
  const max = Math.max(0, ...input.boundaries.map(b => b.members))
  return windowedTable('bounds-window', input.boundaries, { columns, limit, local: selected, scrolled, walk: 0 }, (shown, start) => [
    tableHead('bounds-cols', spec, { name: 'boundary', boundary: '', numbers: PER_TITLES }),
    ...shown.map((b, n) =>
      tableRow(`bounds-${start + n}`, { name: names[start + n]!, boundary: b.name, values: perValues(b), max, selected: start + n === selected, press: `row:${start + n}`, lit: lit.has(`boundary:${b.name}`) }, spec, hues),
    ),
  ])
}

/**
 * The boundaries the marker walks. There is nothing to open: marking one
 * spells out what it depends on and what depends on it under the table. `c`
 * copies its name, and "Ask Claude" asks what its dependencies are for.
 */
export function boundariesList(input: BoundariesInput | null): Openable[] {
  return (input?.boundaries ?? []).map(b => ({
    name: b.label,
    canonical: b.name,
    inert: true,
    copy: b.name,
    ask: `Using the Knossos graph, what does the boundary ${b.name} depend on, what depends on it, and which of those dependencies would a cleaner design remove?`,
  }))
}

/** One cell of the heat map: the boundary its row runs from and the one its column runs to, by index. */
export type HeatCell = { from: number; to: number }

/**
 * The cell the marker is on: the marked boundary's row, and the column of
 * `target` when the marked boundary depends on it, else of what it depends
 * on most. Null when it depends on no other boundary.
 */
export function markedCell(input: BoundariesInput | null, marked: number, target?: string | null): HeatCell | null {
  if (input === null || input.boundaries[marked] === undefined) return null
  const links = linksOf(input, marked, 'out')
  const chosen = links.find(l => l.line.name === target) ?? links[0]
  return chosen === undefined ? null : { from: marked, to: input.boundaries.indexOf(chosen.line) }
}

/** The boundary after `target` among what the marked one depends on, most dependencies first, wrapping round: what `l` moves the cell to. */
export function nextTarget(input: BoundariesInput | null, marked: number, target?: string | null): string | null {
  if (input === null) return null
  const links = linksOf(input, marked, 'out')
  if (links.length === 0) return null
  // No target, or one it no longer depends on, is the cell on what it depends on most: the next is the one after that.
  const at = Math.max(0, links.findIndex(l => l.line.name === target))
  return links[(at + 1) % links.length]!.line.name
}

/** The other boundaries `index` reaches (`out`) or is reached from (`in`), most dependencies first. */
function linksOf(input: BoundariesInput, index: number, way: 'in' | 'out'): { line: BoundaryLine; count: number; forbidden: boolean }[] {
  return input.boundaries
    .map((line, other) => {
      const [from, to] = way === 'out' ? [index, other] : [other, index]
      return { line, count: input.cells[from]?.[to] ?? 0, forbidden: input.forbidden[from]?.[to] ?? false }
    })
    .filter((link, other) => other !== index && link.count > 0)
    .sort((a, b) => b.count - a.count || a.line.label.localeCompare(b.line.label))
}

/**
 * The marked boundary spelled out: what it depends on and what depends on
 * it, each other boundary in its colour with its count, and the boundaries a
 * policy forbids it to depend on. A crossed forbidden pair is in `error`.
 */
function focusSection(input: BoundariesInput, index: number, columns: number, hues: Hues, cell: HeatCell | null = null): Section | null {
  const b = input.boundaries[index]
  if (b === undefined) return null
  const linked = (way: 'in' | 'out'): Segment[][] => {
    const links = linksOf(input, index, way)
    if (links.length === 0) return [[{ text: 'nothing outside itself', dim: true }]]
    return links.map(l => {
      const to = input.boundaries.indexOf(l.line)
      // What it depends on: each a press that moves the cell there, the one the cell is on tinted.
      const on = way === 'out' && cell !== null && cell.to === to
      const swatch: Segment = { text: `${SWATCH} `, color: boundaryColour(l.line.name, hues) ?? FAINT }
      const name: Segment = way === 'out' ? button(`cell:${to}`, l.line.label) : { text: l.line.label }
      const count: Segment = { text: ` ${grouped(l.count)}`, ...(l.forbidden ? { color: STATUS_COLOURS.alert } : { dim: true }) }
      return on ? [{ ...swatch, bg: SELECTED_BG }, { ...name, bg: SELECTED_BG }, { ...count, bg: SELECTED_BG }] : [swatch, name, count]
    })
  }
  const forbidden = input.boundaries.filter((_, to) => to !== index && (input.forbidden[index]?.[to] ?? false))
  // Each a labelled fact, its boundaries wrapped under its value column: at most FOCUS_ROWS rows, the rest counted, so with many boundaries the cell's card stays in view.
  const fact = (key: string, label: string, groups: Segment[][]): Fact => ({
    key,
    label,
    lines: width => {
      for (let shown = groups.length; shown >= 0; shown--) {
        const rest = groups.length - shown
        const rows = wrapGroups(key, [...groups.slice(0, shown), ...(rest === 0 ? [] : [[{ text: moreText(rest), dim: true }]])], width, 2)
        if (rows.length <= FOCUS_ROWS || shown === 0) return rows.map(r => r.segments)
      }
      return []
    },
  })
  return {
    key: 'focus',
    named: true,
    title: `${b.code} ${b.label}`,
    note: [{ text: SWATCH, color: boundaryColour(b.name, hues) ?? FAINT }, { text: ' ' }, { text: grouped(b.members), color: HEADING }, { text: ` ${b.members === 1 ? 'component' : 'components'}`, dim: true }],
    body: labelledRows(
      [
        fact('focus-out', 'depends on', linked('out')),
        fact('focus-in', 'used by', linked('in')),
        ...(forbidden.length === 0 ? [] : [fact('focus-forbidden', 'may not use', forbidden.map(f => [{ text: '× ', color: STATUS_COLOURS.alert }, { text: f.label, dim: true }]))]),
      ],
      columns,
    ),
  }
}

/** The most rows each line of the marked boundary takes. */
const FOCUS_ROWS = 3

/** The fewest boundaries the per-boundary table lists, however short the pane. */
const PER_MIN = 5

/** The most boundaries the heat map draws: past it the tab lists them, as a map that size cannot be read. */
export const HEAT_MAX = 12

/** The most boundaries the pane asks the dashboard for, the core's own cap: past {@link HEAT_MAX} the tab lists them. */
export const BOUNDARY_AXES = 100

/** The heat map as a card: the map (each cell `scale` rows tall when it fits), and its key when `legend`; null without a map to draw. */
export function heatSection(input: BoundariesInput | null, columns: number, hues: Hues = NO_HUES, legend = true, scale = 1, marked: HeatCell | null = null): Section | null {
  if (input === null || input.boundaries.length === 0) return null
  const title = legend ? 'Boundaries' : 'Boundary map'
  const note = countNote(input, title, `${input.edges} edges`, columns)
  return { key: legend ? 'bounds' : 'map', title, note: noteOf(note), body: [...heatRows(input, columns, hues, scale, marked), ...(legend ? legendRows(input, columns) : [])] }
}

/**
 * Where a pair's two sides are declared, as the pane says a place: the
 * source's under the source from the body, cut from its front to the cells
 * before the target's column (`at`), and the target's under the target.
 */
function placesRow(key: string, places: { source: string; target: string }, at: number, columns: number): Row {
  const first = Math.max(1, at - GUTTER - 1)
  const from = placeSegments(places.source, first)
  // A card too narrow to hold the target's column past the source's keeps the row inside its edge all the same.
  return { key, segments: clip(atBody([...from, { text: spaces(at - GUTTER - segmentsWidth(from)) }, ...placeSegments(places.target, Math.max(1, columns - at))]), columns) }
}

/**
 * One cell spelled out, as the pane last read it: loading, the couplings it
 * holds (each a source and a target component, short names and full, and
 * its edges), or nothing when knossos did not answer.
 */
/** One side of a coupling as the answer names it. */
type Side = { name: string; canonical_name: string; kind: string; path?: string | null; line?: number | null }

export type CouplingView = {
  phase: 'loading' | 'done' | 'silent'
  edges: number | null
  truncated: boolean
  /** `places`: where the two sides are declared (`checkout/views.py:12`, `?` for a side that does not say), null when neither says. */
  items: { source: string; target: string; sourceCanonical: string; targetCanonical: string; edges: number; places: { source: string; target: string } | null }[]
}

/**
 * The marked cell spelled out: `A → B` in the title, how many dependencies
 * run that way, and the component pairs that make up the most of them
 * (`source → target`, with their edges), most first.
 */
export function couplingSection(input: BoundariesInput, cell: HeatCell, view: CouplingView | null, columns: number, hues: Hues = NO_HUES): Section | null {
  const from = input.boundaries[cell.from]
  const to = input.boundaries[cell.to]
  if (from === undefined || to === undefined) return null
  const count = view?.phase === 'done' && view.edges !== null ? view.edges : (input.cells[cell.from]?.[cell.to] ?? 0)
  const forbidden = input.forbidden[cell.from]?.[cell.to] ?? false
  const note: Segment[] = [
    { text: `${grouped(count)}${view?.truncated === true ? '+' : ''}`, color: forbidden ? STATUS_COLOURS.alert : HEADING },
    { text: count === 1 ? ' edge' : ' edges', dim: true },
    ...(forbidden ? [{ text: ' · forbidden', color: STATUS_COLOURS.alert }] : []),
  ]
  const title = `${from.label} → ${to.label}`
  // The two boundaries drawn, the dependencies between them on the arrow; under them the component pairs behind it.
  const node = (b: BoundaryLine) => ({ key: b.name, label: b.label, ...(boundaryColour(b.name, hues) === undefined ? {} : { color: boundaryColour(b.name, hues)! }) })
  const said = `${grouped(count)}${view?.truncated === true ? '+' : ''} ${count === 1 ? 'edge' : 'edges'}`
  // The two boxes at the body, so they line up with the pairs listed under them.
  // The two boxes on the card's margin, as every diagram starts; the pairs under them at the body.
  const body: Row[] = pairDiagram(node(from), node(to), said, columns, forbidden, 'coupling-pair').rows
  // A line that says how the pairs stand runs on under the boxes; the pairs listed are another kind of block, after a blank row.
  if (view?.phase === 'done' && view.items.length > 0) body.push(blank('coupling-gap'))
  if (view === null || view.phase === 'loading') body.push(bodyLine('coupling-loading', busy('reading the couplings…'), columns))
  else if (view.phase === 'silent') body.push(bodyLine('coupling-silent', 'knossos did not say which components; press l to try another cell', columns))
  else if (view.items.length === 0) body.push(bodyLine('coupling-none', 'no component pair listed', columns))
  else {
    // Each pair, then under it where its two sides are declared, so two of one name can be told apart: each place under its own side.
    const items = view.items.map(i => ({ source: i.source, target: i.target, edges: grouped(i.edges) }))
    const at = pairTargetAt(items, columns, GUTTER)
    body.push(...pairColumns(items, columns, {}, {}, GUTTER, 'coupling').flatMap((pair, n) => {
      const places = view.items[n]!.places
      return places === null ? [pair] : [pair, placesRow(`coupling-place-${n}`, places, at, columns)]
    }))
  }
  return { key: 'coupling', named: true, title, note, body }
}

/**
 * The couplings answer as the card draws it, most edges first: each side by
 * the name the rest of the pane gives it ({@link displayName}: a method by
 * its class and name, anything else by its own name), never by the record id
 * an enricher may give it, which is kept for lookups; null before anything
 * was asked.
 */
export function couplingView(state: { phase: 'loading' | 'done'; answer: { status: string; edges: number; truncated: boolean; couplings: { source: Side; target: Side; edges: number }[] } | null } | null): CouplingView | null {
  if (state === null) return null
  if (state.phase === 'loading') return { phase: 'loading', edges: null, truncated: false, items: [] }
  const answer = state.answer
  if (answer === null || answer.status !== 'ok') return { phase: 'silent', edges: null, truncated: false, items: [] }
  return {
    phase: 'done',
    edges: answer.edges,
    truncated: answer.truncated,
    items: answer.couplings.map(c => ({
      source: displayName(c.source),
      target: displayName(c.target),
      sourceCanonical: c.source.canonical_name,
      targetCanonical: c.target.canonical_name,
      edges: c.edges,
      places: [c.source, c.target].some(side => (side.path ?? null) !== null) ? { source: placeText(c.source.path ?? null, c.source.line ?? null) || '?', target: placeText(c.target.path ?? null, c.target.line ?? null) || '?' } : null,
    })),
  }
}

/**
 * The heat map as a block that grows late (unless `grows` is false: the
 * Overview's small map stays small): with rows to spare once the lists have
 * theirs, each cell scales up a step (two rows, then three).
 */
export function heatBlock(input: BoundariesInput | null, hues: Hues, legend: boolean, grows = true, marked: HeatCell | null = null): Block {
  const key = legend ? 'bounds' : 'map'
  if (!grows) return { key, make: columns => heatSection(input, columns, hues, legend, 1, marked) }
  return { key, grow: { length: HEAT_SCALE_MAX - 1, min: 0, late: true }, make: (columns, limit) => heatSection(input, columns, hues, legend, 1 + limit, marked) }
}

/**
 * The Boundaries tab: the heat map with its key, the per-boundary table, the
 * marked boundary spelled out, and the cell the marker is on (its row the
 * marked boundary, its column `target`, else what it depends on most)
 * spelled out as the component pairs behind it. Wide, two rows of two equal
 * columns: the map beside the table, the marked boundary beside its cell.
 * Past {@link HEAT_MAX} boundaries there is no map: the table lists them all,
 * the marked boundary and its cell beside it.
 */
export function boundariesArrangement(input: BoundariesInput | null, tier: Tier, hues: Hues = NO_HUES, selected = 0, target: string | null = null, couplings: CouplingView | null = null, lit: ReadonlySet<string> = new Set()): Arrangement {
  const said = (text: string): Block => ({ key: 'bounds', make: columns => ({ key: 'bounds', title: 'Boundaries', body: [bodyLine('bounds-none', text, columns)] }) })
  if (input === null) return { left: [said('This knossos sends no boundary map; update it.')] }
  if (input.boundaries.length === 0) return { left: [said('no boundary labels a component')] }
  const marked = Math.min(Math.max(0, selected), input.boundaries.length - 1)
  const cell = markedCell(input, marked, target)
  const heat = heatBlock(input, hues, true, true, cell)
  const listed = input.boundaries.length > HEAT_MAX
  // Without the map, the table's note carries what the map's would.
  const note = (columns: number) => (listed ? countNote(input, 'Boundaries', `${input.edges} edges across`, columns) : 'edges across')
  const per: Block = {
    key: 'bounds-list',
    grow: { length: input.boundaries.length, min: PER_MIN },
    make: (columns, limit, scrolled) => {
      const { rows, window } = perBoundaryRows(input, marked, columns, limit, tier, hues, lit, scrolled)
      return { key: 'bounds-list', title: listed ? 'Boundaries' : 'Per boundary', note: noteOf(note(columns)), body: rows, window }
    },
  }
  const focus: Block = { key: 'focus', make: columns => focusSection(input, marked, columns, hues, cell) }
  const coupling: Block[] = cell === null ? [] : [{ key: 'coupling', make: columns => couplingSection(input, cell, couplings, columns, hues) }]
  // Past the map's size, the list first: the table beside the marked boundary and its cell.
  if (listed) return { left: [per], right: [focus, ...coupling], split: 0.5 }
  // Wide, a fixed grid: the map beside the table, then the marked boundary beside its cell, each row's cards equally tall.
  return { left: [heat], right: [per, focus, ...coupling], rows: [[heat, per], [focus, ...coupling]], split: 0.5 }
}
