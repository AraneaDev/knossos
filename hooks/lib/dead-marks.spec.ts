import { describe, expect, it } from 'vitest'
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
const deadHead = (d: Dashboard, columns: number): string | undefined =>
  rows(d, columns)
    .map(plainText)
    .find(l => l.includes('Dead code'))

describe('marked dead code', () => {
  it('counts what the marks hid in the Dead code note, apart from the total', () => {
    expect(deadHead(dash(), 300)).toMatch(/Dead code +9 · ● 2 probable · ◐ 1 tests only · first 2 · ✓ 3 intentional · ≠ 1 false positive · ▲ 1 lost · m method/)
    // Narrower, the kinds go first, then the marks' counts; the card keeps its own.
    expect(deadHead(dash(), 120)).toMatch(/Dead code +9 · ● 2 probable · ◐ 1 tests only · first 2 · ✓ 3 intentional · ≠ 1 false positive · ▲ 1 lost$/)
    expect(deadHead(dash(), 100)).toMatch(/Dead code +9 · ● 2 probable · ◐ 1 tests only · first 2$/)
  })

  it('lists each mark after the candidates, marked by its kind and followed by its note', () => {
    const at = (key: string) => plainText(findRow(rows(dash(), 120), key)!)
    expect(at('dead-2')).toMatch(/^ ▲ Gone · called by reflection +component gone/)
    expect(at('dead-3')).toMatch(/^ ✓ Api::keep · plugin API +src\/Api\.php:12/)
    expect(at('dead-4')).toMatch(/^ ≠ Hook::run · called by the framework +src\/Hook\.php:3/)
    // Narrower, the note gives way before the name and the place.
    expect(plainText(findRow(rows(dash(), 40), 'dead-4')!)).toMatch(/^ ≠ Hook::run · called ?… +src\/Hook\.php:3/)
  })

  it('walks the marks after the candidates, each opening its component, without counting them as issues', () => {
    const issues = issuesInput(dash())
    expect(issuesWalk(issues).dead).toEqual({ offset: 0, length: 5 })
    expect(issuesList(issues).map(i => i.canonical)).toEqual(['App\\oldOne', 'App\\testedOne', 'App\\Gone', 'App\\Api::keep', 'App\\Hook::run'])
    expect(issuesList(issues)[3]?.loc).toEqual({ path: '/work/app/src/Api.php', line: 12 })
    expect(issuesList(issues)[2]?.loc).toBeNull()
    expect(issueCount(issues)).toEqual(issueCount(issuesInput(dash(null))))
  })

  it('fits every width with marks listed', () => {
    for (const columns of [30, 40, 60, 80, 100, 140, 200]) for (const r of rows(dash(), columns)) expect(rowWidth(r), `${columns} ${r.key}: ${plainText(r)}`).toBeLessThanOrEqual(columns)
  })

  it('says when there are more marks than it lists, however narrow the card', () => {
    const cut = dash({ intentional: 3, false_positive: 1, lost: 1, total: 250, items: MARKS, truncated: true })
    expect(deadHead(cut, 300)).toMatch(/▲ 1 lost · first 3 marks/)
    expect(deadHead(cut, 100)).toMatch(/first 2 · first 3 marks$/)
    expect(deadHead(dash(), 300)).not.toMatch(/marks/)
    // The note goes whole where it does not fit; the card's last row still says how many marks it left out.
    for (const columns of [30, 40, 100, 300]) expect(plainText(findRow(rows(cut, columns), 'dead-marks-more')!), `${columns}`).toMatch(/\+247 more marks/)
    expect(findRow(rows(dash(), 300), 'dead-marks-more')).toBeUndefined()
  })

  it('says nothing of marks from a knossos that sends none', () => {
    expect(issuesInput(dash(null)).deadCode.marked).toBeNull()
    expect(deadHead(dash(null), 300)).not.toMatch(/intentional|false positive|lost/)
  })
})
