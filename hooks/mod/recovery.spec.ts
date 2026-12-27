import type { TurnBrief } from '../../types'
import { turnEndNote } from './agent'
import { paneSource } from './frame'
import { beforeEach, describe, expect, it } from 'vitest'
import { NO_MOTION } from '../lib/motion'
import { paneFacts, stopped } from '../__tests__/coverage'
import { dashboard, fakePort, ROOT, settle } from '../__tests__/watcher-port'
import { failedDashboard } from '../__tests__/recovery'
import { drawPane } from './render'
import { currentInput } from './input'
import { paneLayout } from '../lib/layout'
import { recoveryAction } from '../lib/envelopes'
import { handlersOf, pressOf } from './actions'
import { refreshDashboard, request, showComponent } from './loaders'
import { mod, reset } from './state'

const component = { name: 'A', label: 'A' }
const view = { tab: 'hubs', inspect: component, selected: 0 }
const graph = dashboard({ ...paneFacts, project_id: 'p1', freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 }, hubs: [], hotspots: [], cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] }, trend: [], fan_in: [] })
const rings = JSON.stringify({ ...paneFacts, answer: stopped, status: 'ok', component: { name: 'A', canonical_name: 'A', kind: 'class' }, rings: [] })

function pane(answers: Record<string, string | (() => string)> = {}) {
  const port = fakePort({ dashboard: graph, sessionStart: 's0', view, rings: null, detail: null, allow: { phase: 'idle', root: null } }, { 'blast-radius': rings, ...answers })
  const press = handlersOf(port.io).press
  return { ...port, press }
}

/** Hold the process reply past a change to the pane. */
function delay(port: ReturnType<typeof pane>, stdout: string) {
  let release!: () => void
  const wait = new Promise<void>(resolve => { release = resolve })
  const run = port.io.process.run
  port.io.process.run = async (...args) => {
    const reply = await run(...args)
    await wait
    return { ...reply, stdout }
  }
  return release
}

beforeEach(() => reset({}))

describe('pane recovery', () => {
  it('discards stale completions', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance(100)
    const release = delay(p, '{"status":"error"}')
    p.press('retry:rings')
    p.press('retry:rings')
    await settle()
    await p.advance()
    expect(p.ran('blast-radius').slice(1)).toEqual([['sh', '/plugin/hooks/scripts/knossos-run.sh', 'blast-radius', ROOT, '--component=A']])
    p.values.set('dashboard', dashboard({ project_root: '/other', project_id: 'p2' }))
    const replacement = { name: 'A', snapshot: 's0', phase: 'done', answer: { status: 'ok', rings: [42] } }
    p.values.set('rings', replacement)
    release()
    await settle()
    expect(p.values.get('rings')).toEqual(replacement)
  })

  it('retains the evidence and its age through an error, then replaces it after success', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance(150)
    const run = p.io.process.run
    const release = delay(p, '{"status":"error"}')
    p.press('retry:rings')
    await settle()
    await p.advance(250)
    release()
    await settle()
    expect(p.values.get('rings')).toMatchObject({ answer: { status: 'ok', answer: stopped }, fetchedAt: 150, failed: true })
    p.io.process.run = run
    p.press('retry:rings')
    await settle()
    await p.advance()
    expect(p.values.get('rings')).toMatchObject({ fetchedAt: 400, failed: false })
  })

  it('drops a delayed disable after moving away and back to the same selection', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance()
    const release = delay(p, '{"status":"no-binary"}')
    p.press('retry:rings')
    await settle()
    await p.advance()
    expect(p.ran('blast-radius')).toHaveLength(2)
    await showComponent(p.io, { name: 'B', label: 'B' })
    await showComponent(p.io, component)
    release()
    await settle()
    expect(mod.session.disabled).toBe(false)
  })

  it('only accepts fixed reads and never executes a command from a result', async () => {
    for (const id of ['retry:scan', 'retry:__proto__', 'retry:allow-root', 'retry:rings:--all']) expect(pressOf(id)).toBeNull()
    const p = pane()
    p.values.set('view', { ...view, finding: true })
    p.values.set('search', { phase: 'idle', query: '  Foo ', for: 'Foo', answer: { status: 'error', command: 'scan' } })
    p.press('retry:search')
    p.press('retry:search')
    await settle()
    await p.advance(200)
    expect(p.runs.map(r => r.slice(2))).toEqual([['graph-search', ROOT, '--query=Foo']])
  })

  it('offers confirmation for refused roots before refreshing', async () => {
    const p = pane()
    p.values.set('rescan', { phase: 'failed', refusedRoot: ROOT })
    p.press('refresh')
    await settle()
    await p.advance()
    expect(p.values.get('allow')).toMatchObject({ phase: 'confirming', root: ROOT })
    expect(p.runs).toEqual([])
  })

  it('coalesces dashboard retries and ignores errors for a former worktree', async () => {
    const p = pane()
    const release = delay(p, '{"status":"error"}')
    p.press('retry:dashboard')
    p.press('retry:dashboard')
    await settle()
    await p.advance()
    expect(p.ran('dashboard')).toHaveLength(1)
    p.io.session.root = async () => '/other'
    const fresh = { failed: false, fetchedAt: 100 }
    p.values.set('refresh', fresh)
    release()
    await settle()
    expect(p.values.get('refresh')).toEqual(fresh)
    expect(p.ran('dashboard')).toHaveLength(1)
  })

  it('uses the pane verdict and ignores executable data when choosing a read', () => {
    const reply = { ...paneFacts, answer: stopped, status: 'ok', command: 'allow-root', action: 'scan' }
    expect(recoveryAction('rings', reply)).toBe('retry:rings')
    expect(recoveryAction('branch', { ...paneFacts, sections: { files: stopped } })).toBe('retry:branch')
    expect(recoveryAction('dashboard', { ...paneFacts, freshness: { state: 'stale' } })).toBe('refresh')
    expect(recoveryAction('detail', { status: 'not-found' })).toBe('find')
    expect(recoveryAction('route', paneFacts)).toBeNull()
  })

  it('drops a delayed grant without starting the first scan in a switched project', async () => {
    const p = pane()
    p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
    const release = delay(p, JSON.stringify({ path: ROOT, added: true, roots_file: '/data/roots.json' }))
    p.press('allow-yes')
    await settle()
    await p.advance()
    expect(p.ran('allow-root')).toHaveLength(1)
    p.values.set('dashboard', dashboard({ project_root: '/other' }))
    const idle = { phase: 'idle', root: null, reason: null }
    p.values.set('allow', idle)
    release()
    await settle()
    expect(p.values.get('allow')).toEqual(idle)
    expect(p.spawned).toEqual([])
  })

  it('discards a failed rescan after the worktree changes', async () => {
    const p = pane()
    Reflect.deleteProperty(p.io.process, 'spawn')
    const release = delay(p, '{"status":"error","reason":"old tree"}')
    p.press('refresh')
    p.press('refresh')
    await settle()
    await p.advance()
    expect(p.ran('scan')).toHaveLength(1)
    p.io.session.root = async () => '/other'
    const idle = { phase: 'idle', reason: null }
    p.values.set('rescan', idle)
    release()
    await settle()
    expect(p.values.get('rescan')).toEqual(idle)
  })

  it('keeps the previous graph age after a failed automatic reload and starts anew on a different project', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance(50)
    p.values.set('dashboard', { ...graph, snapshot_id: 's1' })
    const run = p.io.process.run
    const release = delay(p, '{"status":"error"}')
    await request(p.io, 'rings', component)
    await p.advance(50)
    release()
    await settle()
    expect(p.values.get('rings')).toMatchObject({ failed: true, fetchedAt: 50, snapshot: 's1', evidenceSnapshot: 's0', answer: { status: 'ok' } })
    p.io.process.run = run
    p.values.set('dashboard', { ...graph, snapshot_id: 's1', project_root: '/other' })
    await request(p.io, 'rings', component)
    expect(p.values.get('rings')).toMatchObject({ answer: null })
    await p.advance()
    expect(p.ran('blast-radius').at(-1)?.[3]).toBe('/other')
  })

  it('leaves the selected view untouched when a newer snapshot is shown', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance()
    const release = delay(p, '{"status":"no-binary"}')
    p.press('retry:rings')
    await settle()
    await p.advance()
    expect(p.ran('blast-radius')).toHaveLength(2)
    p.values.set('dashboard', { ...graph, snapshot_id: 's1' })
    release()
    await settle()
    expect(mod.session.disabled).toBe(false)
  })

  it('does not replace evidence with a timed out search that recovered nothing', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance(50)
    const release = delay(p, rings.replace('partial', 'inconclusive'))
    p.press('retry:rings')
    await settle()
    await p.advance(50)
    release()
    await settle()
    expect(p.values.get('rings')).toMatchObject({ failed: true, fetchedAt: 50, answer: { answer: stopped } })
  })

  it('keeps restored evidence even when its original age is unknown', async () => {
    const p = pane()
    p.values.set('rings', { name: 'A', snapshot: 's0', phase: 'done', answer: JSON.parse(rings) })
    const release = delay(p, '')
    p.press('retry:rings')
    await settle()
    await p.advance()
    release()
    await settle()
    expect(p.values.get('rings')).toMatchObject({ failed: true, answer: { status: 'ok' } })
    expect(p.values.get('rings')).not.toHaveProperty('fetchedAt')
  })

  it.each([{ project_root: '/other', project_id: 'p2' }, { snapshot_id: 's1' }])('invalidates an old retry when the dashboard goes away and back through %o', async change => {
    let shown = graph
    const p = pane({ dashboard: () => JSON.stringify(shown) })
    await request(p.io, 'rings', component)
    await p.advance()
    const run = p.io.process.run
    const release = delay(p, '{"status":"no-binary"}')
    p.press('retry:rings')
    await settle()
    await p.advance()
    expect(p.ran('blast-radius')).toHaveLength(2)
    p.io.process.run = run
    shown = { ...graph, ...change }
    expect(await refreshDashboard(p.io)).toBe(true)
    shown = graph
    expect(await refreshDashboard(p.io)).toBe(true)
    release()
    await settle()
    expect(mod.session.disabled).toBe(false)
  })

  it('discards a scheduled first scan when another project opens before the timer', async () => {
    const p = pane()
    p.values.set('allow', { phase: 'scan-failed', root: ROOT, reason: 'failed' })
    p.press('allow')
    await settle()
    expect(p.pending()).toBe(1)
    p.io.session.root = async () => '/other'
    const refused = { phase: 'failed', refusedRoot: '/other' }
    p.values.set('rescan', refused)
    p.values.set('allow', { phase: 'idle', root: null })
    await p.advance()
    expect(p.spawned).toEqual([])
    expect(p.values.get('rescan')).toEqual(refused)
    expect(p.values.get('allow')).toEqual({ phase: 'idle', root: null })
  })

  it('coalesces retry-help-retry and still accepts the pending reply', async () => {
    const p = pane()
    await request(p.io, 'rings', component)
    await p.advance()
    const release = delay(p, '{"status":"error"}')
    p.press('retry:rings')
    await settle()
    await p.advance()
    for (const id of ['keys', 'keys-close', 'copy', 'retry:rings']) {
      p.press(id)
      await settle()
    }
    await p.advance()
    expect(p.ran('blast-radius')).toHaveLength(2)
    release()
    await settle()
    expect(p.values.get('rings')).toMatchObject({ failed: true })
  })

  it('does not let a loading cell block the same name and snapshot in another project', async () => {
    const p = pane()
    const run = p.io.process.run
    const release = delay(p, '{"status":"error"}')
    await request(p.io, 'rings', component)
    await p.advance()
    p.io.process.run = run
    p.values.set('dashboard', { ...graph, project_root: '/other' })
    await request(p.io, 'rings', component)
    await p.advance()
    release()
    await settle()
    expect(p.ran('blast-radius').map(r => r[3])).toEqual([ROOT, '/other'])
    expect(p.values.get('rings')).toMatchObject({ phase: 'done', answer: { status: 'ok' } })
  })

  it('retains a restored detail of unknown age on a failed new snapshot load', async () => {
    const p = pane({ dashboard: JSON.stringify({ ...graph, snapshot_id: 's1' }) })
    const detail = { status: 'ok', component: { name: 'A' } }
    p.values.set('detail', { name: 'A', snapshot_id: 's0', phase: 'done', detail })
    expect(await refreshDashboard(p.io)).toBe(true)
    await p.advance()
    expect(p.values.get('detail')).toMatchObject({ phase: 'done', failed: true, snapshot_id: 's1', evidenceSnapshot: 's0', detail })
    expect(p.values.get('detail')).not.toHaveProperty('fetchedAt')
  })

  it('restarts an interrupted load when returning to the same snapshot', async () => {
    let shown = graph
    const p = pane({ dashboard: () => JSON.stringify(shown) })
    p.values.set('view', { ...view, inspect: null })
    await request(p.io, 'rings', component)
    shown = { ...graph, project_root: '/other' }
    await refreshDashboard(p.io)
    shown = graph
    await refreshDashboard(p.io)
    await request(p.io, 'rings', component)
    await p.advance()
    expect(p.ran('blast-radius')).toHaveLength(1)
    expect(p.values.get('rings')).toMatchObject({ phase: 'done' })
  })

  it('follows the snapshot the requested scan created', async () => {
    const p = pane({ scan: JSON.stringify({ status: 'ok', snapshot_id: 's1' }), dashboard: JSON.stringify({ ...graph, snapshot_id: 's1' }) })
    Reflect.deleteProperty(p.io.process, 'spawn')
    p.press('refresh')
    await settle()
    await p.advance()
    expect(p.values.get('dashboard')).toMatchObject({ snapshot_id: 's1' })
    expect(p.values.get('rescan')).toMatchObject({ phase: 'idle' })
  })

  it.each(['allow-yes', 'refresh'])('ignores a late %s result after returning to the same project', async id => {
    let shown = graph
    const p = pane({ dashboard: () => JSON.stringify(shown) })
    Reflect.deleteProperty(p.io.process, 'spawn')
    p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
    const run = p.io.process.run
    const release = delay(p, '{"status":"no-binary"}')
    p.press(id)
    await settle()
    await p.advance()
    expect(p.ran(id === 'refresh' ? 'scan' : 'allow-root')).toHaveLength(1)
    p.io.process.run = run
    shown = { ...graph, project_root: '/other' }
    await refreshDashboard(p.io)
    shown = graph
    await refreshDashboard(p.io)
    release()
    await settle()
    expect(mod.session.disabled).toBe(false)
  })

  it.each([true, false])('keeps completed finder and churn rows inside their project (refresh %s)', async refresh => {
    const other = { ...graph, project_id: 'p2', project_root: '/other' }
    const match = { type: 'component', name: 'Foo', canonical_name: 'OldFoo', kind: 'class', path: 'Foo.php', line: 1, boundary: null }
    const notes = [{ canonical_name: 'OldFoo', author: 'user', text: 'Old note' }]
    const p = pane({ dashboard: JSON.stringify(other), 'graph-search': JSON.stringify({ ...paneFacts, status: 'ok', results: [match], notes }) })
    p.values.set('view', { ...view, finding: true, inspect: null })
    p.values.set('search', { phase: 'idle', query: '', for: null, answer: null })
    const actions = handlersOf(p.io)
    actions.type('find', 'Foo')
    await settle()
    await p.advance(200)
    expect((await currentInput(p.io, true))?.finder?.results).toHaveLength(1)
    expect((await currentInput(p.io, true))?.finder?.notes).toHaveLength(1)
    const project = (await p.io.state.search.read()).project
    p.values.set('churn', { project, phase: 'done', answer: { status: 'ok', files: [{ path: 'Foo.php' }] } })
    if (refresh) {
      actions.submit('find', 'Next')
      await settle()
      expect(mod.search.openWhenFound).toBe(true)
      await refreshDashboard(p.io)
      expect(mod.search.openWhenFound).toBe(false)
      expect(p.values.get('search')).toMatchObject({ query: '', for: null, answer: null })
    } else p.values.set('dashboard', other)
    const input = await currentInput(p.io, true)
    expect(input?.finder?.results).toEqual([])
    expect(input?.finder?.notes).toEqual([])
    expect(input?.churn.files).toEqual([])
    actions.submit('find', 'Foo')
    await settle()
    expect(p.values.get('view')).toMatchObject({ inspect: null })
  })

  it('lets the finder retry after a real dashboard advance interrupts its current search', async () => {
    const p = pane({ dashboard: JSON.stringify({ ...graph, snapshot_id: 's1' }), 'graph-search': JSON.stringify({ ...paneFacts, status: 'ok', results: [] }) })
    p.values.set('view', { ...view, finding: true, inspect: null })
    p.values.set('search', { phase: 'idle', query: '', for: null, answer: null })
    const run = p.io.process.run
    const release = delay(p, '{"status":"no-binary"}')
    handlersOf(p.io).type('find', 'Foo')
    await settle()
    await p.advance(200)
    expect(p.values.get('search')).toMatchObject({ phase: 'searching' })
    p.io.process.run = run
    expect(await refreshDashboard(p.io)).toBe(true)
    release()
    await settle()
    expect(mod.session.disabled).toBe(false)
    expect(p.values.get('search')).toMatchObject({ phase: 'idle', for: 'Foo', failed: true })
    p.press('retry:search')
    await settle()
    await p.advance()
    expect(p.values.get('search')).toMatchObject({ phase: 'idle', for: 'Foo', evidenceSnapshot: 's1', answer: { status: 'ok' } })
    expect(p.ran('graph-search')).toHaveLength(2)
  })
})

it.each([60, 100])('retry is reachable at narrow width (%i columns)', async bodyColumns => {
  const p = await failedDashboard()
  const draw = () => drawPane(p.io, { Box: 'Box', Button: 'Button', Text: 'Text' } as never, 'terminal', { bodyColumns }, p.act)
  const first = await draw()
  expect(JSON.stringify(first)).toContain('refresh failed')
  expect(JSON.stringify(first)).toContain('13s')
  let pressed = 0
  JSON.stringify(first, (_, node) => {
    if (node?.props?.label === 'Retry') {
      node.props.onPress({ surface: 'terminal' })
      pressed++
    }
    return node
  })
  expect(pressed).toBe(1)
  await settle()
  await p.advance()
  expect(p.ran('dashboard')).toHaveLength(2)
  expect(JSON.stringify(await draw())).not.toMatch(/refresh failed|Retry|Partial/)
  p.values.set('dashboard', { ...p.graph, freshness: { state: 'stale' } })
  expect(JSON.stringify(await draw())).toContain('"label":"Refresh"')
})

it('only offers a retry for an affected dashboard tab and corrects missing input', async () => {
  const p = await failedDashboard()
  const row = async () => paneLayout((await currentInput(p.io, true))!, 60).body.find(r => r.key === 'coverage')
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  expect((await row())?.segments.map(s => s.text).join('')).toContain('time limit')
  expect((await row())?.segments.some(s => s.press?.id === 'retry:dashboard')).toBe(true)
  p.values.set('view', { tab: 'cycles', inspect: null, selected: 0 })
  expect(await row()).toBeUndefined()
  p.values.set('view', view)
  p.values.set('detail', { name: 'A', snapshot_id: 's0', phase: 'done', detail: { status: 'not-found' } })
  expect((await row())?.segments.find(s => s.press)?.press).toEqual({ id: 'find', label: 'Correct input', hotkey: 'f' })
})

it('reports retained search age, ignores a changed query and keeps the previous snapshot visible', async () => {
  const p = await failedDashboard()
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  p.values.set('view', { tab: 'hubs', inspect: null, finding: true })
  const cell = { phase: 'idle', query: ' Foo ', for: 'Foo', failed: true, fetchedAt: 5000, evidenceSnapshot: 'older', answer: { status: 'ok', results: [] } }
  p.values.set('search', cell)
  expect(await currentInput(p.io, true)).toMatchObject({ recovery: 'retry:search', coverage: expect.stringMatching(/7s old.*previous graph/) })
  const coverage = paneLayout((await currentInput(p.io, true))!, 60).body.filter(row => row.key.startsWith('coverage'))
  expect(coverage.flatMap(row => row.segments.map(s => s.text)).join('')).toContain('previous graph')
  const cut = { status: 'ok', results: [], answer: { state: 'complete', reasons: [] }, presentation: { results: { shown: 20, found: 1500, more: true } } }
  p.values.set('search', { ...cell, query: 'Foo', failed: false, evidenceSnapshot: null, answer: cut })
  expect((await currentInput(p.io, true))?.coverage).toBe('Search · Showing 20 of 1,500')
  p.values.set('search', { ...cell, query: 'Bar' })
  expect((await currentInput(p.io, true))?.coverage).toBe('')
})

it('offers a read after an initial dashboard failure without suggesting a scan', async () => {
  const p = await failedDashboard()
  p.values.set('dashboard', null)
  const source = await paneSource(p.io, 60, true)
  expect(source.kind === 'empty' && source.rows.flatMap(r => r.segments.map(s => s.press?.id).filter(Boolean))).toEqual(['retry:dashboard'])
})

it('gives a brief the same bounded retry guidance and stays quiet after completion', () => {
  const brief = { ...paneFacts, tests: [], policy: { total: 0, violations: [] }, sections: { tests: stopped } }
  expect(turnEndNote(brief as unknown as TurnBrief, null)).toMatch(/time limit.*Retry.*same scope/)
  expect(turnEndNote({ ...brief, sections: {} } as unknown as TurnBrief, null)).toBeNull()
})

it.each([
  { phase: 'idle', stale: false },
  { phase: 'idle', stale: true },
  { phase: 'scanning', stale: true },
])('keeps the affected blast-radius retry ahead of a detail preview or refresh %o', async ({ phase, stale }) => {
  const p = await failedDashboard()
  const side = { count: 0, names: [], truncated: false }
  const detail = {
    ...paneFacts, status: 'ok', freshness: { state: stale ? 'stale' : 'fresh' }, presentation: { uses: { shown: 0, found: 5, more: true } },
    component: { name: 'A', kind: 'class', path: null, boundaries: [], uses: side, used_by: side },
  }
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  p.values.set('view', view)
  p.values.set('detail', { name: 'A', snapshot_id: 's0', phase: 'done', detail })
  p.values.set('rescan', { phase })
  p.values.set('rings', { name: 'A', snapshot: 's0', phase: 'done', answer: JSON.parse(rings), failed: stale, fetchedAt: 5000, evidenceSnapshot: 'older' })
  const input = (await currentInput(p.io, true))!
  const rows = paneLayout(input, 60).body.filter(r => r.key.startsWith('coverage'))
  const segments = rows.flatMap(r => r.segments)
  const text = segments.map(s => s.text).join('')
  const retry = segments.find(s => s.press)?.press?.id
  expect(retry).toBe('retry:rings')
  if (stale) {
    expect(text).toContain('refresh failed')
    expect(text).toContain('7s old')
    expect(text).toContain('previous graph')
  } else expect(text).toContain('time limit')
  await p.activate(retry!)
  expect(p.ran('blast-radius')).toHaveLength(1)
  expect(p.spawned).toEqual([])
})

it('offers a stale snapshot refresh only when a scan can start', async () => {
  const p = await failedDashboard()
  p.values.set('dashboard', { ...p.graph, freshness: { state: 'stale' } })
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  p.values.set('rescan', { phase: 'scanning' })
  expect((await currentInput(p.io, true))?.recovery).toBeUndefined()
  p.values.set('rescan', { phase: 'idle' })
  expect((await currentInput(p.io, true))?.recovery).toBe('refresh')
})

it('keeps the retry beside the timed-out section when another section is depth-limited', async () => {
  const p = await failedDashboard()
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  p.values.set('dashboard', { ...p.graph, sections: { hubs: { state: 'partial', reasons: ['depth_horizon'] }, hotspots: stopped } })
  expect(await currentInput(p.io, true)).toMatchObject({ recovery: 'retry:dashboard', coverage: 'hotspots · Partial · time limit' })
})

const cursor = 'a'.repeat(64)
const hub = (name: string) => ({ name, canonical_name: name, kind: 'class', in_degree: 1, out_degree: 0, cross_boundary_degree: 0 })
const preview = { ...graph, hubs: [hub('B')], pages: { hubs: cursor }, presentation: { hubs: { shown: 1, found: 3, more: true } } }
const page = { ...paneFacts, project_id: 'p1', snapshot_id: 's0', status: 'ok', cursor, section: 'hubs', offset: 1, total: 3, rows: [hub('A')], next: 'b'.repeat(64) }

function paging(reply: object) {
  const p = pane({ 'pane-page': () => JSON.stringify(reply), dashboard: JSON.stringify(graph) })
  p.values.set('motion', NO_MOTION)
  p.values.set('dashboard', preview)
  p.values.set('view', { tab: 'hubs', selected: 0, inspect: null })
  p.values.set('peek', null)
  return p
}

it('appends a page once', async () => {
  const p = paging(page)
  const draw = async () => paneLayout((await currentInput(p.io, true))!, 60).body.flatMap(r => r.segments)
  const button = (await draw()).find(s => s.press?.label === 'Show more')?.press
  expect(button).toMatchObject({ hotkey: 'g' })
  const tree = await drawPane(p.io, { Box: 'Box', Button: 'Button', Text: 'Text' } as never, 'terminal', { bodyColumns: 60 }, handlersOf(p.io))
  let activate!: () => void
  JSON.stringify(tree, (_, node) => {
    if (node?.props?.label === 'Show more') activate = () => node.props.onPress({ surface: 'terminal' })
    return node
  })
  activate()
  activate()
  await settle()
  await p.advance()
  expect(p.runs.map(r => r.slice(2))).toEqual([['pane-page', ROOT, '--cursor=' + cursor]])
  expect(p.values.get('dashboard')).toMatchObject({ hubs: [hub('B'), hub('A')], pages: { hubs: page.next } })
  expect(p.values.get('view')).toMatchObject({ selected: 1 })
  expect((await draw()).map(s => s.text).join('')).toContain('Showing 2 of 3')
  expect((await draw()).find(s => s.press?.label === 'Show more')?.press).toEqual(button)
  activate()
  await settle()
  await p.advance()
  expect(p.runs).toHaveLength(1)
})

it.each([{ project_id: 'other' }, { snapshot_id: 's1' }, { offset: 2 }, { cursor: page.next }, { section: 'hotspots' }, { total: 4 }])('refuses a mismatched page %o', async change => {
  const p = paging({ ...page, ...change })
  p.press('page:hubs', undefined, (await currentInput(p.io, true))?.pageBinding)
  await settle()
  await p.advance()
  expect(p.ran('pane-page')).toHaveLength(1)
  expect(p.values.get('dashboard')).toEqual(preview)
})

it('preserves a replacement snapshot when an old page lands', async () => {
  const p = paging(page)
  const release = delay(p, JSON.stringify(page))
  p.press('page:hubs', undefined, (await currentInput(p.io, true))?.pageBinding)
  await settle()
  await p.advance()
  expect(p.ran('pane-page')).toHaveLength(1)
  const replacement = { ...preview, snapshot_id: 's2' }
  p.values.set('dashboard', replacement)
  release()
  await settle()
  expect(p.values.get('dashboard')).toEqual(replacement)
})
