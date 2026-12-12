/**
 * A streamed scan's progress as the pane says it: the stream cut into lines,
 * a heartbeat folded into the stage it repeats, the few words the header and
 * the allow line show, and why a scan that went quiet was stopped. Pure.
 */
import type { ScanProgress } from '../../types'

/**
 * `text` (what came after `rest`, the unfinished line before it) cut into its
 * whole lines and what is left without a newline yet. A carriage return before
 * a newline goes, and so does a blank line.
 */
export function splitLines(rest: string, text: string): { lines: string[]; rest: string } {
  const parts = (rest + text).split('\n')
  const left = parts.pop() ?? ''
  return { lines: parts.map(line => line.replace(/\r$/, '')).filter(line => line.trim() !== ''), rest: left }
}

/**
 * The progress to show after `next`. A heartbeat only says the scan is alive:
 * outside `parse` its figures are null, so it changes nothing shown (the
 * watchdog hears it all the same). Before any stage it is no progress yet.
 */
export function mergeProgress(last: ScanProgress | null, next: ScanProgress): ScanProgress | null {
  return next.stage === 'heartbeat' ? last : next
}

/** A language's files done and in all, as far as they are known: `812/2042`, `812`, or nothing. */
function counts(p: ScanProgress): string {
  if (p.done === null) return ''
  return p.total === null ? String(p.done) : `${p.done}/${p.total}`
}

/** The steps of a dashboard read as the pane names them; one it does not know is shown as its count alone. */
const READ_STEPS: Record<string, string> = { health: 'hubs and cycles', 'fan-in': 'fan-in', boundaries: 'boundaries', findings: 'issues', trend: 'trend' }

/**
 * Where the scan is, in a few words: `python 812/2042` while a language is
 * parsed, `writing the graph` in the commit, `hubs and cycles 1/5` in a
 * dashboard read. Empty for a heartbeat with no
 * stage before it, which says only that the scan is alive.
 */
export function progressLabel(p: ScanProgress): string {
  const n = counts(p)
  switch (p.stage) {
    case 'discover':
      return n === '' ? 'finding files' : `finding files · ${n}`
    case 'plan':
      return 'planning'
    case 'parse':
      return [p.language ?? 'parsing', n].filter(part => part !== '').join(' ')
    case 'reconcile':
      return 'linking the graph'
    case 'commit':
      return 'writing the graph'
    case 'done':
      return 'finishing'
    case 'read':
      return [READ_STEPS[p.step ?? ''] ?? 'step', n].filter(part => part !== '').join(' ')
    default:
      return ''
  }
}

/** Why the pane stopped a scan that went quiet: the stage it was last heard in. */
export function stalledReason(p: ScanProgress | null): string {
  const label = p === null ? '' : progressLabel(p)
  if (label === '') return 'the scan stopped answering after it started'
  return `the scan stopped answering after ${p!.stage === 'parse' && p!.language !== null ? `parsing ${label}` : label}`
}
