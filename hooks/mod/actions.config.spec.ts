import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { configAnswer } from '../__tests__/config'
import { configInput } from '../lib/config-view'
import type { ConfigState, KnossosView } from '../../types'
import { handlersOf } from './actions'
import { request } from './loaders'
import type { Port } from './port'
import { fieldKey, mod, PANE, reset } from './state'

vi.mock('./loaders', async importOriginal => ({
    ...(await importOriginal<typeof import('./loaders')>()),
    request: vi.fn(async () => undefined),
    requestDetail: vi.fn(async () => undefined),
}))

const ROOT = '/work/app'
const RUN = '/plugin/hooks/scripts/knossos-run.sh'
const HASH = 'a'.repeat(64)
const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: false, watchPollMs: 1000, notifications: true }
const VIEW: KnossosView = { inspect: null, isBandHidden: false, tab: 'config', selected: 0, showKeys: false, filter: '', filtering: false, sort: 'in', folds: ['config:policies', 'config:boundaries'] }
const STATE: ConfigState = { snapshot: 's1', version: 0, phase: 'done', answer: configAnswer() }
const change = (over: Record<string, unknown> = {}): string => JSON.stringify({ status: 'ok', executed: false, changed: true, hash: HASH, before: '1', after: '2', looser: false, next_scan: false, creates: false, ...over })
/** Where the marker stands on the line whose setting or sentence is `name`. */
const on = (name: string): number => configInput(STATE, VIEW.folds!, null, false).walk.findIndex(l => (l.kind === 'entry' ? l.text === name : l.kind === 'setting' && l.setting.key === name))

/** A port over plain values, as the Notes tab's tests use: timers run when the test says, and the wrapper answers from a queue. */
function fakePort(view: Partial<KnossosView> = {}, initial: Record<string, unknown> = {}) {
    const values = new Map<string, unknown>(Object.entries({ view: { ...VIEW, ...view }, config: STATE, note: null, detail: null, dashboard: { status: 'ok', project_root: ROOT, snapshot_id: 's1' }, feedback: null, search: { query: '', for: null, phase: 'idle', answer: null }, ...initial }))
    const timers: (() => void)[] = []
    const runs: string[][] = []
    const answers: string[] = []
    const focused: unknown[] = []
    const state = new Proxy(
        {},
        {
            get: (_, key: string) => ({
                read: async () => values.get(key),
                update: async (change: (v: unknown) => unknown) => {
                    values.set(key, change(values.get(key)))
                    return values.get(key)
                },
            }),
        },
    )
    const io = {
        clock: { now: async () => 1_000, after: (_ms: number, run: () => void) => (timers.push(run), { cancel: () => undefined }) },
        ui: { focus: async (args: unknown) => (focused.push(args), {}), scroll: async () => ({}), log: () => undefined, invalidate: () => undefined },
        session: { root: async () => ROOT },
        plugin: { root: '/plugin' },
        process: {
            run: async (argv: string[]) => {
                runs.push(argv)
                return { exitCode: 0, stdout: answers.shift() ?? '', stderr: '' }
            },
        },
        state,
    } as unknown as Port
    const handlers = handlersOf(io)
    const settle = async (): Promise<void> => {
        for (let i = 0; i < 6; i++) await new Promise(resolve => setTimeout(resolve, 0))
    }
    const runTimers = async (): Promise<void> => {
        for (const run of timers.splice(0)) run()
        await settle()
    }
    const press = async (id: string): Promise<void> => {
        handlers.press(id)
        await settle()
    }
    const type = async (field: string, text: string): Promise<void> => {
        handlers.type(field, text)
        await settle()
    }
    const submit = async (field: string, text: string): Promise<void> => {
        handlers.submit(field, text)
        await settle()
    }
    const view_ = () => values.get('view') as KnossosView
    const said = () => (values.get('feedback') as { text: string } | null)?.text ?? null
    return { io, values, runs, answers, focused, press, type, submit, runTimers, view: view_, said }
}

beforeEach(() => {
    reset(options)
    vi.mocked(request).mockClear()
})

afterEach(() => {
    mod.session.disabled = false
})

describe('changing a value', () => {
    it('asks for it, shows what it does, and on y writes exactly that', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        await port.press('config-change')
        await port.runTimers()
        expect(port.view().configEdit).toEqual({ setting: 'limits.max_files', key: 'limits.max_files', hash: HASH, step: 0, values: { value: '5000' } })
        expect(JSON.stringify(port.focused)).toContain(fieldKey('config-value'))
        expect(PANE).toBeTruthy()

        await port.type('config-value', '80')
        port.answers.push(change({ before: '5000', after: '80', next_scan: true }))
        await port.submit('config-value', ' 80 ')
        await port.runTimers()
        expect(port.runs).toEqual([['sh', RUN, 'config', ROOT, '--set=limits.max_files', '--value=80', `--expect=${HASH}`]])
        expect(port.view().configEdit?.change).toMatchObject({ before: '5000', after: '80' })
        expect(mod.config.version).toBe(0)

        port.answers.push(change({ executed: true, next_scan: true, hash: 'b'.repeat(64) }))
        await port.press('config-yes')
        // A second y while it is written does nothing.
        await port.press('config-yes')
        await port.runTimers()
        expect(port.runs.slice(1)).toEqual([['sh', RUN, 'config', ROOT, '--set=limits.max_files', '--value=80', `--expect=${HASH}`, '--execute']])
        expect(port.view()).toMatchObject({ configEdit: null, configDue: 's1' })
        expect(mod.config.version).toBe(1)
        expect(vi.mocked(request)).toHaveBeenCalledWith(port.io, 'config')
        expect(port.said()).toBe('✓ saved limits.max_files; it counts from the next scan')
    })

    it('turns a switch to its other side, and puts a value back to its default, without a field', async () => {
        const port = fakePort({ selected: on('limits.warm_metrics') })
        port.answers.push(change())
        await port.press('config-change')
        await port.runTimers()
        expect(port.runs[0]).toContain('--value=false')

        const back = fakePort({ selected: on('limits.max_files') })
        back.answers.push(change())
        await back.press('config-remove')
        await back.runTimers()
        expect(back.runs).toEqual([['sh', RUN, 'config', ROOT, '--unset=limits.max_files', `--expect=${HASH}`]])
        expect(back.view().configEdit).toMatchObject({ value: null, change: { changed: true } })
    })

    it('keeps the form when knossos refuses the value, and says why', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        await port.press('config-change')
        port.answers.push('{"status":"refused","reason":"max_files must be between 1 and 100000."}')
        await port.submit('config-value', '0')
        await port.runTimers()
        port.focused.length = 0
        await port.runTimers()
        expect(port.view().configEdit).toEqual({ setting: 'limits.max_files', key: 'limits.max_files', hash: HASH, step: 0, values: { value: '0' } })
        // The field was gone while knossos looked: the focus goes back into it, to put the value right.
        expect(JSON.stringify(port.focused)).toContain(fieldKey('config-value'))
        expect(port.said()).toBe('✕ max_files must be between 1 and 100000.')
    })

    it('reads the file again when it changed meanwhile', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        await port.press('config-remove')
        port.answers.push('{"status":"refused","reason":"knossos.json changed since you read it; look at it again first."}')
        await port.runTimers()
        expect(port.view().configEdit).toBeNull()
        expect(mod.config.version).toBe(1)
        expect(port.said()).toContain('changed since you read it')
    })

    it('says so when nothing would change', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        await port.press('config-change')
        port.answers.push(change({ changed: false }))
        await port.submit('config-value', '5000')
        await port.runTimers()
        expect(port.view().configEdit).toBeNull()
        expect(port.said()).toBe('that is what it holds already')
    })

    it('drops what knossos says about a change that was cancelled', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        port.answers.push(change())
        await port.press('config-remove')
        await port.press('config-no')
        await port.runTimers()
        expect(port.view().configEdit).toBeNull()
    })
})

describe('changing a list', () => {
    it('adds a rule one field at a time, a pick or a part of a name being enough', async () => {
        const port = fakePort({ selected: on('policies') })
        await port.press('config-add')
        expect(port.view().configEdit).toMatchObject({ key: 'policies.+', step: 0 })
        await port.press('config-pick:shell')
        expect(port.view().configEdit).toMatchObject({ step: 1, values: { from: 'shell' } })
        await port.submit('config-rule', 'may o')
        await port.press('config-pick:core')
        expect(port.view().configEdit).toMatchObject({ step: 2, values: { targets: 'core, ' } })
        await port.submit('config-targets', 'core, nowhere')
        expect(port.said()).toBe('✕ there is no nowhere to pick')
        port.answers.push(change())
        await port.submit('config-targets', 'core, ')
        await port.runTimers()
        const value = port.runs[0]!.find(a => a.startsWith('--value='))!.slice(8)
        expect(port.runs[0]).toContain('--set=policies.+')
        expect(JSON.parse(value)).toEqual({ id: 'shell-may-only-use-core', from_boundary: 'shell', allow_targets: ['core'] })
    })

    it('changes the marked entry and takes it out', async () => {
        const port = fakePort({ selected: on('core is src') })
        await port.press('config-change')
        expect(port.view().configEdit).toMatchObject({ key: 'boundaries.0', values: { name: 'core', place: 'src' } })
        await port.submit('config-name', 'core')
        port.answers.push(change())
        await port.submit('config-place', 'lib')
        await port.runTimers()
        expect(port.runs[0]).toEqual(['sh', RUN, 'config', ROOT, '--set=boundaries.0', '--value={"name":"core","path_prefix":"lib"}', `--expect=${HASH}`])

        const gone = fakePort({ selected: on('shell is app') })
        gone.answers.push(change())
        await gone.press('config-remove')
        await gone.runTimers()
        expect(gone.runs[0]).toContain('--unset=boundaries.1')
    })

    it('makes the change to the entry it began with, never to one that took its place', async () => {
        const port = fakePort({ selected: on('core may not use shell') })
        await port.press('config-change')
        const moved = configAnswer({ hash: 'b'.repeat(64) })
        moved.settings.find(s => s.key === 'policies')!.entries!.unshift({ text: 'x', value: { id: 'zero', from_boundary: 'shell', deny_targets: ['core'], edge_kinds: ['calls'] } })
        port.values.set('config', { ...STATE, answer: moved })
        await port.submit('config-from', 'core')
        await port.submit('config-rule', 'may not use')
        port.answers.push('{"status":"refused","reason":"knossos.json changed since you read it; look at it again first."}')
        await port.submit('config-targets', 'shell')
        await port.runTimers()
        expect(port.runs[0]).toContain(`--expect=${HASH}`)
        expect(JSON.parse(port.runs[0]!.find(a => a.startsWith('--value='))!.slice(8))).toEqual({ id: 'one', from_boundary: 'core', deny_targets: ['shell'] })
        expect(port.view().configEdit).toBeNull()
        expect(mod.config.version).toBe(1)
    })

    it('never starts a change of a gate', async () => {
        const port = fakePort({ selected: on('gates') })
        for (const id of ['config-change', 'config-add', 'config-remove']) await port.press(id)
        await port.runTimers()
        expect(port.runs).toEqual([])
        expect(port.view().configEdit ?? null).toBeNull()
    })
})

describe('leaving the tab', () => {
    it('drops the change under way, and entering reads the file again', async () => {
        const port = fakePort({ selected: on('limits.max_files') })
        await port.press('config-change')
        await port.press('tab:notes')
        expect(port.view().configEdit).toBeNull()
        await port.press('tabkey:config')
        expect(port.view().tab).toBe('config')
        expect(mod.config.version).toBe(1)
    })
})
