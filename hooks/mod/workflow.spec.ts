import { expect, it } from 'vitest'
import { staleRefresh } from '../__tests__/recovery'
import { settle } from '../__tests__/watcher-port'
import { turnEndNote } from './agent'
import { drawPane } from './render'
import { parseStoredDashboard } from '../lib/envelopes'

it.each([60, 100])('same evidence after stale refresh at %i columns', async bodyColumns => {
  const p = await staleRefresh()
  const { expected, brief } = p
  const note = turnEndNote(brief, null)
  for (const fact of expected.visible) expect(note).toContain(fact)
  expect(note).toContain(`Snapshot only (${expected.freshness})`)
  expect(note).toContain('Retry with the same scope and limits')
  expect(note).toContain('Refresh the graph only if a scan is allowed')
  expect(parseStoredDashboard(JSON.stringify({ ...p.graph, pane_format: 1 }))).toBeNull()

  let retry!: () => void
  const draw = async () => {
    const tree = await drawPane(p.io, { Box: 'Box', Button: 'Button', Text: 'Text' } as never, 'terminal', { bodyColumns }, p.act)
    return JSON.stringify(tree, (_, node) => {
      if (node?.props?.label === 'Retry') retry = () => node.props.onPress({ surface: 'terminal' })
      return node
    })
  }
  const first = await draw()
  for (const fact of expected.visible) expect(first).toContain(fact)
  expect(first).toContain(expected.freshness)
  expect(first).toContain('"label":"Retry"')
  retry()
  await settle()
  await p.advance()
  expect(p.ran('dashboard')).toHaveLength(2)
  expect(p.ran('dashboard')[1]).toEqual(p.ran('dashboard')[0])
  expect(p.spawned).toEqual([])
  expect(p.values.get('dashboard')).toMatchObject({ snapshot_id: expected.generation })
  const next = await draw()
  for (const fact of expected.visible) expect(next).toContain(fact)
  expect(next).toContain(expected.freshness)
  expect(next).not.toContain('refresh failed')
})

it('rejects a delayed success for an older graph after retry', async () => {
  const p = await staleRefresh()
  const run = p.io.process.run
  let release!: () => void
  const wait = new Promise<void>(resolve => { release = resolve })
  p.io.process.run = async (...args) => {
    const reply = await run(...args)
    await wait
    return reply
  }
  await p.activate(p.expected.retry)
  expect(p.ran('dashboard')).toHaveLength(2)
  const newer = { ...p.graph, snapshot_id: 's2', freshness: p.brief.freshness }
  p.values.set('dashboard', newer)
  release()
  await settle()
  expect(p.values.get('dashboard')).toEqual(newer)
  expect(p.values.get('refresh')).toMatchObject({ failed: true })
})
