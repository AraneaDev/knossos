import { beforeEach, describe, expect, it } from 'vitest'
import type { RescanState } from '../../types'
import { paneFacts } from '../__tests__/coverage'
import { NO_CHANGES } from '../lib/session-changes'
import { refreshDashboard } from './loaders'
import { noActivity } from '../lib/activity'
import { LIVE_OFF } from '../lib/live'
import type { Port } from './port'
import { mod, reset } from './state'
import { requestRescan } from './watcher'

const ROOT = '/work/app'
const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: false, watchPollMs: 1000, notifications: true }

/** When the scan begins and when it lands, on the mod's clock. */
const STARTED = 10_000
const ENDED = 12_000

/**
 * A port with what a rescan touches: the session state as plain values, a
 * clock whose timers run only when the test advances it, and a wrapper that
 * records every subcommand it runs. The scan's answer is either a string
 * (moving the clock to {@link ENDED} as it lands) or a promise the test
 * resolves; the dashboard reload answers silence.
 */
function rescanPort(scan: string | Promise<string> | string[] = JSON.stringify({ status: 'ok', snapshot_id: 's2' }), failRescan?: (next: RescanState) => boolean) {
    // A list answers each scan in turn, the last one again for any after.
    const answers = Array.isArray(scan) ? [...scan] : null
    const values = new Map<string, unknown>(
        Object.entries({ rescan: { phase: 'idle', reason: null }, refresh: { fetchedAt: null, failed: false }, dashboard: null, sessionScans: [], live: LIVE_OFF, sessionStart: null, flash: null, view: {} }),
    )
    const runs: string[] = []
    const timers: { at: number; run: () => void; done: boolean }[] = []
    let now = STARTED
    const state = new Proxy(
        {},
        {
            get: (_, key: string) => ({
                read: async () => values.get(key),
                update: async (change: (v: unknown) => unknown) => {
                    const next = change(values.get(key))
                    if (key === 'rescan' && failRescan?.(next as RescanState)) throw new Error('state refused')
                    values.set(key, next)
                    return next
                },
            }),
        },
    )
    const everies: number[] = []
    const io = {
        clock: {
            now: async () => now,
            after: (ms: number, run: () => void) => {
                const timer = { at: now + ms, run, done: false }
                timers.push(timer)
                return { cancel: () => void (timer.done = true) }
            },
            every: () => {
                everies.push(1)
                return { cancel: () => undefined }
            },
        },
        ui: { log: () => undefined, invalidate: () => undefined, toast: () => undefined },
        session: { root: async () => ROOT },
        plugin: { root: '/plugin' },
        process: {
            run: async (argv: string[]) => {
                const sub = argv[2]!
                runs.push(sub)
                if (sub === 'scan') {
                    const stdout = await (answers === null ? scan : (answers.length > 1 ? answers.shift() : answers[0])!)
                    now = ENDED
                    return { exitCode: 0, stdout, stderr: '' }
                }
                return { exitCode: 0, stdout: '', stderr: '' }
            },
        },
        state,
    } as unknown as Port
    const flush = async () => {
        for (let i = 0; i < 20; i++) await new Promise(resolve => setTimeout(resolve, 0))
    }
    /** Runs every timer due within `ms`, then lets what they started settle. */
    const advance = async (ms = 0) => {
        for (let due = timers.find(t => !t.done && t.at <= now + ms); due !== undefined; due = timers.find(t => !t.done && t.at <= now + ms)) {
            due.done = true
            due.run()
        }
        await flush()
    }
    return { io, values, runs, advance, flush, everies }
}

const answer = (body: Record<string, unknown>) => JSON.stringify(body)

beforeEach(() => reset(options))

describe('requestRescan', () => {
    it('runs nothing until the clock advances, then one scan, the dashboard after it, and ends idle', async () => {
        const port = rescanPort()
        requestRescan(port.io)
        await port.flush()
        expect(port.runs).toEqual([])
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        await port.advance(0)
        expect(port.runs).toEqual(['scan', 'dashboard'])
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
    })

    it('says no setting waits for a scan any more once one landed, unless one was saved while it ran', async () => {
        const port = rescanPort()
        port.values.set('view', { configDue: 's2' })
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('view')).toEqual({ configDue: null })

        let end: (scan: string) => void = () => undefined
        const slow = rescanPort(new Promise<string>(resolve => (end = resolve)))
        slow.values.set('view', { configDue: 's2' })
        requestRescan(slow.io)
        await slow.advance(0)
        mod.config.version += 1
        end(answer({ status: 'ok', snapshot_id: 's2' }))
        await slow.flush()
        expect(slow.values.get('view')).toEqual({ configDue: 's2' })
    })

    it('coalesces two presses before the timer fires into one scan', async () => {
        const port = rescanPort()
        requestRescan(port.io)
        requestRescan(port.io)
        await port.advance(0)
        expect(port.runs.filter(r => r === 'scan')).toHaveLength(1)
    })

    it('turns the spinner while a rescan runs on an open pane', async () => {
        mod.pane.text = 'stale'
        let land!: (stdout: string) => void
        const port = rescanPort(new Promise<string>(resolve => (land = resolve)))
        requestRescan(port.io)
        await port.advance(0)
        expect(port.everies).toEqual([1])
        land(answer({ status: 'ok', snapshot_id: 's2' }))
        await port.advance(0)
    })

    it('adds nothing for a press while the scan runs, and shows scanning meanwhile', async () => {
        let land!: (stdout: string) => void
        const port = rescanPort(new Promise<string>(resolve => (land = resolve)))
        requestRescan(port.io)
        await port.advance(0)
        expect(port.runs).toEqual(['scan'])
        expect(port.values.get('rescan')).toEqual({ phase: 'scanning', reason: null })
        requestRescan(port.io)
        await port.advance(0)
        expect(port.runs).toEqual(['scan'])
        land(answer({ status: 'ok', snapshot_id: 's2' }))
        await port.advance(0)
        expect(port.runs).toEqual(['scan', 'dashboard'])
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
    })

    it('runs a second scan for a press after the first completed', async () => {
        const port = rescanPort()
        requestRescan(port.io)
        await port.advance(0)
        requestRescan(port.io)
        await port.advance(0)
        expect(port.runs).toEqual(['scan', 'dashboard', 'scan', 'dashboard'])
    })

    it("keeps an ok scan as the session's own when its tools ran inside the scan's window", async () => {
        mod.activity.calls = { running: new Map(), spans: [{ start: STARTED + 500, end: STARTED + 900 }] }
        const port = rescanPort()
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('sessionScans')).toEqual(['s2'])
        expect(mod.scans.last).toEqual({ start: STARTED, end: ENDED })
    })

    it('keeps an ok scan out of the session when nothing of it ran, and still remembers it as the last scan', async () => {
        mod.activity.calls = noActivity()
        const port = rescanPort()
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('sessionScans')).toEqual([])
        expect(mod.scans.last).toEqual({ start: STARTED, end: ENDED })
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
    })

    it.each([null, 7])('attributes nothing for an ok with snapshot_id %s, but still reloads and goes idle', async snapshot => {
        mod.activity.calls = { running: new Map([['c1', STARTED]]), spans: [] }
        const port = rescanPort(answer({ status: 'ok', snapshot_id: snapshot }))
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('sessionScans')).toEqual([])
        expect(mod.scans.last).toBeNull()
        expect(port.runs).toEqual(['scan', 'dashboard'])
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
    })

    it.each([
        ['silence', '', 'knossos said nothing', null],
        ['not-allowed with a refused root', answer({ status: 'not-allowed', refused_root: '/x' }), 'not an allowed root', '/x'],
        ['not-allowed without a refused root', answer({ status: 'not-allowed' }), 'not an allowed root', null],
        ['missing', answer({ status: 'missing', refused_root: '/x' }), 'the project is gone', null],
        ['unscanned', answer({ status: 'unscanned' }), 'never scanned', null],
        ['scan-failed with a reason', answer({ status: 'scan-failed', reason: 'parser crashed' }), 'parser crashed', null],
        ['scan-failed without a reason', answer({ status: 'scan-failed' }), 'the scan failed', null],
        ['error', answer({ status: 'error' }), 'knossos could not run it', null],
    ])('fails on %s with its reason and reloads nothing', async (_, stdout, reason, refusedRoot) => {
        const port = rescanPort(stdout)
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason, refusedRoot })
        expect(port.runs).toEqual(['scan'])
        expect(mod.scans.last).toBeNull()
    })

    it('goes idle and turns the mod off on no-binary, without a dashboard run', async () => {
        const port = rescanPort(answer({ status: 'no-binary' }))
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        expect(mod.session.disabled).toBe(true)
        expect(port.runs).toEqual(['scan'])
    })

    it('does nothing while the mod is off', async () => {
        mod.session.disabled = true
        const port = rescanPort()
        port.values.set('rescan', { phase: 'failed', reason: 'earlier', refusedRoot: null })
        requestRescan(port.io)
        await port.advance(0)
        expect(port.runs).toEqual([])
        expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: 'earlier', refusedRoot: null })
    })

    it('ends failed without a reason when marking it scanning throws', async () => {
        const port = rescanPort(undefined, next => next.phase === 'scanning')
        requestRescan(port.io)
        await port.advance(0)
        expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: null })
        expect(port.runs).toEqual([])
    })

    it('swallows a failure update that rejects too, and takes the next press', async () => {
        const tried: string[] = []
        const port = rescanPort(undefined, next => {
            tried.push(next.phase)
            return true
        })
        requestRescan(port.io)
        await port.advance(0)
        expect(tried).toEqual(['scanning', 'failed'])
        expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        // The flight settled rather than rejecting: a new press runs again instead of being coalesced away.
        requestRescan(port.io)
        await port.advance(0)
        expect(tried).toEqual(['scanning', 'failed', 'scanning', 'failed'])
        expect(port.runs).toEqual([])
    })

    describe('the retry', () => {
        const killed = answer({ status: 'killed', signal: 15 })
        const ok = answer({ status: 'ok', snapshot_id: 's2' })
        const WORDING = 'Stopped by the system, probably low on memory'

        it('runs a killed scan a second time after 10 s, stays scanning meanwhile, and ends idle on success', async () => {
            const port = rescanPort([killed, ok])
            requestRescan(port.io)
            await port.advance(0)
            expect(port.runs).toEqual(['scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'scanning', reason: null })
            await port.advance(9_999)
            expect(port.runs).toEqual(['scan'])
            await port.advance(10_000)
            expect(port.runs).toEqual(['scan', 'scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        })

        it('ends failed with the wording after a second failure, having scanned exactly twice', async () => {
            const port = rescanPort([killed, killed])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(10_000)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan', 'scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: WORDING, refusedRoot: null })
        })

        it.each([
            ['killed class with SIGTERM', { status: 'scan-failed', reason: WORDING, failure_class: 'killed', signal: 15 }],
            ['killed class with SIGKILL', { status: 'scan-failed', reason: WORDING, failure_class: 'killed', signal: 9 }],
            ['killed class, signal unknown', { status: 'scan-failed', reason: WORDING, failure_class: 'killed' }],
            ['killed with SIGTERM', { status: 'killed', signal: 15 }],
        ])('retries once a failure that is a %s', async (_, body) => {
            const port = rescanPort([answer(body), ok])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(10_000)
            expect(port.runs).toEqual(['scan', 'scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        })

        it.each([
            ['killed with SIGSEGV', { status: 'killed', signal: 11 }, 'Ended by signal 11'],
            ['scan-failed killed by SIGSEGV', { status: 'scan-failed', reason: 'Ended by signal 11', failure_class: 'killed', signal: 11 }, 'Ended by signal 11'],
            ['crashed', { status: 'crashed', exit: 255 }, 'Knossos stopped unexpectedly (exit 255); see knossos doctor'],
        ])('does not retry %s', async (_, body, reason) => {
            const port = rescanPort([answer(body), ok])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason, refusedRoot: null })
        })

        it('does not retry a degraded ok whose worker ended on a signal that is nobody-memory', async () => {
            const degraded = answer({ status: 'ok', snapshot_id: 's2', degraded_reason: 'Ended by signal 11', signal: 11 })
            const port = rescanPort([degraded, ok])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: 'Ended by signal 11', refusedRoot: null })
        })

        it('retries a scan-failed whose class is lock, once', async () => {
            const lock = answer({ status: 'scan-failed', reason: 'Another scan is using the graph; held 40s', failure_class: 'lock' })
            const port = rescanPort([lock, lock])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(10_000)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan', 'scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: 'Another scan is using the graph; held 40s', refusedRoot: null })
        })

        describe('while the watcher, or another process, scans', () => {
            const lock = answer({ status: 'scan-failed', reason: 'Another scan is using the graph; held 40s', failure_class: 'lock' })

            it.each(['initial', 'retry'])('settles the %s wait after a real dashboard reload before polling', async wait => {
                const port = rescanPort(lock)
                const graph = { ...paneFacts, status: 'ok', project_id: 'p', project_root: ROOT, snapshot_id: 's1', freshness: { state: 'fresh' }, hubs: [], hotspots: [], cycles: { count: 0, largest: [] }, trend: [], fan_in: [] }
                port.values.set('dashboard', graph)
                port.values.set('changes', NO_CHANGES)
                port.values.set('brief', null)
                port.values.set('allow', { phase: 'idle', root: null })
                port.values.set('sessionStart', 's1')
                port.values.set('sessionVerdict', null)
                port.values.set('view', { tab: 'hubs', inspect: null })
                mod.session.snapshot = 's1'
                if (wait === 'initial') port.values.set('live', { phase: 'scanning' })
                const run = port.io.process.run
                port.io.process.run = async (...args) => {
                    const reply = await run(...args)
                    if (args[0][2] === 'scan') port.values.set('live', { phase: 'scanning' })
                    return args[0][2] === 'dashboard' ? { ...reply, stdout: JSON.stringify({ ...graph, snapshot_id: 's2' }) } : reply
                }
                requestRescan(port.io)
                await port.advance(0)
                expect(port.values.get('rescan')).toMatchObject({ phase: 'scanning' })
                port.values.set('live', { phase: 'live' })
                expect(await refreshDashboard(port.io)).toBe(true)
                await port.advance(1_000)
                expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
                expect(port.runs).toEqual(wait === 'initial' ? ['dashboard', 'session-verdict'] : ['scan', 'dashboard', 'session-verdict'])
            })

            it('a press starts no scan of its own, and ends idle once that scan lands', async () => {
                const port = rescanPort(ok)
                port.values.set('live', { phase: 'scanning' })
                requestRescan(port.io)
                await port.advance(0)
                await port.advance(30_000)
                expect(port.runs).toEqual([])
                expect(port.values.get('rescan')).toEqual({ phase: 'scanning', reason: null })
                port.values.set('live', { phase: 'live' })
                mod.session.snapshot = 's2'
                await port.advance(30_000)
                expect(port.runs).toEqual([])
                expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
            })

            it('a scan that found the graph locked waits for the holder however long it takes, instead of failing', async () => {
                const port = rescanPort([lock, ok])
                requestRescan(port.io)
                await port.flush()
                // The holder is announced only while this scan already waits for its lock.
                const advanced = port.advance(0)
                port.values.set('live', { phase: 'live', external: { pid: 42 } })
                await advanced
                for (let i = 0; i < 5; i++) await port.advance(30_000)
                expect(port.values.get('rescan')).toEqual({ phase: 'scanning', reason: null })
                port.values.set('live', { phase: 'live' })
                mod.session.snapshot = 's2'
                await port.advance(30_000)
                expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
            })

            it('scans itself when the other scan ended without a new graph', async () => {
                const port = rescanPort(ok)
                port.values.set('live', { phase: 'scanning' })
                requestRescan(port.io)
                await port.advance(0)
                port.values.set('live', { phase: 'live' })
                await port.advance(30_000)
                expect(port.runs).toEqual(['scan', 'dashboard'])
                expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
            })

            it('stops waiting when the session ends', async () => {
                const port = rescanPort(ok)
                port.values.set('live', { phase: 'scanning' })
                requestRescan(port.io)
                await port.advance(0)
                mod.session.disabled = true
                await port.advance(30_000)
                expect(port.runs).toEqual([])
                expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
            })
        })

        it.each([
            ['worker', answer({ status: 'scan-failed', reason: 'parser crashed', failure_class: 'worker' }), 'parser crashed'],
            ['other', answer({ status: 'scan-failed', reason: 'disk full', failure_class: 'other' }), 'disk full'],
            ['timed-out', answer({ status: 'timed-out' }), 'Took longer than 5 minutes'],
        ])('does not retry a %s failure', async (_, stdout, reason) => {
            const port = rescanPort([stdout, ok])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason, refusedRoot: null })
        })

        it('reloads the dashboard for a degraded ok, retries once, and ends failed with that reason if it stays degraded', async () => {
            const degraded = answer({ status: 'ok', snapshot_id: 's2', degraded_reason: WORDING })
            const port = rescanPort([degraded, degraded])
            requestRescan(port.io)
            await port.advance(0)
            expect(port.runs).toEqual(['scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'scanning', reason: null })
            await port.advance(10_000)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan', 'dashboard', 'scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'failed', reason: WORDING, refusedRoot: null })
        })

        it('ends idle when the retry of a degraded ok comes back whole', async () => {
            const port = rescanPort([answer({ status: 'ok', snapshot_id: 's2', degraded_reason: WORDING }), ok])
            requestRescan(port.io)
            await port.advance(0)
            await port.advance(10_000)
            expect(port.runs).toEqual(['scan', 'dashboard', 'scan', 'dashboard'])
            expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        })

        it('runs no second scan when the session ended during the wait', async () => {
            const port = rescanPort([killed, ok])
            requestRescan(port.io)
            await port.advance(0)
            mod.session.disabled = true
            await port.advance(10_000)
            await port.advance(60_000)
            expect(port.runs).toEqual(['scan'])
            expect(port.values.get('rescan')).toEqual({ phase: 'idle', reason: null })
        })
    })
})
