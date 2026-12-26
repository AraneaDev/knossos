/**
 * What this session made worse and better, as the "This session" card says
 * it: worse first, then better, then the changed functions no test reaches,
 * then, neutral, what more files came to depend on. A few lines of each, and
 * how many more; one quiet line when there is nothing to say.
 *
 * Pure: the `session-verdict` answer and the session's changes in, rows out.
 */
import type { SessionChanges, SessionVerdict, VerdictLine } from '../../types'
import { DASH, parse } from './envelopes'
import { stamp } from './session-changes'
import { FAINT, HEADING, STATUS_COLOURS } from './palette'
import { clip } from './rows'
import { bodyLine, bodyRow, GUTTER } from './spacing'
import { grouped, padEnd, plural } from './text'
import type { Row, Segment } from './types'

/** What the session made worse and better from the wrapper's stdout; null for silence or anything unexpected. */
export function parseSessionVerdict(stdout: string): SessionVerdict | null {
  const parsed = parse(stdout, DASH, ['worse', 'better', 'reach', 'partial'], ['totals']) as SessionVerdict | null
  const named = (list: unknown): boolean => Array.isArray(list) && list.every(l => typeof l?.name === 'string')
  return parsed?.status !== 'ok' || [parsed.worse, parsed.better, parsed.reach, parsed.untested ?? []].every(named) ? parsed : null
}

/** A changed function no test reaches. */
type Untested = { name: string; path: string; line: number }

/** The verdict as the card draws it: this session's own lines, and how many came from changes made outside it. */
export type VerdictInput = {
  worse: VerdictLine[]
  better: VerdictLine[]
  reach: VerdictLine[]
  /** Null when git could not say what changed. */
  untested: Untested[] | null
  /** Lines whose every changed file was changed outside this session. */
  outside: number
  /** From when it counts, when that is later than the session's start. */
  from: string | null
  /** The lists that were cut short, so nothing is said about them. */
  partial: string[]
}

/** The most lines of each part the card shows. */
const SHOWN = { worse: 5, better: 3, untested: 3, reach: 3 } as const

/** Kept this long after the session began, the findings are not quite its start: the card says from when it counts. */
const LATE_MS = 120_000

const LISTS: Record<string, string> = { dead: 'unused code', cycles: 'cycles', violations: 'boundaries' }

/**
 * The verdict split by whose change it was. A line belongs outside only when
 * a file it is about was changed there and none was by this session; a line
 * about files nobody changed (a function whose last caller went) is this
 * session's, which is better seen once too often than not at all.
 */
export function verdictInput(verdict: SessionVerdict | null, changes: SessionChanges, start: string | null, began: number | null): VerdictInput | null {
  if (verdict === null || verdict.status !== 'ok' || verdict.began === null || verdict.since !== start) return null
  const origins = changes.origins ?? {}
  const outside = (paths: readonly (string | null)[]): boolean => {
    const known = paths.map(p => (p === null ? undefined : origins[p]))
    return known.includes('outside') && !known.includes('session')
  }
  let left = 0
  const own = <T extends { path: string | null; files?: string[] }>(lines: readonly T[]): T[] => lines.filter(l => {
    const theirs = outside([l.path, ...(l.files ?? [])])
    if (theirs) left += 1
    return !theirs
  })
  const at = verdict.began * 1000
  return {
    worse: own(verdict.worse),
    better: own(verdict.better),
    reach: own(verdict.reach),
    untested: verdict.untested === null ? null : own(verdict.untested),
    outside: left,
    from: began === null || at - began > LATE_MS ? stamp(at) : null,
    partial: verdict.partial.map(p => LISTS[p] ?? p),
  }
}

/** A component's short name: what follows its file, or its last two parts (`Job::run`). */
export function shortName(name: string): string {
  const own = name.slice(name.lastIndexOf('#') + 1)
  if (own !== name) return own
  if (name.includes('/')) return name.slice(name.lastIndexOf('/') + 1)
  return name.slice(name.lastIndexOf('\\') + 1).split('::').slice(-2).join('::')
}

const sizes = (l: VerdictLine): string => `${grouped(l.from ?? 0)} → ${grouped(l.to ?? 0)}`

/** What happened to a finding, in a few words: its subject apart, since that is what the eye looks for. */
export function verdictWords(l: VerdictLine): { what: string; subject: string } {
  if (l.type === 'dependents') return { what: `used by ${sizes(l)} files`, subject: shortName(l.name) }
  if (l.type === 'cycle') {
    const members = (l.members ?? [l.name]).map(shortName)
    const subject = members.length > 3 ? `${members.slice(0, 3).join(', ')} and ${members.length - 3} more` : members.join(', ')
    if (l.change === 'grew' || l.change === 'shrank') return { what: `cycle ${sizes(l)} members`, subject }
    return { what: l.change === 'new' ? 'new cycle' : 'cycle gone', subject }
  }
  if (l.type === 'boundary') {
    const [rule = '', source = '', target = ''] = l.name.split('|')
    return { what: l.change === 'new' ? 'breaks a boundary' : 'boundary kept again', subject: `${shortName(source)} → ${shortName(target)} (${rule})` }
  }
  const noun = { god: 'god class', long: 'long function', dead: 'unused' }[l.type]
  const subject = shortName(l.name)
  if (l.change === 'grew' || l.change === 'shrank') return { what: `${noun} ${sizes(l)} lines`, subject }
  if (l.change === 'new') return { what: l.type === 'dead' ? 'now unused' : `new ${noun}${l.to === undefined ? '' : `, ${grouped(l.to)} lines`}`, subject }
  return { what: l.type === 'dead' ? (l.removed ? 'unused code removed' : 'used again') : `${noun} ${l.removed ? 'removed' : 'split up'}`, subject }
}

/** Where to look, dim after the words. */
const place = (l: { path: string | null; line: number | null }): string => (l.path === null || l.path === '' ? '' : ` ${l.path}${l.line === null || l.line === 0 ? '' : `:${l.line}`}`)

/** Whether the verdict has anything of this session's to say. */
export const hasLines = (v: VerdictInput | null): boolean => v !== null && v.worse.length + v.better.length + v.reach.length + (v.untested?.length ?? 0) > 0

/** The label column of the card's lines. */
const LABEL = 'untested'.length + 2

/** The verdict's rows under the session's figures; none before there is a verdict. */
export function verdictRows(v: VerdictInput | null, columns: number): Row[] {
  if (v === null) return []
  const rows: Row[] = []
  const part = (key: string, label: string, colour: string | undefined, lines: { what: string; subject: string; place: string }[], most: number): void => {
    lines.slice(0, most).forEach((l, i) => {
      const head: Segment = { text: padEnd(i === 0 ? label : '', LABEL), ...(colour === undefined ? { dim: true } : { color: colour }) }
      const said: Segment[] = [...(l.what === '' ? [] : [{ text: `${l.what}: ` }]), { text: l.subject, color: HEADING }, { text: l.place, color: FAINT }]
      rows.push(bodyRow(`verdict-${key}-${i}`, clip([head, ...said], columns - GUTTER)))
    })
    if (lines.length > most) rows.push(bodyLine(`verdict-${key}-more`, `${padEnd('', LABEL)}and ${grouped(lines.length - most)} more`, columns))
  }
  const said = (lines: VerdictLine[]): { what: string; subject: string; place: string }[] => lines.map(l => ({ ...verdictWords(l), place: place(l) }))
  part('worse', 'worse', STATUS_COLOURS.warn, said(v.worse), SHOWN.worse)
  part('better', 'better', STATUS_COLOURS.ok, said(v.better), SHOWN.better)
  part('untested', 'untested', STATUS_COLOURS.warn, (v.untested ?? []).map(u => ({ what: '', subject: shortName(u.name), place: place(u) })), SHOWN.untested)
  part('reach', 'wider', undefined, said(v.reach), SHOWN.reach)
  if (rows.length === 0) rows.push(bodyLine('verdict-quiet', v.untested === null ? 'nothing got worse' : 'nothing got worse, no changed function without a test', columns))
  const notes = [
    v.outside > 0 ? `${plural(v.outside, 'more line comes', 'more lines come')} from changes made outside this session` : '',
    v.from === null ? '' : `compared with the graph of ${v.from}`,
    v.partial.length === 0 ? '' : `not compared: ${v.partial.join(', ')}`,
  ].filter(n => n !== '')
  if (notes.length > 0) rows.push(bodyLine('verdict-notes', notes.join(' · '), columns))
  return rows
}

/** What a question about the verdict lists: everything worse, then the untested functions, each with its place. */
export function verdictItems(v: VerdictInput | null): string[] {
  if (v === null) return []
  const worse = v.worse.map(l => {
    const { what } = verdictWords(l)
    return `${what}: ${l.type === 'cycle' ? (l.members ?? [l.name]).join(' -> ') : l.name.split('|').join(' ')}${place(l) === '' ? '' : ` at${place(l)}`}`
  })
  return [...worse, ...(v.untested ?? []).map(u => `changed, and no test reaches it: ${u.name} at${place(u)}`)]
}
