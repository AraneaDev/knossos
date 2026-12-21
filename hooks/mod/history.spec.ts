import { request } from './loaders'
import { failedDashboard } from '../__tests__/recovery'
import { paneLayout } from '../lib/layout'
import { historyBlocks } from '../lib/file-history'
import { currentInput } from './input'
import { expect, test } from 'vitest'
import { churnInput } from '../lib/churn'
import { parseChurn } from '../lib/envelopes'

test.each(['disabled', 'absent', 'building', 'shallow', 'window_limit'])('a limited %s window cannot claim no files changed', reason => {
  const answer = { state: 'inconclusive', reasons: [reason] }
  const parsed = parseChurn(JSON.stringify({
    pane_format: 2, status: 'ok', answer, sections: { files: answer }, presentation: {},
    files: [], days: 30, commits: null, history: { state: ['shallow', 'window_limit'].includes(reason) ? 'current' : reason, reasons: [reason], requested_days: 30, covered_days: reason === 'window_limit' ? 4 : null },
  }))
  expect(parsed).not.toBeNull()
  const input = churnInput({ phase: 'done', head: null, answer: parsed }, null)
  expect(input.warn).toBe(true)
  expect(input.said).toContain(reason === 'window_limit' ? '4 of 30 days' : reason)
})

test.each(['window_limit', 'shallow'])('the %s chart and coverage row disclose incomplete history in every frame', async reason => {
  const port = await failedDashboard()
  const answer = { state: 'partial', reasons: [reason] }
  const parsed = parseChurn(JSON.stringify({
    pane_format: 2, status: 'ok', answer, sections: { files: answer }, presentation: {},
    files: [{ path: 'File.php', commits: 2, dependents: 2, score: 4 }], days: 30, commits: 2,
    history: { state: 'current', reasons: [reason], requested_days: 30, covered_days: reason === 'window_limit' ? 4 : 30 },
  }))
  port.values.set('refresh', { fetchedAt: 0, failed: false })
  port.values.set('view', { tab: 'churn', inspect: null, selected: 0 })
  port.values.set('churn', { phase: 'done', answer: parsed, head: null })
  for (const terminal of [true, false]) {
    const input = (await currentInput(port.io, terminal))!
    for (const width of [60, 100]) {
      const rows = paneLayout(input, width, 36).body
      expect(rows.find(r => r.key === 'coverage')?.segments.map(s => s.text).join('')).toContain(reason === 'window_limit' ? '4 of 30 days' : 'shallow')
      const text = rows.map(r => r.segments.map(s => s.text).join('')).join('\n')
      expect(text).toContain(reason === 'window_limit' ? '2 commits · 4/30 days' : '2 commits · shallow')
      expect(text).not.toContain('last 30 days')
    }
  }
})

const cursor = 'a'.repeat(64)
const lead = { path: 'Other.php', shared_commits: 3, seed_commits: 12, related_commits: 4, union_commits: 13, score: 3 / 13 }

test('compact historical leads preserve distinct whitespace in quoted paths', () => {
  const paths = ['a b.php', 'a  b.php', 'a\\u0020\\u0020b.php', 'a\u00a0b.php']
  const [block] = historyBlocks({
    historical: {
      path: 'Seed.php', next: null, related: paths.map(path => ({ ...lead, path })),
      activity: { commit_count: 12, author_count: 1, last_changed_at: null },
      history: {
        state: 'current', available: true, generation: 'g', covered_days: 30, requested_days: 30,
        cutoff: null, reasons: [], commits_examined: 13, seed_commits: 12, exclusions: null,
      },
    },
    leadCounts: { shown: paths.length, found: paths.length, more: false },
  })
  const lines = block!.make(56, 32)!.body.map(row => row.segments.map(s => s.text).join('').trim())
  expect(lines.filter(line => line.startsWith('"')).map(line => JSON.parse(line.split(' · ')[0]!))).toEqual(paths)
})

test.each([true, false])('history stays outside structural totals (available %s)', async available => {
  const p = await failedDashboard()
  const name = 'Seed.php'
  const { project_id, snapshot_id } = p.graph
  const side = { count: 0, items: [], boundaries: [] }
  const answer = { state: 'partial', reasons: available ? ['window_limit'] : ['absent'] }
  const facts = { status: 'ok', project_id, snapshot_id, answer, sections: { history: answer }, pane_format: 2 }
  const fileDetail = {
    ...facts, file: { path: name, language: 'php', lines: 5, boundary: null, uses: side, dependents: side, components: { count: 1, items: [{ canonical_name: 'MySeed', name: 'MySeed', line: 1, boundary: null, used_by: 0 }] } },
    presentation: { history: { shown: 1, found: 2, more: true } },
    historical: available ? {
      path: name, activity: { commit_count: 13, author_count: 2, last_changed_at: '2026-10-10' },
      history: { available, covered_days: 4, requested_days: 30, reasons: answer.reasons, exclusions: { bulk_commits: 1, formatting_edits: 2, unclassified_edits: 0 } },
      related: [lead], next: cursor,
    } : { path: name, activity: {}, history: { available, reasons: answer.reasons }, related: [] },
  }
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  p.values.set('view', { tab: 'churn', inspect: { name, label: name, file: true }, selected: 0 })
  p.values.set('detail', { snapshot_id, name, file: true, phase: 'done', fileDetail })
  const frame = async (terminal: boolean, width: number) => {
    const input = (await currentInput(p.io, terminal))!
    const rows = paneLayout(input, width, 32).body
    expect(input.detail?.file?.dependents.count).toBe(0)
    expect(input.detail?.file?.uses?.count).toBe(0)
    return rows.map(r => r.segments.map(s => s.text).join('')).join('\n')
  }
  for (const terminal of [true, false]) for (const width of [60, 100]) {
    const text = await frame(terminal, width)
    const header = text.split('Historical leads')[0]!
    expect(header).toContain('used by 0 · uses 0')
    expect(header).toContain('MySeed')
    expect(text).not.toContain('1 bulk commits')
    expect(text).toContain('Historical leads')
    expect(text).toContain(available ? '4 of 30 days' : 'absent')
    if (!available) {
      expect(text).not.toContain('0 commits')
      continue
    }
    for (const phrase of ['13 commits', '1 bulk', '2 formatting', 'Other.php', '3 shared', 'seed 12', 'other 4', '3/13', '1 of 2']) expect(text).toContain(phrase)
  }
  if (!available) return
  const input = (await currentInput(p.io, true))!
  const key = paneLayout(input, 60, 32).body.flatMap(r => r.segments).find(s => s.press?.hotkey === 'g')
  expect(key?.press?.id).toBe('page:history')
  const run = p.io.process.run
  p.io.process.run = async (...args) => ({
    ...await run(...args),
    stdout: JSON.stringify({ ...facts, section: 'history', cursor, offset: 1, total: 2, rows: [{ ...lead, path: 'Last.php' }], next: null, presentation: {} }),
  })
  await p.activate('page:history', input.pageBinding)
  expect(await frame(true, 60)).toContain('Last.php')
  expect((await currentInput(p.io, true))?.pageAction).toBeUndefined()
})

test.each([
  ['ok', 'snapshot'], ['not-found', 'snapshot'],
  ['ok', 'project'], ['not-found', 'project'],
  ['ok', 'seed'], ['not-found', 'seed'],
  ['ok', 'graph path'], ['not-found', 'absolute path'],
])('rejects enriched %s from a different %s and accepts the matching retry', async (status, mismatch) => {
  const p = await failedDashboard()
  const name = 'Seed.php '
  const shown = { name, label: name, file: true as const }
  const graph = { ...p.graph, snapshot_id: 's1' }
  p.values.set('dashboard', graph)
  p.values.set('view', { tab: 'churn', inspect: shown, selected: 0 })
  p.values.set('refresh', { fetchedAt: 0, failed: false })
  const side = { count: 0, items: [], boundaries: [] }
  const answer = { state: 'complete', reasons: [] }
  const run = p.io.process.run
  let wrong = mismatch
  p.io.process.run = async (...args) => ({
    ...await run(...args),
    stdout: JSON.stringify({
      status, pane_format: 2, answer, sections: { history: answer }, presentation: { history: { shown: 1, found: 2, more: true } },
      snapshot_id: wrong === 'snapshot' ? 's2' : 's1',
      project_id: wrong === 'project' ? 'p2' : graph.project_id,
      path: graph.project_root + '/' + (wrong === 'absolute path' ? name.trim() : name),
      file: status === 'ok' ? { path: wrong === 'graph path' ? name.trim() : name, language: 'php', lines: 5, boundary: null, uses: side, dependents: side, components: side } : null,
      historical: {
        path: wrong === 'seed' ? name.trim() : name, activity: { commit_count: 12, author_count: 1, last_changed_at: null },
        history: { available: true, reasons: [], covered_days: 30, requested_days: 30 }, related: [lead], next: cursor,
      },
    }),
  })
  await request(p.io, 'detail', shown)
  await p.advance()
  const cell = await p.io.state.detail.read()
  expect(cell?.fileDetail).toBeNull()
  expect(cell?.evidenceSnapshot).toBeUndefined()
  const input = (await currentInput(p.io, true))!
  expect(input.detail?.historical).toBeUndefined()
  expect(input.pageAction).toBeUndefined()
  expect(input.recovery).toBe('retry:detail')
  wrong = ''
  await p.activate('retry:detail')
  const recovered = (await currentInput(p.io, true))!
  expect(recovered.detail?.historical?.path).toBe(name)
  expect(recovered.pageAction).toBe('page:history')
})
