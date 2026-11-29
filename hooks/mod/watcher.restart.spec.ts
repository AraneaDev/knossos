import { beforeEach, describe, expect, it } from 'vitest'
import { channel, fakePort, settle } from '../__tests__/watcher-port'
import { LIVE_OFF } from '../lib/live'
import { endSession } from './session'
import { mod, reset } from './state'
import { ensureWatcher } from './watcher'

const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: true, watchPollMs: 1000, notifications: true }

beforeEach(() => reset(options))

/** Starts watchers that come up and end, `times` over, each at the moment its pause is over. */
async function failTimes(port: ReturnType<typeof fakePort>, times: number): Promise<void> {
    for (let i = 0; i < times; i++) {
        port.setNow(Math.max(port.now(), mod.watch.retryAt))
        const ch = await port.start(channel())
        ch.event({ event: 'leading' })
        ch.end()
        await settle()
    }
}

describe('a watcher that ended on its own', () => {
    it('after the three quick restarts, is retried every 10 minutes instead of never', async () => {
        const port = fakePort()
        port.setNow(1_000)
        await failTimes(port, 4)
        expect(mod.watch.failures).toBe(4)
        expect(mod.watch.retryAt).toBe(port.now() + 600_000)

        port.setNow(mod.watch.retryAt - 1)
        await ensureWatcher(port.io)
        expect(mod.watch.starting).toBe(false)

        await failTimes(port, 1)
        expect(port.spawned).toHaveLength(5)
        expect(mod.watch.retryAt).toBe(port.now() + 600_000)
    })

    it('leaves the header stopped, saying when it is retried and the last error it gave', async () => {
        const port = fakePort()
        port.setNow(1_000)
        const ch = await port.start(channel())
        ch.event({ event: 'ready', pid: 1234 })
        ch.event({ event: 'error', retryable: false, message: 'scan timed out' })
        ch.end()
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'stopped', retryAt: 31_000, reason: 'scan timed out' })
    })

    it('that gave no error leaves no reason, and an earlier watcher\'s error is not carried over', async () => {
        const port = fakePort()
        port.setNow(1_000)
        const first = await port.start(channel())
        first.event({ event: 'error', retryable: true, message: 'old trouble' })
        first.event({ event: 'leading' })
        first.end()
        await settle()
        port.setNow(mod.watch.retryAt)
        const second = await port.start(channel())
        second.event({ event: 'ready', pid: 99 })
        second.end()
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'stopped', retryAt: mod.watch.retryAt, reason: null })
    })

    it('an error it recovered from is not given as the reason it stopped', async () => {
        const port = fakePort()
        const ch = await port.start(channel())
        ch.event({ event: 'ready', pid: 7 })
        ch.event({ event: 'error', retryable: true, message: 'database is locked' })
        ch.event({ event: 'scan_completed', snapshot_id: 's0' })
        ch.end()
        await settle()
        expect(port.values.get('live')).toMatchObject({ phase: 'stopped', reason: null })
    })

    it('a retry whose start throws leaves the header off, not stopped with a retry that never comes', async () => {
        const port = fakePort()
        port.setNow(1_000)
        await failTimes(port, 1)
        expect(port.values.get('live')).toMatchObject({ phase: 'stopped' })
        port.setNow(mod.watch.retryAt)
        port.streams.push(new Error('spawn failed'))
        await ensureWatcher(port.io)
        await port.advance(0)
        expect(port.values.get('live')).toEqual(LIVE_OFF)
    })

    it('stays off, never stopped or retried, when it was refused', async () => {
        const port = fakePort()
        const ch = await port.start(channel())
        ch.event({ event: 'refused' })
        await settle()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
        expect(mod.watch.refused).toBe(true)
    })

    it('stays off when it ended without a word', async () => {
        const port = fakePort()
        const ch = await port.start(channel())
        ch.end()
        await settle()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
        expect(mod.watch.refused).toBe(true)
    })

    it('is started at once when a new session begins, even during the slow retry', async () => {
        const port = fakePort()
        port.setNow(1_000)
        await failTimes(port, 4)
        expect(mod.watch.retryAt).toBeGreaterThan(port.now())

        // The harness's dashboard carries no cycles, which a session end reads: none to read here.
        port.values.set('dashboard', null)
        await endSession(port.io, 'clear', 'sess-old')
        expect(mod.watch.retryAt).toBe(0)
        expect(mod.watch.failures).toBe(0)
    })
})
