import { beforeEach, describe, expect, it } from 'vitest'
import type { Port } from './port-type'
import { loadVerdict, openVerdict, verdictStart } from './session-verdict'
import { mod, reset } from './state'

const answer = (since: string) => ({ status: 'ok', since, snapshot_id: 's2', began: 5, worse: [], better: [], reach: [], untested: null, totals: {}, partial: [], pane_format: 2, answer: { state: 'complete', reasons: [] }, sections: {}, presentation: {} })

function port(values: Record<string, unknown>, reply: (args: string[]) => unknown) {
  const runs: string[][] = []
  const state = new Proxy({}, { get: (_t, key: string) => ({ read: () => Promise.resolve(values[key] ?? null), update: (f: (v: unknown) => unknown) => Promise.resolve(void (values[key] = f(values[key] ?? null))) }) })
  const io = {
    session: { root: () => Promise.resolve('/p') }, plugin: { root: '/k' }, state, ui: { log: () => undefined, toast: () => undefined }, clock: { now: () => Promise.resolve(0), after: () => () => undefined },
    process: { run: (args: string[]) => { runs.push(args.slice(2)); return Promise.resolve({ stdout: JSON.stringify(reply(args)), stderr: '', exitCode: 0, code: 0 }) } },
  } as unknown as Port
  return { io, runs, values }
}

describe('reading the verdict', () => {
  beforeEach(() => reset({}))

  it('asks by the snapshot and commit the session began at, and keeps the last answer over an error', async () => {
    const p = port({ sessionStart: 's1', sessionRev: { status: 'ok', rev: 'abcdef1' } }, () => answer('s1'))
    await loadVerdict(p.io)
    expect(p.runs[0]!.join(' ')).toMatch(/^session-verdict .*--since=s1 --rev=abcdef1/)
    expect(p.values['sessionVerdict']).toMatchObject({ since: 's1', began: 5 })
    const failing = port({ ...p.values }, () => ({ status: 'error', reason: 'x' }))
    await loadVerdict(failing.io)
    expect(failing.values['sessionVerdict']).toMatchObject({ since: 's1' })
  })

  it('drops an answer for a session that ended while it was read', async () => {
    const p = port({ sessionStart: 's1' }, () => { p.values['sessionStart'] = 's9'; return answer('s1') })
    await loadVerdict(p.io)
    expect(p.values['sessionVerdict'] ?? null).toBeNull()
  })

  it('asks nothing without a start, and once for each', async () => {
    const p = port({}, () => answer('s1'))
    mod.session.snapshot = 's1'
    await openVerdict(p.io)
    expect(p.runs).toEqual([])
    p.values['sessionStart'] = 's1'
    await openVerdict(p.io)
    mod.session.snapshot = 's2'
    await openVerdict(p.io)
    await new Promise(done => setTimeout(done, 5))
    expect(p.runs).toHaveLength(1)
  })

  it('asks again after a failure as the next dashboard lands, three times at most', async () => {
    const p = port({ sessionStart: 's1' }, () => ({ status: 'error', reason: 'busy' }))
    mod.session.snapshot = 's1'
    for (let i = 0; i < 5; i += 1) {
      await openVerdict(p.io)
      await new Promise(done => setTimeout(done, 5))
    }
    expect(p.runs).toHaveLength(3)
    // Another session starts its own count.
    p.values['sessionStart'] = 's9'
    await openVerdict(p.io)
    await new Promise(done => setTimeout(done, 5))
    expect(p.runs).toHaveLength(4)
  })

  it('counts from the last commit on the web, once per graph', async () => {
    mod.session.host = 'web'
    const p = port({ sessionRev: { status: 'ok', rev: 'abcdef1' } }, () => answer('head.abcdef1'))
    expect(await verdictStart(p.io)).toEqual({ start: 'head.abcdef1', rev: 'abcdef1' })
    for (const graph of ['s1', 's1', 's2']) {
      mod.session.snapshot = graph
      await openVerdict(p.io)
      await new Promise(done => setTimeout(done, 5))
    }
    expect(p.runs).toHaveLength(2)
  })
})
