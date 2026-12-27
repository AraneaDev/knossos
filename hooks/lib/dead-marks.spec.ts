import { describe, expect, it } from 'vitest'
import { deadNote } from './dead-marks'
import type { Dashboard, DeadCodeMark } from '../../types'
import { issueRows } from './__tests__/tabs'
import { findRow, plainText } from './__tests__/plain-text'
import { rowWidth } from './layout'
import type { Row } from './types'
import { issueCount, issuesInput, issuesList, issuesWalk } from './views'

const candidate = (name: string, reachability: string) => ({ name, canonical_name: `App\\${name}`, kind: 'method', boundary: null, reachability, confidence: 'probable', path: 'src/Old.php', line: 4 })

const MARKS: DeadCodeMark[] = [
  { name: 'Gone', canonical_name: 'App\\Gone', kind: 'false_positive', value: 'called by reflection', author: 'model', lost: true, component_kind: null, path: null, line: null },
  // A scanner names a method by itself; the row names its owner too, as a candidate's does.
  { name: 'keep', canonical_name: 'App\\Api::keep', kind: 'intentional', value: 'plugin API', author: 'user', lost: false, component_kind: 'method', path: 'src/Api.php', line: 12 },
  { name: 'run', canonical_name: 'App\\Hook::run', kind: 'false_positive', value: 'called by the framework', author: 'model', lost: false, component_kind: 'method', path: 'src/Hook.php', line: 3 },
]

/** The fields the Issues tab reads, with two candidates and, unless `marked` is null, three marks. */
const dash = (marked: Dashboard['dead_code_marked'] | null = { intentional: 3, false_positive: 1, lost: 1, total: 3, items: MARKS, truncated: false }): Dashboard =>
  ({
    project_root: '/work/app',
    dead_code_candidates: 9,
    dead_code_probable: 2,
    dead_code_test_only: 1,
    dead_code_truncated: false,
    dead_code: [candidate('oldOne', 'unreferenced'), candidate('testedOne', 'test_only')],
    ...(marked === null ? {} : { dead_code_marked: marked }),
  }) as unknown as Dashboard

const rows = (d: Dashboard, columns: number): Row[] => issueRows(issuesInput(d), -1, columns)
const head = (title: string) => (d: Dashboard, columns: number): string | undefined =>
  rows(d, columns)
    .map(plainText)
    .find(l => l.includes(title))
const deadHead = head('DEAD CODE')
const markedHead = head('MARKED, NOT COUNTED')

describe('marked dead code', () => {
  it('checks off dead code when there is none, as the other cards do, and not when it is unknown', () => {
    const none = { total: '0', probable: 0, testOnly: 0, items: [] }
    expect(deadNote(none, 80)).toBe('✓ 0')
    expect(deadNote({ ...none, total: '0+' }, 80)).toBe('0+')
  })

  it('keeps the Dead code card to the candidates: its note counts only them', () => {
    // Wide, the marks' card stands beside it on the same line: only the Dead code card's own part is read.
    const own = deadHead(dash(), 300)!.split('MARKED, NOT COUNTED')[0]
    expect(own).toMatch(/DEAD CODE +9 · ◕ 2 probable · ◐ 1 tests only · first 2 · m method/)
    expect(own).not.toMatch(/intentional|false positive|lost/)
    const dead = rows(dash(), 120).filter(r => /^dead-\d+$/.test(r.key)).map(plainText)
    expect(dead).toHaveLength(2)
    expect(dead.join('\n')).not.toMatch(/Gone|Api::keep|Hook::run/)
  })

  it('gives the marks a card of their own, its title counting what they hid', () => {
    expect(markedHead(dash(), 120)).toMatch(/MARKED, NOT COUNTED +✓ 3 intentional · ≠ 1 false positive · ▲ 1 lost$/)
    // Too narrow for the counts, the card still says what it is.
    expect(markedHead(dash(), 40)).toMatch(/MARKED, NOT COUNTED/)
  })

  it('lists each mark in that card, marked by its kind and followed by its note, lost ones first', () => {
    const at = (key: string) => plainText(findRow(rows(dash(), 120), key)!)
    expect(at('marked-0')).toMatch(/^ ▲ Gone · called by reflection +component gone/)
    expect(at('marked-1')).toMatch(/^ ✓ Api::keep · plugin API +src\/Api\.php:12/)
    expect(at('marked-2')).toMatch(/^ ≠ Hook::run · called by the framework +src\/Hook\.php:3/)
    // Narrower, the note gives way before the name and the place.
    expect(plainText(findRow(rows(dash(), 40), 'marked-2')!)).toMatch(/^ ≠ Hook::run · called ?… +src\/Hook\.php:3/)
  })

  it('walks the marks after the candidates, each opening its component, without counting them as issues', () => {
    const issues = issuesInput(dash())
    expect(issuesWalk(issues).dead).toEqual({ offset: 0, length: 2 })
    expect(issuesWalk(issues).marked).toEqual({ offset: 2, length: 3 })
    expect(issuesList(issues).map(i => i.canonical)).toEqual(['App\\oldOne', 'App\\testedOne', 'App\\Gone', 'App\\Api::keep', 'App\\Hook::run'])
    expect(issuesList(issues)[3]?.loc).toEqual({ path: '/work/app/src/Api.php', line: 12 })
    expect(issuesList(issues)[2]?.loc).toBeNull()
    expect(issueCount(issues)).toEqual(issueCount(issuesInput(dash(null))))
    // The marker on a mark is drawn in the marks' card, each row pressing its own place in the walk.
    const onMark = issueRows(issuesInput(dash()), 3, 120)
    expect(findRow(onMark, 'marked-1')!.segments.find(s => s.press)?.press?.id).toBe('row:3')
    expect(plainText(findRow(onMark, 'marked-1')!)).toMatch(/^▎/)
  })

  it('fits every width with marks listed', () => {
    for (const columns of [30, 40, 60, 80, 100, 140, 200]) for (const r of rows(dash(), columns)) expect(rowWidth(r), `${columns} ${r.key}: ${plainText(r)}`).toBeLessThanOrEqual(columns)
  })

  it('says when there are more marks than it lists, however narrow the card', () => {
    const cut = dash({ intentional: 3, false_positive: 1, lost: 1, total: 250, items: MARKS, truncated: true })
    for (const columns of [30, 40, 100, 300]) expect(plainText(findRow(rows(cut, columns), 'marked-more')!), `${columns}`).toMatch(/\+247 more marks/)
    expect(findRow(rows(dash(), 300), 'marked-more')).toBeUndefined()
  })

  it('shows no marks card from a knossos that sends none, nor when nothing is marked', () => {
    expect(issuesInput(dash(null)).deadCode.marked).toBeNull()
    expect(markedHead(dash(null), 300)).toBeUndefined()
    expect(markedHead(dash({ intentional: 0, false_positive: 0, lost: 0, total: 0, items: [], truncated: false }), 300)).toBeUndefined()
  })
})
