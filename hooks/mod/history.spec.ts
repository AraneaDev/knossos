import { failedDashboard } from '../__tests__/recovery'
import { paneLayout } from '../lib/layout'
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
