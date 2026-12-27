import type { Config, ConfigSetting } from '../../types'

const one = (key: string, group: string, over: Partial<ConfigSetting>): ConfigSetting => ({ key, group, type: 'integer', about: `What ${key} does.`, set: false, next_scan: false, read_only: null, unset: '', unit: '', ...over })
const list = (key: string, group: string, entries: { text: string; value: unknown }[], over: Partial<ConfigSetting> = {}): ConfigSetting => ({ key, group, type: 'objects', about: `What ${key} does.`, set: entries.length > 0, next_scan: false, read_only: null, entries, ...over })

/** What `knossos config` answers for a project with a rule, a changed limit and a gate. */
export const configAnswer = (over: Partial<Config> = {}): Config => ({
  status: 'ok',
  file: 'knossos.json',
  exists: true,
  hash: 'a'.repeat(64),
  read_only: null,
  groups: { limits: 'Limits', budgets: 'Quality budgets', rules: 'Rules', ignores: 'Ignores', gates: 'Gates' },
  settings: [
    one('limits.max_files', 'limits', { value: 5000, default: 100_000, set: true, minimum: 1, maximum: 100_000, unit: 'files', next_scan: true }),
    one('limits.warm_metrics', 'limits', { type: 'boolean', value: true, default: true, next_scan: true }),
    one('quality_budgets.new_cycles', 'budgets', { value: null, default: null, unset: 'not checked', minimum: 0, maximum: 100_000 }),
    list('boundaries', 'rules', [{ text: 'core is src', value: { name: 'core', path_prefix: 'src' } }, { text: 'shell is app', value: { name: 'shell', path_prefix: 'app' } }], { next_scan: true }),
    list('policies', 'rules', [{ text: 'core may not use shell', value: { id: 'one', from_boundary: 'core', deny_targets: ['shell'] } }]),
    list('ignores', 'ignores', [], { type: 'strings', next_scan: true }),
    list('gates', 'gates', [{ text: 'cs runs make cs', value: { name: 'cs', command: 'make cs' } }], { read_only: 'Gates name commands.' }),
  ],
  ...over,
})
