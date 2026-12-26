/**
 * The Issues tab's cards of code that is large for what depends on it: the
 * complexity hotspots, by file, the god classes, by class, and the long
 * functions.
 */
import type { Dashboard } from '../../types'
import type { Block } from './cards'
import { noteOf, windowedTable } from './cards'
import { locIn } from './loc'
import { SEVERITY, mark } from './marks'
import type { Hues } from './palette'
import { inList } from './rows'
import type { Tier } from './table'
import { numberWidth, tableHead, tableRow, tableSpec, withDependents } from './table'
import { shortName } from './text'
import type { Loc, Row } from './types'

/** How few rows a list on the Issues tab may shrink to. */
export const ISSUES_MIN = 3

/** Where a list stands in the marker's walk. */
export type WalkPart = { offset: number; length: number }

/** The marker's index in one list of the walk, -1 when it is on another. */
export const localTo = (part: WalkPart, selected: number): number => inList(selected - part.offset, part.length)

/** A file a change is risky in: its lines times its dependents. */
export type Hotspot = { path: string; lines: number; dependents: number; score: number; loc: Loc | null }

/** The classes that carry too much; `searched` is false when the search stopped, or judged by settings it could not read. */
export type GodClasses = { total: number; searched: boolean; items: { name: string; canonical: string; lines: number; methods: number; uses: number; loc: Loc | null }[] }

/** The god classes of a dashboard; undefined when the knossos that answered does not say. */
export function godClassesInput(d: Dashboard): GodClasses | undefined {
  if (d.god_classes === undefined) return undefined
  return {
    total: d.presentation?.god_classes?.found ?? d.god_classes.length,
    searched: (d.sections?.god_classes?.state ?? 'complete') === 'complete',
    items: d.god_classes.map(c => ({ name: shortName(c.component), canonical: c.component, lines: c.lines, methods: c.methods, uses: c.fan_out, loc: locIn(d.project_root, c.path, c.line) })),
  }
}

/** The functions too long to follow, by their own lines. */
export type LongFunctions = { total: number; items: { name: string; canonical: string; place: string; lines: number; limit: number; loc: Loc | null }[] }

/** The long functions of a dashboard; undefined when the knossos that answered does not say. */
export function longFunctionsInput(d: Dashboard): LongFunctions | undefined {
  if (d.long_functions === undefined) return undefined
  return {
    total: d.long_functions.total,
    items: d.long_functions.items.map(f => ({ name: shortName(f.component), canonical: f.component, place: `${f.path}:${f.line}`, lines: f.lines, limit: f.limit, loc: locIn(d.project_root, f.path, f.line) })),
  }
}

/** The complexity hotspots' card: each file's path, a bar of its score (lines times dependents) and the two figures. */
export function hotBlock(list: Hotspot[], selected: number, part: WalkPart, tier: Tier, hues: Hues): Block {
  return {
    key: 'hotspots',
    grow: { length: list.length, min: ISSUES_MIN },
    make: (columns, limit, scrolled) => {
      const max = Math.max(0, ...list.map(f => f.score))
      const { rows, window } = windowedTable('hot-window', list, { columns, limit, local: localTo(part, selected), scrolled, walk: part.offset }, (shown, start) => {
        // The bar draws the score (lines times dependents); the two figures it is made of stand beside it.
        const { title, spec } = withDependents(t => tableSpec(columns, shown.map(f => f.path), [], [numberWidth('lines', shown.map(f => f.lines), tier), numberWidth(t, shown.map(f => f.dependents), tier)], 56, { tier }), tier)
        const head: Row[] = list.length === 0 ? [] : [tableHead('hot-cols', spec, { name: 'file', boundary: '', numbers: ['lines', title] })]
        return [
          ...head,
          ...shown.map((f, n) => {
            const i = start + n
            return tableRow(`hot-${i}`, { name: f.path, boundary: null, values: [f.lines, f.dependents], barValue: f.score, max, path: true, press: `row:${part.offset + i}`, selected: part.offset + i === selected }, spec, hues)
          }),
        ]
      })
      return { key: 'hotspots', title: 'Complexity hotspots', note: noteOf(list.length > 0 ? 'lines × dependents' : ''), body: rows, empty: 'none', window }
    },
  }
}

/** The god classes' card: each class with a bar of its lines, and its lines, methods and classes used. */
export function godBlock(gods: GodClasses | undefined, selected: number, part: WalkPart, tier: Tier, hues: Hues): Block {
  const title = 'God classes'
  const list = gods?.items ?? []
  return {
    key: 'gods',
    grow: { length: list.length, min: ISSUES_MIN },
    make: (columns, limit, scrolled) => {
      if (gods === undefined) return { key: 'gods', title, note: noteOf('not reported'), body: [], empty: 'not reported' }
      if (list.length === 0) return { key: 'gods', title, note: gods.searched ? [mark(SEVERITY.ok, ' 0')] : noteOf('unchecked'), body: [], empty: gods.searched ? 'none' : 'unchecked' }
      const max = Math.max(0, ...list.map(c => c.lines))
      const { rows, window } = windowedTable('god-window', list, { columns, limit, local: localTo(part, selected), scrolled, walk: part.offset }, (shown, start) => {
        const spec = tableSpec(columns, shown.map(c => c.name), [], [numberWidth('lines', shown.map(c => c.lines), tier), numberWidth('methods', shown.map(c => c.methods), tier), numberWidth('uses', shown.map(c => c.uses), tier)], 56, { tier })
        return [
          tableHead('god-cols', spec, { name: 'class', boundary: '', numbers: ['lines', 'methods', 'uses'] }),
          ...shown.map((c, n) => {
            const i = part.offset + start + n
            return tableRow(`god-${start + n}`, { name: c.name, boundary: null, values: [c.lines, c.methods, c.uses], barValue: c.lines, max, press: `row:${i}`, selected: i === selected }, spec, hues)
          }),
        ]
      })
      return { key: 'gods', title, note: [mark(SEVERITY.warn, ` ${gods.total}${gods.searched ? '' : '+'}`)], body: rows, empty: 'none', window }
    },
  }
}

/** The long functions' card: each with a bar of how far it is over its limit, its own lines and the limit. */
export function longBlock(long: LongFunctions, selected: number, part: WalkPart, tier: Tier, hues: Hues): Block {
  const title = 'Long functions'
  const list = long.items
  return {
    key: 'long',
    grow: { length: list.length, min: ISSUES_MIN },
    make: (columns, limit, scrolled) => {
      if (list.length === 0) return { key: 'long', title, note: [mark(SEVERITY.ok, ' 0')], body: [], empty: 'none' }
      const max = Math.max(...list.map(f => f.lines / f.limit))
      const { rows, window } = windowedTable('long-window', list, { columns, limit, local: localTo(part, selected), scrolled, walk: part.offset }, (shown, start) => {
        const spec = tableSpec(columns, shown.map(f => f.name), [], [numberWidth('lines', shown.map(f => f.lines), tier), numberWidth('limit', shown.map(f => f.limit), tier)], 56, { tier })
        return [
          tableHead('long-cols', spec, { name: 'function', boundary: '', numbers: ['lines', 'limit'] }),
          ...shown.map((f, n) => {
            const i = part.offset + start + n
            return tableRow(`long-${start + n}`, { name: f.name, boundary: null, values: [f.lines, f.limit], barValue: f.lines / f.limit, max, press: `row:${i}`, selected: i === selected }, spec, hues)
          }),
        ]
      })
      return { key: 'long', title, note: [mark(SEVERITY.warn, ` ${long.total}`)], body: rows, empty: 'none', window }
    },
  }
}
