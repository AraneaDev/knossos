/**
 * Cards, the two-column grid and lists sized to the pane's height. Pure:
 * sections in, rows out, every row exactly as wide as the card it is in.
 *
 * Every section of the pane is a card, one style at every {@link Tier}:
 * the title in violet capitals (with the section's note, its count or
 * standing, at the right edge), a blank row above and below it, and the rows
 * under it; both stand on the pane's margin (two cells, one when narrow: see
 * `spacing.ts`), so the marker and a row's mark fall in the gutter after it
 * at every tier. Never two blank rows run.
 *
 * A card of text, facts or bars is a panel: a filled ground with a coloured
 * edge in the marker's cell. A list stands on the bare ground, every second
 * row striped. A diff (the engine's own element, which paints
 * its backgrounds to the edge) is drawn as it comes.
 *
 * Lists grow with the height the pane has: each card that holds one says how
 * long it is and the fewest rows it shows, and {@link fitBlocks} hands out
 * the rows left after the rest, one row at a time to each list in turn. A
 * list cut short shows the rows around the marker and an `n more ↓` line.
 */
import { CARD_BG, HEADING, STATUS_COLOURS, STRIPE_BG, TITLE } from './palette'
import type { Tone } from './palette'
import { clip, rowsHeight, rowWidth, segmentsWidth, tinted } from './rows'
import { tierOf } from './table'
import { cells, fit, spaces } from './text'
import { blankRow, bodyIndent, bodyLine, GRID_GAP, gutter, MARGIN, marginOf, trimBlanks } from './spacing'
import type { ListSpan, Row, Segment } from './types'
import type { Tier } from './table'
import { CARD_ICON } from './marks'

/**
 * One card: its title (and a dim subtitle beside it), a note against the
 * right edge, and its rows. A `bare` section is drawn without a card: its
 * rows alone on the margin (the stat tiles, which draw their own frames). `glyph` is the
 * small mark before the title, when not the one its kind has ({@link GLYPHS}).
 * A section with no rows and an `empty` word collapses to one line: its title
 * and its note (or, without one, that word) set into a rule
 * (`── ! Policy violations ───── ✓ 0 ──`), at every tier.
 */
export type Section = {
  key: string
  title: string
  subtitle?: string
  note?: Segment[]
  body: Row[]
  bare?: true
  glyph?: string
  empty?: string
  /** The title is a name: it stays as it is written. */
  named?: true
  /** A list, on the bare ground, in a card whose key is a panel's elsewhere. */
  listed?: true
  /** How what a panel says stands: its edge has that colour. */
  tone?: Tone
  /** What a `bare` section draws instead of its body where there is room to spare. */
  roomy?: Row[]
  /** The window of the list the card shows, for the wheel to scroll: its first item, how many show, how many there are. */
  window?: { start: number; shown: number; length: number }
}

/**
 * The mark before each kind of card's title, drawn dim: one glyph per kind
 * of thing a card lists, the same on every tab, so a card reads by its shape
 * before its words. Every glyph is one cell wide.
 */
export const GLYPHS: Readonly<Record<string, string>> = CARD_ICON

/** The cells a card's top edge spends on its frame, glyph and gaps beside the title and the note. */
export const NOTE_ROOM = 12

/** The columns between two cards' own widths side by side: each brings its margin, which makes the {@link GRID_GAP} between their rules. */
const COLUMN_GAP = GRID_GAP - 2 * MARGIN
/** The fewest cells a title is cut to so that its card's note still shows. */
const TITLE_MIN = 10
/** Lines a pane is assumed to have when its surface does not say. */
export const DEFAULT_ROWS = 40

/** The columns a card `width` wide leaves its rows at `tier`: its margin, either side. */
export const cardInner = (width: number, tier: Tier): number => Math.max(1, width - 2 * marginOf(tier))

/** The two columns of the wide grid: the left one (`split` of the width, half by default), then the right one, their rules {@link GRID_GAP} apart. */
export function gridColumns(width: number, split = 0.5): [number, number] {
  const left = Math.floor((width - COLUMN_GAP) * split)
  return [left, width - COLUMN_GAP - left]
}

/**
 * A note as segments: what most cards say against their right edge. Its
 * figures are drawn at full contrast and the words around them dim, so a
 * note reads by its numbers.
 */
export const noteOf = (text: string): Segment[] => figures(text)

/** `text` split into its figures (`7,878`, `50+`), in the text colour, and the dim words between them. */
export function figures(text: string): Segment[] {
  if (text === '') return []
  return text
    .split(/(\d[\d,]*\+?)/)
    .filter(part => part !== '')
    .map(part => (/^\d/.test(part) ? { text: part, color: HEADING } : { text: part, dim: true }))
}

/**
 * A card's title row, `width` wide: its mark in the gutter, its title in
 * violet capitals (as written when it is a name) and the subtitle, the note
 * against the right edge. As the width shrinks the subtitle goes, then the
 * note, then the title is cut.
 */
export function topRow(section: Section, width: number, margin = MARGIN): Row {
  return framedRow({ key: `${section.key}-head`, segments: titleOf(section, Math.max(1, width - 2 * marginIn(width, margin))) }, width, margin, edgeOf(section))
}

/** What a card's title row says in `width` cells (see {@link topRow}). */
function titleOf(section: Section, width: number): Segment[] {
  const note = section.note ?? []
  const glyph = section.glyph ?? GLYPHS[section.key]
  const mark = gutter(false, glyph === undefined ? undefined : { text: glyph, dim: true })
  const words = section.named === true ? section.title : section.title.toUpperCase()
  const build = (subtitle: boolean, withNote: boolean, room = cells(words)): Segment[] | null => {
    const title: Segment[] = [...mark, { text: fit(words, room).replace(/ …$/, '…'), bold: true, color: TITLE }, ...(subtitle && section.subtitle ? [{ text: ` · ${section.subtitle}`, dim: true }] : [])]
    const right: Segment[] = withNote ? note : []
    const fill = width - segmentsWidth(title) - segmentsWidth(right)
    if (fill < (right.length > 0 ? 2 : 0)) return null
    return [...title, ...(fill > 0 ? [{ text: spaces(fill) }] : []), ...right]
  }
  // The title may be cut for the note, down to a word's worth: the note is often the figure the card is about.
  const room = width - segmentsWidth(mark) - (note.length > 0 ? segmentsWidth(note) + 2 : 0)
  const cut = room >= Math.min(TITLE_MIN, cells(words)) ? build(false, true, room) : null
  return build(true, true) ?? build(false, true) ?? cut ?? build(false, false) ?? [{ text: fit(words, width), bold: true, color: TITLE }] // too narrow for the gutter: the title alone
}

/** The cards that are panels: text, facts, bars. Every other card is a list on the bare ground, its rows striped. */
const PANELS: ReadonlySet<string> = new Set([
  'look', 'turn', 'session', 'composition', 'concentration', 'health', 'trend', 'flows', 'detail', 'notes', 'notes-detail', 'keys', 'branch', 'tests', 'history', 'marked',
])

/** The colour of a panel's edge, or null for a card that is none. A card holding a grid of cells or a diff has no panel: each paints its own ground. */
function edgeOf(section: Section): string | null {
  if (section.bare === true || section.listed === true || section.body.length === 0 || !PANELS.has(section.key)) return null
  if (section.body.some(row => row.raster !== undefined || row.code !== undefined)) return null
  return section.tone === undefined ? TITLE : STATUS_COLOURS[section.tone]
}

/**
 * One body row of a card: on the `margin`, the row padded to the inner
 * width, the margin again to the edge. In a panel (`edge`) the row lies on
 * the panel's ground with the edge in the marker's cell. A tinted row (the
 * marked one, a stripe) carries its own ground. Either runs from the marker
 * to one cell past the inner width.
 */
function framedRow(row: Row, width: number, margin: number, edge: string | null = null): Row {
  const m = marginIn(width, margin)
  const inner = width - 2 * m
  const fitted = rowWidth(row) <= inner ? row.segments : clip(row.segments, inner)
  const padding = inner - segmentsWidth(fitted) + (m > 0 ? 1 : 0)
  const whole: Segment[] = [...(edge === null ? fitted : edged(fitted, edge)), ...(padding > 0 ? [{ text: spaces(padding) }] : [])]
  // A stripe would not read on a panel's own ground: there only the marked row keeps its tint.
  const ground = edge === null ? row.tint : row.tint === undefined || row.tint === STRIPE_BG ? CARD_BG : row.tint
  const outer = (n: number): Segment[] => (n > 0 ? [{ text: spaces(n) }] : [])
  return { ...row, segments: [...outer(m), ...(ground === undefined ? whole : tinted(whole, ground)), ...outer(m - 1)], inset: m }
}

/** `segments` with a panel's edge in their first cell, where that is blank: a marker or a drawing keeps its place. */
function edged(segments: Segment[], color: string): Segment[] {
  const [first, ...rest] = segments
  if (first === undefined) return [{ text: '▎', color }]
  if (!first.text.startsWith(' ') || first.press !== undefined || first.cell !== undefined) return segments
  return [{ text: '▎', color }, ...(first.text.length > 1 ? [{ ...first, text: first.text.slice(1) }] : []), ...rest]
}

/** The margin a card `width` wide can keep either side and still hold a cell: none on a card too narrow for it. */
const marginIn = (width: number, margin: number): number => Math.max(0, Math.min(margin, Math.floor((width - 1) / 2)))

/** A card's rows at `width`: its top edge, its rows (framed where the tier frames them) and, framed, its bottom edge. */
export function cardRows(section: Section, width: number, tier: Tier, air = false): Row[] {
  const rows = cardRowsOf(section, width, tier, air)
  // Every row of a card that windows a list carries it, so the wheel over any of them scrolls the list.
  const span = section.window === undefined ? undefined : { key: section.key, from: 0, to: width, ...section.window }
  return span === undefined ? rows : rows.map(row => ({ ...row, lists: [span] }))
}

function cardRowsOf(section: Section, width: number, tier: Tier, air: boolean): Row[] {
  if (section.body.length === 0 && section.empty !== undefined) {
    // Its note says how it stands when it has one (`✓ 0`); else the word.
    const note = section.note !== undefined && section.note.length > 0 ? section.note : [{ text: section.empty, dim: true }]
    return [topRow({ key: section.key, title: section.title, note, ...(section.glyph === undefined ? {} : { glyph: section.glyph }), body: [] }, width, marginOf(tier))]
  }
  const margin = marginOf(tier)
  const edge = edgeOf(section)
  // On the margin like any card's rows; what it draws is its own frame.
  if (section.bare === true) return (air ? (section.roomy ?? section.body) : section.body).map(row => (row.code !== undefined ? row : framedRow(row, width, margin)))
  // A blank row under the title, so the title stands apart from what it heads; the body's own blank rows at its ends would double it.
  const body = trimBlanks(section.body)
  const gap = (place: string): Row => framedRow(blankRow(`${section.key}-${place}`), width, margin, edge)
  const head = [topRow(section, width, margin), ...(body.length > 0 ? [gap('under')] : [])]
  const rows = [...head, ...body.map(row => (row.code !== undefined ? row : framedRow(row, width, margin, edge)))]
  // Room to spare: a panel has a row of its own ground above its title and below its last line.
  return air && edge !== null ? [gap('above'), ...rows, gap('below')] : rows
}

/** Cards stacked, each after a blank row. */
export function stackRows(sections: Section[], width: number, tier: Tier, air = false): Row[] {
  return sections.flatMap(section => [blankRow(`gap-${section.key}`), ...cardRows(section, width, tier, air)])
}

/** Whether a row holds something a person presses or types in: such a row cannot be drawn as raster cells. */
const interactive = (row: Row): boolean => row.segments.some(s => s.press !== undefined || s.field !== undefined)

/**
 * Two columns of rows side by side: the left padded to `leftWidth`, a gap,
 * then the right; the shorter column ends in blank space. A heat map's
 * raster block stays one only while no row it shares holds a press or a
 * field: those would be lost in a grid of cells, so the block is drawn
 * as text instead.
 */
export function besideRows(left: Row[], right: Row[], leftWidth: number, gap = COLUMN_GAP): Row[] {
  const out: Row[] = []
  for (let i = 0; i < Math.max(left.length, right.length); i++) {
    const l = left[i]
    const r = right[i]
    const used = segmentsWidth(l?.segments ?? [])
    const key = `${l?.key ?? `pad-l-${i}`}|${r?.key ?? `pad-r-${i}`}`
    const head = [...(l?.segments ?? []), { text: spaces(leftWidth - used + gap) }].filter(s => s.text !== '')
    const raster = l?.raster ?? r?.raster
    const insets = { ...(l?.inset === undefined ? {} : { inset: l.inset }), ...(r?.inset === undefined ? {} : { insetRight: r.inset }) }
    // Each side's lists where they stand in the joined row: the right one's past the left column and the gap.
    const lists = [...(l?.lists ?? []), ...(r?.lists ?? []).map(span => ({ ...span, from: span.from + leftWidth + gap, to: span.to + leftWidth + gap }))]
    out.push({ key, segments: [...head, ...(r?.segments ?? [])], split: head.length, ...insets, ...(raster === undefined ? {} : { raster }), ...(lists.length === 0 ? {} : { lists }) })
  }
  const textual = new Set(out.filter(row => row.raster !== undefined && interactive(row)).map(row => row.raster))
  return out.map(row => (row.raster !== undefined && textual.has(row.raster) ? { key: row.key, segments: row.segments, split: row.split, ...(row.inset === undefined ? {} : { inset: row.inset }), ...(row.insetRight === undefined ? {} : { insetRight: row.insetRight }), ...(row.lists === undefined ? {} : { lists: row.lists }) } : row))
}

/**
 * The first and one-past-last index of a list `length` long shown `limit` at
 * a time: from `scrolled`, the first row the wheel moved the window to, held
 * inside the list; else the marked one (`selected`, local; -1 for none)
 * inside.
 */
export function windowOf(length: number, limit: number, selected = -1, scrolled?: number): { start: number; end: number } {
  const n = Math.max(1, limit)
  if (length <= n) return { start: 0, end: length }
  const start = scrolled !== undefined ? Math.min(Math.max(0, scrolled), length - n) : selected < n ? 0 : Math.min(selected - n + 1, length - n)
  return { start, end: start + n }
}

/**
 * The list the wheel is over: in `rows` as drawn (a diff element takes a row
 * for each of its lines), the card's list at row `row`, cell `column`; null
 * over no list (a row of none, the gap between cards, past the rows).
 */
export function wheelTarget(rows: readonly Row[], row: number, column: number): ListSpan | null {
  if (row < 0) return null
  let at = 0
  for (const r of rows) {
    const tall = rowsHeight([r])
    if (row < at + tall) return r.lists?.find(span => column >= span.from && column < span.to) ?? null
    at += tall
  }
  return null
}

/**
 * Where a wheel tick of `by` rows moves a list: the list under the pointer
 * (`pointer.row` in the window that shows the drawn rows from `offset`) and
 * the first item its window shows next, held inside the list. Null when the
 * page takes the tick instead: over no list, a list that shows whole, or a
 * list already at the end the tick moves toward.
 */
export function wheelMove(rows: readonly Row[], offset: number, pointer: { row: number; column: number }, by: number): { key: string; start: number } | null {
  const span = wheelTarget(rows, offset + pointer.row, pointer.column)
  if (span === null || span.length <= span.shown) return null
  const start = Math.min(Math.max(0, span.start + by), span.length - span.shown)
  return start === span.start ? null : { key: span.key, start }
}

/** A window as its card reports it to the wheel (`Section.window`): its first item, how many it shows, of how many. */
export const shownOf = (window: { start: number; end: number }, length: number): { start: number; shown: number; length: number } => ({ start: window.start, shown: window.end - window.start, length })

/**
 * The rows of a list with every second item on the stripe's ground, so the
 * eye keeps its line across the columns. Counted from the list's start, so
 * an item keeps its stripe while the list scrolls. A list whose items take
 * more than a row each has none.
 */
export function striped(rows: Row[], window: { start: number; end: number }): Row[] {
  const heads = rows.length - (window.end - window.start)
  if (heads < 0 || heads > 1) return rows
  return rows.map((row, i) => (i < heads || (window.start + i - heads) % 2 === 0 || row.tint !== undefined || row.raster !== undefined ? row : { ...row, tint: STRIPE_BG }))
}

/**
 * A list cut to a window `limit` long ({@link windowOf}: around the marker,
 * `local` its index in the list or -1, or where the wheel left it): `draw`
 * makes the rows of the items shown, the first of them `start` in the list,
 * and the line under them counts what is above and below ({@link moreRows},
 * `key` its key, `walk` the list's place in the marker's walk). With the
 * window as the card reports it.
 */
export function windowedTable<T>(
  key: string,
  items: readonly T[],
  at: { columns: number; limit: number; local?: number; scrolled?: number; walk?: number | ((index: number) => number) },
  draw: (shown: T[], start: number) => Row[],
): { rows: Row[]; window: { start: number; shown: number; length: number } } {
  const window = windowOf(items.length, at.limit, at.local, at.scrolled)
  const rows = [...striped(draw(items.slice(window.start, window.end), window.start), window), ...moreRows(key, window, items.length, at.columns, at.walk)]
  return { rows, window: shownOf(window, items.length) }
}

/**
 * The line under a list cut to a window: how many are above and how many
 * more below, or nothing when all show. Where the marker walks the list,
 * `walk` places its items in the walk (an offset, or a function of the
 * item's index), and each part is a press (`more:N`) that moves the marker
 * onto the nearest item it counts: the last above, the first below. The
 * window follows the marker, so the press brings them into view.
 */
export function moreRows(key: string, window: { start: number; end: number }, length: number, width: number, walk?: number | ((index: number) => number)): Row[] {
  const parts = [...(window.start > 0 ? [{ text: `${window.start} above ↑`, item: window.start - 1 }] : []), ...(length > window.end ? [{ text: `${length - window.end} more ↓`, item: window.end }] : [])]
  if (parts.length === 0) return []
  if (walk === undefined) return [bodyLine(key, parts.map(p => p.text).join(' · '), width)]
  const at = (item: number): number => (typeof walk === 'number' ? walk + item : walk(item))
  const segments: Segment[] = [bodyIndent()]
  parts.forEach((part, i) => {
    if (i > 0) segments.push({ text: ' · ', dim: true })
    segments.push({ text: part.text, dim: true, press: { id: `more:${at(part.item)}`, label: part.text } })
  })
  return [{ key, segments: clip(segments, width) }]
}

/**
 * A card the height can size: `make` lays it out at an inner width with a
 * list `limit` rows long (ignored by a card without one); `grow` says how
 * long its list is and the fewest rows it shows. A card with nothing to show
 * makes null. A `late` card (a chart that scales up a step at a time) takes
 * only the rows the lists leave.
 */
export type Block = { key: string; grow?: { length: number; min: number; late?: true }; make: (inner: number, limit: number, scrolled?: number) => Section | null }

/**
 * `arrangement` with each card handed the first item the wheel scrolled its
 * list to (`scrolls`, by the card's key), for {@link windowOf}; a card
 * the view holds none for windows round the marker.
 */
export function scrolledTo(arrangement: Arrangement, scrolls: Readonly<Record<string, number>>): Arrangement {
  if (Object.keys(scrolls).length === 0) return arrangement
  const each = (blocks: Block[] | undefined): Block[] | undefined =>
    blocks?.map(block => (scrolls[block.key] === undefined ? block : { ...block, make: (inner: number, limit: number) => block.make(inner, limit, scrolls[block.key]) }))
  return {
    ...arrangement,
    left: each(arrangement.left)!,
    ...(arrangement.top === undefined ? {} : { top: each(arrangement.top)! }),
    ...(arrangement.right === undefined ? {} : { right: each(arrangement.right)! }),
    ...(arrangement.float === undefined ? {} : { float: each(arrangement.float)! }),
    ...(arrangement.bottom === undefined ? {} : { bottom: each(arrangement.bottom)! }),
    ...(arrangement.order === undefined ? {} : { order: each(arrangement.order)! }),
    ...(arrangement.rows === undefined ? {} : { rows: arrangement.rows.map(line => each(line)!) }),
  }
}

/** How long a list grows before the late cards (the charts) take their rows: past it, lists take the rest. */
export const LIST_SOFT = 10

/**
 * Grows each list toward `most(i)` rows while `spare()` stays at or above
 * zero: each in turn takes its share of the spare rows at once, halving the
 * step when that does not fit and doubling it while growing costs nothing (a
 * list beside a taller card), so a tall pane costs a few builds of each card
 * rather than one a row.
 */
function growLists(limits: number[], most: (i: number) => number, spare: () => number): void {
  let grew = true
  while (grew) {
    grew = false
    const open = limits.map((_, i) => i).filter(i => limits[i]! < most(i))
    // An even share of the round's spare rows each, so the lists split the height as they would a row at a time.
    const share = Math.floor(spare() / Math.max(1, open.length))
    for (const i of open) {
      let step = Math.max(1, Math.min(most(i) - limits[i]!, share))
      while (step >= 1) {
        const before = spare()
        limits[i]! += step
        const after = spare()
        if (after < 0) {
          limits[i]! -= step
          step = Math.floor(step / 2)
          continue
        }
        grew = true
        // Free rows: the list grew beside a taller card, so it may take more at once.
        if (after < before || limits[i]! >= most(i)) break
        step = Math.min(step * 2, most(i) - limits[i]!)
      }
    }
  }
}

/**
 * Cards stacked in `width`, each list as long as `budget` rows allow: every
 * list starts at its minimum, then each in turn takes one more row while the
 * whole still fits, up to {@link LIST_SOFT}; then the late cards grow the
 * same way, within `lateBudget` too; then the lists take what is left. A
 * short pane shows the minimums and scrolls. The text a tall, wide pane draws
 * is held under the engine's bound when it is drawn (`TEXT_BUDGET` in
 * hooks/mod/render.tsx), which gives rows back.
 */
export function fitBlocks(blocks: Block[], width: number, tier: Tier, budget: number, lateBudget = budget, air = false): Row[] {
  const inner = cardInner(width, tier)
  const limits = blocks.map(b => (b.grow === undefined ? 0 : Math.min(b.grow.min, b.grow.length)))
  const heights = new Map<string, number>()
  const heightOf = (i: number): number => {
    const id = `${i}:${limits[i]}`
    let h = heights.get(id)
    if (h === undefined) {
      const section = blocks[i]!.make(inner, limits[i]!)
      h = section === null ? 0 : cardRows(section, width, tier, air).length + 1
      heights.set(id, h)
    }
    return h
  }
  const total = () => blocks.reduce((n, _, i) => n + heightOf(i), 0)
  const phases: { late: boolean; cap: number; within: number }[] = [
    { late: false, cap: LIST_SOFT, within: budget },
    { late: true, cap: Number.POSITIVE_INFINITY, within: Math.min(budget, lateBudget) },
    { late: false, cap: Number.POSITIVE_INFINITY, within: budget },
  ]
  for (const phase of phases) {
    const most = (i: number): number => {
      const grow = blocks[i]!.grow
      return grow === undefined || (grow.late === true) !== phase.late ? limits[i]! : Math.min(grow.length, phase.cap)
    }
    growLists(limits, most, () => phase.within - total())
  }
  const sections = blocks.map((b, i) => b.make(inner, limits[i]!)).filter((s): s is Section => s !== null)
  return stackRows(sections, width, tier, air)
}

/**
 * A tab's cards for every tier. Wide: `top` across the pane, `left` and
 * `right` side by side under it (each column sized to the height on its
 * own), `bottom` across again; each `float` card goes under whichever
 * column leaves the two closest in height; `split` is the left column's
 * share of the width (half when absent), for a tab whose wider table is on
 * one side. Narrower: one column, in `order` when given, else top, left,
 * right, float, bottom.
 */
export type Arrangement = {
  top?: Block[]
  left: Block[]
  right?: Block[]
  float?: Block[]
  bottom?: Block[]
  order?: Block[]
  split?: number
  rows?: Block[][]
  /** Secondary cards for a pane with height to spare: laid out after the rest only when they fit at their fewest rows, else left out. */
  extra?: Block[][]
}

/** The most floating cards balanced by trying every way to place them: two to the power of this many layouts. */
const FLOAT_MAX = 4

/** How many rows a column's charts may grow past the other column's end before they stop: a chart never leaves its neighbour short. */
export const BALANCE_SLACK = 3

/**
 * Two columns sized on their own, then evened: a column taller than the
 * other by more than {@link BALANCE_SLACK} rows is laid out again with its
 * charts held to the other's height (its lists keep their rows: those are
 * data, not size).
 */
function sizedPair(left: Block[], right: Block[], widths: [number, number], tier: Tier, room: number, air: boolean): [Row[], Row[]] {
  let l = fitBlocks(left, widths[0], tier, room, room, air)
  let r = fitBlocks(right, widths[1], tier, room, room, air)
  if (l.length > r.length + BALANCE_SLACK) l = fitBlocks(left, widths[0], tier, room, r.length + BALANCE_SLACK, air)
  else if (r.length > l.length + BALANCE_SLACK) r = fitBlocks(right, widths[1], tier, room, l.length + BALANCE_SLACK, air)
  return [l, r]
}

/**
 * The two columns of the wide grid with the floating cards placed: of every
 * way to put each under the left or the right column, the one whose columns
 * end closest in height (the first such, so a tie keeps a card left).
 */
export function balanceColumns(left: Block[], right: Block[], float: Block[], widths: [number, number], tier: Tier, room: number, air = false): [Row[], Row[]] {
  const floating = float.slice(0, FLOAT_MAX)
  const rest = float.slice(FLOAT_MAX)
  let best: [Row[], Row[]] | null = null
  for (let mask = 0; mask < 1 << floating.length; mask++) {
    const l = [...left, ...floating.filter((_, i) => (mask & (1 << i)) === 0)]
    const r = [...right, ...floating.filter((_, i) => (mask & (1 << i)) !== 0), ...rest]
    const rows = sizedPair(l, r, widths, tier, room, air)
    if (best === null || Math.abs(rows[0].length - rows[1].length) < Math.abs(best[0].length - best[1].length)) best = rows
  }
  return best!
}

/** `count` columns of equal width across `width`, their rules {@link GRID_GAP} apart, the first ones taking the remainder. */
export function equalColumns(width: number, count: number): number[] {
  const n = Math.max(1, count)
  const each = Math.floor((width - COLUMN_GAP * (n - 1)) / n)
  const rest = width - COLUMN_GAP * (n - 1) - each * n
  return Array.from({ length: n }, (_, i) => each + (i < rest ? 1 : 0))
}

/** A card's rows stretched to `height`: blank rows after its last. */
function stretched(rows: Row[], width: number, height: number, key: string): Row[] {
  const tall = rowsHeight(rows)
  if (tall >= height || rows.length === 0) return rows
  return [...rows, ...Array.from({ length: height - tall }, (_, i): Row => blankRow(`${key}-fill-${i}`, width))]
}

/**
 * Rows of cards side by side, each grid row's cards equally wide (a row of
 * two at `split` when given: the fixed ratio of a tab whose left card holds
 * the wider table) and drawn equally tall: a shorter card is stretched to the tallest one's height, so
 * no column of the row ends half way. The lists share the height the way
 * {@link fitBlocks} shares it, one row at a time each while the whole fits;
 * a list beside a taller card grows for free up to that card's height. Each
 * grid row is as tall as its tallest card and no taller: height left over
 * stays at the pane's foot, under the last card, never as blank rows between
 * one grid row and the next.
 */
export function gridRows(grid: Block[][], width: number, tier: Tier, budget: number, split?: number, air = false): Row[] {
  // A collapsed card (an empty list, one line) has no frame to stretch: beside a framed card it would leave blank rows under it,
  // so it stands on a line of its own, just before the line it was on, and never takes a share of the spare height.
  const lines = grid.flatMap(line => {
    const flat = line.filter(block => collapsedAt(block, width, line.length, tier))
    const framed = line.filter(block => !flat.includes(block))
    return flat.length === 0 || framed.length === 0 ? [line] : [flat, framed]
  })
  const placed = lines.filter(line => line.length > 0).map(line => ({ line, widths: line.length === 2 && split !== undefined ? gridColumns(width, split) : equalColumns(width, line.length) }))
  const blocks = placed.flatMap(p => p.line.map((block, i) => ({ block, width: p.widths[i]! })))
  const limits = blocks.map(({ block }) => (block.grow === undefined ? 0 : Math.min(block.grow.min, block.grow.length)))
  const cache = new Map<string, Row[]>()
  const rowsOf = (i: number): Row[] => {
    const id = `${i}:${limits[i]}`
    let rows = cache.get(id)
    if (rows === undefined) {
      const { block, width: w } = blocks[i]!
      const section = block.make(cardInner(w, tier), limits[i]!)
      rows = section === null ? [] : cardRows(section, w, tier, air)
      cache.set(id, rows)
    }
    return rows
  }
  const lineHeight = (start: number, count: number): number => Math.max(0, ...Array.from({ length: count }, (_, j) => rowsOf(start + j).length))
  const starts = placed.map((_, n) => placed.slice(0, n).reduce((sum, p) => sum + p.line.length, 0))
  const total = () => placed.reduce((sum, p, n) => sum + 1 + lineHeight(starts[n]!, p.line.length), 0)
  for (const cap of [LIST_SOFT, Number.POSITIVE_INFINITY]) {
    growLists(limits, i => (blocks[i]!.block.grow === undefined ? limits[i]! : Math.min(blocks[i]!.block.grow!.length, cap)), () => budget - total())
  }
  return placed.flatMap((p, n) => {
    const height = lineHeight(starts[n]!, p.line.length)
    const cards = p.line.map((block, j) => stretched(rowsOf(starts[n]! + j), p.widths[j]!, height, block.key))
    let joined = cards[0]!
    let used = p.widths[0]!
    for (let j = 1; j < cards.length; j++) {
      joined = besideRows(joined, cards[j]!, used)
      used += COLUMN_GAP + p.widths[j]!
    }
    return [blankRow(`gap-${p.line.map(b => b.key).join('|')}`), ...joined]
  })
}

/**
 * A column of cards made `height` rows tall: blank rows after its last
 * card, at the foot. Taller already, it is left as it is.
 */
export function fillColumn(rows: Row[], width: number, height: number, tier: Tier, key = 'stretch'): Row[] {
  // Counted as drawn: a diff element takes a row for each of its lines.
  const tall = rowsHeight(rows)
  if (tall >= height || rows.length === 0) return rows
  return [...rows, ...Array.from({ length: height - tall }, (_, i): Row => blankRow(`${key}-${i}`))]
}

/** Whether `block`, one of `count` side by side in `width`, collapses to one line (an empty list with its `empty` word). */
function collapsedAt(block: Block, width: number, count: number, tier: Tier): boolean {
  const own = equalColumns(width, count)[0]!
  const section = block.make(cardInner(own, tier), block.grow === undefined ? 0 : Math.min(block.grow.min, block.grow.length))
  return section !== null && section.body.length === 0 && section.empty !== undefined
}

/** From this width and with this much height under the header, cards have room to spare for air around their text. */
const ROOMY = { columns: 60, rows: 27 }

/**
 * The rows of `arrangement` at `width`, its lists sized to `budget` rows.
 * With `fill`, the rows reach the budget: the height the cards leave is
 * blank rows under the last of them (under each column's, side by side),
 * at the pane's foot, and no card grows into it. `as` lays it out at
 * a tier other than its width's (a panel of a wider pane keeps its frames).
 *
 * With room to spare the cards are drawn with air around their text, unless
 * that alone would make the pane scroll.
 */
export function arrange(arrangement: Arrangement, width: number, budget: number, fill = false, as?: Tier): Row[] {
  const tight = () => laidOut(arrangement, width, budget, fill, as, false)
  if (width < ROOMY.columns || budget < ROOMY.rows) return tight()
  const airy = laidOut(arrangement, width, budget, fill, as, true)
  if (rowsHeight(airy) <= budget) return airy
  const rows = tight()
  return rowsHeight(rows) <= budget ? rows : airy
}

/** The arrangement laid out with or without `air` (see {@link arrange}). */
function laidOut(arrangement: Arrangement, width: number, budget: number, fill: boolean, as: Tier | undefined, air: boolean): Row[] {
  const extra = arrangement.extra ?? []
  if (extra.length > 0) {
    // With the secondary cards when they fit the budget at their fewest rows; the rest of the arrangement as it would be without them.
    const plain = { ...arrangement, extra: [] }
    const without = laidOut(plain, width, budget, false, as, air)
    // A card at its fewest rows: its top edge, its list, its bottom edge; a blank row before each card (each grid row, wide).
    const fewest = (b: Block): number => {
      const tier = as ?? tierOf(width)
      const section = b.make(cardInner(width, tier), b.grow === undefined ? 0 : Math.min(b.grow.min, b.grow.length))
      return section === null ? 0 : cardRows(section, width, tier, air).length
    }
    const wideGrid = (as ?? tierOf(width)) === 'wide' && arrangement.rows !== undefined
    const least = wideGrid ? extra.reduce((n, line) => n + 1 + Math.max(0, ...line.map(fewest)), 0) : extra.flat().reduce((n, b) => n + 1 + fewest(b), 0)
    const withExtra = wideGrid ? { ...plain, rows: [...(arrangement.rows ?? []), ...extra] } : { ...plain, order: [...(arrangement.order ?? [...(arrangement.top ?? []), ...arrangement.left, ...(arrangement.right ?? []), ...(arrangement.float ?? []), ...(arrangement.bottom ?? [])]), ...extra.flat()] }
    if (without.length + least <= budget) return laidOut(withExtra, width, budget, fill, as, air)
    return fill ? laidOut(plain, width, budget, fill, as, air) : without
  }
  const tier = as ?? tierOf(width)
  const top = arrangement.top ?? []
  if (tier === 'wide' && arrangement.rows !== undefined) {
    const above = fitBlocks(top, width, tier, 0, 0, air)
    const below = fitBlocks(arrangement.bottom ?? [], width, tier, 0, 0, air)
    const laid = [...above, ...gridRows(arrangement.rows, width, tier, budget - above.length - below.length, arrangement.split, air), ...below]
    // Filling, the height left over goes under the last card, at the pane's foot.
    return fill ? fillColumn(laid, width, budget, tier) : laid
  }
  const right = arrangement.right ?? []
  const float = arrangement.float ?? []
  const bottom = arrangement.bottom ?? []
  // Two columns need two cards to stand side by side: a floating card can fill either column.
  const sides = arrangement.left.length + right.length + float.length
  if (tier !== 'wide' || sides < 2 || right.length + float.length === 0 || arrangement.left.length + float.length === 0) {
    const stacked = fitBlocks(arrangement.order ?? [...top, ...arrangement.left, ...right, ...float, ...bottom], width, tier, budget, budget, air)
    return fill ? fillColumn(stacked, width, budget, tier) : stacked
  }
  // Cards across the pane take what they need; the columns share what is left, each on its own.
  const above = fitBlocks(top, width, tier, 0, 0, air)
  const below = fitBlocks(bottom, width, tier, 0, 0, air)
  const room = budget - above.length - below.length
  const widths = gridColumns(width, arrangement.split)
  const [l, r] = balanceColumns(arrangement.left, right, float, widths, tier, room, air)
  // Filling, both columns end at the same row: the foot of the pane, or the taller column's.
  const height = Math.max(l.length, r.length, below.length === 0 ? room : 0)
  const [fl, fr] = fill ? [fillColumn(l, widths[0], height, tier, 'stretch-l'), fillColumn(r, widths[1], height, tier, 'stretch-r')] : [l, r]
  return [...above, ...besideRows(fl, fr, widths[0]), ...below]
}

/** The rows the pane's body has, from its scroll window; {@link DEFAULT_ROWS} where the surface does not say. */
export const paneHeight = (scroll: { bodyRows: number } | undefined): number => (scroll !== undefined && scroll.bodyRows > 0 ? scroll.bodyRows : DEFAULT_ROWS)
