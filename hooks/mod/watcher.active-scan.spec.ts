import { beforeEach, describe, expect, it } from 'vitest'
import { channel, fakePort, ROOT, settle } from '../__tests__/watcher-port'
import type { Port } from './port'
import { mod, reset } from './state'
import { ACTIVE_SCAN_POLL_MS, ensureWatcher, pollActiveScan } from './watcher'

const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: true, watchPollMs: 1000, notifications: true }
const at = (snapshot: string) => JSON.stringify({ status: 'ok', project_id: 'p1', snapshot_id: snapshot, finished_at: '2026-11-29T13:00:00Z' })
/** A dashboard the parser takes: the arrays and objects it requires, at `snapshot`. */
const board = (snapshot: string) =>
    JSON.stringify({
        status: 'ok', path: ROOT, project_root: ROOT, project_id: 'p1', snapshot_id: snapshot, freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 },
        hubs: [], hubs_truncated: false, hubs_truncation_reasons: [], hotspots: [], dead_code_candidates: 0, dead_code_truncated: false,
        cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] }, trend: [], fan_in: [], fan_in_truncated: false,
    })

beforeEach(() => reset(options))

describe('noticing a scan run elsewhere while no watcher runs', () => {
    it('asks every 15 s and reloads the dashboard only when the snapshot moved', async () => {
        expect(ACTIVE_SCAN_POLL_MS).toBe(15_000)
        // The reload itself is the loader's (loaders.dashboard.spec): here it answers nothing, and the test lands it.
        const port = fakePort({ dashboard: JSON.parse(board('s0')) }, { 'active-scan': at('s1'), dashboard: '' })

        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('active-scan')).toHaveLength(1)
        expect(port.ran('active-scan')[0]![3]).toBe(ROOT)
        expect(port.ran('dashboard')).toHaveLength(1)
        port.values.set('dashboard', JSON.parse(board('s1')))

        port.setNow(14_999)
        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('active-scan')).toHaveLength(1)

        port.setNow(15_000)
        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('active-scan')).toHaveLength(2)
        expect(port.ran('dashboard')).toHaveLength(1)
    })

    it('tries the reload again on the next question when it failed', async () => {
        const port = fakePort({}, { 'active-scan': at('s1'), dashboard: '' })
        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('dashboard')).toHaveLength(1)

        port.setNow(15_000)
        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('dashboard')).toHaveLength(2)
    })

    it('asks nothing while a watcher runs', async () => {
        const port = fakePort({}, { 'active-scan': at('s1') })
        const ch = await port.start(channel())
        ch.event({ event: 'ready', pid: 1234 })
        await settle()

        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('active-scan')).toHaveLength(0)
    })

    it('asks nothing while a watcher is starting', async () => {
        const port = fakePort({}, { 'active-scan': at('s1') })
        await ensureWatcher(port.io)
        expect(mod.watch.starting).toBe(true)

        await pollActiveScan(port.io)
        await settle()
        expect(port.ran('active-scan')).toHaveLength(0)
    })

    it('keeps one request in flight however often the tick comes', async () => {
        const port = fakePort()
        let calls = 0
        let release: (stdout: string) => void = () => undefined
        const io = { ...port.io, process: { ...port.io.process, run: () => (calls++, new Promise(resolve => (release = stdout => resolve({ exitCode: 0, stdout, stderr: '' })))) } } as unknown as Port

        void pollActiveScan(io)
        for (const t of [15_000, 30_000, 45_000]) {
            port.setNow(t)
            void pollActiveScan(io)
            await settle()
        }
        expect(calls).toBe(1)
        release(at('s0'))
        await settle()
    })

    it('does nothing on none or error', async () => {
        for (const answer of ['{"status":"none"}', '{"status":"error"}', '']) {
            reset(options)
            const port = fakePort({}, { 'active-scan': answer })
            mod.session.snapshot = 's0'
            await pollActiveScan(port.io)
            await settle()
            expect(port.ran('dashboard')).toHaveLength(0)
            expect(mod.session.snapshot).toBe('s0')
            expect(mod.session.disabled).toBe(false)
        }
    })

    it('turns the mod off when the binary is gone', async () => {
        const port = fakePort({}, { 'active-scan': '{"status":"no-binary"}' })
        await pollActiveScan(port.io)
        await settle()
        expect(mod.session.disabled).toBe(true)
    })
})
