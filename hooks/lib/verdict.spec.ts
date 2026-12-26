import { describe, expect, it } from 'vitest'
import type { SessionChanges, SessionVerdict, VerdictLine } from '../../types'
import { cardAsk } from './card-ask'
import type { PaneInput } from './pane-types'
import { NO_CHANGES } from './session-changes'
import { rawText } from './__tests__/plain-text'
import { rowWidth } from './rows'
import { shortName, verdictInput, verdictRows, verdictWords } from './verdict'

const line = (over: Partial<VerdictLine>): VerdictLine => ({ type: 'long', change: 'new', name: 'src/a.ts#run', path: 'src/a.ts', line: 4, ...over })
const verdict = (over: Partial<SessionVerdict> = {}): SessionVerdict => ({
  status: 'ok', since: 's1', snapshot_id: 's2', began: 1000, exact: true, worse: [], better: [], reach: [], untested: [],
  totals: { worse: 0, better: 0, reach: 0, untested: 0 }, partial: [], ...over,
})
const file = { status: 'changed' as const, dependents: 0, boundaries: [], boundary: null }
const changes = (origins: Record<string, 'session' | 'outside'> = { 'src/b.ts': 'session' }): SessionChanges => ({ ...NO_CHANGES, origins, files: Object.fromEntries(Object.keys(origins).map(p => [p, file])) })
const shown = (v: SessionVerdict, c = changes(), columns = 100): string[] => verdictRows(verdictInput(v, c, 's1'), columns).map(r => rawText(r).trim())

describe('what a session made worse and better', () => {
  it('says worse, then better, then untested, then what more files use, a few of each', () => {
    const rows = shown(verdict({
      worse: Array.from({ length: 7 }, (_, i) => line({ name: `src/a.ts#f${i}`, to: 210 })),
      better: [line({ type: 'god', change: 'gone', name: 'App\\Store', path: 'src/Store.php', line: 1 })],
      untested: [{ name: 'src/b.ts#lonely', path: 'src/b.ts', line: 9 }],
      reach: [line({ type: 'dependents', change: 'grew', name: 'src/c.ts#shared', path: 'src/c.ts', from: 8, to: 1200 })],
    }))
    expect(rows.map(r => r.replace(/ +/g, ' '))).toEqual([
      'worse now a long function, 210 lines: f0 src/a.ts:4',
      ...[1, 2, 3, 4].map(i => `now a long function, 210 lines: f${i} src/a.ts:4`),
      'and 2 more',
      'better no longer a god class: Store src/Store.php:1',
      'untested lonely src/b.ts:9',
      'wider used by 8 → 1,200 files: shared src/c.ts:4',
    ])
  })

  it('is one quiet line when nothing changed for the worse, and claims no tests when git could not say', () => {
    expect(shown(verdict())).toEqual(['nothing got worse, no changed function without a test'])
    expect(shown(verdict({ untested: null }))).toEqual(['nothing got worse'])
  })

  it('is absent before it is read, and for the start of another session', () => {
    expect(verdictInput(null, changes(), 's1')).toBeNull()
    expect(verdictInput(verdict({ began: null }), changes(), 's1')).toBeNull()
    expect(verdictInput(verdict(), changes(), 's0')).toBeNull()
    expect(verdictRows(null, 80)).toEqual([])
  })

  it('sets apart what is about files only others changed, cycles by the files of their members', () => {
    const worse = [
      line({ path: 'src/theirs.ts' }), line({ path: 'src/mine.ts' }), line({ path: 'src/unchanged.ts' }),
      line({ type: 'cycle', path: null, files: ['src/theirs.ts', 'src/mine.ts'] }), line({ type: 'cycle', path: null, files: ['src/theirs.ts'] }),
    ]
    const v = verdictInput(verdict({ worse }), changes({ 'src/theirs.ts': 'outside', 'src/mine.ts': 'session' }), 's1')!
    expect([v.worse.length, v.aside]).toEqual([3, 2])
    expect(rawText(verdictRows(v, 100).at(-1)!)).toContain('2 more lines are about files this session did not change')
  })

  it('credits new users to the session only when it changed as many as were gained, or nobody else changed any', () => {
    const reach = [line({ type: 'dependents', change: 'grew', from: 4, to: 9, files: ['t1', 't2', 't3', 't4', 't5', 'm1', 'old'] })]
    const theirs = { t1: 'outside', t2: 'outside', t3: 'outside', t4: 'outside', t5: 'outside' } as const
    expect(verdictInput(verdict({ reach }), changes({ ...theirs, m1: 'session' }), 's1')!.reach).toEqual([])
    expect(verdictInput(verdict({ reach }), changes({ m1: 'session' }), 's1')!.reach).toHaveLength(1)
  })

  it('says untested only of files known to have changed since the start, not of what was uncommitted before it', () => {
    const untested = [{ name: 'src/old.ts#before', path: 'src/old.ts', line: 1 }, { name: 'src/b.ts#lonely', path: 'src/b.ts', line: 9 }, { name: 'src/t.ts#x', path: 'src/t.ts', line: 9 }]
    expect(verdictInput(verdict({ untested }), changes({ 'src/b.ts': 'session', 'src/t.ts': 'outside' }), 's1')!.untested!.map(u => u.path)).toEqual(['src/b.ts'])
    expect(verdictInput(verdict({ untested }), changes({}), 's1', { whole: true })!.untested).toHaveLength(3)
  })

  it('without the scan ledger keeps only lines about files the turns reported', () => {
    const reported: SessionChanges = { ...NO_CHANGES, files: { 'src/a.ts': file } }
    const v = verdictInput(verdict({ worse: [line({}), line({ path: 'src/other.ts' })] }), reported, 's1')!
    expect([v.worse.length, v.aside]).toEqual([1, 1])
  })

  it('tells nothing apart in a resumed session, and says so', () => {
    const v = verdictInput(verdict({ worse: [line({ path: 'src/t.ts' })] }), changes({ 'src/t.ts': 'outside' }), 's1', { mixed: true })!
    expect([v.worse.length, v.aside]).toEqual([1, 0])
    expect(rawText(verdictRows(v, 100).at(-1)!)).toContain('this session was resumed, so changes made outside it count too')
  })

  it('gives a count the answer cut short as at least that', () => {
    const v = verdict({ worse: Array.from({ length: 6 }, () => line({ to: 200 })), totals: { worse: 240, better: 0, reach: 0, untested: 0 } })
    expect(shown(v).at(-1)).toBe('and 1+ more')
  })

  it('says from when it counts when that is not the start itself, and which lists it could not compare', () => {
    const notes = (exact: boolean): string => rawText(verdictRows(verdictInput(verdict({ exact, partial: ['dead', 'gods'] }), changes(), 's1'), 120).at(-1)!)
    expect(notes(true)).toMatch(/^ +not compared: unused code, god classes *$/)
    expect(notes(false)).toMatch(/compared with the graph of 1970-01-01 \d\d:\d\d · not compared: unused code/)
  })

  it('fits every width', () => {
    const v = verdict({ worse: [line({ type: 'cycle', name: 'a', members: ['A\\VeryLongName', 'B\\VeryLongName', 'C', 'D', 'E'] })], partial: ['dead', 'violations', 'cycles'] })
    for (const columns of [30, 40, 60, 100, 200]) {
      for (const r of verdictRows(verdictInput(v, changes(), 's1'), columns)) expect(rowWidth(r), rawText(r)).toBeLessThanOrEqual(columns)
    }
  })

  it('names each kind of change in its own words', () => {
    const words = (over: Partial<VerdictLine>): string => Object.values(verdictWords(line(over))).join(': ')
    expect(words({ type: 'cycle', name: 'A', members: ['X\\A', 'X\\B', 'X\\C', 'X\\D'] })).toBe('new cycle: A, B, C and 1 more')
    expect(words({ type: 'cycle', change: 'gone', members: ['A', 'B'] })).toBe('cycle gone: A, B')
    expect(words({ type: 'cycle', change: 'grew', members: ['A', 'B'], from: 2, to: 3 })).toBe('cycle 2 → 3 members: A, B')
    expect(words({ type: 'boundary', name: 'layers|src/a.ts#x|src/b.ts#y' })).toBe('breaks a boundary: x → y (layers)')
    expect(words({ type: 'boundary', change: 'gone', name: 'layers|a|b' })).toBe('boundary break gone: a → b (layers)')
    expect(words({ type: 'dead' })).toBe('now unused: run')
    expect(words({ type: 'dead', tests: true })).toBe('now used only by tests: run')
    expect(words({ type: 'god', change: 'gone' })).toBe('no longer a god class: run')
    expect(words({ type: 'dead', change: 'gone' })).toBe('used again: run')
    expect(words({ type: 'dead', change: 'gone', removed: true })).toBe('unused code removed: run')
    expect(words({ change: 'shrank', from: 900, to: 300 })).toBe('long function 900 → 300 lines: run')
    expect(words({ type: 'god', change: 'gone', removed: true })).toBe('god class removed: run')
    expect(['App\\Job::run', 'src/x/file.ts', 'pkg.mod'].map(shortName)).toEqual(['Job::run', 'file.ts', 'pkg.mod'])
  })

  it('asks Claude about everything worse and untested, and offers nothing without either', () => {
    const ask = (v: SessionVerdict) => cardAsk({ tab: 'overview', selected: 0, detail: null, driftOpen: false, drift: null, verdict: verdictInput(v, changes(), 's1') } as unknown as PaneInput)
    const asked = ask(verdict({ worse: [line({ to: 210 })], better: [line({ name: 'better' })], untested: [{ name: 'src/b.ts#lonely', path: 'src/b.ts', line: 9 }] }))!
    expect(asked).toMatchObject({ card: 'verdict', items: 2, total: '2' })
    expect(asked.text).toContain('Knossos lists 2 things this session made worse or left untested. Which')
    expect(asked.text).toContain('1. now a long function, 210 lines: src/a.ts#run at src/a.ts:4\n2. changed, and no test reaches it: src/b.ts#lonely at src/b.ts:9')
    expect(asked.text).not.toContain('better')
    expect(ask(verdict({ better: [line({})] }))).toBeNull()
  })
})
