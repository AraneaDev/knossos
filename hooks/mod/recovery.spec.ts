import { beforeEach, describe, expect, it } from 'vitest'
import { paneFacts, stopped } from '../__tests__/coverage'
import { dashboard, fakePort, ROOT, settle } from '../__tests__/watcher-port'
import { recoveryAction } from '../lib/envelopes'
import { handlersOf, pressOf } from './actions'
import { request, showComponent } from './loaders'
import { mod, reset } from './state'

const component = { name: 'A', label: 'A' }
const view = { tab: 'hubs', inspect: component, selected: 0 }
const graph = dashboard({ project_id: 'p1' })
const rings = JSON.stringify({ ...paneFacts, answer: stopped, status: 'ok', component: { name: 'A', canonical_name: 'A', kind: 'class' }, rings: [] })

function pane() {
  const port = fakePort({ dashboard: graph, view, rings: null, detail: null, allow: { phase: 'idle', root: null } }, { 'blast-radius': rings })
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
})
