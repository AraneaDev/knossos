/** Where a session began, as kept in the plugin's store under the session's id. */
import { BASELINES_KEY, baselinesOf, remember } from '../lib/baseline'
import type { Baseline } from '../lib/baseline'
import type { Port } from './port'
import { mod } from './state'

/** The session's id, or null when the engine does not say, or still names the session that ended. */
export async function currentSession(io: Port): Promise<string | null> {
  const id = await io.session.id().catch(() => null)
  return typeof id === 'string' && id !== '' && id !== mod.session.ended ? id : null
}

/** The baselines kept in the plugin's store, by session id; none when it cannot be read. */
export async function storedBaselines(io: Port): Promise<Record<string, Baseline>> {
  return baselinesOf(await io.store.get(BASELINES_KEY).catch(() => undefined))
}

/** Stores the session's baseline as it stands, under its id; a store that refuses is no failure. */
export async function saveBaseline(io: Port): Promise<void> {
  const id = await currentSession(io)
  if (id === null || mod.session.disabled) return
  const all = await storedBaselines(io)
  const baseline: Baseline = { rev: await io.state.sessionRev.read(), snapshot: await io.state.sessionStart.read(), startedAt: await io.clock.now() }
  await io.store.set(BASELINES_KEY, remember(all, id, baseline)).catch(() => undefined)
  // A session saved before keeps the moment it began.
  await io.state.sessionBegan.update(() => all[id]?.startedAt ?? baseline.startedAt)
  mod.session.baselineOf = id
}
