import { describe, test, expect } from 'claude-code/testing'
import { START, dashboard, world } from './__tests__/world'

/** `active-scan`'s answer: the graph is at `snapshot`. */
const at = (snapshot: string) => ({ stdout: JSON.stringify({ status: 'ok', project_id: 'p1', snapshot_id: snapshot, finished_at: '2026-11-29T13:00:00Z' }) })
/** The world's dashboard, at `snapshot`. */
const board = (snapshot: string) => ({ stdout: JSON.stringify({ ...JSON.parse(dashboard), snapshot_id: snapshot }) })
const READY = { event: 'ready', snapshot_id: 's1', pid: 4242 }

describe('the pane without a live watcher', () => {
  test('a scan run elsewhere reaches the pane within 15 s', { options: { watch: false } }, async ($, on) => {
    const w = world(on, { activeScan: [at('s1'), at('s2')], dashboard: [board('s1'), board('s2')] })
    await $.session.start(START)
    await w.clock.settle()
    const before = w.dashboardRuns().length
    // Nothing moved yet: asked, and no reload.
    await w.clock.advance(1_000)
    expect(w.calls.filter(c => c[2] === 'active-scan')).toHaveLength(1)
    expect(w.dashboardRuns()).toHaveLength(before)
    // A scan elsewhere moved the graph: the next question sees it, and the pane reloads.
    await w.clock.advance(15_000)
    expect(w.calls.filter(c => c[2] === 'active-scan')).toHaveLength(2)
    expect(w.dashboardRuns()).toHaveLength(before + 1)
  })

  test('asks nothing while a watcher runs', async ($, on) => {
    const w = world(on, { watch: [[READY]], activeScan: [at('s2')] })
    await $.session.start(START)
    await w.clock.settle()
    await w.clock.advance(31_000)
    expect(w.calls.filter(c => c[2] === 'active-scan')).toHaveLength(0)
  })
})
