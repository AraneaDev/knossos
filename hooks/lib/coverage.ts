import type { Dashboard, PaneAnswer, PaneFacts, PaneList, PaneTab } from '../../types'
import { grouped } from './text'

export const projectOf = (d: Dashboard | null): string => JSON.stringify([d?.project_id, d?.project_root])

export const UPGRADE = 'Upgrade Knossos and its pane together (pane format 2 required).'

/** One shared caption for the prompt, the Claude pane and the terminal and browser frames. */
export function coverageCaption(answer?: PaneAnswer, list?: PaneList): string {
  const state = answer?.state
  const cause = answer?.reasons.map(r => r.replaceAll('_', ' ')).join(', ')
  const work = state === 'partial' ? 'Partial' : state === 'inconclusive' ? 'Inconclusive' : ''
  const display = list?.more ? `Showing ${grouped(list.shown)} of ${work ? 'at least ' : ''}${grouped(list.found)}` : ''
  return [work && cause ? `${work} · ${cause}` : work, display].filter(Boolean).join(' · ')
}

export function retryGuidance(answer?: PaneAnswer): string {
  return answer?.reasons.includes('time_limit') ? 'Retry with the same scope and limits.' : ''
}

export function snapshotCaution(facts: Partial<PaneFacts>): string {
  const state = facts.freshness?.state
  return state === 'stale' || state === 'unverified' ? `Snapshot only (${state}). ` : ''
}

const fields: Partial<Record<PaneTab, string[]>> = {
  overview: ['trend', 'boundary_matrix', 'test_findings'],
  hubs: ['hubs', 'hotspots', 'fan_in'],
  boundaries: ['boundary_matrix', 'boundaries'],
  cycles: ['cycles'],
  issues: ['policy', 'dead_code', 'diagnostics', 'test_findings', 'over_budget', 'god_classes'],
  changes: ['history', 'files', 'tests', 'scans'],
}

/** A list as a reader names it: `boundaries items` is the boundaries, `comparison crossing items` what crosses one. */
function listName(section: string): string {
  const name = section.replace(/^comparison /, '').replace(/ (items|largest)$/, '')
  return name === 'crossing' ? 'cross-boundary dependencies' : name
}

/** Prefer a stopped search over a preview. Show the list whose count the user is reading. */
export function paneCaption(facts: Partial<PaneFacts> | null | undefined, tab?: PaneTab): string {
  return paneCoverage(facts, tab).caption
}

export function paneCoverage(facts: Partial<PaneFacts> | null | undefined, tab?: PaneTab): { caption: string; answer?: PaneAnswer; section?: string } {
  if (facts?.reason === UPGRADE) return { caption: UPGRADE }
  if (!facts?.answer) return { caption: '' }
  const names = tab && fields[tab]
  const matches = (name: string) => !names || names.includes(name.split('.')[0]!)
  const entries = Object.entries(facts.sections ?? {}).filter(([name]) => matches(name))
  const limited = entries.filter(([, a]) => a.state === 'inconclusive' || a.state === 'partial')
  const stopped = limited.find(([, a]) => a.reasons.includes('time_limit')) ?? limited[0]
  const cut = Object.entries(facts.presentation ?? {}).find(([key, p]) => matches(key) && p.more && (!stopped || key.split('.')[0] === stopped[0]))
  const name = stopped?.[0] ?? cut?.[0]
  const answer = stopped?.[1] ?? (!tab || (tab === 'overview' && !Object.keys(facts.sections ?? {}).length) ? facts.answer : undefined)
  const caption = coverageCaption(answer, cut?.[1])
  const section = name?.replaceAll(/[._]/g, ' ')
  const said = section && listName(section)
  const label = said && caption ? `${said} · ${caption}` : caption
  return { caption: tab ? label : (snapshotCaution(facts) + label).trim(), answer, section }
}

const record = (v: unknown): v is Record<string, unknown> => typeof v === 'object' && v !== null && !Array.isArray(v)
const validAnswer = (v: unknown, section = false): boolean =>
  record(v) && Array.isArray(v.reasons) && v.reasons.every(r => typeof r === 'string' && r.length > 0) &&
  (v.state === 'complete' ? v.reasons.length === 0 : (v.state === 'partial' || v.state === 'inconclusive' || (section && v.state === 'not_evaluated')) && v.reasons.length > 0)
const validList = (v: unknown): boolean =>
  record(v) && typeof v.shown === 'number' && Number.isSafeInteger(v.shown) && v.shown >= 0 &&
  typeof v.found === 'number' && Number.isSafeInteger(v.found) && v.found >= v.shown && v.more === (v.shown < v.found)

/** Derive local layout flags from format 2. A command status says only whether the read ran. */
export function paneRecord(data: Record<string, unknown>, stored: boolean): Record<string, unknown> | null {
  if (data.pane_format !== 2) return stored ? null : { status: 'error', reason: UPGRADE }
  if (!validAnswer(data.answer) || !record(data.presentation) || !Object.values(data.presentation).every(validList) ||
    !record(data.sections) || !Object.values(data.sections).every(a => validAnswer(a, true))) return null
  const facts = data as unknown as PaneFacts
  const stopped = (key: string) => (facts.sections[key]?.state ?? 'complete') !== 'complete' && facts.sections[key]?.state !== 'not_evaluated'
  const more = (key: string) => facts.presentation[key]?.more === true
  const reasons = (key: string) => facts.sections[key]?.reasons ?? []
  if (Array.isArray(data.hubs)) {
    const d = data as unknown as Dashboard
    d.hubs_truncated = stopped('hubs') || stopped('hotspots')
    d.hubs_truncation_reasons = [...reasons('hubs'), ...reasons('hotspots')]
    d.dead_code_truncated = stopped('dead_code')
    d.fan_in_truncated = more('fan_in')
    if (stopped('trend')) d.trend_truncated = true
    if (more('freshness.drifted') || d.freshness.added_files_lower_bound) d.freshness.drifted_truncated = true
    d.cycles.truncated = stopped('cycles')
    d.cycles.truncation_reasons = [...reasons('cycles')]
    d.cycles.largest?.forEach((cycle, i) => { if (more(`cycles.largest.${i}.nodes`)) cycle.nodes_truncated = true })
    if (d.in_degree) d.in_degree.truncated = d.hubs_truncated
    if (d.summary) {
      d.summary.kinds_truncated = more('summary.kinds')
      d.summary.languages_truncated = more('summary.languages')
    }
    if (d.boundaries) {
      d.boundaries.truncated = more('boundaries.items')
      d.boundaries.declared_truncated = more('boundaries.declared')
      d.boundaries.inferred_truncated = more('boundaries.inferred')
    }
    if (d.boundary_matrix) {
      d.boundary_matrix.boundaries_truncated = more('boundary_matrix.boundaries')
      d.boundary_matrix.truncated = stopped('boundary_matrix')
      d.boundary_matrix.truncation_reasons = [...reasons('boundary_matrix')]
    }
    if (d.dead_code_marked) d.dead_code_marked.truncated = more('dead_code_marked.items')
    if (d.test_findings) {
      d.test_findings.list_truncated = more('test_findings.list')
      d.test_findings.by_production_file_truncated = stopped('test_findings')
    }
  }
  if (record(data.policy)) {
    data.policy.truncated = stopped('policy')
    if (Array.isArray(data.hubs)) data.policy.truncation_reasons = reasons('policy')
    if (more('policy.files')) data.policy.files_truncated = true
  }
  if (Array.isArray(data.tests)) {
    if (stopped('tests') || record(data.files)) data.tests_truncated = stopped('tests')
    if (record(data.test_findings)) data.test_findings.truncated = more('test_findings.introduced')
    if (record(data.files)) {
      if (!facts.sections.history) return null
      data.complete = !stopped('history')
      data.files_truncated = stopped('files')
      if (more('scans')) data.scans_truncated = true
    }
  }
  if (record(data.file)) for (const key of ['uses', 'dependents', 'components']) {
    const side = data.file[key]
    if (record(side)) side.truncated = more(`file.${key}.items`)
  }
  if (record(data.component)) for (const key of ['uses', 'used_by']) {
    const side = data.component[key]
    if (record(side)) side.truncated = stopped(key)
  }
  if (record(data.comparison) && record(data.comparison.violations)) data.comparison.violations.truncated = stopped('violations')
  if ('comparison' in data && record(data.files) && more('files.items')) data.files.truncated = true
  if ('rings' in data) data.tests_partial = stopped('tests')
  if ('routes' in data || 'couplings' in data || 'rings' in data || 'results' in data || 'groups' in data || (Array.isArray(data.files) && facts.answer.state !== 'complete')) {
    data.truncated = 'rings' in data ? stopped('rings') : facts.answer.state !== 'complete'
    if (facts.answer.reasons.length) data.truncation_reasons = facts.answer.reasons
  }
  return data
}
