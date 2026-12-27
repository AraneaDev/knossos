/**
 * The marks on the Issues tab: the components a person or the model marked
 * `intentional` or `false_positive`, which the dashboard takes out of the
 * dead-code total. They have a card of their own beside Dead code, which
 * counts what they hid in its title and lists each mark, so marked code
 * reads as such without passing for dead code.
 */
import type { Dashboard } from '../../types'
import type { Entry, Openable } from './views'
import { SEVERITY, CERTAINTY, MARKED, REACH, kindLegend, legend, mark } from './marks'
import { NOTE_ROOM, noteOf } from './cards'
import type { Block, Section } from './cards'
import { absolute, placeText } from './paths'
import { button, moreListedRow } from './rows'
import type { Row } from './types'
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
export type DeadCounts = { total: string; probable: number | null; testOnly: number | null; items: { kind: string }[] }

/**
 * The Dead code card's note in `columns`: the total, how many are probable
 * and how many only tests reach, how many are listed, then the kinds the
 * rows show, which go first when it is too long.
 */
export function deadNote(dead: DeadCounts, columns: number): string {
  if (dead.total === '0') return `${SEVERITY.ok.glyph} 0`
  // The probable and test-only counts beside the total, so the card does not read as that much dead code.
  const sure = ((key: string) => (key === '' ? '' : ` · ${key}`))(legend([[CERTAINTY.probable, dead.probable ?? 0], [REACH.testsOnly, dead.testOnly ?? 0]]))
  const listed = dead.items.length > 0 && dead.total !== String(dead.items.length) ? `${dead.total}${sure} · first ${dead.items.length}` : `${dead.total}${sure}`
  const kinds = kindLegend(dead.items.map(c => c.kind))
  const keyed = kinds === '' ? listed : `${listed} · ${kinds}`
  return cells('Dead code') + cells(keyed) + NOTE_ROOM <= columns ? keyed : listed
}

/** Whether there is anything to show in the marks' card: a knossos that sends none, or no marks at all, gets none. */
export const hasMarks = (marked: Marked | null): marked is Marked => marked !== null && marked.total + marked.intentional + marked.falsePositive > 0

const MARKED_TITLE = 'Marked, not counted'

/**
 * The marks' card: in its title what each kind hid from the dead-code total
 * and how many marks lost their component; its rows the marks, lost ones
 * first, listed by `list` as the other Issues cards are, and a last row
 * saying how many it left out when the dashboard sent fewer than there are.
 */
export function markedBlock(marked: Marked, entries: Entry[], list: (entries: Entry[], at: { columns: number; limit: number; scrolled?: number }) => { body: Row[]; window: Section['window'] }, min: number): Block {
  return {
    key: 'marked',
    grow: { length: entries.length, min },
    make: (columns, limit, scrolled) => {
      const counts = legend([[MARKED.intentional, marked.intentional], [MARKED.falsePositive, marked.falsePositive], [MARKED.lost, marked.lost]])
      const note = cells(MARKED_TITLE) + cells(counts) + NOTE_ROOM <= columns ? counts : ''
      const { body, window } = list(entries, { columns, limit, scrolled })
      const more = moreListedRow('marked-more', marked.total, marked.items.length, columns, { kind: 'marks' })
      return { key: 'marked', title: MARKED_TITLE, note: noteOf(note), body: [...body, ...more], empty: 'none', ...(window === undefined ? {} : { window }) }
    },
  }
}
