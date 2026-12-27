import { paneFacts } from '../__tests__/coverage'
import { describe, expect, it } from 'vitest'
import type { Config, ConfigEdit, ConfigState, Dashboard, KnossosView } from '../../types'
import { configAnswer } from '../__tests__/config'
import { footerRows, TABS } from './chrome'
import { parseConfig, parseConfigChange } from './config-envelopes'
import { paneLayout } from './layout'
import { paneInput } from './pane-input'
import { listFor } from './pane-list'
import { plainText, rawText } from './__tests__/plain-text'

const ROOT = '/work/app'
const d = { ...paneFacts, status: 'ok', path: ROOT, project_root: ROOT, project_id: 'p1', snapshot_id: 's1', freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 }, hubs: [], hubs_truncated: false, hubs_truncation_reasons: [], hotspots: [], dead_code_candidates: 0, dead_code_truncated: false, cycles: { count: 0, truncated: false, truncation_reasons: [], largest: [] }, trend: [], fan_in: [], fan_in_truncated: false } as Dashboard
const view = (over: Partial<KnossosView> = {}): KnossosView => ({ inspect: null, isBandHidden: false, tab: 'config', selected: 0, showKeys: false, filter: '', filtering: false, sort: 'in', ...over })
const state = (answer: Config | null = configAnswer(), phase: ConfigState['phase'] = 'done'): ConfigState => ({ snapshot: 's1', version: 0, phase, answer })
const pane = (s: ConfigState | null, v = view()) => paneInput({ dashboard: d, brief: null, refresh: { fetchedAt: 0, failed: false }, rescan: { phase: 'idle', reason: null }, view: v, now: 0, terminal: true, detail: null, allow: null, sessionRoot: null, extras: { config: s } })
const text = (v = view(), s: ConfigState | null = state(), columns = 110) => paneLayout(pane(s, v), columns, 70).body.map(plainText).join('\n')
/** Where the marker stands for the row named `name`. */
const at = (name: string, v = view()) => listFor(pane(state(), v)).findIndex(i => i.name === name)
const openKey = (v: KnossosView) => footerRows(pane(state(), v), 200, true).bar.flatMap(r => r.segments).find(x => x.press?.hotkey === 'o')?.press?.label
const keys = (v: KnossosView, s = state()) => footerRows(pane(s, v), 200, true).bar.flatMap(r => r.segments).flatMap(x => (x.press === undefined ? [] : [x.press.id])).filter(id => id.startsWith('config'))

describe('the Config tab', () => {
  it('comes last, on 0, so the older tabs keep their keys', () => {
    expect(TABS.at(-1)).toEqual({ id: 'config', full: 'Config', hotkey: '0' })
  })

  it('lists each setting under its group with what holds and whether the project set it', () => {
    const drawn = text()
    expect(drawn).toMatch(/Limits .*1 set here/)
    expect(drawn).toMatch(/max_files +5,000 files +set here/)
    expect(drawn).toMatch(/warm_metrics +on +default/)
    expect(drawn).toMatch(/new_cycles +not checked +default/)
    expect(drawn).toMatch(/▸ boundaries +2/)
    expect(drawn).not.toContain('core is src')
    expect(drawn).toContain('knossos.json · 4 settings set here')
  })

  it('opens a list into its entries, a rule as its sentence, and folds a group', () => {
    const open = view({ folds: ['config:policies', 'config-shut:limits'] })
    expect(text(open)).toContain('core may not use shell')
    expect(text(open)).not.toContain('max_files')
    const items = listFor(pane(state(), view()))
    expect(items.find(i => i.name === 'policies')).toMatchObject({ fold: 'config:policies' })
    expect(items.find(i => i.name === 'ignores')).toMatchObject({ change: true })
    expect(items.find(i => i.name === 'Limits')).toMatchObject({ fold: 'config-shut:limits' })
  })

  it('explains the marked line: what it does, its default, its bounds and when it counts', () => {
    const drawn = text(view({ selected: at('limits.max_files') }))
    expect(drawn).toContain('What limits.max_files does.')
    expect(drawn).toContain('5,000 files, set by this project; without it 100,000 files')
    expect(drawn).toContain('1 to 100,000')
    expect(drawn).toContain('from the next scan')
    expect(text(view({ selected: at('gates') }))).toContain('Gates name commands.')
  })

  it('offers only the keys that do something on the marked line', () => {
    expect(keys(view())).toEqual([])
    expect(keys(view({ selected: at('limits.max_files') }))).toEqual(['config-change', 'config-remove'])
    expect(keys(view({ selected: at('limits.warm_metrics') }))).toEqual(['config-change'])
    expect(keys(view({ selected: at('ignores') }))).toEqual(['config-add'])
    expect(keys(view({ selected: at('gates') }))).toEqual([])
    const open = view({ folds: ['config:policies'] })
    expect(keys({ ...open, selected: at('core may not use shell', open) })).toEqual(['config-change', 'config-add', 'config-remove'])
    // A file that is only changed by hand offers none, and says why.
    const fixed = state(configAnswer({ read_only: 'It can hold comments.' }))
    expect(keys(view({ selected: at('limits.max_files') }), fixed)).toEqual([])
    expect(text(view(), fixed)).toContain('It can hold comments.')
  })

  it('opens a list and folds a group on o, from the keyboard too', () => {
    expect(openKey(view())).toBe('fold')
    expect(openKey(view({ selected: at('policies') }))).toBe('open')
    expect(openKey(view({ selected: at('policies'), folds: ['config:policies'] }))).toBe('fold')
    expect(openKey(view({ selected: at('limits.max_files') }))).toBeUndefined()
  })

  it('asks one field at a time, showing what was filled and the names to pick from', () => {
    const edit: ConfigEdit = { setting: 'policies', key: 'policies.+', hash: 'a', step: 2, values: { from: 'core', rule: 'may not use', targets: 'sh' } }
    const rows = paneLayout(pane(state(), view({ configEdit: edit })), 110, 70).body
    const drawn = rows.map(plainText).join('\n')
    expect(drawn).toContain('ADD TO POLICIES')
    expect(drawn).toContain('which part: core')
    expect(rows.flatMap(r => r.segments).find(s => s.field !== undefined)?.field).toMatchObject({ id: 'config-targets', value: 'sh' })
    expect(rows.flatMap(r => r.segments).flatMap(s => (s.press?.id.startsWith('config-pick:') ? [s.press.id] : []))).toEqual(['config-pick:shell'])
    // The list's own keys wait until this is answered.
    expect(keys(view({ selected: at('ignores'), configEdit: edit }))).toEqual([])
  })

  it('shows exactly what changes, whether a check gets less strict, and asks', () => {
    const edit: ConfigEdit = { setting: 'policies', key: 'policies.0', hash: 'a', step: 0, values: {}, value: null, change: { status: 'ok', executed: false, changed: true, hash: 'a', before: 'core may not use shell', after: null, looser: true, next_scan: false } }
    const drawn = text(view({ configEdit: edit }))
    expect(drawn).toContain('REMOVE FROM POLICIES?')
    expect(drawn).toMatch(/now +core may not use shell/)
    expect(drawn).toMatch(/after +gone/)
    expect(drawn).toContain('This makes a check less strict.')
    expect(drawn).toContain('It counts right away.')
    const saving = paneLayout(pane(state(), view({ configEdit: { ...edit, running: true } })), 110, 70).body.map(rawText).join('\n')
    expect(saving).toContain('Saving')
    expect(saving).not.toContain('yes, save it')
  })

  it('says a saved setting waits for a scan until one lands', () => {
    expect(text(view({ configDue: 's1' }))).toContain('A saved setting waits for the next scan.')
    expect(text(view({ configDue: 's0' }))).not.toContain('waits for the next scan')
  })

  it('says what it is doing, or why there is nothing to list', () => {
    expect(text(view(), null)).toContain('Reading the settings')
    expect(text(view(), state(null))).toContain('did not answer')
    expect(text(view(), state(parseConfig('{"status":"refused","reason":"max_files must be between 1 and 100000."}')))).toContain('The settings cannot be read: max_files must be')
    expect(text(view(), state(configAnswer({ exists: false })))).toContain('no knossos.json yet')
  })

  it('fits every width it is drawn at', () => {
    const v = view({ folds: ['config:policies', 'config:boundaries'], selected: 1 })
    for (const columns of [40, 60, 80, 100, 140]) for (const row of paneLayout(pane(state(), v), columns, 30).body) expect([...rawText(row)].length, `${columns}: ${rawText(row)}`).toBeLessThanOrEqual(columns)
  })
})

describe("knossos config's answers", () => {
  it('takes a whole one and nothing less', () => {
    expect(parseConfig(JSON.stringify(configAnswer()))).toEqual(configAnswer())
    expect(parseConfig(JSON.stringify({ ...configAnswer(), hash: undefined }))).toBeNull()
    expect(parseConfig(JSON.stringify({ ...configAnswer(), settings: [{ key: 'x' }] }))).toBeNull()
    expect(parseConfig('')).toBeNull()
    expect(parseConfigChange('{"status":"ok","executed":true}')).toBeNull()
    expect(parseConfigChange('{"status":"refused","reason":"no"}')).toEqual({ status: 'refused', reason: 'no' })
  })
})
