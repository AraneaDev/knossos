/**
 * The Config tab: every setting of `knossos.json` under its group, with what
 * holds now and whether the project set it, and the change under way.
 *
 * Pure. The list is a tree: a group, its settings, and under a setting that
 * is a list, once `o` opened it, its entries, a rule as the sentence it
 * says. Under it the marked line is explained; over it, while something is
 * being changed, stands the card that asks for it and shows what the change
 * does before anything is written.
 */
import type { Config, ConfigEdit, ConfigSetting, ConfigState } from '../../types'
import { moreRows, noteOf, shownOf, windowOf } from './cards'
import type { Arrangement, Block, Section } from './cards'
import { fieldsOf, offers, rangeOf } from './config-form'
import type { Field } from './config-form'
import { mark, SEVERITY } from './marks'
import { busy } from './motion'
import { NO_HUES, STATUS_COLOURS } from './palette'
import type { Hues } from './palette'
import { button } from './rows'
import { apart, bodyLine, bodyRow, bodyText, labelledRows, NEST } from './spacing'
import type { Fact } from './spacing'
import { cells, fit, grouped, plural, spaces, wrapWords } from './text'
import type { Row, Segment } from './types'
import { entryRow, entrySpec } from './views'
import type { Entry, Openable } from './views'

/** A line the marker walks: a group, a setting, or one entry of a list. */
export type ConfigLine =
  | { kind: 'group'; id: string; title: string; open: boolean; fold: string; count: number }
  | { kind: 'setting'; setting: ConfigSetting; open: boolean; fold: string | null }
  | { kind: 'entry'; setting: ConfigSetting; at: number; text: string }

/** The Config tab's view of the answer. */
export type ConfigInput = {
  /** What to say instead of the list, or null when there is one. */
  said: string | null
  warn: boolean
  loading: boolean
  answer: Config | null
  walk: ConfigLine[]
  edit: ConfigEdit | null
  /** Whether a saved setting still waits for the next scan. */
  due: boolean
}

/** A group is open until the person folds it; a list is folded until the person opens it. */
function walkOf(answer: Config, folds: string[]): ConfigLine[] {
  return Object.entries(answer.groups).flatMap(([id, title]): ConfigLine[] => {
    const settings = answer.settings.filter(s => s.group === id)
    const shut = `config-shut:${id}`
    const open = !folds.includes(shut)
    const head: ConfigLine = { kind: 'group', id, title, open, fold: shut, count: settings.filter(s => s.set).length }
    if (!open) return [head]
    return [
      head,
      ...settings.flatMap((setting): ConfigLine[] => {
        const entries = setting.entries ?? []
        const fold = entries.length === 0 ? null : `config:${setting.key}`
        const listed = fold !== null && folds.includes(fold)
        return [{ kind: 'setting', setting, open: listed, fold }, ...(listed ? entries.map((e, at): ConfigLine => ({ kind: 'entry', setting, at, text: e.text })) : [])]
      }),
    ]
  })
}

/** The tab's view of the stored answer, with the groups folded and the change under way as the view holds them. */
export function configInput(state: ConfigState | null, folds: string[], edit: ConfigEdit | null, due: boolean): ConfigInput {
  const base = { warn: false, loading: false, answer: null, walk: [], edit: null, due: false }
  const answer = state?.answer ?? null
  if (answer === null) {
    return state === null || state.phase === 'loading' ? { ...base, said: busy('Reading the settings…'), loading: true } : { ...base, said: 'knossos did not answer; open the tab again to ask once more.', warn: true }
  }
  if (answer.status !== 'ok') return { ...base, said: `The settings cannot be read: ${answer.reason ?? 'knossos did not say why'}`, warn: true }
  return { said: null, warn: false, loading: state?.phase === 'loading', answer, walk: walkOf(answer, folds), edit, due }
}

/** The line the marker stands on, or null with nothing listed. */
export const markedLine = (input: ConfigInput, selected: number): ConfigLine | null => input.walk[Math.min(Math.max(0, selected), input.walk.length - 1)] ?? null

/** The rows the tab walks: `o` folds a group or a list, and starts a change on anything else. */
export const configList = (input: ConfigInput): Openable[] =>
  input.walk.map((line): Openable => {
    if (line.kind === 'group') return { name: line.title, canonical: line.title, inert: true, fold: line.fold }
    if (line.kind === 'entry') return { name: line.text, canonical: line.text, inert: true, change: true, ask: askAbout(line.setting) }
    return { name: line.setting.key, canonical: line.setting.key, inert: true, ask: askAbout(line.setting), ...(line.fold === null ? { change: true as const } : { fold: line.fold }) }
  })

const askAbout = (s: ConfigSetting): string => `What does the Knossos setting ${s.key} in knossos.json do for this project, and is its current value a good one?`

/** Whether the setting holds entries rather than one value. */
export const isList = (s: ConfigSetting): boolean => s.entries !== undefined

/** What the marked line lets the person do: add an entry, change it, take it out (an entry, or a value back to its default). */
export function canDo(input: ConfigInput, selected: number): { add: boolean; change: boolean; remove: boolean } {
  const line = markedLine(input, selected)
  const none = { add: false, change: false, remove: false }
  if (line === null || line.kind === 'group' || input.answer === null || input.answer.read_only !== null || line.setting.read_only !== null) return none
  if (line.kind === 'entry') return { add: true, change: true, remove: true }
  return isList(line.setting) ? { add: true, change: false, remove: false } : { add: false, change: true, remove: line.setting.set }
}

/** A value as a person reads it: `on`, `2,000,000 bytes`, or in words what holds without one. */
export function valueText(s: ConfigSetting, value: number | boolean | null | undefined): string {
  if (typeof value === 'boolean') return value ? 'on' : 'off'
  if (typeof value === 'number') return `${grouped(value)}${s.unit === undefined || s.unit === '' ? '' : ` ${s.unit}`}`
  return s.unset === undefined || s.unset === '' ? 'nothing' : s.unset
}

/** What a setting holds, for its line. */
const holds = (s: ConfigSetting): string => (s.entries === undefined ? valueText(s, s.value) : s.entries.length === 0 ? 'none' : grouped(s.entries.length))

/** A setting's name in its group: what follows the last dot, or the whole key where the group does not say what it belongs to. */
const nameOf = (s: ConfigSetting): string => (s.group === 'other' ? s.key : s.key.slice(s.key.lastIndexOf('.') + 1))

const foldMark = (open: boolean): Segment => ({ text: open ? '▾' : '▸', dim: true })

/** The columns the settings line up in: the longest name, and the longest value. */
type Widths = { name: number; value: number }

/** One line of the tree as a row; what the project set stands out from what is a default. */
function lineEntry(line: ConfigLine, at: number, selected: number, widths: Widths): Entry {
  const base = { selected: at === selected, place: '' }
  if (line.kind === 'group') {
    const count = line.count === 0 ? '' : `${spaces(NEST)}${grouped(line.count)} set here`
    return { ...base, mark: foldMark(line.open), need: cells(line.title + count), main: () => [button(`row:${at}`, line.title), { text: count, dim: true }] }
  }
  if (line.kind === 'entry') {
    return { ...base, need: 2 * NEST + cells(line.text), main: width => [{ text: spaces(2 * NEST) }, button(`row:${at}`, fit(line.text, Math.max(1, width - 2 * NEST)))] }
  }
  const s = line.setting
  const fold: Segment = line.fold === null ? { text: ' ' } : foldMark(line.open)
  return {
    ...base,
    need: 3 * NEST + widths.name + widths.value + cells('set here'),
    main: width => {
      const room = Math.max(1, Math.min(widths.name, width - NEST - 6))
      const name = fit(nameOf(s), room)
      const left = Math.max(0, width - 2 * NEST - room)
      const value = fit(holds(s), left)
      const state = s.set ? 'set here' : 'default'
      const gap = widths.value - cells(value) + NEST
      return [
        fold,
        { text: ' ' },
        button(`row:${at}`, name),
        { text: spaces(room - cells(name) + NEST) },
        { text: value, dim: !s.set },
        ...(isList(s) || cells(value) + gap + cells(state) > left ? [] : [{ text: spaces(gap) }, { text: state, dim: !s.set }]),
      ]
    },
  }
}

/** A labelled line of words, wrapped under its label. */
const words = (key: string, label: string, text: string, tone?: string): Fact => ({ key, label, numbered: true, lines: width => wrapWords(text, width).map((part): Segment[] => [{ text: part, ...(tone === undefined ? {} : { color: tone }) }]) })

/** Whether a change is about one entry of a list, not a value. */
const isEntry = (edit: ConfigEdit): boolean => /\.(\d+|\+)$/.test(edit.key)

/** Where a change counts from, in words. */
const countsFrom = (nextScan: boolean): string => (nextScan ? 'from the next scan' : 'right away')

/** The marked line explained, under the list. */
function detailSection(line: ConfigLine, input: ConfigInput, columns: number): Section | null {
  if (line.kind === 'group') return null
  const s = line.setting
  const fixed = input.answer?.read_only ?? s.read_only
  const facts = [
    words('config-detail-about', 'what', s.about),
    ...(line.kind === 'entry' ? [words('config-detail-entry', 'entry', line.text)] : isList(s) ? [] : [words('config-detail-value', 'now', `${valueText(s, s.value)}${s.set ? `, set by this project; without it ${valueText(s, s.default)}` : ', the default'}`)]),
    ...(rangeOf(s) === '' ? [] : [words('config-detail-range', 'takes', `${grouped(s.minimum ?? 0)} to ${grouped(s.maximum ?? 0)}`)]),
    words('config-detail-counts', 'counts', countsFrom(s.next_scan)),
    ...(fixed === null ? [] : [words('config-detail-fixed', 'change', fixed, STATUS_COLOURS.warn)]),
  ]
  return { key: 'config-detail', named: true, title: s.key, note: noteOf(line.kind === 'entry' ? `entry ${line.at + 1}` : ''), body: labelledRows(facts, columns) }
}

/** The most names a field offers at once; typing on narrows them. */
const OFFERED = 8

/** The field being filled, what was filled before it, and what it offers. */
function fieldRows(edit: ConfigEdit, fields: Field[], columns: number): Row[] {
  const rows: Row[] = []
  fields.slice(0, edit.step).forEach((f, i) => rows.push(...bodyText(`config-had-${i}`, `${f.asks}: ${(edit.values[f.id] ?? '') === '' ? 'everywhere' : edit.values[f.id]}`, columns, { dim: true })))
  const field = fields[edit.step]
  if (field === undefined) return rows
  const typed = edit.values[field.id] ?? ''
  rows.push(bodyRow('config-field', [{ text: `${field.asks}: `, color: STATUS_COLOURS.warn }, { text: typed, field: { id: `config-${field.id}`, value: typed, placeholder: field.hint } }]))
  // The field's own placeholder says it while it is empty.
  if (typed !== '' && field.hint !== '') rows.push(...bodyText('config-hint', field.hint, columns, { dim: true }))
  const offered = offers(field, typed)
  offered.slice(0, OFFERED).forEach((name, i) => rows.push(bodyRow(`config-pick-${i}`, [{ text: spaces(NEST) }, button(`config-pick:${name}`, fit(name, Math.max(1, columns - 2 * NEST)))])))
  if (offered.length > OFFERED) rows.push(bodyLine('config-pick-more', `${grouped(offered.length - OFFERED)} more: type part of a name`, columns))
  const last = edit.step === fields.length - 1
  rows.push(bodyRow('config-keys', [button('config-no', 'cancel', 'x'), apart(), { text: last ? 'Enter shows what changes' : 'Enter goes on to the next', dim: true }]))
  return rows
}

/** What the change does, and y or n. */
function changeRows(edit: ConfigEdit, columns: number): Row[] {
  const change = edit.change!
  const warn = { color: STATUS_COLOURS.warn }
  return [
    ...labelledRows([...(change.before === null || change.before === undefined ? [] : [words('config-before', 'now', change.before)]), words('config-after', 'after', change.after ?? (isEntry(edit) ? 'gone' : 'not set'))], columns),
    ...(change.looser === true ? bodyText('config-looser', 'This makes a check less strict.', columns, warn, mark(SEVERITY.warn)) : []),
    ...(change.creates === true ? bodyText('config-creates', 'The project has no knossos.json yet; this makes one.', columns, { dim: true }) : []),
    ...bodyText('config-counts', `It counts ${countsFrom(change.next_scan === true)}.`, columns, { dim: true }),
    edit.running === true ? bodyLine('config-keys', busy('Saving…'), columns) : bodyRow('config-keys', [button('config-yes', 'yes, save it', 'y'), apart(), button('config-no', 'no', 'n')]),
  ]
}

/** What the card over the list is about. */
const editTitle = (edit: ConfigEdit): string => (edit.value === null ? (isEntry(edit) ? `Remove from ${edit.setting}?` : `${edit.setting} back to its default?`) : edit.key.endsWith('.+') ? `Add to ${edit.setting}` : `Change ${edit.setting}`)

/** The change under way, over the list. */
function editSection(edit: ConfigEdit, input: ConfigInput, columns: number): Section {
  const settings = input.answer?.settings ?? []
  const setting = settings.find(s => s.key === edit.setting)
  const body = edit.change !== undefined ? changeRows(edit, columns) : setting === undefined || edit.value !== undefined ? [bodyRow('config-keys', [{ text: busy('Looking at what changes…'), dim: true }, apart(), button('config-no', 'cancel', 'x')])] : fieldRows(edit, fieldsOf(setting, settings), columns)
  return { key: 'config-edit', title: editTitle(edit), body }
}

/** The fewest rows the list shows, however short the pane. */
const LIST_MIN = 5

/** The Config tab: the change under way when there is one, the list, and the marked line explained. */
export function configArrangement(input: ConfigInput, selected: number, hues: Hues = NO_HUES): Arrangement {
  const walk = input.walk
  const list: Block = {
    key: 'config',
    grow: { length: walk.length, min: LIST_MIN },
    make: (columns, limit, scrolled) => {
      const title = 'Config'
      const answer = input.answer
      if (input.said !== null || answer === null) return { key: 'config', title, body: bodyText('config-said', input.said ?? '', columns, input.warn ? { color: STATUS_COLOURS.warn } : { dim: true }, input.warn ? mark(SEVERITY.warn) : undefined) }
      const changed = answer.settings.filter(s => s.set).length
      const head: Row[] = [
        ...(input.due ? [bodyRow('config-due', [{ text: 'A saved setting waits for the next scan. ', color: STATUS_COLOURS.warn }, button('config-scan', 'scan now')])] : []),
        ...(answer.read_only === null ? [] : bodyText('config-fixed', answer.read_only, columns, { color: STATUS_COLOURS.warn }, mark(SEVERITY.warn))),
      ]
      const widths = { name: Math.max(0, ...answer.settings.map(s => cells(nameOf(s)))), value: Math.max(0, ...answer.settings.map(s => cells(holds(s)))) }
      const entries = walk.map((line, i) => lineEntry(line, i, selected, widths))
      const spec = entrySpec(columns, entries, hues)
      const window = windowOf(walk.length, Math.max(1, limit), selected, scrolled)
      const body = [...head, ...entries.slice(window.start, window.end).map((entry, i) => entryRow(`config-${window.start + i}`, entry, spec, hues)), ...moreRows('config-window', window, walk.length, columns, 0)]
      return { key: 'config', listed: true, title, note: noteOf(answer.exists ? `${answer.file} · ${plural(changed, 'setting', 'settings')} set here` : 'no knossos.json yet · all defaults'), body, window: shownOf(window, walk.length) }
    },
  }
  if (input.said !== null) return { left: [list] }
  const edit = input.edit
  const over: Block[] = edit === null ? [] : [{ key: 'config-edit', make: columns => editSection(edit, input, columns) }]
  const line = markedLine(input, selected)
  const under: Block[] = line === null || line.kind === 'group' || edit !== null ? [] : [{ key: 'config-detail', make: columns => detailSection(line, input, columns)! }]
  return { left: [...over, list, ...under] }
}
