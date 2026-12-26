/** Keep the Changes tab aligned with the session baseline or the web checkout. */
import { changesInput } from '../lib/changes'
import { parseSessionLedger } from '../lib/envelopes'
import { ledgerFlashKeys } from '../lib/flash'
import { isWatching } from '../lib/live'
import { SingleFlight } from '../lib/scheduler'
import { openVerdict } from './session-verdict'
import { disable, light, shownChanges, wrapper } from './port'
import type { Port } from './port'
import { readHeadRev } from './session-baseline'
import { mod } from './state'

/** What `session-changes` is asked: the changes since the snapshot the session began at, or (`null`, the web host) what git says is not committed. */
export const ledgerArgs = (since: string | null): string[] => [since === null ? '--working-tree' : `--since=${since}`]

/** The wrapper bounds session-changes at 15 s. */
const LEDGER_TIMEOUT_MS = 20_000

/**
 * Asks for the changes since the session began again (from the scan ledger),
 * coalesced with a read in flight. In Claude Code only while a watcher keeps
 * that ledger: without one the Changes tab shows the turn briefs. On the web
 * the read is git's, which needs no watcher. Called from the watcher's loop,
 * after a turn's brief and from {@link followHead}, never inside a render.
 */
export function requestLedger(io: Port): void {
  if (mod.session.disabled || (mod.watcher.stream === null && mod.session.host !== 'web')) return
  void (mod.loads.ledgerFlight ??= new SingleFlight(() => loadLedger(io))).request().catch(() => undefined)
}

/**
 * One read of the changes since the session began; silence or an error keeps
 * the last one. On the web host there is no session: the read is what is not
 * committed yet, and nothing can begin again under it. There `no-git` is
 * kept, and so is an error with nothing read before it, so the Changes tab
 * says why it lists nothing.
 */
export async function loadLedger(io: Port): Promise<void> {
  const web = mod.session.host === 'web'
  const since = web ? null : await io.state.sessionStart.read()
  if ((!web && since === null) || mod.session.disabled) return
  const parsed = parseSessionLedger(await wrapper(io, 'session-changes', ledgerArgs(web ? null : since), LEDGER_TIMEOUT_MS))
  if (parsed?.status === 'no-binary') return disable(io)
  if (web && (parsed?.status === 'no-git' || (parsed?.status === 'error' && (await io.state.sessionLedger.read())?.status !== 'ok'))) {
    await io.state.sessionLedger.update(() => parsed)
    return
  }
  if (parsed?.status !== 'ok') return
  // A session that began again (a /clear) while this read ran reads since its own start.
  if (!web && (await io.state.sessionStart.read()) !== since) return
  await light(io, ledgerFlashKeys(await io.state.sessionLedger.read(), parsed), await io.clock.now())
  await io.state.sessionLedger.update(() => parsed)
  await settleUntested(io)
}

/**
 * Reads where the checkout stands and, when its commit is not the one the
 * Changes tab counts from, counts from it: the commit is kept as the one the
 * session began at, the open diff (drawn against the old one) is dropped and
 * the changes are read again. True when the commit moved. With no live
 * watcher to say when a file changed, the changes are read again on every
 * call, moved or not. Only the web host calls it; Claude Code counts from
 * where its session began.
 */
export async function followHead(io: Port): Promise<boolean> {
  const head = await readHeadRev(io)
  const known = await io.state.sessionRev.read()
  const moved = head?.status === 'ok' && !(known?.status === 'ok' && known.rev === head.rev)
  if (moved) {
    await io.state.sessionRev.update(() => head)
    await io.state.fileDiff.update(() => null)
  }
  await openVerdict(io)
  if (moved || mod.watcher.stream === null || !isWatching(await io.state.live.read())) requestLedger(io)
  return moved
}

/**
 * The Changes list narrowed to the files no test reaches goes back to every
 * file once none is left, so a later file none reaches does not narrow it
 * again unasked.
 */
export async function settleUntested(io: Port): Promise<void> {
  if (!(await io.state.untestedOnly.read())) return
  const d = await io.state.dashboard.read()
  const root = d?.status === 'ok' ? (d.project_root ?? null) : null
  if (changesInput(await shownChanges(io, root), root).untested === 0) await io.state.untestedOnly.update(() => false)
}
