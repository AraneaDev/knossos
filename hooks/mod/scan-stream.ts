/**
 * The pane's scan, and its dashboard read, as a stream: the wrapper's
 * `scan --stream` or `dashboard --stream` through the port's spawn, which has no time limit, read line by line. Each progress line
 * is handed on as it comes; the last other line is the scan's answer, read as
 * a plain scan's stdout is. A scan that goes quiet is stopped by a watchdog,
 * not a clock: a cold scan of a large project may well take longer than any
 * bound `$.process.run` allows, and says it is alive every few seconds.
 */
import type { RescanState, ScanProgress } from '../../types'
import { parseProgress, wrapperRefusal } from '../lib/envelopes'
import { mergeProgress, splitLines } from '../lib/scan-progress'
import type { Port } from './port'

/** How long a scan may say nothing at all before the pane stops it: the binary says it is alive every 5 s. */
export const STALL_MS = 90_000

/** The same for a dashboard read, which speaks only as a step begins; the wrapper stops a step at 4 minutes. */
export const READ_STALL_MS = 270_000

/** The least time between two header updates for counts that moved within the same stage. */
export const PROGRESS_EVERY_MS = 500

/** What asks the wrapper to stream the scan's progress. */
export const STREAM_ARGS = ['--stream']

/**
 * How a streamed run ended: the answer's line ('' for none, or a call the
 * wrapper refused), and, when the watchdog stopped it, the progress it was
 * last heard at (`null` inside when it never said where it was); `last`, the
 * progress it had reported when it ended, for a wrapper's own stall answer.
 */
export type StreamAnswer = { stdout: string; stalled: { at: ScanProgress | null } | null; last?: ScanProgress | null }

/** Whether this port can stream a child; a host without spawn keeps the wrapper's bounded run. */
export const canStream = (io: Port): boolean => typeof (io.process as Partial<Port['process']>).spawn === 'function'

/** The watchdog's word that the child went quiet. */
const QUIET = Symbol('quiet')

/**
 * Runs `sub` with `args` (which ask for the stream) in `dir` (the session's root by
 * default) and reads it to its end, calling `onProgress` with each progress,
 * a heartbeat only keeping the watchdog quiet. Never throws: a child that
 * could not start, or a stream torn down under the loop, is no answer.
 */
export async function streamRun(io: Port, sub: 'scan' | 'dashboard', args: string[], dir: string | undefined, onProgress: (p: ScanProgress) => Promise<void>): Promise<StreamAnswer> {
  let stream: AsyncGenerator<{ stream: string; text: string }, unknown>
  try {
    const root = dir ?? (await io.session.root())
    stream = io.process.spawn({ argv: ['sh', `${io.plugin.root}/hooks/scripts/knossos-run.sh`, sub, root, ...args] })
  } catch {
    return { stdout: '', stalled: null }
  }
  const stallMs = sub === 'scan' ? STALL_MS : READ_STALL_MS
  let heardAt = await io.clock.now()
  let quiet: () => void = () => undefined
  const stalled = new Promise<typeof QUIET>(resolve => (quiet = () => resolve(QUIET)))
  let timer: { cancel(): void } | null = null
  let ended = false
  // One timer at a time: when it fires early (a line came meanwhile), it waits out the rest.
  const arm = (ms: number) => {
    timer = io.clock.after(ms, () => {
      void io.clock.now().then((now: number) => {
        if (ended) return
        if (now - heardAt >= stallMs) quiet()
        else arm(stallMs - (now - heardAt))
      })
    })
  }
  arm(stallMs)
  let rest = ''
  let answer = ''
  let progress: ScanProgress | null = null
  const take = async (line: string) => {
    heardAt = await io.clock.now()
    const p = parseProgress(line)
    if (p === null) {
      answer = line
      return
    }
    const shown = mergeProgress(progress, p)
    if (shown === progress || shown === null) return
    progress = shown
    await onProgress(shown)
  }
  try {
    for (;;) {
      const pull = stream.next()
      // A read the watchdog left behind may still fail; nobody waits on it then.
      pull.catch(() => undefined)
      const next = await Promise.race([pull, stalled])
      if (next === QUIET) {
        // Leaving the loop ends the child; nothing waits for it to go.
        void stream.return(undefined).catch(() => undefined)
        return { stdout: '', stalled: { at: progress } }
      }
      if (next.done === true) break
      if (next.value.stream !== 'stdout') continue
      const got = splitLines(rest, next.value.text)
      rest = got.rest
      for (const line of got.lines) await take(line)
    }
    // The last line may come with no newline after it.
    if (rest.trim() !== '') await take(rest.replace(/\r$/, ''))
  } catch {
    // A stream torn down under the loop: what was read so far stands.
  } finally {
    ended = true
    ;(timer as { cancel(): void } | null)?.cancel()
  }
  const refused = wrapperRefusal(answer)
  if (refused === null) return { stdout: answer, stalled: null, last: progress }
  await io.ui.log(`knossos: the wrapper refused ${sub} (${refused}); read as no data`, { to: 'debug' })
  return { stdout: '', stalled: null }
}

/** The rescan state without the last scan's progress, for a scan that starts over or waits. */
export function withoutProgress(r: RescanState): RescanState {
  if (r.progress === undefined) return r
  const rest = { ...r }
  delete rest.progress
  return rest
}

/**
 * The pane's scan streamed ({@link streamRun}), its progress shown in the
 * rescan state while that says `scanning`: a new stage or language at once,
 * counts that moved within one at most every {@link PROGRESS_EVERY_MS}. Each
 * update is written before the next line is read, so none lands after the
 * scan's end has been written.
 */
export async function streamRescan(io: Port, args: string[], dir: string | undefined): Promise<StreamAnswer> {
  await io.state.rescan.update(withoutProgress)
  let shown: ScanProgress | null = null
  let shownAt = 0
  return streamRun(io, 'scan', [...args, ...STREAM_ARGS], dir, async p => {
    const now = await io.clock.now()
    if (shown !== null && shown.stage === p.stage && shown.language === p.language && now - shownAt < PROGRESS_EVERY_MS) return
    shown = p
    shownAt = now
    await io.state.rescan.update((r): RescanState => (r.phase === 'scanning' ? { ...r, progress: p } : r))
  })
}
