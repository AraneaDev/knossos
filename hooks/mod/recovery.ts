import type { Dashboard, Evidence, KnossosView, PaneFacts, RetrySource } from '../../types'
import { SingleFlight } from '../lib/scheduler'
import type { Port } from './port'
import { mod } from './state'
import { projectOf } from '../lib/coverage'

export { projectOf }

/** Discard a completed search and any queued Enter when a different project replaces it. */
export async function resetFinder(io: Port): Promise<void> {
  mod.search.timer?.cancel()
  mod.search.timer = null
  mod.search.openWhenFound = false
  await io.state.search.update(() => ({ query: '', for: null, phase: 'idle', answer: null }))
}

/** A replacement can restore a previous ID. Its old work must stay invalid. */
export function graphChanged(before: Dashboard | null, after: Dashboard): void {
  const switched = projectOf(before) !== projectOf(after)
  if (!switched && before?.snapshot_id === after.snapshot_id) return
  if (switched) mod.loads.projectGeneration++
  mod.loads.graphGeneration++
  mod.loads.previousGraph = before?.status === 'ok' ? { project: projectOf(before), snapshot: before.snapshot_id } : null
}

/** A newer snapshot retires a reply, but its owner may still settle a pending indicator within this project. */
export async function readScope(io: Port, graph?: Dashboard | null) {
  const { graphGeneration, projectGeneration } = mod.loads
  const session = mod.generations.register
  const [d, root] = await Promise.all([graph === undefined ? io.state.dashboard.read() : graph, io.session.root().catch(() => null)])
  const project = JSON.stringify([session, projectGeneration, root, projectOf(d)])
  return { project, tree: JSON.stringify([project, graphGeneration, d?.snapshot_id]) }
}

/** The host can switch working trees before the dashboard for the new project arrives. */
export async function worktree(io: Port, graph?: Dashboard | null): Promise<string> {
  return (await readScope(io, graph)).tree
}

export type Current = () => Promise<boolean>

export const viewKey = (v: KnossosView): string =>
  JSON.stringify([v.tab, v.selected, v.target, v.inspect, v.route, v.finding, v.filter, v.notesText, v.notesFilter, v.sort, v.degree, v.drift])

async function selection(io: Port, source: RetrySource): Promise<string> {
  const v = await io.state.view.read()
  const d = await io.state.dashboard.read()
  const query = source === 'search' ? (await io.state.search.read()).query.trim() : null
  return JSON.stringify([await worktree(io, d), viewKey(v), query])
}

/** One press starts a read outside the handler. Repeated presses must not queue SingleFlight's trailing run. */
export async function retryOnce(io: Port, source: RetrySource, args: string[], run: (current: Current) => Promise<void>): Promise<void> {
  const generation = mod.loads.selection
  const pending = mod.loads.retries
  const scope = await selection(io, source)
  const key = JSON.stringify([generation, scope, source, args])
  if (pending.has(key) || mod.session.disabled) return
  const current = async () =>
    scope === await selection(io, source) && generation === mod.loads.selection &&
    pending === mod.loads.retries && pending.get(key) === flight && !mod.session.disabled
  const flight: SingleFlight = new SingleFlight(async () => {
    if (await current()) await run(current)
  })
  pending.set(key, flight)
  io.clock.after(0, () => {
    void flight.request().catch(() => undefined).finally(() => pending.delete(key))
  })
}

export function evidence(d: Dashboard | null, fetchedAt: number): Evidence {
  return { fetchedAt, failed: false, project: projectOf(d), evidenceSnapshot: d?.snapshot_id ?? null }
}

/** An empty timed-out read is a failure even when its command exited successfully. */
export function missed(reply: (Partial<PaneFacts> & { status: string }) | null): boolean {
  return !reply || reply.status === 'error' || (reply.answer?.state === 'inconclusive' && reply.answer.reasons.includes('time_limit'))
}
