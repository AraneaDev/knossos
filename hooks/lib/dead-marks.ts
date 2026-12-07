/**
 * The Dead code card's marks: the components a person or the model marked
 * `intentional` or `false_positive`, which the dashboard takes out of the
 * dead-code total. The card counts what they hid in its note and lists each
 * mark after the candidates, so marked code reads as such instead of
 * vanishing.
 */
import type { Dashboard } from '../../types'
import type { Entry, Openable } from './views'
import { CERTAINTY, MARKED, REACH, kindLegend, legend, mark } from './marks'
import { NOTE_ROOM } from './cards'
import { absolute, placeText } from './paths'
import { button } from './rows'
import { cells, displayName, fit } from './text'

/** A component marked out of the dead-code total: `mark` is the annotation's kind, `note` why, `lost` when its component is gone. */
export type MarkedLine = Openable & { mark: 'intentional' | 'false_positive'; note: string; place: string; lost: boolean }
/** How many candidates each kind of mark hid, how many marks lost their component, and the marks; `truncated` when there are more than it lists. */
export type Marked = { intentional: number; falsePositive: number; lost: number; total: number; items: MarkedLine[]; truncated: boolean }

/** The dashboard's marks as the card shows them; null from a knossos that sends none. */
export function markedInput(marked: Dashboard['dead_code_marked'], root: string | null): Marked | null {
  if (marked === undefined) return null
  return {
    intentional: marked.intentional,
    falsePositive: marked.false_positive,
    lost: marked.lost,
    total: marked.total,
    truncated: marked.truncated,
    items: marked.items.map(m => ({
      // A lost one has no node kind: its name says whether it was a member.
      name: displayName({ name: m.name, canonical_name: m.canonical_name, kind: m.component_kind ?? (m.canonical_name.includes('::') ? 'method' : '') }),
      canonical: m.canonical_name,
      loc: root === null || m.path === null ? null : { path: absolute(root, m.path), line: m.line },
      mark: m.kind,
      note: m.value,
      place: m.lost ? 'component gone' : placeText(m.path, m.line),
      lost: m.lost,
    })),
  }
}

/**
 * Each mark as an entry after the candidates: in the gutter what kind it is
 * (or that its component is gone), its name, then its note dimmed where the
 * row has room; its place, or that its component is gone.
 */
export function markedEntries(items: MarkedLine[], offset: number, selected: number): Entry[] {
  return items.map((c, i) => ({
    selected: offset + i === selected,
    mark: mark(c.lost ? MARKED.lost : c.mark === 'intentional' ? MARKED.intentional : MARKED.falsePositive),
    place: c.place,
    whole: c.lost ? (true as const) : undefined,
    loc: c.loc ?? null,
    // The note is part of what the row says, so the column makes room for it; it gives way first.
    need: cells(c.name) + (c.note === '' ? 0 : 3 + cells(c.note)),
    main: width => {
      const name = button(`row:${offset + i}`, fit(c.name, width))
      const room = width - cells(c.name) - 3
      return c.note === '' || room < 4 ? [name] : [name, { text: ` · ${fit(c.note, room)}`, dim: true }]
    },
  }))
}

/** What the Dead code card says it holds, as {@link deadNote} reads it. */
export type DeadCounts = { total: string; probable: number | null; testOnly: number | null; items: { kind: string }[]; marked: Marked | null }

/**
 * The Dead code card's note in `columns`: the total, how many are probable
 * and how many only tests reach, how many are listed, what the marks hid,
 * then the kinds the rows show. Too long, the kinds go first, then the
 * marks' counts, whose rows still show their marks.
 */
export function deadNote(dead: DeadCounts, columns: number): string {
  // The probable and test-only counts beside the total, so the card does not read as that much dead code.
  const sure = dead.total === '0' ? '' : ((key: string) => (key === '' ? '' : ` · ${key}`))(legend([[CERTAINTY.probable, dead.probable ?? 0], [REACH.testsOnly, dead.testOnly ?? 0]]))
  const listed = dead.items.length > 0 && dead.total !== String(dead.items.length) ? `${dead.total}${sure} · first ${dead.items.length}` : `${dead.total}${sure}`
  const marks = dead.marked === null ? '' : legend([[MARKED.intentional, dead.marked.intentional], [MARKED.falsePositive, dead.marked.falsePositive], [MARKED.lost, dead.marked.lost]])
  // A mark list cut short says so in every fallback, since its rows cannot.
  const cut = dead.marked?.truncated === true ? ` · first ${dead.marked.items.length} marks` : ''
  const counted = marks === '' ? `${listed}${cut}` : `${listed} · ${marks}${cut}`
  const kinds = kindLegend(dead.items.map(c => c.kind))
  const keyed = kinds === '' ? counted : `${counted} · ${kinds}`
  return [keyed, counted, `${listed}${cut}`].find(note => cells('Dead code') + cells(note) + NOTE_ROOM <= columns) ?? `${listed}${cut}`
}
