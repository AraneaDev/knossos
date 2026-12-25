// AraneaDev UI kit 0.2.0, a copy from aranea-marketplace/ui-kit. Do not edit it here.
import { cells, clean, fit } from './cells'
import type { Tone } from './colours'
import { TOKENS } from './tokens'

/**
 * The parts every AraneaDev pane and terminal app is built from. Each takes
 * data and a width and gives back rows of text. A segment names what its
 * colour is for; paint.ts and ansi.ts turn that into a colour.
 */

/**
 * A run of text in one style. `press` is whatever the tool wants back when it
 * is pressed, `key` its address, and `hotkey` the key that presses it too.
 * Neighbours with the same `key` are one button; see `groups`.
 */
export interface Segment<P = never> {
  text: string
  tone?: Tone
  bold?: boolean
  fill?: Tone
  press?: P
  key?: string
  hotkey?: string
}

/** One line. */
export type Row<P = never> = Segment<P>[]

/** How something stands. It has one colour and one sign everywhere. */
export type State = 'neutral' | 'fine' | 'look' | 'wrong'

/** The mark of each tool, two cells wide. */
export const MARKS = TOKENS.marks

/** The sign that says a state without colour. */
export const SIGNS: Readonly<Record<State, string>> = TOKENS.signs

/** The colour of a state. */
export const STATE_TONES: Readonly<Record<State, Tone>> = { neutral: 'second', fine: 'good', look: 'look', wrong: 'wrong' }

/** From this width four tiles stand on a row, below it two. */
const WIDE_ENOUGH_FOR_FOUR = 64
/** A context shorter than this says nothing, so it is left out. */
const SHORTEST_CONTEXT = 6

/** Below this there is no room for a chip and the signs beside it. */
const NARROWEST_TABS = 8

/** A pane this wide and high has room to spare for air around its text. */
const ROOMY = { columns: 60, rows: 32 }

/** How a part is set. Roomy is the look; the tight form is for a pane without the space. */
export interface Setting {
  roomy?: boolean
}

export const isRoomy = (columns: number, rows: number): boolean => columns >= ROOMY.columns && rows >= ROOMY.rows

export const BLANK: Row = [{ text: ' ' }]

/** How many cells a row takes. */
export const sizeOf = (row: readonly Segment<unknown>[]): number => row.reduce((sum, s) => sum + cells(s.text), 0)

/** A row cut at `width`, with a sign that something is missing. */
export function clip<P>(row: Row<P>, width: number): Row<P> {
  const safe = row.map((s) => ({ ...s, text: clean(s.text) }))
  if (sizeOf(safe) <= width) return safe
  const out: Row<P> = []
  let left = width
  for (const [i, s] of safe.entries()) {
    if (left <= 0) break
    const size = cells(s.text)
    const isLast = sizeOf(safe.slice(i + 1)) === 0
    const fits = size < left || (size === left && isLast)
    // A space more than there is room for makes `fit` show the cut.
    out.push(fits ? s : { ...s, text: fit(s.text + ' '.repeat(left + 1), left) })
    left -= size
  }
  return out
}

/** What is drawn as one element: a run of plain text, or a button with all its pieces. */
export interface Group<P = never> {
  segments: Row<P>
  press?: P
  key?: string
  hotkey?: string
}

/**
 * A row as the elements to draw. The pieces of one button come together, so a press lands anywhere on it.
 * The key of a shortcut is left out: Claude Code writes `b: ` before such a button itself.
 */
export function groups<P>(row: Row<P>): Group<P>[] {
  const out: Group<P>[] = []
  for (const s of row) {
    const last = out.at(-1)
    if (s.press !== undefined && s.key !== undefined && last?.press !== undefined && last.key === s.key) {
      last.segments.push(s)
      continue
    }
    out.push({
      segments: [s],
      ...(s.press === undefined ? {} : { press: s.press }),
      ...(s.key === undefined ? {} : { key: s.key }),
      ...(s.hotkey === undefined ? {} : { hotkey: s.hotkey }),
    })
  }
  return out.map((g) => (g.hotkey !== undefined && g.segments.length > 1 && g.segments[0]!.text === `${g.hotkey}: ` ? { ...g, segments: g.segments.slice(1) } : g))
}

/** Two rows as one, the second against the right edge. The first gives way. */
export function spread<P>(left: Row<P>, right: Row<P>, width: number): Row<P> {
  const end = clip(right, width)
  if (end.length === 0) return clip(left, width)
  const start = clip(left, Math.max(0, width - sizeOf(end) - 2))
  return [...start, { text: ' '.repeat(Math.max(0, width - sizeOf(start) - sizeOf(end))) }, ...end]
}

/** The top line: whose pane this is, what it is about, and the one thing to know. */
export function header(
  { mark, name, context, status }: { mark: string; name: string; context: string; status: { state: State; text: string } },
  width: number,
): Row {
  const own: Row = [{ text: mark, tone: 'accent' }, { text: '  ' }, { text: name, tone: 'text', bold: true }]
  const end = clip<never>([{ text: `${SIGNS[status.state]} ${status.text}`, tone: STATE_TONES[status.state] }], Math.max(0, width - sizeOf(own) - 2))
  const room = width - sizeOf(own) - 2 - sizeOf(end) - 2
  const about: Row = room >= SHORTEST_CONTEXT && context !== '' ? [{ text: '  ' }, ...clip<never>([{ text: context, tone: 'quiet' }], room)] : []
  return spread<never>([...own, ...about], end, width)
}

/** The views of a pane, the open one as a chip. When they do not all fit, those around the open one stay. */
export function tabs<P>(items: readonly { label: string; press: P; key?: string }[], active: number, width: number): Row<P> {
  const labels = items.map((item) => fit(clean(item.label), Math.min(cells(clean(item.label)), Math.max(1, width - 8))))
  const size = (from: number, to: number): number => labels.slice(from, to + 1).reduce((sum, l) => sum + cells(l) + 3, -1)
  const isAll = size(0, items.length - 1) <= width
  let [from, to] = isAll ? [0, items.length - 1] : [active, active]
  // Two cells on each side are kept for the sign that there is more.
  for (let isGrown = !isAll; isGrown; ) {
    isGrown = false
    if (to + 1 < items.length && size(from, to + 1) <= width - 4) [to, isGrown] = [to + 1, true]
    if (from > 0 && size(from - 1, to) <= width - 4) [from, isGrown] = [from - 1, true]
  }
  if (width < NARROWEST_TABS) return clip<P>([{ text: labels[active] ?? '', tone: 'accent', bold: true }], width)
  const row: Row<P> = from > 0 ? [{ text: '… ', tone: 'quiet' }] : []
  for (let i = from; i <= to; i++) {
    const item = items[i]!
    if (i > from) row.push({ text: ' ' })
    row.push(
      i === active
        ? { text: ` ${labels[i]!} `, tone: 'accent', fill: 'selected', bold: true }
        : { text: ` ${labels[i]!} `, tone: 'quiet', press: item.press, ...(item.key === undefined ? {} : { key: item.key }) },
    )
  }
  if (to < items.length - 1) row.push({ text: ' …', tone: 'quiet' })
  return row
}

export interface Tile {
  label: string
  figure: string
  remark?: string
  state: State
}

/** The figures a pane leads with. A remark that does not fit whole is left out. */
export function tiles(items: readonly Tile[], width: number, { roomy = false }: Setting = {}): Row[] {
  const across = Math.min(items.length, width >= WIDE_ENOUGH_FOR_FOUR ? 4 : 2)
  const gap = roomy ? 2 : 1
  const free = width - (across - 1) * gap
  const rows: Row[] = []
  for (let at = 0; at < items.length; at += across) {
    if (at > 0) rows.push(BLANK)
    const drawn = items.slice(at, at + across).map((tile, i) => tileLines(tile, Math.floor(free / across) + (i < free % across ? 1 : 0), roomy))
    for (let line = 0; line < drawn[0]!.length; line++) {
      rows.push(clip<never>(drawn.flatMap((own, i) => [...(i > 0 ? [{ text: ' '.repeat(gap) }] : []), ...own[line]!]), width))
    }
  }
  return rows
}

/** One tile, every line as wide as the tile. */
function tileLines(tile: Tile, width: number, roomy: boolean): Row[] {
  const edge: Row = [{ text: '▎', tone: STATE_TONES[tile.state], fill: 'panel' }, { text: roomy ? '  ' : ' ', fill: 'panel' }]
  const room = Math.max(0, width - sizeOf(edge))
  const line = (text: string, tone: Tone, bold = false): Row => [...edge, { text: fit(text, room), tone, fill: 'panel', ...(bold ? { bold } : {}) }]
  const label = line(clean(tile.label).toUpperCase(), 'quiet')
  const figure = clean(tile.figure)
  const remark = clean(tile.remark ?? '')
  if (roomy) {
    const air = line('', 'quiet')
    return [air, label, air, line(figure, 'text', true), line(remark, 'quiet'), air]
  }
  const size = Math.min(cells(figure), room)
  const beside = remark !== '' && cells(figure) + 1 + cells(remark) <= room ? ` ${remark}` : ''
  return [label, [...edge, { text: fit(figure, size), tone: 'text', bold: true, fill: 'panel' }, { text: fit(beside, room - size), tone: 'quiet', fill: 'panel' }]]
}

export interface PanelRow<P = never> {
  cells: Row<P>
  selected?: boolean
}

/** The cells a panel's or table's rows have for themselves, inside its edges. */
export const roomIn = (width: number, { roomy = false }: Setting = {}): number => Math.max(1, width - (roomy ? 6 : 3))

/** One line of a block, its edge included and filled to the full width. */
function lineIn<P>(row: PanelRow<P>, width: number, setting: Setting, ground?: Tone): Row<P> {
  const fill = row.selected ? 'selected' : ground
  const on = fill === undefined ? {} : { fill }
  const edge: Row<P> = [
    { ...(row.selected ? { text: '▎', tone: 'accent' as const } : { text: ' ' }), ...on },
    { text: setting.roomy ? '  ' : ' ', ...on },
  ]
  if (width <= sizeOf(edge)) return clip<P>(edge, width)
  const inside = clip(row.selected ? lit(row.cells) : row.cells, roomIn(width, setting))
  return [...edge, ...inside.map((s) => ({ ...on, ...s })), { text: ' '.repeat(Math.max(0, width - sizeOf(edge) - sizeOf(inside))), ...on }]
}

/**
 * The cells of the selected row. Its first is bold, so it shows without colour too.
 * A button gets the accent: Claude Code swaps the colours of the one with the focus,
 * and that makes a chip of it instead of a white block.
 */
function lit<P>(row: Row<P>): Row<P> {
  const pressed = row.findIndex((s) => s.press !== undefined)
  const first = pressed >= 0 ? pressed : row.findIndex((s) => s.text.trim() !== '')
  return row.map((s, i): Segment<P> => ({
    ...s,
    ...(s.tone === 'quiet' ? { tone: 'quietSelected' } : {}),
    ...(s.press === undefined ? {} : { tone: 'accent' }),
    ...(i === first ? { bold: true } : {}),
  }))
}

const titled = <P>(title: string, note?: string): Row<P> => [
  { text: title.toUpperCase(), tone: 'second', bold: true },
  ...(note === undefined ? [] : [{ text: `  ${note}`, tone: 'quiet' } as Segment<P>]),
]

/** A titled block of text or a short list, filled to its full width. */
export function panel<P>({ title, note, rows }: { title: string; note?: string; rows: readonly PanelRow<P>[] }, width: number, setting: Setting = {}): Row<P>[] {
  const line = (row: PanelRow<P>): Row<P> => lineIn(row, width, setting, 'panel')
  const air = setting.roomy ? [line({ cells: [] })] : []
  return [...air, line({ cells: titled(title, note) }), ...air, ...rows.map(line), ...air]
}

/**
 * A list with columns, on the pane's own ground with every other row striped.
 * `heads` names the columns at the right, laid out by the tool like its rows.
 * Where the title does not fit beside them, the note goes first, then the names.
 */
export function table<P>(
  { title, note, heads = [], rows }: { title: string; note?: string; heads?: Row; rows: readonly PanelRow<P>[] },
  width: number,
  setting: Setting = {},
): Row<P>[] {
  const room = roomIn(width, setting)
  const names: Row<P> = (heads as Row<P>).map((s) => ({ tone: 'second', bold: true, ...s }))
  const fits = (left: Row<P>): boolean => sizeOf(left) + 2 + sizeOf(names) <= room
  const own = titled<P>(title)
  const all = titled<P>(title, note)
  const heading = names.length === 0 ? all : fits(all) ? spread(all, names, room) : fits(own) ? spread(own, names, room) : own
  return [
    lineIn({ cells: heading }, width, setting),
    ...(setting.roomy ? [BLANK as Row<P>] : []),
    ...rows.map((row, i) => lineIn(row, width, setting, i % 2 === 1 ? 'stripe' : undefined)),
  ]
}

/** A share as a line. Anything above zero fills at least one cell. */
export function bar(part: number, whole: number, width: number, state?: State): Row {
  const share = whole > 0 ? Math.min(1, part / whole) : 0
  if (width <= 0) return []
  const filled = part > 0 ? Math.min(width, Math.max(1, Math.round(share * width))) : 0
  const row: Row = [
    { text: '━'.repeat(filled), tone: state === undefined ? 'accent' : STATE_TONES[state] },
    { text: '─'.repeat(width - filled), tone: 'line' },
  ]
  return row.filter((s) => s.text !== '')
}

/**
 * The keys that work here. One that does not fit whole is left out, with those after it.
 *
 * With `press` the item is a button and its key a hotkey, which works only
 * while the button is drawn. Leave `press` out for a key Claude Code handles itself.
 * A row with such a button writes all its keys as Claude Code writes them, `b: back`.
 * `lit` is the address of the button that has the keyboard, `key:b`.
 */
export function footer<P = never>(keys: readonly { key: string; does: string; press?: P }[], width: number, lit: string | null = null): Row<P> {
  const row: Row<P> = []
  const after = keys.some((k) => k.press !== undefined) ? ': ' : ' '
  for (const { key, does, press } of keys) {
    const button = press === undefined ? {} : { press, key: `key:${key}`, hotkey: key }
    const next: Row<P> = [
      ...(row.length > 0 ? [{ text: '   ' }] : []),
      { text: key + after, tone: 'accent', ...button },
      { text: clean(does), tone: lit === `key:${key}` ? 'accent' : 'quiet', ...button },
    ]
    if (sizeOf(row) + sizeOf(next) > width) break
    row.push(...next)
  }
  return row
}

/** Columns at the right of a table. */
export interface Columns {
  heads: Row
  /** The cells they take together. */
  width: number
  /** One row's values, in the order of the columns. Quiet unless told otherwise. */
  cells: (values: readonly { text: string; tone?: Tone; bold?: boolean }[]) => Row
}

/** Lines columns up at the right of a table, each as wide as told. The last ones go first when `room` is short. */
export function columns(defs: readonly { name: string; width: number }[], room: number): Columns {
  const shown = defs.filter((_, i) => defs.slice(0, i + 1).reduce((sum, d) => sum + d.width, 0) <= room)
  const right = (text: string, width: number): string => ' '.repeat(Math.max(0, width - cells(text))) + (cells(text) > width ? fit(text, width) : text)
  return {
    heads: shown.map((d) => ({ text: right(d.name.toUpperCase(), d.width) })),
    width: shown.reduce((sum, d) => sum + d.width, 0),
    cells: (values) => shown.map((d, i) => ({ tone: 'quiet', ...values[i], text: right(values[i]?.text ?? '', d.width) })),
  }
}

/** A pane in three parts. The head and the foot stay in view, the body scrolls when it has to. */
export interface Screen<P = never, Line = Row<P>> {
  head: Row<P>[]
  body: Line[]
  foot: Row<P>[]
}

/**
 * A screen set to a height, its foot on the last row. `isTall` says that the
 * body does not fit and has to scroll. A height of null is a pane that is as
 * high as what it holds. `rowsOf` counts a line of the body that is higher
 * than one row, such as a diff Claude Code draws.
 */
export function stand<P, Line = Row<P>>(screen: Screen<P, Line>, height: number | null, rowsOf: (line: Line) => number = () => 1): Screen<P, Line | Row<P>> & { isTall: boolean } {
  const used = screen.head.length + screen.body.reduce((sum, line) => sum + rowsOf(line), 0) + screen.foot.length
  const spare = height === null ? 0 : height - used
  const air = Array.from({ length: Math.max(0, spare) }, () => BLANK as Row<P>)
  return { ...screen, body: air.length > 0 ? [...screen.body, ...air] : screen.body, isTall: spare < 0 }
}

/** Rows with a margin at their left. */
export const indent = <P>(rows: readonly Row<P>[], margin: number): Row<P>[] =>
  margin <= 0 ? [...rows] : rows.map((row) => [{ text: ' '.repeat(margin) }, ...row])
