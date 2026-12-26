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
  status: 'ok', since: 's1', snapshot_id: 's2', began: 1000, worse: [], better: [], reach: [], untested: [],
  totals: { worse: 0, better: 0, reach: 0, untested: 0 }, partial: [], ...over,
})
const changes = (origins: Record<string, 'session' | 'outside'> = {}): SessionChanges => ({ ...NO_CHANGES, origins })
const shown = (v: SessionVerdict, c = changes(), columns = 100): string[] => verdictRows(verdictInput(v, c, 's1', 1_000_000), columns).map(r => rawText(r).trim())

describe('what a session made worse and better', () => {
  it('says worse, then better, then untested, then what more files use, a few of each', () => {
    const rows = shown(verdict({
      worse: Array.from({ length: 7 }, (_, i) => line({ name: `src/a.ts#f${i}`, to: 210 })),
      better: [line({ type: 'god', change: 'gone', name: 'App\\Store', path: 'src/Store.php', line: 1 })],
      untested: [{ name: 'src/b.ts#lonely', path: 'src/b.ts', line: 9 }],
      reach: [line({ type: 'dependents', change: 'grew', name: 'src/c.ts#shared', path: 'src/c.ts', from: 8, to: 1200 })],
    }))
    expect(rows.map(r => r.replace(/ +/g, ' '))).toEqual([
      'worse new long function, 210 lines: f0 src/a.ts:4',
      ...[1, 2, 3, 4].map(i => `new long function, 210 lines: f${i} src/a.ts:4`),
      'and 2 more',
      'better god class split up: Store src/Store.php:1',
      'untested lonely src/b.ts:9',
      'wider used by 8 → 1,200 files: shared src/c.ts:4',
    ])
  })

  it('is one quiet line when nothing changed for the worse, and claims no tests when git could not say', () => {
    expect(shown(verdict())).toEqual(['nothing got worse, no changed function without a test'])
    expect(shown(verdict({ untested: null }))).toEqual(['nothing got worse'])
  })

  it('is absent before it is read, and for the start of another session', () => {
    expect(verdictInput(null, changes(), 's1', null)).toBeNull()
    expect(verdictInput(verdict({ began: null }), changes(), 's1', null)).toBeNull()
    expect(verdictInput(verdict(), changes(), 's0', null)).toBeNull()
    expect(verdictRows(null, 80)).toEqual([])
  })

  it('counts apart what only changes outside this session made', () => {
    const worse = [line({ path: 'src/theirs.ts' }), line({ path: 'src/mine.ts' }), line({ path: 'src/unchanged.ts' }), line({ type: 'cycle', path: 'src/theirs.ts', files: ['src/theirs.ts', 'src/mine.ts'] })]
    const v = verdictInput(verdict({ worse }), changes({ 'src/theirs.ts': 'outside', 'src/mine.ts': 'session' }), 's1', 1_000_000)!
    expect([v.worse.length, v.outside]).toEqual([3, 1])
    expect(rawText(verdictRows(v, 100).at(-1)!)).toContain('1 more line comes from changes made outside this session')
  })

  it('says from when it counts when that is later than the session, and which lists it could not compare', () => {
    const notes = (began: number): string => rawText(verdictRows(verdictInput(verdict({ partial: ['dead'] }), changes(), 's1', began), 120).at(-1)!)
    expect(notes(1_000_000)).toMatch(/^ +not compared: unused code *$/)
    expect(notes(0)).toMatch(/compared with the graph of 1970-01-01 \d\d:\d\d · not compared: unused code/)
  })

  it('fits every width', () => {
    const v = verdict({ worse: [line({ type: 'cycle', name: 'a', members: ['A\\VeryLongName', 'B\\VeryLongName', 'C', 'D', 'E'] })], partial: ['dead', 'violations', 'cycles'] })
    for (const columns of [30, 40, 60, 100, 200]) {
      for (const r of verdictRows(verdictInput(v, changes(), 's1', 0), columns)) expect(rowWidth(r), rawText(r)).toBeLessThanOrEqual(columns)
    }
  })

  it('names each kind of change in its own words', () => {
    const words = (over: Partial<VerdictLine>): string => Object.values(verdictWords(line(over))).join(': ')
    expect(words({ type: 'cycle', name: 'A', members: ['X\\A', 'X\\B', 'X\\C', 'X\\D'] })).toBe('new cycle: A, B, C and 1 more')
    expect(words({ type: 'cycle', change: 'gone', members: ['A', 'B'] })).toBe('cycle gone: A, B')
    expect(words({ type: 'cycle', change: 'grew', members: ['A', 'B'], from: 2, to: 3 })).toBe('cycle 2 → 3 members: A, B')
    expect(words({ type: 'boundary', name: 'layers|src/a.ts#x|src/b.ts#y' })).toBe('breaks a boundary: x → y (layers)')
    expect(words({ type: 'boundary', change: 'gone', name: 'layers|a|b' })).toBe('boundary kept again: a → b (layers)')
    expect(words({ type: 'dead' })).toBe('now unused: run')
    expect(words({ type: 'dead', change: 'gone' })).toBe('used again: run')
    expect(words({ type: 'dead', change: 'gone', removed: true })).toBe('unused code removed: run')
    expect(words({ change: 'shrank', from: 900, to: 300 })).toBe('long function 900 → 300 lines: run')
    expect(words({ type: 'god', change: 'gone', removed: true })).toBe('god class removed: run')
    expect(['App\\Job::run', 'src/x/file.ts', 'pkg.mod'].map(shortName)).toEqual(['Job::run', 'file.ts', 'pkg.mod'])
  })

  it('asks Claude about everything worse and untested, and offers nothing without either', () => {
    const ask = (v: SessionVerdict) => cardAsk({ tab: 'overview', selected: 0, detail: null, driftOpen: false, drift: null, verdict: verdictInput(v, changes(), 's1', 1_000_000) } as unknown as PaneInput)
    const asked = ask(verdict({ worse: [line({ to: 210 })], better: [line({ name: 'better' })], untested: [{ name: 'src/b.ts#lonely', path: 'src/b.ts', line: 9 }] }))!
    expect(asked).toMatchObject({ card: 'verdict', items: 2, total: '2' })
    expect(asked.text).toContain('Knossos lists 2 things this session made worse or left untested. Which')
    expect(asked.text).toContain('1. new long function, 210 lines: src/a.ts#run at src/a.ts:4\n2. changed, and no test reaches it: src/b.ts#lonely at src/b.ts:9')
    expect(asked.text).not.toContain('better')
    expect(ask(verdict({ better: [line({})] }))).toBeNull()
  })
})
