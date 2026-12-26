/**
 * The watcher specs' harness: a fake watcher child (`channel`) and a port over
 * plain values with a clock the test advances (`fakePort`). Test code only,
 * kept out of the mod's coverage with the other `__tests__` helpers.
 */
import { streamsDashboard } from './streamed'
import type { Dashboard } from '../../types'
import { LIVE_OFF } from '../lib/live'
import { NO_CHANGES } from '../lib/session-changes'
import type { Port } from '../mod/port'
import { ensureWatcher } from '../mod/watcher'

export const ROOT = '/work/app'
export const dashboard = (over: Partial<Dashboard> = {}): Dashboard => ({ status: 'ok', path: ROOT, project_root: ROOT, snapshot_id: 's0', ...over }) as Dashboard

export type Piece = { stream: string; text: string }

/**
 * A watcher child's output the test writes piece by piece: `push` hands the
 * loop one piece, `end` ends the stream, `fail` makes the read throw.
 */
export function channel() {
    const queue: ({ piece: Piece } | { end: true } | { error: unknown })[] = []
    let wake: (() => void) | null = null
    const put = (item: (typeof queue)[number]) => {
        queue.push(item)
        wake?.()
        wake = null
    }
    async function* read(): AsyncGenerator<Piece, unknown> {
        for (;;) {
            while (queue.length === 0) await new Promise<void>(resolve => (wake = resolve))
            const item = queue.shift()!
            if ('end' in item) return undefined
            if ('error' in item) throw item.error
            yield item.piece
        }
    }
    return {
        stream: read(),
        push: (text: string, stream = 'stdout') => put({ piece: { stream, text } }),
        event: (e: object) => put({ piece: { stream: 'stdout', text: `${JSON.stringify(e)}\n` } }),
        end: () => put({ end: true }),
        fail: (error: unknown) => put({ error }),
    }
}

/**
 * A port over plain values: the session state as cells, a clock whose timers
 * run only when the test advances it, a wrapper answering each subcommand
 * from `answers` (a string, or a function run when it is asked), and a spawn
 * that hands out the next of `streams` (or throws when given an error).
 */
export function fakePort(initial: Record<string, unknown> = {}, answers: Record<string, string | (() => string)> = {}) {
    const blank = {
        dashboard: dashboard(),
        live: LIVE_OFF,
        sessionLedger: null,
        sessionVerdict: null,
        sessionStart: null,
        sessionScans: [],
        untestedOnly: false,
        flash: null,
        refresh: { fetchedAt: null, failed: false },
        changes: NO_CHANGES,
        rescan: { phase: 'idle', reason: null },
        job: { phase: 'idle', lastAttemptAt: 0 },
        brief: null,
    }
    const values = new Map<string, unknown>(Object.entries({ ...blank, ...initial }))
    const timers: { at: number; run: () => void; cancelled: boolean }[] = []
    const runs: string[][] = []
    const spawned: string[][] = []
    const streams: (ReturnType<typeof channel> | Error)[] = []
    let now = 0
    const state = new Proxy(
        {},
        {
            get: (_, key: string) => ({
                read: async () => values.get(key),
                update: async (change: (v: unknown) => unknown) => {
                    values.set(key, change(values.get(key)))
                    return values.get(key)
                },
            }),
        },
    )
    const everies: number[] = []
    const io: Port = {
        clock: {
            now: async () => now,
            after: (ms: number, run: () => void) => {
                const timer = { at: now + ms, run, cancelled: false }
                timers.push(timer)
                return { cancel: () => void (timer.cancelled = true) }
            },
            every: () => {
                everies.push(1)
                return { cancel: () => undefined }
            },
        },
        ui: { log: () => undefined, invalidate: () => undefined },
        session: { root: async () => ROOT },
        plugin: { root: '/plugin' },
        process: {
            run: async (argv: string[]) => {
                runs.push(argv)
                const answer = answers[argv[2]!]
                return { exitCode: 0, stdout: typeof answer === 'function' ? answer() : (answer ?? ''), stderr: '' }
            },
            spawn: ({ argv }: { argv: string[] }) => {
                // The pane's streamed dashboard read: the wrapper's answer as its one line, counted as a run.
                if (argv[2] === 'dashboard') return streamsDashboard(a => io.process.run(a, { timeoutMs: 0 }))({ argv })
                spawned.push(argv)
                const next = streams.shift()
                if (next === undefined || next instanceof Error) throw next ?? new Error('no stream')
                return next.stream
            },
        },
        state,
    } as unknown as Port
    /** Runs every timer due within `ms`, then lets what they started settle. */
    const advance = async (ms = 0) => {
        now += ms
        for (let due = timers.find(t => !t.cancelled && t.at <= now); due !== undefined; due = timers.find(t => !t.cancelled && t.at <= now)) {
            due.cancelled = true
            due.run()
            await settle()
        }
        await settle()
    }
    /** Starts a watcher on `ch` and lets it come to its first read. */
    const start = async (ch = channel()) => {
        streams.push(ch)
        await ensureWatcher(io)
        await advance(0)
        return ch
    }
    return {
        io,
        values,
        runs,
        spawned,
        everies,
        streams,
        advance,
        start,
        setNow: (ms: number) => void (now = ms),
        now: () => now,
        pending: () => timers.filter(t => !t.cancelled).length,
        ran: (sub: string) => runs.filter(r => r[2] === sub),
    }
}

/** Lets the loop's reads and the state writes they start settle. */
export const settle = async () => {
    for (let i = 0; i < 10; i++) await new Promise(resolve => setTimeout(resolve, 0))
}
