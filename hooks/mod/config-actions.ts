/**
 * What the Config tab's keys do: `m` changes the marked setting or entry, `n`
 * adds an entry to the marked list, `w` takes an entry out or puts a value
 * back to its default. The form asks one field at a time, then knossos says
 * what the change does without writing it, and `y` writes exactly that: the
 * hash of the file goes with both, so a file edited meanwhile is refused.
 */
import type { ConfigEdit, ConfigSetting, KnossosView } from '../../types'
import { canDo, configInput, markedLine } from '../lib/config-view'
import type { ConfigInput } from '../lib/config-view'
import { fieldsOf, filled, picked, settle, valueOf } from '../lib/config-form'
import type { Field } from '../lib/config-form'
import { parseConfigChange } from '../lib/config-envelopes'
import { focusField } from './field-actions'
import { request } from './loaders'
import { disable, say, wrapper } from './port'
import type { Port } from './port'
import { mod } from './state'

/** The wrapper bounds a config change at 15 s. */
const CONFIG_TIMEOUT_MS = 20_000

/** The tab as it is drawn now. */
async function shown(io: Port): Promise<{ input: ConfigInput; selected: number }> {
  const v = await io.state.view.read()
  return { input: configInput(await io.state.config.read(), v.folds ?? [], v.configEdit ?? null, false), selected: v.selected }
}

const put = (io: Port, edit: ConfigEdit | null): Promise<unknown> => io.state.view.update((v): KnossosView => ({ ...v, configEdit: edit }))

/** The setting a change is about, and the fields it asks. */
function formOf(input: ConfigInput, edit: ConfigEdit): { setting: ConfigSetting; fields: Field[] } | null {
  const settings = input.answer?.settings ?? []
  const setting = settings.find(s => s.key === edit.setting)
  return setting === undefined ? null : { setting, fields: fieldsOf(setting, settings) }
}

/** Puts the form up at the field its step names. */
async function open(io: Port, input: ConfigInput, edit: ConfigEdit): Promise<void> {
  await put(io, edit)
  const field = formOf(input, edit)?.fields[edit.step]
  if (field !== undefined) focusField(io, `config-${field.id}`)
}

/** `m`, or `o` on a value or an entry: the form with what holds now; a switch has only one other side, so what turning it does is shown at once. */
export async function changeMarked(io: Port): Promise<void> {
  const { input, selected } = await shown(io)
  const line = markedLine(input, selected)
  if (line === null || line.kind === 'group') return
  if (!canDo(input, selected).change) {
    const why = input.answer?.read_only ?? line.setting.read_only
    return why === null ? undefined : say(io, why, 'alert')
  }
  const s = line.setting
  const was = line.kind === 'entry' ? s.entries?.[line.at]?.value : undefined
  const base = { setting: s.key, hash: input.answer!.hash, step: 0, values: {}, ...(was === undefined ? {} : { was }) }
  if (s.type === 'boolean') return preview(io, { ...base, key: s.key, value: s.value === true ? 'false' : 'true' })
  const values = filled(s, line.kind === 'entry' ? was : s.value)
  if (values === null) return say(io, 'this rule does not fit the form; change it in the file itself', 'alert')
  await open(io, input, { ...base, key: line.kind === 'entry' ? `${s.key}.${line.at}` : s.key, values })
}

/** `n`: the form for one more entry of the marked list. */
export async function addToMarked(io: Port): Promise<void> {
  const { input, selected } = await shown(io)
  const line = markedLine(input, selected)
  if (line === null || line.kind === 'group' || !canDo(input, selected).add) return
  await open(io, input, { setting: line.setting.key, key: `${line.setting.key}.+`, hash: input.answer!.hash, step: 0, values: {} })
}

/** `w`: what taking the marked entry out, or the marked value back to its default, does. */
export async function removeMarked(io: Port): Promise<void> {
  const { input, selected } = await shown(io)
  const line = markedLine(input, selected)
  if (line === null || line.kind === 'group' || !canDo(input, selected).remove) return
  await preview(io, { setting: line.setting.key, key: line.kind === 'entry' ? `${line.setting.key}.${line.at}` : line.setting.key, hash: input.answer!.hash, step: 0, values: {}, value: null })
}

/** What is typed into the form's field `id`, kept at once. */
export async function typeConfig(io: Port, id: string, text: string): Promise<void> {
  await io.state.view.update((v): KnossosView => (v.configEdit === undefined || v.configEdit === null || v.configEdit.change !== undefined ? v : { ...v, configEdit: { ...v.configEdit, values: { ...v.configEdit.values, [id]: text } } }))
}

/** A name the field offers, pressed: taken; a field that takes one goes on, one that takes more waits for the next. */
export async function pickConfig(io: Port, name: string): Promise<void> {
  const { input } = await shown(io)
  const edit = input.edit
  const field = edit === null ? undefined : formOf(input, edit)?.fields[edit.step]
  if (edit === null || field === undefined) return
  const text = picked(field, edit.values[field.id] ?? '', name)
  if (field.many !== true) return submitConfig(io, field.id, text)
  await typeConfig(io, field.id, text)
  focusField(io, `config-${field.id}`)
}

/** Enter in the form's field: the next one, and after the last what the change does. */
export async function submitConfig(io: Port, id: string, text: string): Promise<void> {
  const { input } = await shown(io)
  const edit = input.edit
  const form = edit === null ? null : formOf(input, edit)
  const field = form?.fields[edit!.step]
  if (edit === null || form === null || field === undefined || field.id !== id || edit.change !== undefined) return
  const settled = settle(field, text)
  if ('wrong' in settled) {
    await typeConfig(io, id, text)
    return say(io, `✕ ${settled.wrong}`, 'alert')
  }
  const values = { ...edit.values, [id]: settled.value }
  const next = form.fields[edit.step + 1]
  if (next !== undefined) {
    await put(io, { ...edit, values, step: edit.step + 1 })
    return focusField(io, `config-${next.id}`)
  }
  await preview(io, { ...edit, values, value: valueOf(form.setting, values, edit.was) })
}

/** The wrapper's argv for a change: the hash of the file it was decided on, and `--execute` once it was confirmed. */
export const configArgs = (edit: ConfigEdit, execute: boolean): string[] => [
  ...(edit.value === null || edit.value === undefined ? [`--unset=${edit.key}`] : [`--set=${edit.key}`, `--value=${edit.value}`]),
  `--expect=${edit.hash}`,
  ...(execute ? ['--execute'] : []),
]

/** Asks knossos what the change does, on a timer, never inside the press: the card says so at once. */
async function preview(io: Port, edit: ConfigEdit): Promise<void> {
  await put(io, edit)
  io.clock.after(0, () => void ask(io, edit, false).catch(() => undefined))
}

/** `y`: the change is written on a timer; a second press while it is does nothing. */
export async function confirmConfig(io: Port): Promise<void> {
  let taken: ConfigEdit | null = null
  await io.state.view.update((v): KnossosView => {
    const edit = v.configEdit ?? null
    if (edit === null || edit.change === undefined || edit.running === true) return v
    taken = edit
    return { ...v, configEdit: { ...edit, running: true } }
  })
  if (taken === null) return
  const edit: ConfigEdit = taken
  io.clock.after(0, () => void ask(io, edit, true).catch(() => undefined))
}

/** Runs the change, dry or for real, and says how it went. */
async function ask(io: Port, edit: ConfigEdit, execute: boolean): Promise<void> {
  const dashboard = await io.state.dashboard.read()
  const done = parseConfigChange(await wrapper(io, 'config', configArgs(edit, execute), CONFIG_TIMEOUT_MS, dashboard?.project_root ?? undefined))
  if (done?.status === 'no-binary') return disable(io)
  const before = (await io.state.view.read()).configEdit ?? null
  // Cancelled, or another change begun, while knossos looked: what it says is about nothing on show.
  if (!execute && (before === null || before.key !== edit.key || before.value !== edit.value || before.change !== undefined)) return
  if (done?.status !== 'ok') {
    const stale = done?.reason?.includes('changed since') === true
    // The filled form stays to be put right; a change with no form has nothing to keep, and one of a file that changed is about what is no longer there.
    if (execute || stale || Object.keys(edit.values).length === 0) await put(io, null)
    else await open(io, (await shown(io)).input, { setting: edit.setting, key: edit.key, hash: edit.hash, step: edit.step, values: edit.values, ...(edit.was === undefined ? {} : { was: edit.was }) })
    if (execute || stale) await reread(io)
    return say(io, `✕ ${done?.reason ?? 'knossos said nothing'}`, 'alert')
  }
  if (!execute) {
    if (done.changed !== true) return void (await put(io, null), say(io, 'that is what it holds already', 'ok'))
    return void (await put(io, { ...edit, change: done }))
  }
  await io.state.view.update((v): KnossosView => ({ ...v, configEdit: null, ...(done.next_scan === true ? { configDue: dashboard?.snapshot_id ?? null } : {}) }))
  await reread(io)
  await say(io, done.next_scan === true ? `✓ saved ${edit.setting}; it counts from the next scan` : `✓ saved ${edit.setting}`, 'ok')
}

/** Reads the settings again: what the pane holds is no longer what the file says. */
async function reread(io: Port): Promise<void> {
  mod.config.version += 1
  await request(io, 'config')
}
