/**
 * Allowing a root knossos refused (`a`, then `y`): the question first, then
 * `knossos allow-root` through the wrapper, the root's first scan once it is, and the turn's brief after it.
 */
import type { AllowState, RescanState } from '../../types'
import { allowedNote } from '../lib/agent'
import { parseAllowRoot } from '../lib/envelopes'
import { refusedRoot } from '../lib/empty-state'
import { SingleFlight } from '../lib/scheduler'
import { deliverNote } from './agent'
import { disable, wrapperAnswer } from './port'
import type { Port } from './port'
import type { ScanScope } from './watcher'
import { worktree } from './recovery'
import { mod } from './state'
import { rescanRoot, scanSafely } from './watcher'

/** Whether an allow-root run is under way, which only these presses keep. */
const { allow } = mod

/** The wrapper bounds allow-root at 15 s. */
const ALLOW_TIMEOUT_MS = 20_000

/**
 * `a`: asks the person to confirm allowing the refused root, and runs nothing.
 * On a root that is allowed but whose first scan did not land, it scans it
 * again at once: the person already said yes to it.
 */
export async function offerAllow(io: Port): Promise<void> {
  const tree = await worktree(io)
  const refused = refusedRoot(await io.state.brief.read(), await io.state.rescan.read())
  const current = await io.state.allow.read()
  if (current.phase === 'scan-failed' && current.root !== null) return retryFirstScan(io, current.root, tree)
  const root = refused?.root ?? (current.phase === 'failed' ? current.root : null)
  if (root === null || current.phase === 'running') return
  await io.state.allow.update((): AllowState => ({ phase: 'confirming', root, reason: null }))
}

/**
 * `y` on the question: allows the root it asked about, once the press has
 * resolved. Nothing runs unless the pane is asking; a second press while a
 * run is queued or under way adds nothing.
 */
export async function confirmAllow(io: Port): Promise<void> {
  const asked = await io.state.allow.read()
  if (asked.phase !== 'confirming' || asked.root === null || allow.inFlight) return
  allow.inFlight = true
  const root = asked.root
  const tree = await worktree(io)
  await io.state.allow.update((): AllowState => ({ phase: 'running', root, reason: null }))
  io.clock.after(0, () => {
    void runAllow(io, root, tree)
      .catch(() => undefined)
      .finally(() => {
        allow.inFlight = false
      })
  })
}

/**
 * Runs `knossos allow-root <root> --execute` through the wrapper, which
 * writes the roots file baked in at install. Allowed, the root's first scan
 * runs at once so the band and pane pick the project up.
 */
async function runAllow(io: Port, root: string, tree: string): Promise<void> {
  if (tree !== await worktree(io)) return
  const { stdout, refusal } = await wrapperAnswer(io, 'allow-root', [], ALLOW_TIMEOUT_MS, root)
  if (tree !== await worktree(io)) return
  const parsed = parseAllowRoot(stdout)
  if (parsed?.status === 'no-binary') {
    await io.state.allow.update((): AllowState => ({ phase: 'idle', root: null, reason: null }))
    await disable(io)
    return
  }
  if (parsed === null) {
    // A refusal from the wrapper names its reason (no roots file baked in, say); an empty answer has none.
    const reason = refusal ?? 'knossos did not allow it'
    await io.state.allow.update((): AllowState => ({ phase: 'failed', root, reason }))
    return
  }
  await afterGrant(io, root, undefined, tree)
}

/** `a` on a first scan that did not land: the same first scan again, once the press has resolved; a second press adds nothing. */
function retryFirstScan(io: Port, root: string, tree: string): void {
  if (allow.inFlight) return
  allow.inFlight = true
  io.clock.after(0, () => {
    void afterGrant(io, root, undefined, tree)
      .catch(() => undefined)
      .finally(() => {
        allow.inFlight = false
      })
  })
}

/**
 * What follows a root that is allowed, whoever allowed it (the person in the
 * pane, or starting Knossos in its folder): the first scan, which creates the
 * project, and the turn's brief after it. `live` says whether it should go
 * on: it is asked before each step that starts work.
 *
 * `done` ("scanning it now") is shown only while the first scan runs: however
 * this ends, by a scan that did not land, a stop, or a throw, the pane is left
 * saying what happened, never that a scan is under way when none is.
 */
export async function afterGrant(io: Port, root: string, live: () => boolean = () => true, tree?: string): Promise<void> {
  const scope = { tree: tree ?? await worktree(io) }
  if (scope.tree !== await worktree(io) || !live()) return
  await io.state.allow.update((): AllowState => ({ phase: 'done', root, reason: null }))
  try {
    await firstScan(io, root, live, scope)
  } finally {
    if (scope.tree === await worktree(io)) await io.state.allow
      .update((a): AllowState => (a.phase === 'done' && a.root === root ? { phase: 'idle', root: null, reason: null } : a))
      .catch(() => undefined)
  }
}

/**
 * Tells the model the root is allowed now, unless notes are off or the mod
 * is: the session-start brief it read may say otherwise, and is not read again.
 */
async function tellModel(io: Port, root: string, failure: string | null): Promise<void> {
  if (mod.agent.notesOn && !mod.session.disabled) await deliverNote(io, allowedNote(root, failure))
}

/** {@link afterGrant}'s work once `done` is shown: the scan, then the brief, each only while `live`. */
async function firstScan(io: Port, root: string, live: () => boolean, scope: ScanScope): Promise<void> {
  const current = async () => scope.tree === await worktree(io)
  if (!live() || !await current()) return
  await io.state.rescan.update((r): RescanState => ({ ...r, refusedRoot: null }))
  // A watcher refused for this root may watch it now, once the scan below lands a dashboard.
  mod.watch.refused = false
  // The turn brief would answer `unscanned` for a project nobody has scanned, so the pane's own rescan runs first:
  // it creates the project at exactly this root, shows scanning, done or failed, and reloads the dashboard.
  await rescanRoot(io, root, scope)
  const scanned = await io.state.rescan.read()
  if (!await current()) return
  if (scanned.phase !== 'idle' && !mod.session.disabled) {
    // Said even when the server stopped meanwhile: the scan ran and did not land. `a` tries it again;
    // the next turn's brief still reports the edits that were refused.
    const reason = scanned.phase === 'failed' ? scanned.reason : null
    await io.state.allow.update((): AllowState => ({ phase: 'scan-failed', root, reason }))
    if (live() && await current()) await tellModel(io, root, reason ?? 'knossos said nothing')
    return
  }
  // Ended while the first scan ran (its server stopped): nothing more is started for it.
  if (!live()) return
  await tellModel(io, root, null)
  // The project exists now: the turn brief reports the edits that were refused before the allow.
  if (live() && !mod.session.disabled && await current()) await (mod.scans.flight ??= new SingleFlight(() => scanSafely(io))).request()
}
