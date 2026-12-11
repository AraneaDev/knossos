import { beforeEach, describe, expect, it } from 'vitest'
import type { AllowState, RescanState } from '../../types'
import { NO_CHANGES } from '../lib/session-changes'
import { LIVE_OFF } from '../lib/live'
import { allowInput, allowRows } from '../lib/empty-state'
import { PRESSES } from './actions'
import type { Port } from './port'
import { endDeliberately, startDeliberately } from './start'
import { mod, reset } from './state'

const ROOT = '/work/app'
const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: false, watchPollMs: 1000, notifications: true }

/** Every way the wrapper says a first scan ended without landing, and a few words the pane must show for each. */
const FAILURES: [string, string, string][] = [
    ['timed-out', JSON.stringify({ status: 'timed-out' }), 'took longer than 5 minutes'],
    ['killed by the system', JSON.stringify({ status: 'killed', signal: 9 }), 'stopped by the system'],
    ['killed by another signal', JSON.stringify({ status: 'killed', signal: 6 }), 'ended by signal 6'],
    ['crashed', JSON.stringify({ status: 'crashed', exit: 255 }), 'exit 255'],
    ['scan-failed', JSON.stringify({ status: 'scan-failed', reason: 'the python worker failed', failure_class: 'worker' }), 'the python worker failed'],
    ['error', JSON.stringify({ status: 'error', reason: 'database disk image is malformed' }), 'database disk image is malformed'],
    ['an empty answer', '', 'knossos said nothing'],
    ['stopped by the wrapper for going quiet', JSON.stringify({ status: 'timed-out', limit_s: 60, stalled: true }), 'stopped answering'],
]

/** The one progress line a streamed first scan reports before its answer. */
const PROGRESS = JSON.stringify({ event: 'progress', stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 1000 })

/**
 * A port over plain values for both ways a first scan starts: the pane's allow
 * (`allow-root`) and a deliberate start (`claim`). Timers run on the next
 * macrotask whatever their delay, so a retry runs at once; `during` is called
 * after each wrapper run with its subcommand.
 */
function port(scan: string, during: (sub: string) => void = () => undefined, onAllow: (a: AllowState) => void = () => undefined, stream = false) {
    const values = new Map<string, unknown>(
        Object.entries({
            brief: null,
            dashboard: null,
            refresh: { fetchedAt: null, failed: false },
            rescan: { phase: 'idle', reason: null },
            allow: { phase: 'idle', root: null, reason: null } satisfies AllowState,
            changes: NO_CHANGES,
            live: LIVE_OFF,
            sessionScans: [],
            sessionEdits: [],
            job: null,
        }),
    )
    const answers: Record<string, string> = {
        'allow-root': JSON.stringify({ path: ROOT, added: true, roots_file: '/data/roots.json' }),
        claim: JSON.stringify({ status: 'added', root: ROOT, reason: null }),
        scan,
    }
    const subs: string[] = []
    const bounds: Record<string, number> = {}
    const notes: string[] = []
    const state = new Proxy(
        {},
        {
            get: (_, key: string) => ({
                read: async () => values.get(key),
                update: async (change: (v: unknown) => unknown) => {
                    values.set(key, change(values.get(key)))
                    if (key === 'allow') onAllow(values.get(key) as AllowState)
                    return values.get(key)
                },
            }),
        },
    )
    const io = {
        clock: {
            now: async () => 0,
            after: (_ms: number, run: () => void) => {
                const t = setTimeout(run, 0)
                return { cancel: () => clearTimeout(t) }
            },
            every: () => ({ cancel: () => undefined }),
        },
        ui: { log: () => undefined, invalidate: () => undefined, toast: () => undefined },
        session: {
            root: async () => ROOT,
            id: async () => null,
            append: async (row: { message: { content: { text: string }[] } }) => {
                notes.push(row.message.content.map(c => c.text).join(''))
                return {}
            },
        },
        plugin: { root: '/plugin' },
        process: {
            run: async (argv: string[], opts?: { timeoutMs?: number }) => {
                const sub = argv[2] ?? ''
                subs.push(sub)
                bounds[argv.slice(2).join(' ')] = opts?.timeoutMs ?? 0
                const answer = { exitCode: 0, stdout: answers[sub] ?? '', stderr: '' }
                during(sub)
                return answer
            },
            // A host that streams the scan: one progress line, then the answer as its last line, with no newline after it.
            ...(stream
                ? {
                      spawn: ({ argv }: { argv: string[] }) =>
                          (async function* () {
                              const sub = argv[2] ?? ''
                              subs.push(sub)
                              bounds[argv.slice(2).join(' ')] = 0
                              yield { stream: 'stdout', text: `${PROGRESS}\n` }
                              during(sub)
                              if (answers[sub]) yield { stream: 'stdout', text: answers[sub] }
                          })(),
                  }
                : {}),
        },
        state,
    } as unknown as Port
    const settle = async () => {
        for (let i = 0; i < 50; i++) await new Promise(resolve => setTimeout(resolve, 0))
    }
    const allow = () => values.get('allow') as AllowState
    /** All the pane's allow rows say, as one line. */
    const shown = () => {
        const input = allowInput(null, values.get('rescan') as RescanState, allow())
        if (input === null) return ''
        return allowRows(input, 400)
            .map(r => r.segments.map(s => s.text).join(''))
            .join(' ')
            .replace(/\s+/g, ' ')
    }
    return { io, values, subs, bounds, notes, settle, allow, shown }
}

const press = (io: Port, id: string) => PRESSES.get(id)!(io, '', undefined, id)

beforeEach(() => reset(options))

/** What the pane must say once a first scan ended without landing: what happened, and what to do next. */
function expectFailureShown(p: ReturnType<typeof port>, words: string) {
    expect(p.allow().phase).toBe('scan-failed')
    const text = p.shown()
    expect(text).not.toContain('scanning it now')
    expect(text).toContain(`first scan of ${ROOT} did not finish`)
    expect(text.toLowerCase()).toContain(words)
    expect(text).toContain(`knossos rescan ${ROOT}`)
}

describe('a first scan that does not land, started by the pane allowing a root', () => {
    it.each(FAILURES)('%s: the pane says so and how to go on', async (_name, answer, words) => {
        const p = port(answer)
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expect(p.subs).toContain('scan')
        expectFailureShown(p, words)
        expect(mod.allow.inFlight).toBe(false)
    })

    it('a scan the system killed is tried once more before the pane says it failed', async () => {
        const p = port(JSON.stringify({ status: 'killed', signal: 9 }))
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expect(p.subs.filter(s => s === 'scan')).toHaveLength(2)
        expectFailureShown(p, 'stopped by the system')
    })

    it('a, pressed on the failure, scans the root again without asking to allow it again', async () => {
        const p = port(JSON.stringify({ status: 'timed-out' }))
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expect(p.allow().phase).toBe('scan-failed')
        p.subs.length = 0
        await press(p.io, 'allow')
        await p.settle()
        expect(p.subs).toEqual(['scan'])
        expectFailureShown(p, 'took longer than 5 minutes')
    })
})

describe('the bound a first scan runs under', () => {
    it('asks the wrapper for the first-scan bound, and waits a little past it, within the ten minutes a run may take', async () => {
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }))
        await startDeliberately(p.io)
        await p.settle()
        const bound = p.bounds[`scan ${ROOT} --first`]
        // The wrapper's `scan --first` bound is 540 s; the mod's own must outlast it, and $.process.run allows ten minutes at most.
        expect(bound).toBeGreaterThan(540_000)
        expect(bound).toBeLessThanOrEqual(600_000)
    })

    it('a timed-out first scan says the bound the wrapper gave', async () => {
        const p = port(JSON.stringify({ status: 'timed-out', limit_s: 540 }))
        await startDeliberately(p.io)
        await p.settle()
        expectFailureShown(p, 'took longer than 9 minutes')
    })
})

describe('a first scan that does not land, started deliberately in a folder', () => {
    it.each(FAILURES)('%s: the pane says so and how to go on', async (_name, answer, words) => {
        const p = port(answer)
        await startDeliberately(p.io)
        await p.settle()
        expect(p.subs.slice(0, 2)).toEqual(['claim', 'scan'])
        expectFailureShown(p, words)
    })

    it.each(FAILURES)('%s, and the server stopped while it ran: still never "scanning it now"', async (_name, answer) => {
        const p = port(answer, sub => {
            if (sub === 'scan') endDeliberately()
        })
        await startDeliberately(p.io)
        await p.settle()
        expect(p.shown()).not.toContain('scanning it now')
        expect(p.allow().phase).not.toBe('done')
    })

    it('a server that stopped before the first scan started leaves no "scanning it now" behind', async () => {
        // The server stops in the moment the allow state turns to done, before the scan starts.
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }), () => undefined, a => {
            if (a.phase === 'done') endDeliberately()
        })
        await startDeliberately(p.io)
        await p.settle()
        expect(p.subs).not.toContain('scan')
        expect(p.allow().phase).not.toBe('done')
        expect(p.shown()).not.toContain('scanning it now')
    })

    it('a first scan that lands leaves no allow line at all', async () => {
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }))
        await startDeliberately(p.io)
        await p.settle()
        expect(p.allow().phase).toBe('idle')
        expect(p.shown()).toBe('')
    })
})

/**
 * The session-start brief is read once, before anything was allowed: a root
 * allowed later leaves the model told it is not. The mod corrects that the
 * moment the first scan ends.
 */
describe('the model hears that a root it was told is not allowed now is', () => {
    it('allowed from the pane and scanned: the start brief is out of date, the graph answers', async () => {
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }))
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expect(p.notes).toHaveLength(1)
        expect(p.notes[0]).toContain(`${ROOT} is now an allowed root`)
        expect(p.notes[0]).toContain('out of date')
    })

    it('claimed by a deliberate start whose first scan did not land: allowed, and how to scan it', async () => {
        const p = port(JSON.stringify({ status: 'timed-out', limit_s: 540 }))
        await startDeliberately(p.io)
        await p.settle()
        expect(p.notes).toHaveLength(1)
        expect(p.notes[0]).toContain(`${ROOT} is now an allowed root`)
        expect(p.notes[0]).toContain('Took longer than 9 minutes')
        expect(p.notes[0]).toContain(`scan_project path=${ROOT}`)
    })

    it('says nothing with agent notes off', async () => {
        reset({ ...options, agentNotes: false })
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }))
        await startDeliberately(p.io)
        await p.settle()
        expect(p.notes).toEqual([])
    })

    it('says nothing for a server that stopped while the scan ran', async () => {
        const p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }), sub => {
            if (sub === 'scan') endDeliberately()
        })
        await startDeliberately(p.io)
        await p.settle()
        expect(p.notes).toEqual([])
    })
})

/**
 * The same guarantees where the host streams the scan (`scan --stream` through
 * `$.process.spawn`): the allow line says where the scan is while it runs, and
 * however it ends it never says a scan is under way.
 */
describe('a first scan streamed through spawn', () => {
    it('says where the scan is while it runs, and asks for the stream', async () => {
        const seen: string[] = []
        const holder: { p?: ReturnType<typeof port> } = {}
        const p = (holder.p = port(JSON.stringify({ status: 'ok', snapshot_id: 's1' }), sub => {
            if (sub === 'scan') seen.push(holder.p!.shown())
        }, undefined, true))
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expect(Object.keys(p.bounds)).toContain(`scan ${ROOT} --first --stream`)
        expect(seen[0]).toContain(`${ROOT} allowed · scanning · python 812/2042`)
        expect(p.allow().phase).toBe('idle')
        expect(p.shown()).toBe('')
    })

    it.each(FAILURES)('%s, allowed in the pane: the pane says so and how to go on', async (_name, answer, words) => {
        const p = port(answer, undefined, undefined, true)
        await p.values.set('allow', { phase: 'confirming', root: ROOT, reason: null })
        await press(p.io, 'allow-yes')
        await p.settle()
        expectFailureShown(p, words)
        expect(p.shown()).not.toContain('scanning ·')
        expect((p.values.get('rescan') as RescanState).phase).toBe('failed')
    })

    it('a scan the wrapper stopped for going quiet says the stage it went quiet in', async () => {
        const p = port(JSON.stringify({ status: 'timed-out', limit_s: 60, stalled: true }), undefined, undefined, true)
        await startDeliberately(p.io)
        await p.settle()
        expectFailureShown(p, 'the scan stopped answering after parsing python 812/2042')
        expect(p.shown()).not.toContain('took longer')
    })

    it.each(FAILURES)('%s, started deliberately: the pane says so and how to go on', async (_name, answer, words) => {
        const p = port(answer, undefined, undefined, true)
        await startDeliberately(p.io)
        await p.settle()
        expect(p.subs.slice(0, 2)).toEqual(['claim', 'scan'])
        expectFailureShown(p, words)
    })

    it.each(FAILURES)('%s, and the server stopped while it ran: never "scanning"', async (_name, answer) => {
        const p = port(answer, sub => {
            if (sub === 'scan') endDeliberately()
        }, undefined, true)
        await startDeliberately(p.io)
        await p.settle()
        expect(p.shown()).not.toContain('scanning')
        expect(p.allow().phase).not.toBe('done')
        expect((p.values.get('rescan') as RescanState).phase).not.toBe('scanning')
    })
})
