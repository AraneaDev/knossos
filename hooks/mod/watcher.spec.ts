import { ledgerFacts } from '../__tests__/coverage'
import { beforeEach, describe, expect, it } from 'vitest'
import type { SessionLedger } from '../../types'
import { FOLLOWED_SCAN_MS } from '../lib/activity'
import { LIVE_OFF } from '../lib/live'
import { shownChanges } from './port'
import { mod, reset, stopWatcher } from './state'
import { ensureWatcher, followHead } from './watcher'
import { channel, dashboard, fakePort, ROOT, settle } from '../__tests__/watcher-port'

const SCRIPT = '/plugin/hooks/scripts/knossos-run.sh'
const ledger = (since: string, files: SessionLedger['files'] = {}): SessionLedger => ({ ...ledgerFacts, status: 'ok', since, complete: true, files, files_truncated: false, tests: [], tests_truncated: false })
const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: true, watchPollMs: 1000, notifications: true }

/** The watcher's lookback (poll 1000 + debounce 300 + grace 1500), as `attributeScan` widens a scan's window by. */
const LOOKBACK_MS = 1_000 + 300 + 1_500

beforeEach(() => reset(options))

describe('ensureWatcher guards', () => {
    const guards: [string, () => void, Record<string, unknown>][] = [
        ['the watcher is switched off', () => void (mod.watch.on = false), {}],
        ['the mod is disabled', () => void (mod.session.disabled = true), {}],
        ['a watcher runs', () => void (mod.watcher.stream = channel().stream), {}],
        ['a watcher is starting', () => void (mod.watch.starting = true), {}],
        ['the root was refused', () => void (mod.watch.refused = true), {}],
        ['the pause before a restart is not over', () => void (mod.watch.retryAt = 5), {}],
        ['there is no dashboard', () => undefined, { dashboard: null }],
        ['the dashboard is not ok', () => undefined, { dashboard: { status: 'unscanned' } }],
        ['the dashboard names no project root', () => undefined, { dashboard: dashboard({ project_root: null } as never) }],
    ]

    it.each(guards)('schedules nothing when %s', async (_, arrange, initial) => {
        const port = fakePort(initial)
        arrange()
        const gen = mod.generations.watch
        const starting = mod.watch.starting
        await ensureWatcher(port.io)
        expect(port.pending()).toBe(0)
        expect(mod.generations.watch).toBe(gen)
        expect(mod.watch.starting).toBe(starting)
        await port.advance(0)
        expect(port.spawned).toEqual([])
    })
})

describe('starting the watcher', () => {
    it('marks it starting and bumps the generation at once, and spawns the watch on the next tick', async () => {
        const port = fakePort()
        port.streams.push(channel())
        const gen = mod.generations.watch
        await ensureWatcher(port.io)
        expect(mod.watch.starting).toBe(true)
        expect(mod.generations.watch).toBe(gen + 1)
        expect(port.spawned).toEqual([])
        await port.advance(0)
        expect(port.spawned).toEqual([['sh', SCRIPT, 'watch', ROOT, '--poll-ms=1000']])
        expect(mod.watch.starting).toBe(false)
        expect(mod.watcher.stream).not.toBeNull()
        expect(port.values.get('live')).toEqual({ phase: 'starting' })
    })

    it('a second call while one is starting schedules no second start', async () => {
        const port = fakePort()
        port.streams.push(channel())
        await ensureWatcher(port.io)
        await ensureWatcher(port.io)
        expect(port.pending()).toBe(1)
    })

    it('refuses the root for good when the spawn throws', async () => {
        const port = fakePort()
        port.streams.push(new Error('spawn failed'))
        await ensureWatcher(port.io)
        await port.advance(0)
        expect(port.spawned).toHaveLength(1)
        expect(mod.watch.refused).toBe(true)
        expect(mod.watcher.stream).toBeNull()
        // Not asked again.
        await ensureWatcher(port.io)
        expect(port.pending()).toBe(0)
    })
})

describe('the watcher stream', () => {
    it('a ready event takes the header out of off, resets the failures, and reads the ledger since the session began', async () => {
        const port = fakePort({ sessionStart: 's0' })
        mod.watch.failures = 2
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'live' })
        expect(mod.watch.failures).toBe(0)
        expect(port.ran('session-changes')).toEqual([['sh', SCRIPT, 'session-changes', ROOT, '--since=s0']])
    })

    it('reads an event split over two pieces once, and ignores stderr', async () => {
        const port = fakePort({ sessionStart: 's0' })
        const ch = await port.start()
        ch.push('{"event":"ready","pid":4321}\n', 'stderr')
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'starting' })
        expect(mod.watcher.pid).toBeNull()
        ch.push('{"event":"rea')
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'starting' })
        ch.push('dy","pid":42}\n')
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'live' })
        expect(mod.watcher.pid).toBe(42)
        expect(port.ran('session-changes')).toHaveLength(1)
    })

    it('a changes event marks changes pending until a scan_completed lands them', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'ready' })
        ch.event({ event: 'changes' })
        await settle()
        expect(mod.watcher.pending).toBe(true)
        ch.event({ event: 'scan_completed' })
        await settle()
        expect(mod.watcher.pending).toBe(false)
    })

    it.each(['absorbed', 'stopped'])('a %s event clears pending changes', async event => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'changes' })
        await settle()
        expect(mod.watcher.pending).toBe(true)
        ch.event({ event })
        await settle()
        expect(mod.watcher.pending).toBe(false)
    })

    it('records only a whole pid above 1', async () => {
        const port = fakePort()
        const ch = await port.start()
        for (const pid of [1, 12.5, '1234', 0, -7]) ch.event({ event: 'ready', pid })
        await settle()
        expect(mod.watcher.pid).toBeNull()
        ch.event({ event: 'ready', pid: 1234 })
        await settle()
        expect(mod.watcher.pid).toBe(1234)
    })

    it('a new snapshot updates the known one and reloads the dashboard; the same one again does nothing', async () => {
        const port = fakePort()
        mod.session.snapshot = 's0'
        const ch = await port.start()
        ch.event({ event: 'snapshot', snapshot_id: 's1' })
        await settle()
        expect(mod.session.snapshot).toBe('s1')
        expect(port.ran('dashboard')).toHaveLength(1)
        ch.event({ event: 'snapshot', snapshot_id: 's1' })
        await settle()
        expect(port.ran('dashboard')).toHaveLength(1)
    })

    it('turns the spinner for a scan the watcher starts, on an open pane', async () => {
        mod.pane.text = 'live'
        const port = fakePort()
        const ch = await port.start()
        expect(port.everies).toEqual([])
        ch.event({ event: 'scan_started' })
        await settle()
        expect(port.everies).toEqual([1])
    })

    it("keeps a scan as the session's when its tools ran while it was under way", async () => {
        const port = fakePort()
        port.setNow(100_000)
        const ch = await port.start()
        ch.event({ event: 'scan_started' })
        await settle()
        mod.activity.calls.spans.push({ start: 100_200, end: 100_400 })
        port.setNow(101_000)
        ch.event({ event: 'scan_completed', snapshot_id: 's1' })
        await settle()
        expect(port.values.get('sessionScans')).toEqual(['s1'])
        expect(mod.scans.last).toEqual({ start: 100_000, end: 101_000 })
    })

    it("keeps a scan that had to wait for another one as the session's, by when its changes were noticed", async () => {
        const port = fakePort()
        port.setNow(100_000)
        const ch = await port.start()
        mod.activity.calls.spans.push({ start: 100_200, end: 100_400 })
        const at = async (now: number, event: Record<string, unknown>) => {
            port.setNow(now)
            ch.event(event)
            await settle()
        }
        await at(101_000, { event: 'changes', changes: 1 })
        await at(161_000, { event: 'scan_started' })
        await at(200_000, { event: 'scan_completed', snapshot_id: 's1' })
        expect(port.values.get('sessionScans')).toEqual(['s1'])
        // The next scan's changes were noticed on their own: nothing of the session's ran by then.
        await at(300_000, { event: 'changes', changes: 1 })
        await at(301_000, { event: 'scan_started' })
        await at(302_000, { event: 'scan_completed', snapshot_id: 's2' })
        expect(port.values.get('sessionScans')).toEqual(['s1'])
    })

    it('does not keep a scan nothing of the session ran during', async () => {
        const port = fakePort()
        port.setNow(100_000)
        const ch = await port.start()
        ch.event({ event: 'scan_started' })
        await settle()
        port.setNow(101_000)
        ch.event({ event: 'scan_completed', snapshot_id: 's1' })
        await settle()
        expect(port.values.get('sessionScans')).toEqual([])
        // Remembered as the last scan either way.
        expect(mod.scans.last).toEqual({ start: 100_000, end: 101_000 })
    })

    it.each(['absorbed', 'snapshot'])('an unseen %s scan is dated a poll and a followed scan back', async event => {
        const port = fakePort()
        const now = 200_000
        port.setNow(now)
        const ch = await port.start()
        const start = now - 1_000 - FOLLOWED_SCAN_MS
        // Activity that ended exactly where the window opens counts.
        mod.activity.calls.spans.push({ start: start - LOOKBACK_MS - 500, end: start - LOOKBACK_MS })
        ch.event({ event, snapshot_id: 's1' })
        await settle()
        expect(port.values.get('sessionScans')).toEqual(['s1'])
        expect(mod.scans.last).toEqual({ start, end: now })
    })

    it('an unseen absorbed scan is not kept for activity just outside that window', async () => {
        const port = fakePort()
        const now = 200_000
        port.setNow(now)
        const ch = await port.start()
        const start = now - 1_000 - FOLLOWED_SCAN_MS
        mod.activity.calls.spans.push({ start: start - LOOKBACK_MS - 500, end: start - LOOKBACK_MS - 1 })
        ch.event({ event: 'absorbed', snapshot_id: 's1' })
        await settle()
        expect(port.values.get('sessionScans')).toEqual([])
    })
})

describe('the end of the stream', () => {
    it('a refused event ends the loop for good: refused, off, no restart', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'refused' })
        await settle()
        expect(mod.watch.refused).toBe(true)
        expect(mod.watcher.stream).toBeNull()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
        expect(mod.watch.failures).toBe(0)
        expect(mod.watch.retryAt).toBe(0)
        await ensureWatcher(port.io)
        expect(port.pending()).toBe(0)
    })

    it('a stopped event ends the loop without waiting for the stream to end', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'ready', pid: 99 })
        ch.event({ event: 'stopped' })
        await settle()
        expect(mod.watcher.stream).toBeNull()
        expect(mod.watcher.pid).toBeNull()
        expect(port.values.get('live')).toEqual({ phase: 'stopped', retryAt: 30_000, reason: null })
        expect(mod.watch.failures).toBe(1)
    })

    it('a no-binary answer turns the mod off', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ status: 'no-binary' })
        await settle()
        expect(mod.session.disabled).toBe(true)
        expect(mod.watcher.stream).toBeNull()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
    })

    it('a stream that ends without a word refuses the root', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.end()
        await settle()
        expect(mod.watch.refused).toBe(true)
        expect(mod.watch.failures).toBe(0)
        expect(mod.watcher.stream).toBeNull()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
    })

    it('a stream that ends after coming up is retried after a growing pause, then every 10 minutes after the third failure', async () => {
        const port = fakePort()
        port.setNow(1_000)
        const ch = await port.start()
        ch.event({ event: 'ready', pid: 1234 })
        await settle()
        expect(mod.watcher.pid).toBe(1234)
        ch.end()
        await settle()
        expect(mod.watch.failures).toBe(1)
        expect(mod.watch.retryAt).toBe(31_000)
        expect(mod.watcher.stream).toBeNull()
        expect(mod.watcher.pid).toBeNull()
        expect(port.values.get('live')).toEqual({ phase: 'stopped', retryAt: 31_000, reason: null })
        expect(mod.watch.refused).toBe(false)

        // Not before the pause is over.
        port.setNow(30_999)
        await ensureWatcher(port.io)
        expect(port.pending()).toBe(0)

        // Later runs come up without `ready`, so the count goes on.
        for (const [failures, pause] of [
            [2, 60_000],
            [3, 90_000],
        ] as const) {
            port.setNow(mod.watch.retryAt)
            const next = await port.start()
            next.event({ event: 'leading' })
            next.end()
            await settle()
            expect(mod.watch.failures).toBe(failures)
            expect(mod.watch.retryAt).toBe(port.now() + pause)
        }
        port.setNow(mod.watch.retryAt)
        const last = await port.start()
        last.event({ event: 'leading' })
        last.end()
        await settle()
        expect(mod.watch.failures).toBe(4)
        expect(mod.watch.retryAt).toBe(port.now() + 600_000)
        expect(port.spawned).toHaveLength(4)
    })

    it('a read that throws is handled as an end', async () => {
        const port = fakePort()
        port.setNow(5_000)
        const ch = await port.start()
        ch.event({ event: 'ready', pid: 77 })
        await settle()
        ch.fail(new Error('torn down'))
        await settle()
        expect(mod.watcher.stream).toBeNull()
        expect(mod.watcher.pid).toBeNull()
        expect(mod.watch.failures).toBe(1)
        expect(mod.watch.retryAt).toBe(35_000)
        expect(port.values.get('live')).toEqual({ phase: 'stopped', retryAt: 35_000, reason: null })
    })

    it('stopped from outside, it counts no failure and says nothing is live', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'leading' })
        await settle()
        mod.watch.failures = 2
        expect(port.values.get('live')).toEqual({ phase: 'live' })
        stopWatcher()
        ch.event({ event: 'changes' })
        await settle()
        expect(port.values.get('live')).toEqual(LIVE_OFF)
        expect(mod.watch.failures).toBe(2)
        expect(mod.watch.retryAt).toBe(0)
        expect(mod.watch.refused).toBe(false)
        // The piece that arrived after the stop was not acted on.
        expect(mod.watcher.pending).toBe(false)
    })

    it('stopped from outside while a newer watcher is starting, it leaves the header alone', async () => {
        const port = fakePort()
        const ch = await port.start()
        ch.event({ event: 'leading' })
        await settle()
        stopWatcher()
        mod.watch.starting = true
        ch.event({ event: 'changes' })
        await settle()
        expect(port.values.get('live')).toEqual({ phase: 'live' })
        expect(mod.watch.failures).toBe(0)
    })
})

describe('the session ledger', () => {
    it('stores an ok answer', async () => {
        const answer = ledger('s0', { 'src/a.ts': { status: 'modified', dependents: 1, boundaries: [], boundary: null } } as never)
        const port = fakePort({ sessionStart: 's0' }, { 'session-changes': JSON.stringify(answer) })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.values.get('sessionLedger')).toEqual(answer)
    })

    it('turns the mod off on no-binary', async () => {
        const port = fakePort({ sessionStart: 's0' }, { 'session-changes': '{"status":"no-binary"}' })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(mod.session.disabled).toBe(true)
        expect(port.values.get('sessionLedger')).toBeNull()
    })

    it('drops an answer when the session began again during the read', async () => {
        let port: ReturnType<typeof fakePort> | null = null
        port = fakePort(
            { sessionStart: 's0' },
            {
                'session-changes': () => {
                    port!.values.set('sessionStart', 's9')
                    return JSON.stringify(ledger('s0'))
                },
            },
        )
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.ran('session-changes')).toHaveLength(1)
        expect(port.values.get('sessionLedger')).toBeNull()
    })

    it('asks nothing without a session start', async () => {
        const port = fakePort({ sessionStart: null }, { 'session-changes': JSON.stringify(ledger('s0')) })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.ran('session-changes')).toEqual([])
    })

    it('keeps the previous ledger when the answer is not ok', async () => {
        const previous = ledger('s0')
        const port = fakePort({ sessionStart: 's0', sessionLedger: previous }, { 'session-changes': '{"status":"error"}' })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.ran('session-changes')).toHaveLength(1)
        expect(port.values.get('sessionLedger')).toBe(previous)
    })

    it.each(['leading', 'following'])('a %s event reads the ledger too', async event => {
        const port = fakePort({ sessionStart: 's0' })
        const ch = await port.start()
        ch.event({ event })
        await settle()
        expect(port.ran('session-changes')).toHaveLength(1)
    })
})

describe('the ledger on the web host', () => {
    it('asks for what is not committed, with no session start, and keeps the answer', async () => {
        mod.session.host = 'web'
        const answer = ledger('HEAD', { 'src/a.ts': { status: 'changed', dependents: 1, boundaries: [], boundary: null } } as never)
        const port = fakePort({}, { 'session-changes': JSON.stringify(answer) })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.ran('session-changes')).toEqual([['sh', SCRIPT, 'session-changes', ROOT, '--working-tree']])
        expect(port.values.get('sessionLedger')).toEqual(answer)
    })

    it('shows what the ledger lists with no origins and counted from the last commit, whatever the session start', async () => {
        mod.session.host = 'web'
        const answer = ledger('HEAD', { 'src/a.ts': { status: 'changed', dependents: 1, boundaries: [], boundary: null } } as never)
        const port = fakePort({ sessionLedger: answer, sessionEdits: [], sessionBegan: null })
        await port.start()
        port.values.set('live', { phase: 'live' })
        const shown = await shownChanges(port.io, ROOT)
        expect(Object.keys(shown.files)).toEqual(['src/a.ts'])
        expect('origins' in shown).toBe(false)
        expect(shown.since).toBe('since the last commit')
    })

    it.each([
        ['a no-git answer', '{"status":"no-git","complete":false,"files":{}}', null, 'no-git'],
        ['an error with nothing read before it', '{"status":"error","complete":false,"files":{}}', null, 'error'],
        ['the last good read over an error', '{"status":"error","complete":false,"files":{}}', ledger('HEAD'), 'ok'],
    ])('keeps %s', async (_, answer, before, kept) => {
        mod.session.host = 'web'
        const port = fakePort({ sessionLedger: before }, { 'session-changes': answer })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.values.get('sessionLedger')).toMatchObject({ status: kept })
    })

    it('shows the changes with no watcher at all, and says why when there is no git or the read failed', async () => {
        mod.session.host = 'web'
        const answer = ledger('HEAD', { 'src/a.ts': { status: 'changed', dependents: 1, boundaries: [], boundary: null } } as never)
        const port = fakePort({ sessionLedger: answer })
        expect(mod.watcher.stream).toBeNull()
        const shown = await shownChanges(port.io, ROOT)
        expect(Object.keys(shown.files)).toEqual(['src/a.ts'])
        expect(shown.fallback).toBeUndefined()
        port.values.set('sessionLedger', { status: 'no-git', complete: false, files: {} })
        expect(await shownChanges(port.io, ROOT)).toMatchObject({ files: {}, fallback: 'Not a git repository, so there is no last commit to count from.' })
        port.values.set('sessionLedger', { status: 'error', complete: false, files: {} })
        expect((await shownChanges(port.io, ROOT)).fallback).toBe('The changes since the last commit could not be read. The next change reads them again.')
    })

    it('leaves Claude Code as it was: no ledger without a watcher, and a no-git answer dropped', async () => {
        const port = fakePort({ sessionStart: 's0', sessionLedger: ledger('s0') })
        expect((await shownChanges(port.io, ROOT)).fallback).toMatch(/watcher/i)
        const noGit = fakePort({ sessionStart: 's0' }, { 'session-changes': '{"status":"no-git","complete":false,"files":{}}' })
        const ch = await noGit.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(noGit.values.get('sessionLedger')).toBeNull()
    })

    it('still asks since the snapshot on Claude Code', async () => {
        const port = fakePort({ sessionStart: 's0' }, { 'session-changes': JSON.stringify(ledger('s0')) })
        const ch = await port.start()
        ch.event({ event: 'ready' })
        await settle()
        expect(port.ran('session-changes')).toEqual([['sh', SCRIPT, 'session-changes', ROOT, '--since=s0']])
    })
})

describe('following the checkout\'s commit', () => {
    const REV = 'a'.repeat(40)
    const NEXT = 'b'.repeat(40)
    const view = { inspect: null, isBandHidden: false, tab: 'hubs', selected: 0, showKeys: false, filter: '', filtering: false, sort: 'in' }
    const head = (rev: string) => JSON.stringify({ status: 'ok', path: ROOT, rev, branch: 'main' })

    it('counts from a new commit: keeps it, drops the open diff and reads the changes again', async () => {
        mod.session.host = 'web'
        let answer = head(REV)
        const port = fakePort({ view, sessionRev: { status: 'ok', rev: REV }, fileDiff: { stale: true }, gitHead: null }, { 'session-head': () => answer, 'session-changes': JSON.stringify(ledger('HEAD')) })
        await port.start()
        // A live watcher says when a file changes: only a moved commit reads the changes here.
        port.values.set('live', { phase: 'live' })
        expect(await followHead(port.io)).toBe(false)
        await settle()
        expect(port.ran('session-changes')).toEqual([])
        expect(port.values.get('fileDiff')).toEqual({ stale: true })
        answer = head(NEXT)
        expect(await followHead(port.io)).toBe(true)
        await settle()
        expect(port.values.get('sessionRev')).toEqual({ status: 'ok', rev: NEXT })
        expect(port.values.get('fileDiff')).toBeNull()
        expect(port.values.get('gitHead')).toEqual({ rev: NEXT, branch: 'main' })
        expect(port.ran('session-changes')).toHaveLength(1)
        // The same commit again changes nothing.
        expect(await followHead(port.io)).toBe(false)
        await settle()
        expect(port.ran('session-changes')).toHaveLength(1)
    })

    it('reads the changes on every call while no watcher is live, moved or not, as git reads need none', async () => {
        mod.session.host = 'web'
        const port = fakePort({ view, sessionRev: { status: 'ok', rev: REV } }, { 'session-head': head(REV), 'session-changes': JSON.stringify(ledger('HEAD')) })
        expect(mod.watcher.stream).toBeNull()
        expect(await followHead(port.io)).toBe(false)
        await settle()
        expect(port.ran('session-changes')).toEqual([['sh', SCRIPT, 'session-changes', ROOT, '--working-tree']])
        expect(await followHead(port.io)).toBe(false)
        await settle()
        expect(port.ran('session-changes')).toHaveLength(2)
        expect(port.values.get('sessionLedger')).toEqual(ledger('HEAD'))
    })

    it('reads the changes outside git too, so the Changes tab can say why there are none', async () => {
        mod.session.host = 'web'
        const port = fakePort({ view, sessionRev: null }, { 'session-head': '{"status":"no-git"}', 'session-changes': '{"status":"no-git","complete":false,"files":{}}' })
        expect(await followHead(port.io)).toBe(false)
        await settle()
        expect(port.values.get('sessionLedger')).toMatchObject({ status: 'no-git' })
    })

    it('does nothing on silence or for a project git does not hold', async () => {
        mod.session.host = 'web'
        const port = fakePort({ view, sessionRev: { status: 'ok', rev: REV } }, { 'session-head': '' })
        await port.start()
        expect(await followHead(port.io)).toBe(false)
        const noGit = fakePort({ view, sessionRev: { status: 'ok', rev: REV } }, { 'session-head': '{"status":"no-git"}' })
        expect(await followHead(noGit.io)).toBe(false)
        expect(noGit.values.get('sessionRev')).toEqual({ status: 'ok', rev: REV })
    })
})
