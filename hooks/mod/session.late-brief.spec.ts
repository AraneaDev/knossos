import { beforeEach, describe, expect, it } from 'vitest'
import { paneFacts } from '../__tests__/coverage'
import { dashboard, fakePort } from '../__tests__/watcher-port'
import { refreshDashboard } from './loaders'
import { shownTurn } from './port'
import { endTurn } from './session'
import { mod, reset } from './state'

const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: true, watchPollMs: 1000, notifications: true }
const brief = JSON.stringify({
    ...paneFacts, status: 'ok', project_root: '/work/app', project_id: 'p1', snapshot_id: 's1', scanned_at: 1, scan_ms: 5,
    reason: null, roots_file: null, refused_root: null, path: '/work/app',
    changed_files: ['a.ts'], added_files: [], deleted_files: [], impact: {}, tests: [],
    policy: { status: 'evaluated', total: 0, violations: [], truncated: false },
})

/** A dashboard with every field the pane checks, so that it is taken in. */
const graph = (snapshot: string) => dashboard({
    ...paneFacts, project_id: 'p1', snapshot_id: snapshot, freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 },
    hubs: [], hotspots: [], trend: [], fan_in: [], cycles: { count: 0, truncated: false, largest: [] },
} as never)

/** A turn that edited `a.ts` and whose brief ran out of time: the wrapper then prints nothing. */
async function missedBrief() {
    let snapshot = 's0'
    let answer = ''
    const port = fakePort({ dashboard: graph('s0'), sessionRoot: '/work/app', sessionStart: 's0', view: { tab: 'overview', inspect: null, selected: 0 }, rings: null, detail: null, allow: { phase: 'idle', root: null } }, { 'turn-brief': () => answer, dashboard: () => JSON.stringify(graph(snapshot)) })
    Object.assign(port.io.session, { id: async () => 'session-1' })
    Object.assign(port.io, { store: { get: async () => undefined, set: async () => undefined, delete: async () => undefined } })
    mod.turn.dirty = true
    mod.turn.edited.add('a.ts')
    await endTurn(port.io, undefined)
    await port.advance(0)
    const asked = () => port.runs.filter(argv => argv[2] === 'turn-brief')
    expect(asked()).toHaveLength(1)
    expect(port.values.get('job')).toMatchObject({ phase: 'failed' })
    return { ...port, asked, answers: (text: string) => void (answer = text), moves: (to: string) => void (snapshot = to) }
}

describe('a brief that ran out of time while another scan took its edits in', () => {
    beforeEach(() => reset(options))

    it('is asked for again once that scan lands, so the turn still gets its summary', async () => {
        const port = await missedBrief()
        port.answers(brief)
        port.moves('s1')
        await refreshDashboard(port.io)
        await port.advance(0)
        expect(port.asked()).toHaveLength(2)
        expect(port.asked()[1]).toContain('--files=a.ts')
        expect(port.values.get('brief')).toMatchObject({ status: 'ok', changed_files: ['a.ts'] })
        expect(port.values.get('job')).toMatchObject({ phase: 'idle' })
        expect(mod.turn.edited.size).toBe(0)
    })

    it('reads as scanning while that scan is at work, and as failed when none is', async () => {
        const port = await missedBrief()
        port.values.set('brief', { status: 'scan-failed', reason: 'A scan is already running' })
        expect((await shownTurn(port.io)).job.phase).toBe('failed')
        port.values.set('live', { phase: 'scanning' })
        expect(await shownTurn(port.io)).toMatchObject({ brief: null, job: { phase: 'scanning' } })
    })

    it('is not asked for again while the graph has not moved', async () => {
        const port = await missedBrief()
        await refreshDashboard(port.io)
        await port.advance(0)
        expect(port.asked()).toHaveLength(1)
    })

    it('waits for the end of a turn that is editing', async () => {
        const port = await missedBrief()
        mod.turn.dirty = true
        port.moves('s1')
        await refreshDashboard(port.io)
        await port.advance(0)
        expect(port.values.get('dashboard')).toMatchObject({ snapshot_id: 's1' })
        expect(port.asked()).toHaveLength(1)
    })
})
