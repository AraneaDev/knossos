import { describe, expect, it } from 'vitest'
import type { Dashboard } from '../../types'
import { arrange } from './cards'
import { NO_HUES } from './palette'
import { findRow, rawText } from './__tests__/plain-text'
import { tierOf } from './table'
import { issuesArrangement, issuesInput, issuesList, issuesWalk } from './views'

const dash = (more: Record<string, unknown>) =>
  ({
    status: 'ok', path: '/work/p', project_root: '/work/p', project_id: 'p1', snapshot_id: 's1', freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 },
    hubs: [], hotspots: [], dead_code_candidates: 0, dead_code_truncated: false, cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] }, trend: [], fan_in: [],
    ...more,
  }) as unknown as Dashboard

const big = { component: 'App\\Http\\BigController', path: 'src/Big.php', line: 5, lines: 900, methods: 40, fan_out: 13, commits: 2 }

const rows = (d: Dashboard, columns = 100, selected = -1) => arrange(issuesArrangement(issuesInput(d), selected, tierOf(columns), NO_HUES), columns, 1000)
const head = (d: Dashboard) => rawText(findRow(rows(d), 'gods-head')!)

describe('the god classes card', () => {
  it('lists each class with its lines, methods and the classes it uses', () => {
    const d = dash({ god_classes: [big], presentation: { god_classes: { found: 29, shown: 1, more: true } } })
    expect(head(d)).toMatch(/GOD CLASSES.*29/)
    expect(rawText(findRow(rows(d), 'god-0')!)).toMatch(/BigController .*900 +40 +13/)
    expect(rawText(findRow(rows(d), 'god-cols')!)).toMatch(/CLASS .*LINES +METHODS +USES/)
  })

  it('opens the class at its line from the row the marker is on', () => {
    const issues = issuesInput(dash({ god_classes: [big] }))
    expect(issuesList(issues)[issuesWalk(issues).gods.offset]).toMatchObject({ canonical: 'App\\Http\\BigController', loc: { line: 5 } })
  })

  it('tells none from a search that stopped and from a knossos that does not say', () => {
    const stopped = { sections: { god_classes: { state: 'inconclusive', reasons: ['time_limit'] } } }
    expect(head(dash({ god_classes: [] }))).toContain('✓ 0')
    expect(head(dash({ god_classes: [], ...stopped }))).toContain('unchecked')
    expect(head(dash({}))).toContain('not reported')
  })

  it('counts a partial list as a floor', () => {
    expect(head(dash({ god_classes: [big], sections: { god_classes: { state: 'partial', reasons: ['span_unknown'] } } }))).toMatch(/GOD CLASSES.*1\+/)
  })
})

describe('the long functions card', () => {
  const run = { component: 'src/run.ts#runAll', path: 'src/run.ts', line: 9, lines: 1440, limit: 150 }
  const page = { component: 'src/Page.tsx#Page', path: 'src/Page.tsx', line: 3, lines: 600, limit: 300 }

  it('lists each function with its own lines and its limit, after the god classes and before the budget', () => {
    const d = dash({ god_classes: [big], long_functions: { total: 31, items: [run, page] } })
    expect(rawText(findRow(rows(d), 'long-head')!)).toMatch(/LONG FUNCTIONS.*31/)
    expect(rawText(findRow(rows(d), 'long-0')!)).toMatch(/runAll .*1,?440 +150/)
    expect(rawText(findRow(rows(d), 'long-1')!)).toMatch(/Page .*600 +300/)
    const walk = issuesWalk(issuesInput(d))
    expect([walk.long, walk.budget.offset]).toEqual([{ offset: 1, length: 2 }, 3])
  })

  it('opens the function at its line from the row the marker is on', () => {
    const issues = issuesInput(dash({ long_functions: { total: 1, items: [run] } }))
    expect(issuesList(issues)[issuesWalk(issues).long.offset]).toMatchObject({ canonical: 'src/run.ts#runAll', loc: { line: 9 } })
  })

  it('says 0 with none, and is no card at all from a knossos that does not say', () => {
    expect(rawText(findRow(rows(dash({ long_functions: { total: 0, items: [] } })), 'long-head')!)).toMatch(/✓ 0/)
    expect(findRow(rows(dash({})), 'long-head')).toBeFalsy()
  })
})
