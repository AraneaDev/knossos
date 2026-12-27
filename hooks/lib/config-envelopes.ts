/** What `knossos config` answers the pane, checked before the Config tab draws it. */
import type { Config, ConfigChange } from '../../types'
import { parse } from './envelopes'

const CONFIG = new Set(['ok', 'refused', 'error', 'no-binary'])

/** Whether `s` is a setting as `knossos config` lists it: named, explained, and with entries only as sentences. */
function isSetting(s: unknown): boolean {
  const setting = s as Record<string, unknown> | null
  if (typeof setting !== 'object' || setting === null || !['key', 'group', 'type', 'about'].every(k => typeof setting[k] === 'string')) return false
  return setting.entries === undefined || (Array.isArray(setting.entries) && setting.entries.every(e => typeof (e as { text?: unknown } | null)?.text === 'string'))
}

/** `config`'s answer from the wrapper's stdout: every setting; null for silence or anything unexpected. */
export function parseConfig(stdout: string): Config | null {
  const parsed = parse(stdout, CONFIG, ['settings'], ['groups']) as Config | null
  if (parsed === null || parsed.status !== 'ok') return parsed === null ? null : { ...parsed, groups: {}, settings: [] }
  if (typeof parsed.hash !== 'string' || !parsed.settings.every(isSetting)) return null
  return { ...parsed, read_only: parsed.read_only ?? null, settings: parsed.settings.map(s => ({ ...s, read_only: s.read_only ?? null })) }
}

/** What a change to a setting does, or did, from the wrapper's stdout; null for silence or anything unexpected. */
export function parseConfigChange(stdout: string): ConfigChange | null {
  const parsed = parse(stdout, CONFIG, [], []) as ConfigChange | null
  if (parsed === null || parsed.status !== 'ok') return parsed
  return typeof parsed.executed === 'boolean' && typeof parsed.changed === 'boolean' && typeof parsed.hash === 'string' ? parsed : null
}
