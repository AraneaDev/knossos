import { expect, it } from 'vitest'
import workflow from '../../tools/eval/fixtures/stale-refresh.json'
import { complete, ledgerFacts } from '../__tests__/coverage'
import { fromLedger, NO_CHANGES } from '../lib/session-changes'
import { failedDashboard, staleRefresh } from '../__tests__/recovery'
import { settle } from '../__tests__/watcher-port'
import { turnEndNote } from './agent'
import { drawPane } from './render'
import { parseStoredDashboard, parseTurnBrief } from '../lib/envelopes'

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

it.each(['stale', 'unverified'])('keeps a complete zero-hit turn marked %s after dashboard retry', async state => {
  const brief = parseTurnBrief(JSON.stringify({
    ...workflow.brief, freshness: { state }, answer: complete,
    sections: { ...workflow.brief.sections, tests: complete },
    tests: [], presentation: { tests: { shown: 0, found: 0, more: false } },
  }))
  if (!brief || brief.status !== 'ok') throw new Error('Rejected complete brief')
  const p = await failedDashboard(brief)
  await p.activate(workflow.expected.retry)
  expect(p.values.get('dashboard')).toMatchObject({ snapshot_id: workflow.expected.generation, freshness: { state: 'fresh' } })
  const tree = await drawPane(p.io, { Box: 'Box', Button: 'Button', Text: 'Text' } as never, 'terminal', { bodyColumns: 60 }, p.act)
  expect(JSON.stringify(tree)).toContain('no test reaches these changes')
  expect(JSON.stringify(tree)).toContain(`Snapshot only (${state})`)
})

it('uses a complete ledger without the older turn’s partial search or freshness warning', async () => {
  const p = await staleRefresh()
  await p.activate(p.expected.retry)
  p.values.set('changes', fromLedger({
    ...ledgerFacts, status: 'ok', complete: true, files_truncated: false, tests_truncated: false,
    files: { 'src/Ledger.php': { status: 'changed', dependents: 0, boundaries: [], boundary: null } },
    tests: [{ path: 'tests/LedgerTest.php', distance: 1 }],
  }, NO_CHANGES, new Set()))
  const tree = await drawPane(p.io, { Box: 'Box', Button: 'Button', Text: 'Text' } as never, 'terminal', { bodyColumns: 100 }, p.act)
  const text = JSON.stringify(tree)
  expect(text).toContain('LedgerTest.php')
  expect(text).not.toContain('Snapshot only (stale)')
  expect(text).not.toContain('time limit')
})
