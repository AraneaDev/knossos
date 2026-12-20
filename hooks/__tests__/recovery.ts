import { paneFacts, stopped } from './coverage'
import { dashboard, fakePort, settle } from './watcher-port'
import { NO_MOTION } from '../lib/motion'
import { handlersOf } from '../mod/actions'
import { refreshDashboard } from '../mod/loaders'
import { reset } from '../mod/state'

/** One failed read of a retained dashboard, then a complete reply to the visible retry. */
export async function failedDashboard() {
  reset({ watch: false })
  const graph = dashboard({ ...paneFacts, project_id: 'p1', freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 }, hubs: [], hotspots: [], cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] }, trend: [], fan_in: [] })
  let reply = ''
  const port = fakePort({
    dashboard: { ...graph, sections: { hubs: stopped } },
    refresh: { fetchedAt: 0, failed: false },
    view: { tab: 'hubs', inspect: null, selected: 0 },
    detail: null, allow: null, sessionRoot: null, motion: NO_MOTION, theme: 'dark', peek: null,
  }, { dashboard: () => reply })
  await port.advance(12000)
  await refreshDashboard(port.io)
  reply = JSON.stringify(graph)
  const act = handlersOf(port.io)
  async function activate(id: string, binding?: string) {
    act.press(id, undefined, binding)
    await settle()
    await port.advance()
  }
  return { ...port, graph, act, activate }
}
