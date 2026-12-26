/**
 * What the session made worse and better: asked for as it begins, which is
 * when `session-verdict` keeps what the graph found wrong then, and after a
 * turn that changed code. Never while the pane draws, and never per scan: it
 * reads every finding of the graph, seconds of work on a large project.
 */
import { parseSessionVerdict } from '../lib/verdict'
import type { Port } from './port-type'
import { wrapper } from './port'
import { mod } from './state'
import { SingleFlight } from '../lib/scheduler'

/** The wrapper bounds session-verdict at 60 s, plus room for it to exit on its own. */
const VERDICT_TIMEOUT_MS = 65_000

/** After this many failures in a row, such as a graph too large to finish in time, nothing asks again for the same start. */
const TRIES = 3

/** Asks for the verdict in the background; a request while one runs runs once more after it. */
export function requestVerdict(io: Port): void {
  if (mod.session.disabled) return
  void (mod.loads.verdictFlight ??= new SingleFlight(() => loadVerdict(io))).request().catch(() => undefined)
}

/**
 * What the verdict counts from: the session's first snapshot, or on the web,
 * where there is no session, the last commit. Null when not known yet.
 */
export async function verdictStart(io: Port): Promise<{ start: string; rev: string | null } | null> {
  const known = await io.state.sessionRev.read()
  const rev = known?.status === 'ok' ? known.rev : null
  // The web follows the checkout's commit, and keeps it as the one counted from (`followHead`).
  const start = mod.session.host === 'web' ? (rev === null ? null : `head.${rev}`) : await io.state.sessionStart.read()
  return start === null ? null : { start, rev }
}

/**
 * Asks once per start as a dashboard lands, which is what records the
 * session's start; on the web, which has no turns, once per graph as well.
 */
export async function openVerdict(io: Port): Promise<void> {
  const from = await verdictStart(io)
  if (from === null || mod.session.snapshot === null) return
  const asked = mod.session.host === 'web' ? `${from.start}@${mod.session.snapshot}` : from.start
  if (mod.loads.verdictAsked === asked) return
  mod.loads.verdictAsked = asked
  if (mod.loads.verdictStart !== from.start) mod.loads.verdictFailed = 0
  mod.loads.verdictStart = from.start
  requestVerdict(io)
}

/** What the wrapper is asked with. */
export const verdictArgs = (from: { start: string; rev: string | null }): string[] => [`--since=${from.start}`, ...(from.rev === null ? [] : [`--rev=${from.rev}`])]

/** One read of the verdict; silence or an error keeps the last one. */
export async function loadVerdict(io: Port): Promise<void> {
  const from = await verdictStart(io)
  if (from === null || mod.session.disabled || mod.loads.verdictFailed >= TRIES) return
  const parsed = parseSessionVerdict(await wrapper(io, 'session-verdict', verdictArgs(from), VERDICT_TIMEOUT_MS))
  if (parsed?.status !== 'ok') {
    // Asked again as the next dashboard lands: the findings kept should be those the session began with, not a turn later's.
    mod.loads.verdictFailed += 1
    mod.loads.verdictAsked = null
    return
  }
  mod.loads.verdictFailed = 0
  // A session that began again (a /clear) while this read ran has a start of its own.
  if ((await verdictStart(io))?.start !== from.start) return
  await io.state.sessionVerdict.update(() => parsed)
}
