/**
 * What the Config tab asks for when an entry of a list is added or changed:
 * the fields of each list, one after the other, what an existing entry fills
 * them with, and the entry they make. Pure.
 *
 * Knossos checks the whole file before it writes it, so this only holds back
 * what the person can put right in the field: something left empty, or a
 * boundary that does not exist.
 */
import type { ConfigSetting } from '../../types'

/** One field of a form: what it asks, how it hints at an answer, and what it offers to pick from. */
export type Field = { id: string; asks: string; hint: string; optional?: true; picks?: string[]; many?: true }

/** A rule's two directions, as the person picks them and as the file names them. */
const RULES: Record<string, 'deny_targets' | 'allow_targets'> = { 'may not use': 'deny_targets', 'may only use': 'allow_targets' }

/** The names a rule may give beside the project's own boundaries. */
const OUTSIDE = ['@unassigned', '@external']

/** The framework hints knossos takes. */
export const FRAMEWORKS = ['laravel', 'livewire', 'symfony', 'django', 'fastapi', 'flask', 'nextjs', 'nestjs', 'react', 'vue', 'axum', 'actix', 'rocket']

const REASON: Field = { id: 'reason', asks: 'why', hint: 'why this is fine, for whoever reads it later' }
const WHERE: Field = { id: 'path', asks: 'only in', hint: 'a folder or file; empty for everywhere', optional: true }

/** An entry of a list of objects, as knossos sent it. */
type Entry = Record<string, unknown>
const entryIn = (value: unknown): Entry => (typeof value === 'object' && value !== null ? (value as Entry) : typeof value === 'string' ? { component: value } : {})
const text = (value: unknown): string => (typeof value === 'string' ? value : '')
const names = (value: unknown): string[] => (Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : [])

/** The boundaries a rule can name: the project's own, those its rules already name, and the two outside them. */
export function boundaryNames(settings: ConfigSetting[]): string[] {
  const entries = (key: string): Entry[] => (settings.find(s => s.key === key)?.entries ?? []).map(e => entryIn(e.value))
  const ruled = entries('policies').flatMap(p => [text(p.from_boundary), ...names(p.deny_targets), ...names(p.allow_targets)])
  return [...new Set([...entries('boundaries').map(b => text(b.name)), ...ruled, ...OUTSIDE])].filter(n => n !== '')
}

/** The fields a change to `setting` asks, in order: one for a value, a list's own for an entry. */
export function fieldsOf(setting: ConfigSetting, settings: ConfigSetting[]): Field[] {
  switch (setting.key) {
    case 'boundaries':
      return [
        { id: 'name', asks: 'name', hint: 'what the rules call it' },
        { id: 'place', asks: 'place', hint: 'a folder like src/Query, or a PHP namespace ending in \\' },
      ]
    case 'policies':
      return [
        { id: 'from', asks: 'which part', hint: 'a boundary', picks: boundaryNames(settings).filter(n => !OUTSIDE.includes(n)) },
        { id: 'rule', asks: 'rule', hint: 'may not use, or may only use', picks: Object.keys(RULES) },
        { id: 'targets', asks: 'which others', hint: 'boundaries, with a comma between', picks: boundaryNames(settings).filter(n => !n.includes(',')), many: true },
      ]
    case 'diagnostic_suppressions':
      return [{ id: 'code', asks: 'code', hint: 'the code it is reported with, like TS5101' }, WHERE, REASON]
    case 'test_finding_suppressions':
      return [{ id: 'rule', asks: 'finding', hint: 'the rule it is reported with, like GHOST_MEMBER' }, WHERE, REASON]
    case 'god_class_suppressions':
      return [{ id: 'component', asks: 'class', hint: 'its full name; a * at the end takes all that start so' }, REASON]
    case 'dead_code_suppressions':
      return [{ id: 'component', asks: 'component', hint: 'its full name; a * at the end takes all that start so' }, REASON]
    case 'frameworks':
      return [{ id: 'value', asks: 'framework', hint: 'one of those below', picks: FRAMEWORKS }]
    case 'ignores':
      return [{ id: 'value', asks: 'pattern', hint: 'a file or folder, like docs/generated' }]
    default:
      return [{ id: 'value', asks: 'new value', hint: rangeOf(setting) }]
  }
}

/** The bounds of a number, as a hint: `1 to 100000`. */
export const rangeOf = (s: ConfigSetting): string => (typeof s.minimum === 'number' && typeof s.maximum === 'number' ? `${s.minimum} to ${s.maximum}` : '')

/** What an existing entry fills the fields with; null for a rule that both forbids and allows, which these fields cannot show whole. */
export function filled(setting: ConfigSetting, value: unknown): Record<string, string> | null {
  if (setting.type !== 'objects') return { value: value === null || value === undefined ? '' : String(value) }
  const e = entryIn(value)
  if (setting.key === 'boundaries') {
    const namespace = text(e.namespace_prefix)
    return { name: text(e.name), place: namespace === '' ? text(e.path_prefix) : namespace.endsWith('\\') ? namespace : `${namespace}\\` }
  }
  if (setting.key === 'policies') {
    if (e.deny_targets !== undefined && e.allow_targets !== undefined) return null
    // The field keeps its names apart with commas, so it cannot hold one that has one.
    if ([...names(e.deny_targets), ...names(e.allow_targets)].some(n => n.includes(','))) return null
    const rule = e.allow_targets === undefined ? 'may not use' : 'may only use'
    return { from: text(e.from_boundary), rule, targets: names(e[RULES[rule]!]).join(', ') }
  }
  return Object.fromEntries(['code', 'rule', 'component', 'path', 'reason'].map(k => [k, text(e[k])]))
}

/** The part of `typed` being typed: with several, what follows the last comma. */
const lastPart = (field: Field, typed: string): string => (field.many === true ? typed.slice(typed.lastIndexOf(',') + 1) : typed).trim()

/** What the field offers for what is typed so far: the names that hold it, those that start with it first; none already named. */
export function offers(field: Field, typed: string): string[] {
  if (field.picks === undefined) return []
  const part = lastPart(field, typed).toLowerCase()
  const taken = field.many === true ? typed.split(',').slice(0, -1).map(t => t.trim()) : []
  const held = field.picks.filter(p => !taken.includes(p) && p.toLowerCase().includes(part))
  // A name typed whole needs no list of longer ones to choose from.
  if (field.picks.some(p => p.toLowerCase() === part)) return []
  return [...held.filter(p => p.toLowerCase().startsWith(part)), ...held.filter(p => !p.toLowerCase().startsWith(part))]
}

/** `typed` with `pick` in place of the part being typed; with several, ready for the next one. */
export function picked(field: Field, typed: string, pick: string): string {
  return field.many === true ? [...typed.split(',').slice(0, -1).map(t => t.trim()), pick].join(', ') + ', ' : pick
}

/** What Enter keeps of what was typed into `field`: names completed from what it offers, or why it cannot be kept. */
export function settle(field: Field, typed: string): { value: string } | { wrong: string } {
  const parts = (field.many === true ? typed.split(',') : [typed]).map(t => t.trim()).filter(t => t !== '')
  if (parts.length === 0) return field.optional === true ? { value: '' } : { wrong: `${field.asks}: fill this in first` }
  if (field.picks === undefined) return { value: parts.join(', ') }
  const known = field.picks
  const settled: string[] = []
  for (const part of parts) {
    const name = known.find(k => k === part) ?? known.find(k => k.toLowerCase() === part.toLowerCase()) ?? known.find(k => k.toLowerCase().startsWith(part.toLowerCase())) ?? offers({ ...field, many: undefined } as Field, part)[0]
    if (name === undefined) return { wrong: `there is no ${part} to pick` }
    if (!settled.includes(name)) settled.push(name)
  }
  return { value: settled.join(', ') }
}

/** An id for a new rule, said the way the rule reads and not yet taken. */
function idFor(values: Record<string, string>, taken: string[]): string {
  const slug = (s: string): string => s.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
  const base = slug(`${values.from ?? ''} ${values.rule ?? ''} ${(values.targets ?? '').split(',')[0] ?? ''}`)
  for (let n = 1; ; n++) {
    const id = n === 1 ? base : `${base}-${n}`
    if (!taken.includes(id)) return id
  }
}

/** The `--value` the filled fields make: the plain text of a value, or an entry as JSON, what the fields do not show kept from `before`. */
export function valueOf(setting: ConfigSetting, values: Record<string, string>, before?: unknown): string {
  if (setting.type !== 'objects') return values.value ?? ''
  const old = { ...entryIn(before) }
  if (setting.key === 'boundaries') {
    delete old.path_prefix
    delete old.namespace_prefix
    const place = values.place ?? ''
    return JSON.stringify({ ...old, name: values.name, ...(place.includes('\\') && !place.includes('/') ? { namespace_prefix: place.replace(/\\+$/, '') } : { path_prefix: place }) })
  }
  if (setting.key === 'policies') {
    const { id, edge_kinds, ...rest } = old
    delete rest.deny_targets
    delete rest.allow_targets
    const targets = (values.targets ?? '').split(',').map(t => t.trim()).filter(t => t !== '')
    const taken = (setting.entries ?? []).map(e => text(entryIn(e.value).id))
    return JSON.stringify({ id: text(id) === '' ? idFor(values, taken) : id, ...rest, from_boundary: values.from, [RULES[values.rule ?? ''] ?? 'deny_targets']: targets, ...(edge_kinds === undefined ? {} : { edge_kinds }) })
  }
  const kept = { ...old }
  for (const [key, value] of Object.entries(values)) {
    if (value === '') delete kept[key]
    else kept[key] = value
  }
  return JSON.stringify(kept)
}
