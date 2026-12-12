import { beforeEach, describe, expect, it } from 'vitest'
import type { AllowState, Dashboard, RescanState, ScanProgress } from '../../types'
import { channel, dashboard, fakePort, ROOT } from '../__tests__/watcher-port'
import { allowInput, allowRows, emptyRows } from '../lib/empty-state'
import { parseProgress } from '../lib/envelopes'
import { paneStatus } from '../lib/pane-status'
import { progressLabel } from '../lib/scan-progress'
import { paneInput } from '../lib/pane-input'
import { paneRows } from '../lib/__tests__/pane'
import { findRow, plainText } from '../lib/__tests__/plain-text'
import type { Port } from './port'
import { PROGRESS_EVERY_MS, STALL_MS } from './scan-stream'
import { mod, reset } from './state'
import { requestRescan, rescanRoot } from './watcher'

const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: false, watch: false, watchPollMs: 1000, notifications: true }
const SCRIPT = '/plugin/hooks/scripts/knossos-run.sh'

const progress = (stage: string, language: string | null, done: number | null, total: number | null, elapsed = 1000) =>
  `${JSON.stringify({ event: 'progress', stage, language, done, total, elapsed_ms: elapsed })}\n`
const OK = JSON.stringify({ status: 'ok', snapshot_id: 's1' })

/** A stale dashboard the pane can draw whole, so the pill says how old the figures on show are while the scan runs. */
const STALE = dashboard({
  freshness: { state: 'stale', age_seconds: 600, drift_files: 3 },
  hubs: [],
  hubs_truncated: false,
  hubs_truncation_reasons: [],
  hotspots: [],
  dead_code_candidates: 0,
  dead_code_probable: 0,
  dead_code_test_only: 0,
  dead_code_truncated: false,
  cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] },
  trend: [],
  fan_in: [],
  fan_in_truncated: false,
} as Partial<Dashboard>)

/** The header's title row as the pane draws it, as plain text. */
function title(port: ReturnType<typeof fakePort>): string {
  const input = paneInput({
    dashboard: port.values.get('dashboard') as Dashboard,
    brief: null,
    refresh: { fetchedAt: 0, failed: false },
    rescan: port.values.get('rescan') as RescanState,
    view: { inspect: null, isBandHidden: false, tab: 'overview', selected: 0, showKeys: false, filter: '', filtering: false, sort: 'in' },
    now: 0,
    terminal: true,
  })
  return plainText(findRow(paneRows(input, 100), 'title')!)
}

const rescan = (port: ReturnType<typeof fakePort>) => port.values.get('rescan') as RescanState

/** Starts the pane's rescan on `ch` and lets it come to its first read. */
async function started(port: ReturnType<typeof fakePort>, ch = channel()) {
  port.streams.push(ch)
  requestRescan(port.io)
  await port.advance(0)
  return ch
}

beforeEach(() => reset(options))

describe("the pane's rescan streams the wrapper's scan", () => {
  it('spawns the wrapper with --stream, and runs nothing through $.process.run for it', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    expect(port.spawned).toEqual([['sh', SCRIPT, 'scan', ROOT, '--stream']])
    ch.push(`${OK}\n`)
    ch.end()
    await port.advance(0)
    expect(port.ran('scan')).toEqual([])
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
    // Landed: the dashboard is read again.
    expect(port.ran('dashboard')).toHaveLength(1)
  })

  it("a just-allowed root's first scan streams with --first", async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = channel()
    port.streams.push(ch)
    const done = rescanRoot(port.io, ROOT)
    await port.advance(0)
    expect(port.spawned).toEqual([['sh', SCRIPT, 'scan', ROOT, '--first', '--stream']])
    ch.push(`${OK}\n`)
    ch.end()
    await done
    expect(rescan(port).phase).toBe('idle')
  })

  it('shows each stage in the header as the scan reports it, and nothing of it once the scan landed', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    expect(title(port)).toContain(' scanning… · stale 10m')
    ch.push(progress('discover', null, 3184, null))
    await port.advance(0)
    expect(title(port)).toContain(' scanning · finding files · 3184 · stale 10m')
    port.setNow(PROGRESS_EVERY_MS)
    ch.push(progress('parse', 'python', 812, 2042))
    await port.advance(0)
    expect(rescan(port).progress).toEqual({ stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 1000 })
    expect(title(port)).toContain(' scanning · python 812/2042 · stale 10m')
    ch.push(progress('commit', null, null, null))
    await port.advance(0)
    expect(title(port)).toContain(' scanning · writing the graph · stale 10m')
    ch.push(`${OK}\n`)
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
    expect(title(port)).not.toContain('scanning')
  })

  it('a heartbeat changes nothing shown: in the commit it carries no figures, and the stage stays', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('commit', null, null, null))
    await port.advance(0)
    port.setNow(PROGRESS_EVERY_MS)
    ch.push(progress('heartbeat', null, null, null))
    await port.advance(0)
    expect(title(port)).toContain(' scanning · writing the graph')
  })

  it('a heartbeat before any stage leaves the plain scanning pill', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('heartbeat', null, null, null))
    await port.advance(0)
    expect(rescan(port).progress).toBeUndefined()
    expect(title(port)).toContain(' scanning… · stale 10m')
  })

  it('a language still at 0 of its files reads as working on it', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'typescript', 0, 400))
    await port.advance(0)
    expect(title(port)).toContain(' scanning · typescript 0/400')
  })

  it('reads lines split across pieces, several lines in one piece, and a last line with no newline', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    const parse = progress('parse', 'python', 812, 2042)
    ch.push(parse.slice(0, 7))
    ch.push(parse.slice(7, 30))
    await port.advance(0)
    expect(rescan(port).progress).toBeUndefined()
    ch.push(parse.slice(30) + progress('commit', null, null, null).slice(0, 12))
    await port.advance(0)
    expect(rescan(port).progress?.stage).toBe('parse')
    ch.push(progress('commit', null, null, null).slice(12) + OK)
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
    expect(port.ran('dashboard')).toHaveLength(1)
  })

  it('reads only stdout', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 1, 2), 'stderr')
    ch.push(`${OK}\n`, 'stderr')
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'knossos said nothing', refusedRoot: null })
  })
})

describe('the header is redrawn at most twice a second', () => {
  it('holds a count that moved too soon, and shows the next one after the pause', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    for (let done = 1; done <= 5; done++) ch.push(progress('parse', 'python', done, 100))
    await port.advance(0)
    expect(rescan(port).progress?.done).toBe(1)
    port.setNow(PROGRESS_EVERY_MS - 1)
    ch.push(progress('parse', 'python', 6, 100))
    await port.advance(0)
    expect(rescan(port).progress?.done).toBe(1)
    port.setNow(PROGRESS_EVERY_MS)
    ch.push(progress('parse', 'python', 7, 100))
    await port.advance(0)
    expect(rescan(port).progress?.done).toBe(7)
  })

  it('shows a new stage or language at once', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 1, 100))
    ch.push(progress('parse', 'php', 1, 50))
    ch.push(progress('commit', null, null, null))
    await port.advance(0)
    expect(rescan(port).progress?.stage).toBe('commit')
  })
})

describe('the watchdog', () => {
  it('stops a scan that said nothing for the stall time, and says the stage it went quiet in', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 812, 2042))
    await port.advance(0)
    await port.advance(STALL_MS - 1)
    expect(rescan(port).phase).toBe('scanning')
    await port.advance(1)
    const reason = 'the scan stopped answering after parsing python 812/2042'
    expect(rescan(port)).toEqual({ phase: 'failed', reason, refusedRoot: null })
    expect(title(port)).toContain(' scan failed')
    expect(title(port)).not.toContain('scanning')
    // The loop has left the child: what it writes later changes nothing, and nothing is retried.
    ch.push(`${OK}\n`)
    ch.end()
    await port.advance(60_000)
    expect(rescan(port)).toEqual({ phase: 'failed', reason, refusedRoot: null })
    expect(port.spawned).toHaveLength(1)
  })

  it('heartbeats keep it quiet, and the reason names the stage before them', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'typescript', 0, 400))
    await port.advance(0)
    for (let i = 0; i < 4; i++) {
      await port.advance(60_000)
      ch.push(progress('heartbeat', 'typescript', 0, 400))
      await port.advance(0)
    }
    expect(rescan(port).phase).toBe('scanning')
    await port.advance(STALL_MS)
    expect(rescan(port)).toMatchObject({ phase: 'failed', reason: 'the scan stopped answering after parsing typescript 0/400' })
  })

  it('counts from the last line, whatever it said', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('commit', null, null, null))
    await port.advance(0)
    await port.advance(60_000)
    ch.push('PHP Warning: a line that is not progress\n')
    await port.advance(0)
    await port.advance(60_000)
    expect(rescan(port).phase).toBe('scanning')
    await port.advance(30_000)
    expect(rescan(port)).toMatchObject({ phase: 'failed', reason: 'the scan stopped answering after writing the graph' })
  })

  it('stops a scan that never said a line', async () => {
    const port = fakePort({ dashboard: STALE })
    await started(port)
    await port.advance(STALL_MS)
    expect(rescan(port)).toMatchObject({ phase: 'failed', reason: 'the scan stopped answering after it started' })
  })

  it('leaves no timer behind once the scan ended', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(`${OK}\n`)
    ch.end()
    await port.advance(0)
    expect(port.pending()).toBe(0)
  })
})

describe('a stream that ends without its answer', () => {
  it('ends failed with a plain reason, never scanning', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 812, 2042))
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'knossos said nothing', refusedRoot: null })
    expect(title(port)).not.toContain('scanning')
  })

  it('a stream torn down under the loop ends the same way', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 812, 2042))
    ch.fail(new Error('the module unloaded'))
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'knossos said nothing', refusedRoot: null })
  })

  it('a child that could not start ends the same way', async () => {
    const port = fakePort({ dashboard: STALE })
    port.streams.push(new Error('spawn failed'))
    requestRescan(port.io)
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'knossos said nothing', refusedRoot: null })
  })
})

describe("the stream's last line ends the scan as a plain scan's answer does", () => {
  it('a killed scan is tried once more, streamed again, and its progress starts over', async () => {
    const port = fakePort({ dashboard: STALE })
    const first = await started(port)
    const second = channel()
    port.streams.push(second)
    first.push(progress('parse', 'python', 812, 2042))
    first.push(`${JSON.stringify({ status: 'killed', signal: 9 })}\n`)
    first.end()
    await port.advance(0)
    expect(rescan(port).phase).toBe('scanning')
    await port.advance(10_000)
    expect(port.spawned).toHaveLength(2)
    expect(rescan(port)).toEqual({ phase: 'scanning', reason: null })
    second.push(`${OK}\n`)
    second.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
  })

  it('a timed-out scan says the bound KNOSSOS_RUN_TIMEOUT gave it', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(`${JSON.stringify({ status: 'timed-out', limit_s: 900 })}\n`)
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'Took longer than 15 minutes', refusedRoot: null })
  })

  it("a scan the wrapper stopped for going quiet names the stage it went quiet in, not a time limit", async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(progress('parse', 'python', 812, 2042))
    ch.push(`${JSON.stringify({ status: 'timed-out', limit_s: 60, stalled: true })}\n`)
    ch.end()
    await port.advance(0)
    const reason = 'the scan stopped answering after parsing python 812/2042'
    expect(rescan(port)).toEqual({ phase: 'failed', reason, refusedRoot: null })
    expect(title(port)).toContain(' scan failed')
    expect(title(port)).not.toContain('took longer')
    // Not tried again: a stuck scan would only get stuck again.
    await port.advance(10_000)
    expect(port.spawned).toHaveLength(1)
  })

  it('a scan the wrapper stopped before it said where it was says so plainly', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(`${JSON.stringify({ status: 'timed-out', limit_s: 60, stalled: true })}\n`)
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toMatchObject({ phase: 'failed', reason: 'the scan stopped answering after it started' })
  })

  it('a refused root is kept for the allow offer', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push(`${JSON.stringify({ status: 'not-allowed', refused_root: '/work' })}\n`)
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'not an allowed root', refusedRoot: '/work' })
  })

  it('no binary turns the mod off', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push('{"status":"no-binary"}\n')
    ch.end()
    await port.advance(0)
    expect(mod.session.disabled).toBe(true)
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
  })

  it('a call the wrapper refused reads as no answer', async () => {
    const port = fakePort({ dashboard: STALE })
    const ch = await started(port)
    ch.push('{"status":"refused","by":"wrapper","reason":"scan does not take these arguments"}\n')
    ch.end()
    await port.advance(0)
    expect(rescan(port)).toEqual({ phase: 'failed', reason: 'knossos said nothing', refusedRoot: null })
  })
})

describe('a dashboard read as a stream', () => {
  const read = (step: string, done: number) => ({ stage: 'read', step, language: null, done, total: 5, elapsed_ms: 1 }) as ScanProgress

  it('is named step by step, beside the age of the stored picture it will replace', () => {
    expect(progressLabel(read('health', 1))).toBe('hubs and cycles 1/5')
    expect(progressLabel(read('new-step', 2))).toBe('step 2/5')
    expect(parseProgress(JSON.stringify({ event: 'progress', ...read('trend', 5) }))).toEqual(read('trend', 5))
    const d = { ...STALE, stored: true as const }
    const status = (loading: boolean, progress?: ScanProgress) => paneStatus(d, { fetchedAt: 0, failed: false, loading, ...(progress === undefined ? {} : { progress }) }, { phase: 'idle', reason: null }, 0)
    expect(status(true).text).toBe('stale 10m · reading…')
    expect(status(true, read('fan-in', 2)).text).toBe('stale 10m · reading fan-in 2/5')
    expect(status(false).text).toBe('stale 10m')
  })

  it('says in an empty pane where the read is', () => {
    expect(emptyRows('loading', null, 100, undefined, false, null, 'fan-in 2/5').map(plainText).join(' ')).toContain('Now: fan-in 2/5.')
    expect(emptyRows('unreadable', null, 100, undefined, false, null, 'fan-in 2/5').map(plainText).join(' ')).not.toContain('Now:')
  })
})

describe('a host whose port has no spawn', () => {
  /** The watcher harness's port with its spawn taken away. */
  const noSpawn = (answers: Record<string, string>) => {
    const port = fakePort({ dashboard: STALE }, answers)
    const bounds: number[] = []
    const run = port.io.process.run
    const io = { ...port.io, process: { run: (argv: string[], opts?: { timeoutMs?: number }) => (bounds.push(opts?.timeoutMs ?? 0), run(argv, opts)) } } as unknown as Port
    return { port, io, bounds }
  }

  it("keeps the wrapper's bounded scan through $.process.run", async () => {
    const { port, io, bounds } = noSpawn({ scan: OK })
    requestRescan(io)
    await port.advance(0)
    expect(port.ran('scan')).toEqual([['sh', SCRIPT, 'scan', ROOT]])
    expect(bounds[0]).toBe(310_000)
    expect(rescan(port)).toEqual({ phase: 'idle', reason: null })
  })

  it('and its first-scan bound for a just-allowed root', async () => {
    const { port, io, bounds } = noSpawn({ scan: OK })
    await rescanRoot(io, ROOT)
    expect(port.ran('scan')).toEqual([['sh', SCRIPT, 'scan', ROOT, '--first']])
    expect(bounds[0]).toBe(550_000)
  })
})

describe('the allow line and the empty pane say where the first scan is', () => {
  const allowText = (rescan: RescanState, allow: AllowState) =>
    allowRows(allowInput(null, rescan, allow)!, 400)
      .map(r => r.segments.map(s => s.text).join(''))
      .join(' ')
      .replace(/\s+/g, ' ')
  const DONE: AllowState = { phase: 'done', root: ROOT, reason: null }
  const at = { stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 1 } as const

  it('a first scan under way names its stage', () => {
    expect(allowText({ phase: 'scanning', reason: null, progress: at }, DONE)).toContain(`${ROOT} allowed · scanning · python 812/2042`)
    expect(allowText({ phase: 'scanning', reason: null, progress: { ...at, stage: 'commit', language: null, done: null, total: null } }, DONE)).toContain(
      `${ROOT} allowed · scanning · writing the graph`,
    )
  })

  it('says it scans now before the first progress line', () => {
    expect(allowText({ phase: 'scanning', reason: null }, DONE)).toContain(`${ROOT} allowed · scanning it now`)
  })

  it("the web host's empty pane names the stage too", () => {
    const text = emptyRows('unscanned', null, 120, 'web', true, null, 'python 812/2042')
      .map(r => r.segments.map(s => s.text).join(''))
      .join(' ')
    expect(text).toContain('Knossos is scanning this project (python 812/2042)')
  })
})
