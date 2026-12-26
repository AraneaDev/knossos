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
import { HEADING, STATUS_COLOURS } from './palette'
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

/** The verdict as the card draws it: this session's own lines, and how many are about files it did not change. */
export type VerdictInput = {
  worse: VerdictLine[]
  better: VerdictLine[]
  reach: VerdictLine[]
  /** Null when git could not say what changed. */
  untested: Untested[] | null
  /** Lines about files this session did not change. */
  aside: number
  /** The parts the answer itself cut short: their counts are at least that. */
  cut: ReadonlySet<Part>
  /** From when it counts, when the findings kept are not those of the session's very start. */
  from: string | null
  /** The lists nothing can be said about. */
  partial: string[]
  /** A resumed session no longer knows its earlier edits, so nothing is told apart. */
  mixed: boolean
}

type Part = 'worse' | 'better' | 'reach' | 'untested'

/** The most lines of each part the card shows. */
const SHOWN = { worse: 5, better: 3, untested: 3, reach: 3 } as const

const LISTS: Record<string, string> = { dead: 'unused code', cycles: 'cycles', violations: 'boundaries', gods: 'god classes' }

/**
 * The verdict split by whose change it was. With the scan ledger a line is
 * set aside when a file it is about was changed outside and none by this
 * session: one about files nobody changed (a function whose last caller
 * went) is kept. Without it only the files the turns reported are known, so
 * a line must be about one of those. On the web (`whole`) everything since
 * the commit counts.
 *
 * An untested function must be in a file known to have changed since the
 * start: git also names what was already uncommitted then. Users gained are
 * this session's when it changed at least as many of them, or nobody else did.
 */
export function verdictInput(verdict: SessionVerdict | null, changes: SessionChanges, start: string | null, how: { whole?: boolean; mixed?: boolean } = {}): VerdictInput | null {
  if (verdict === null || verdict.status !== 'ok' || verdict.began === null || verdict.since !== start) return null
  const { whole = false, mixed = false } = how
  const origins = changes.origins
  const count = (paths: readonly (string | null)[], who: 'session' | 'outside'): number => paths.filter(p => p !== null && origins?.[p] === who).length
  const own = (l: VerdictLine): boolean => {
    if (whole || mixed) return true
    const paths = [l.path, ...(l.files ?? [])]
    if (origins === undefined) return paths.some(p => p !== null && changes.files[p] !== undefined)
    if (l.type === 'dependents') return count(l.files ?? [], 'outside') === 0 || count(l.files ?? [], 'session') >= (l.to ?? 0) - (l.from ?? 0)
    return count(paths, 'outside') === 0 || count(paths, 'session') > 0
  }
  let aside = 0
  const kept = (lines: readonly VerdictLine[]): VerdictLine[] => {
    const mine = lines.filter(own)
    aside += lines.length - mine.length
    return mine
  }
  const listed = { worse: verdict.worse, better: verdict.better, reach: verdict.reach, untested: verdict.untested ?? [] }
  return {
    worse: kept(verdict.worse),
    better: kept(verdict.better),
    reach: kept(verdict.reach),
    untested: verdict.untested?.filter(u => whole || (changes.files[u.path] !== undefined && (mixed || origins?.[u.path] !== 'outside'))) ?? null,
    aside,
    cut: new Set((Object.keys(listed) as Part[]).filter(k => verdict.totals[k] > listed[k].length)),
    from: verdict.exact ? null : stamp(verdict.began * 1000),
    partial: verdict.partial.map(p => LISTS[p] ?? p),
    mixed,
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
    return { what: l.change === 'new' ? 'breaks a boundary' : 'boundary break gone', subject: `${shortName(source)} → ${shortName(target)} (${rule})` }
  }
  const noun = l.type === 'god' ? 'god class' : 'long function'
  const subject = shortName(l.name)
  if (l.change === 'grew' || l.change === 'shrank') return { what: `${noun} ${sizes(l)} lines`, subject }
  if (l.type === 'dead') {
    if (l.change === 'new') return { what: l.tests === true ? 'now used only by tests' : 'now unused', subject }
    return { what: l.removed ? 'unused code removed' : 'used again', subject }
  }
  // Said of where it stands, not of what was done to it: a line or two may have taken it over the limit.
  if (l.change === 'new') return { what: `now a ${noun}${l.to === undefined ? '' : `, ${grouped(l.to)} lines`}`, subject }
  return { what: l.removed ? `${noun} removed` : `no longer a ${noun}`, subject }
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
  const part = (key: Part, label: string, colour: string | undefined, lines: { what: string; subject: string; place: string }[], most: number): void => {
    lines.slice(0, most).forEach((l, i) => {
      const head: Segment = { text: padEnd(i === 0 ? label : '', LABEL), ...(colour === undefined ? { dim: true } : { color: colour }) }
      const said: Segment[] = [...(l.what === '' ? [] : [{ text: `${l.what}: ` }]), { text: l.subject, color: HEADING }, { text: l.place, dim: true }]
      rows.push(bodyRow(`verdict-${key}-${i}`, clip([head, ...said], columns - GUTTER)))
    })
    if (lines.length > most) rows.push(bodyLine(`verdict-${key}-more`, `${padEnd('', LABEL)}and ${grouped(lines.length - most)}${v.cut.has(key) ? '+' : ''} more`, columns))
  }
  const said = (lines: VerdictLine[]): { what: string; subject: string; place: string }[] => lines.map(l => ({ ...verdictWords(l), place: place(l) }))
  part('worse', 'worse', STATUS_COLOURS.warn, said(v.worse), SHOWN.worse)
  part('better', 'better', STATUS_COLOURS.ok, said(v.better), SHOWN.better)
  part('untested', 'untested', STATUS_COLOURS.warn, (v.untested ?? []).map(u => ({ what: '', subject: shortName(u.name), place: place(u) })), SHOWN.untested)
  part('reach', 'wider', undefined, said(v.reach), SHOWN.reach)
  if (rows.length === 0) rows.push(bodyLine('verdict-quiet', v.untested === null ? 'nothing got worse' : 'nothing got worse, no changed function without a test', columns))
  const notes = [
    v.aside > 0 ? `${plural(v.aside, 'more line is', 'more lines are')} about files this session did not change` : '',
    v.mixed ? 'this session was resumed, so changes made outside it count too' : '',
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
