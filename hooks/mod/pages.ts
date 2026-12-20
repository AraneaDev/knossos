import type { Dashboard } from '../../types'
import { parsePage, validCursor } from '../lib/envelopes'
import { currentInput, currentList } from './input'
import { retryOnce, viewKey } from './recovery'
import { wrapper, type Port } from './port'

/** Only a currently visible action can run. Capture the cursor before scheduling any work. */
export async function readPage(io: Port, id: string, restart: () => Promise<void>): Promise<void> {
  const section = id.split(':')[1]
  if (section !== 'hubs' && section !== 'hotspots') return
  const d = await io.state.dashboard.read()
  if (!d?.project_id || !d.snapshot_id || (await currentInput(io, true))?.pageAction !== id) return
  if (!id.startsWith('page:')) return restart()
  const cursor = d.pages?.[section]
  if (!validCursor(cursor)) return
  const args = ['--cursor=' + cursor]
  const matches = (graph: Dashboard | null): graph is Dashboard =>
    graph?.project_id === d.project_id && graph?.snapshot_id === d.snapshot_id && graph?.pages?.[section] === cursor
  await retryOnce(io, 'dashboard', args, async current => {
    if (!matches(await io.state.dashboard.read())) return
    const stdout = await wrapper(io, 'pane-page', args, 20_000)
    if (!await current()) return
    const view = await io.state.view.read()
    const marked = (await currentList(io))[view.selected]
    if (!await current()) return
    let appended = false
    const updated = await io.state.dashboard.update(graph => {
      if (!matches(graph)) return graph
      const next = parsePage(stdout, graph, section, cursor)
      appended = !!next && next !== graph
      return next ?? { ...graph, pageExpired: section }
    })
    // The merged list can re-sort when new rows arrive. Keep the same subject marked.
    if (!appended || !marked || !updated) return
    const selected = (await currentList(io)).findIndex(row => row.canonical === marked.canonical && row.file === marked.file)
    if (selected >= 0 && selected !== view.selected && await current()) {
      await io.state.view.update(v => viewKey(v) === viewKey(view) ? { ...v, selected } : v)
    }
  })
}
