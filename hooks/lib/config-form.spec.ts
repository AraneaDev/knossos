import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import type { ConfigSetting } from '../../types'
import { boundaryNames, fieldsOf, filled, FRAMEWORKS, offers, picked, settle, valueOf } from './config-form'

const setting = (key: string, entries: unknown[], over: Partial<ConfigSetting> = {}): ConfigSetting => ({ key, group: 'rules', type: 'objects', about: 'x.', set: true, next_scan: false, read_only: null, entries: entries.map(value => ({ text: '', value })), ...over })
const boundaries = setting('boundaries', [{ name: 'core', path_prefix: 'src' }, { name: 'ns:Query', path_prefix: 'src/Query' }, { name: 'ns:Quality', namespace_prefix: 'App\\Quality' }])
const policies = setting('policies', [{ id: 'core-may-not-use-shell', from_boundary: 'core', deny_targets: ['shell'], edge_kinds: ['calls'] }, { id: 'both', from_boundary: 'core', deny_targets: ['a'], allow_targets: ['b'] }])
const all = [boundaries, policies]

describe('the form of a rule', () => {
  const [from, rule, targets] = fieldsOf(policies, all)

  it('picks from the boundaries there are, and those the rules already name', () => {
    expect(boundaryNames(all)).toEqual(['core', 'ns:Query', 'ns:Quality', 'shell', 'a', 'b', '@unassigned', '@external'])
    // A rule is about a part of the project itself.
    expect(from!.picks).not.toContain('@external')
    expect(targets!.picks).toContain('@external')
  })

  it('offers the names that hold what is typed, those that start with it first, and nothing once a name is whole', () => {
    expect(offers(from!, 'ns:q')).toEqual(['ns:Query', 'ns:Quality'])
    expect(offers(from!, 'Core')).toEqual([])
    expect(offers(targets!, 'core, qu')).toEqual(['ns:Query', 'ns:Quality'])
    expect(offers(targets!, 'core, ')).not.toContain('core')
  })

  it('takes a pick in place of what was being typed', () => {
    expect(picked(from!, 'ns:q', 'ns:Query')).toBe('ns:Query')
    expect(picked(targets!, 'core, qu', 'ns:Query')).toBe('core, ns:Query, ')
  })

  it('completes a name on Enter, and says which one there is none of', () => {
    expect(settle(targets!, 'core, ns:que, core, ')).toEqual({ value: 'core, ns:Query' })
    expect(settle(targets!, 'core, nowhere')).toEqual({ wrong: 'there is no nowhere to pick' })
    expect(settle(rule!, 'may o')).toEqual({ value: 'may only use' })
    expect(settle(from!, ' ')).toEqual({ wrong: 'which part: fill this in first' })
  })

  it('makes a rule with an id of its own, not one that is taken', () => {
    expect(JSON.parse(valueOf(policies, { from: 'ns:Query', rule: 'may only use', targets: 'core, shell' }))).toEqual({ id: 'ns-query-may-only-use-core', from_boundary: 'ns:Query', allow_targets: ['core', 'shell'] })
    expect(JSON.parse(valueOf(policies, { from: 'core', rule: 'may not use', targets: 'shell' })).id).toBe('core-may-not-use-shell-2')
  })

  it('fills in an existing rule and keeps what the form does not show', () => {
    const before = policies.entries![0]!.value
    const values = filled(policies, before)!
    expect(values).toEqual({ from: 'core', rule: 'may not use', targets: 'shell' })
    expect(JSON.parse(valueOf(policies, { ...values, targets: 'shell, ns:Query' }, before))).toEqual({ id: 'core-may-not-use-shell', from_boundary: 'core', deny_targets: ['shell', 'ns:Query'], edge_kinds: ['calls'] })
    // A name with a comma in it cannot stand in a field that parts names with commas.
    expect(filled(policies, { from_boundary: 'core', deny_targets: ['Web, API'] })).toBeNull()
    // One that forbids and allows at once does not fit these fields.
    expect(filled(policies, policies.entries![1]!.value)).toBeNull()
  })
})

describe('the other forms', () => {
  it('reads a place ending in a backslash as a namespace, and any other as a folder', () => {
    expect(filled(boundaries, boundaries.entries![2]!.value)).toEqual({ name: 'ns:Quality', place: 'App\\Quality\\' })
    expect(JSON.parse(valueOf(boundaries, { name: 'x', place: 'App\\' }, boundaries.entries![0]!.value))).toEqual({ name: 'x', namespace_prefix: 'App' })
    expect(JSON.parse(valueOf(boundaries, { name: 'x', place: 'App\\Query' }))).toEqual({ name: 'x', namespace_prefix: 'App\\Query' })
    expect(JSON.parse(valueOf(boundaries, { name: 'x', place: 'lib' }))).toEqual({ name: 'x', path_prefix: 'lib' })
  })

  it('asks every suppression with a reason field for one, and leaves an empty place out', () => {
    for (const key of ['diagnostic_suppressions', 'test_finding_suppressions', 'god_class_suppressions', 'dead_code_suppressions']) {
      const reason = fieldsOf(setting(key, []), all).at(-1)!
      expect(reason.id, key).toBe('reason')
      expect(settle(reason, ''), key).toHaveProperty('wrong')
    }
    const s = setting('diagnostic_suppressions', [{ code: 'TS1', path: 'a/*', reason: 'old' }])
    expect(settle(fieldsOf(s, all)[1]!, '')).toEqual({ value: '' })
    expect(JSON.parse(valueOf(s, { ...filled(s, s.entries![0]!.value)!, path: '', reason: 'new' }, s.entries![0]!.value))).toEqual({ code: 'TS1', reason: 'new' })
  })

  it('gives a dead-code suppression that is only a name its reason', () => {
    const s = setting('dead_code_suppressions', ['App\\Old*', { component: 'App\\Plugin', reason: 'by name' }])
    expect(filled(s, 'App\\Old*')).toMatchObject({ component: 'App\\Old*', reason: '' })
    expect(JSON.parse(valueOf(s, { component: 'App\\Old*', reason: 'unused on purpose' }, 'App\\Old*'))).toEqual({ component: 'App\\Old*', reason: 'unused on purpose' })
    expect(filled(s, s.entries![1]!.value)).toMatchObject({ component: 'App\\Plugin', reason: 'by name' })
  })

  it('asks a value with its bounds, and gives it back as it was typed', () => {
    const files = setting('limits.max_files', [], { type: 'integer', entries: undefined, minimum: 1, maximum: 100, value: 7 } as Partial<ConfigSetting>)
    expect(fieldsOf(files, all)).toEqual([{ id: 'value', asks: 'new value', hint: '1 to 100' }])
    expect(filled(files, 7)).toEqual({ value: '7' })
    expect(valueOf(files, { value: '8' })).toBe('8')
  })

  it('offers the frameworks knossos takes', () => {
    const loader = readFileSync(new URL('../../src/Configuration/ProjectConfigurationLoader.php', import.meta.url), 'utf8')
    const listed = /const FRAMEWORKS = \[(.*?)\];/.exec(loader)![1]!.split(', ').map(f => f.replace(/'/g, ''))
    expect(FRAMEWORKS).toEqual(listed)
  })
})
