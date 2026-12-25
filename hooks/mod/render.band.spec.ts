import { paneFacts, stopped } from '../__tests__/coverage'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { Dashboard, JobState, KnossosView, TurnBrief } from '../../types'
import { cells } from '../lib/text'
import type { Port } from './port'
import { drawBand } from './render'
import type { BandHandlers } from './render'
import { mod, reset } from './state'

const options = { fanInThreshold: 20, enforcePolicies: true, agentNotes: true, watch: true, watchPollMs: 1000, notifications: true }

/** The surface's elements by name: the JSX stub turns each into `{ type: '<Name>', props, key }`. */
const elements = { Box: 'Box', Text: 'Text', Button: 'Button', Markdown: 'Markdown', Input: 'Input', Code: 'Code', Raster: 'Raster' }

/** The mod clock, in milliseconds: 12 seconds after the brief's scan. */
const NOW = 1_012_000

const brief = (over: Partial<TurnBrief> = {}): TurnBrief =>
    ({
        status: 'ok',
        project_root: '/r',
        project_id: 'p',
        snapshot_id: 's',
        scanned_at: 1_000,
        scan_ms: 5,
        reason: null,
        roots_file: null,
        refused_root: null,
        path: '/r',
        changed_files: ['a.php'],
        added_files: [],
        deleted_files: [],
        impact: { 'a.php': { path: 'a.php', dependent_files: 37, boundaries: ['core', 'http'] } },
        tests: [{ path: 't/A.php', distance: 1 }],
        policy: { status: 'evaluated', total: 0, violations: [], truncated: false },
        ...over,
    }) as TurnBrief

const idle: JobState = { phase: 'idle', lastAttemptAt: 1_000_000 } as JobState

const view = (over: Partial<KnossosView> = {}): KnossosView => ({
    inspect: null,
    isBandHidden: false,
    tab: 'hubs',
    selected: 0,
    showKeys: false,
    filter: '',
    filtering: false,
    sort: 'in',
    ...over,
})

/** A dashboard that declares `core` as its only boundary. */
const declaring = (): Dashboard => ({ status: 'ok', project_root: '/r', boundaries: { declared: ['core'], items: [] } }) as unknown as Dashboard

/** A port over plain cells, recording which ones were read. */
function fakePort(cells: Record<string, unknown> = {}) {
    const values: Record<string, unknown> = { view: view(), dashboard: null, brief: brief(), job: idle, ...cells }
    const reads: string[] = []
    const state = new Proxy(
        {},
        {
            get: (_, key: string) => ({
                read: async () => {
                    reads.push(key)
                    return values[key]
                },
            }),
        },
    )
    const io = { state, clock: { now: async () => NOW } } as unknown as Port
    return { io, reads }
}

type Node = { type: string; props: Record<string, unknown> & { children?: unknown }; key: string | null }

const children = (n: Node): Node[] =>
    (Array.isArray(n.props.children) ? (n.props.children as unknown[]).flat(Infinity) : [n.props.children]).filter((c): c is Node => c !== null && typeof c === 'object' && 'type' in (c as object))

/** The band's parts: its text box, the Text inside, the string it shows, and its buttons by label. */
function partsOf(tree: unknown) {
    const band = tree as Node
    const rest = children(band)
    const textBox = rest.find(n => n.key === 'band-text')
    const text = children(textBox!)[0]!
    const shown = (text.props.children as unknown[]).join('')
    const buttons = new Map(rest.filter(n => n.type === 'Button').map(n => [n.props.label as string, n]))
    return { band, textBox: textBox!, text, shown, buttons }
}

function handlers() {
    return { details: vi.fn(), hide: vi.fn() } satisfies BandHandlers
}

beforeEach(() => {
    reset(options)
})

describe('drawBand: nothing drawn', () => {
    it('draws nothing while the mod is off, clears the band text and never resolves the elements', async () => {
        const { io } = fakePort()
        mod.session.disabled = true
        mod.pane.bandText = 'drawn earlier'
        const resolve = vi.fn(() => elements as never)
        expect(await drawBand(io, resolve, { hasSurvey: false, bodyColumns: 80 }, handlers())).toBeNull()
        expect(mod.pane.bandText).toBeNull()
        expect(resolve).not.toHaveBeenCalled()
    })

    it('gives way to a survey', async () => {
        const { io } = fakePort()
        mod.pane.bandText = 'drawn earlier'
        const resolve = vi.fn(() => elements as never)
        expect(await drawBand(io, resolve, { hasSurvey: true, bodyColumns: 80 }, handlers())).toBeNull()
        expect(mod.pane.bandText).toBeNull()
        expect(resolve).not.toHaveBeenCalled()
    })

    it('stays hidden while the view hides the band', async () => {
        const { io, reads } = fakePort({ view: view({ isBandHidden: true }) })
        mod.pane.bandText = 'drawn earlier'
        const resolve = vi.fn(() => elements as never)
        expect(await drawBand(io, resolve, { hasSurvey: false, bodyColumns: 80 }, handlers())).toBeNull()
        expect(mod.pane.bandText).toBeNull()
        expect(resolve).not.toHaveBeenCalled()
        // Hidden is decided before the brief is even looked at.
        expect(reads).not.toContain('brief')
    })

    it('draws nothing when there is no brief and no scan to report', async () => {
        const { io } = fakePort({ brief: null })
        mod.pane.bandText = 'drawn earlier'
        const resolve = vi.fn(() => elements as never)
        expect(await drawBand(io, resolve, { hasSurvey: false, bodyColumns: 80 }, handlers())).toBeNull()
        expect(mod.pane.bandText).toBeNull()
        expect(resolve).not.toHaveBeenCalled()
    })
})

describe('drawBand: a turn that changed the graph', () => {
    it('draws a band Box as wide as the body, showing the text it records', async () => {
        const { io } = fakePort()
        const resolve = vi.fn(() => elements as never)
        const tree = await drawBand(io, resolve, { hasSurvey: false, bodyColumns: 200 }, handlers())
        expect(resolve).toHaveBeenCalledTimes(1)
        const { band, textBox, shown } = partsOf(tree)
        expect(band).toMatchObject({ type: 'Box', key: 'band', props: { width: 200 } })
        expect(textBox).toMatchObject({ type: 'Box', key: 'band-text' })
        expect(mod.pane.bandText).toBe('knossos · 1 file → 37 dependents · 1 test · as of 12s ago · reaching core, http')
        // Wide enough for all of it: the text is the recorded one, then a space before the buttons.
        expect(shown).toBe(`${mod.pane.bandText} `)
        expect(textBox.props.width).toBe(cells(mod.pane.bandText!) + 1)
    })

    it.each([60, 100])('keeps the test search timeout and Retry in the rendered text at %i columns', async bodyColumns => {
        const { io } = fakePort({ brief: brief({ ...paneFacts, answer: stopped, sections: { tests: stopped }, presentation: { tests: { found: 5, shown: 1, more: true } } }) })
        const { shown, textBox } = partsOf(await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns }, handlers()))
        expect(shown).toContain('tests')
        expect(shown).toContain('time limit')
        expect(shown).toContain('Retry')
        expect(textBox.props.width).toBeLessThanOrEqual(bodyColumns - 21)
    })

    it.each([
        ['scanning', 'scanning…', 60],
        ['scanning', 'scanning…', 100],
        ['failed', 'scan failed', 60],
        ['failed', 'scan failed', 100],
    ] as const)('shows a %s job (%s) and evidence age before a retained timeout at %i columns', async (phase, status, bodyColumns) => {
        const previous = brief({ ...paneFacts, answer: stopped, sections: { tests: stopped } })
        const { io } = fakePort({ brief: previous, job: { phase, lastAttemptAt: NOW - 1000 } })
        const { shown, textBox } = partsOf(await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns }, handlers()))
        expect(shown).toContain(status)
        expect(shown).toContain('12s ago')
        expect(shown).not.toContain('Retry')
        expect(textBox.props.width).toBeLessThanOrEqual(bodyColumns - 21)
    })

    it('keeps the timeout readable for an inconclusive search in a short band', async () => {
        const answer = { ...stopped, state: 'inconclusive' as const }
        const { io } = fakePort({ brief: brief({ ...paneFacts, answer, sections: { tests: answer } }) })
        const { shown } = partsOf(await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns: 60 }, handlers()))
        expect(shown).toContain('time limit')
        expect(shown).toContain('Retry')
    })

    it.each([
        ['alert', 'error', brief({ policy: { status: 'evaluated', total: 2, violations: [], truncated: false } }), idle],
        ['warn', 'warning', null, { phase: 'failed', lastAttemptAt: 1_000_000 } as JobState],
        ['normal', 'inactive', brief(), idle],
    ])('colours a %s band %s', async (_tone, color, b, job) => {
        const { io } = fakePort({ brief: b, job })
        const { text } = partsOf(await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers()))
        expect(text.type).toBe('Text')
        expect(text.props.color).toBe(color)
    })

    it('offers details only when the model shows them, and its press opens them', async () => {
        const act = handlers()
        const withDetails = partsOf(await drawBand(fakePort().io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, act))
        expect([...withDetails.buttons.keys()]).toEqual(['details', 'hide'])
        ;(withDetails.buttons.get('details')!.props.onPress as () => void)()
        expect(act.details).toHaveBeenCalledTimes(1)
        expect(act.hide).not.toHaveBeenCalled()

        // A scan with no brief yet: the band says so, with nothing to open.
        const scanning = partsOf(
            await drawBand(fakePort({ brief: null, job: { phase: 'scanning', lastAttemptAt: 0 } }).io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers()),
        )
        expect([...scanning.buttons.keys()]).toEqual(['hide'])
        expect(scanning.shown).toBe('knossos · scanning… ')
    })

    it('draws nothing for a refused root: sessions stay quiet until Knossos is started there', async () => {
        const refused = brief({ status: 'not-allowed', refused_root: '/work/app', path: '/work/app' } as Partial<TurnBrief>)
        expect(await drawBand(fakePort({ brief: refused }).io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers())).toBeNull()
    })

    it('always offers hide, and its press hides the band', async () => {
        const act = handlers()
        const { buttons } = partsOf(await drawBand(fakePort().io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, act))
        ;(buttons.get('hide')!.props.onPress as () => void)()
        expect(act.hide).toHaveBeenCalledTimes(1)
        expect(act.details).not.toHaveBeenCalled()
    })
})

describe('drawBand: a narrow body', () => {
    // Each button takes its label and five cells (`[ label ]` and a space); one cell more is kept free.
    it('cuts the text so it and the buttons fit the body', async () => {
        const columns = 40
        const { shown, textBox } = partsOf(await drawBand(fakePort().io, () => elements as never, { hasSurvey: false, bodyColumns: columns }, handlers()))
        const room = columns - ('details'.length + 5) - ('hide'.length + 5) - 1
        expect(shown.endsWith('… ')).toBe(true)
        expect(cells(shown.trimEnd())).toBe(room)
        expect(shown.startsWith('knossos · 1 file')).toBe(true)
        expect((textBox.props.width as number) + ('details'.length + 5) + ('hide'.length + 5)).toBeLessThanOrEqual(columns)
        // What the band records is the whole text, not the cut one.
        expect(mod.pane.bandText).toBe('knossos · 1 file → 37 dependents · 1 test · as of 12s ago · reaching core, http')
    })

    it('keeps at least one cell of text when the buttons take the whole body', async () => {
        const { shown, textBox, band } = partsOf(await drawBand(fakePort().io, () => elements as never, { hasSurvey: false, bodyColumns: 5 }, handlers()))
        expect(band.props.width).toBe(5)
        expect(shown).toBe('… ')
        expect(textBox.props.width).toBe(2)
    })
})

describe('drawBand: the dashboard', () => {
    it('names only the declared boundaries when the dashboard declares some', async () => {
        const { io } = fakePort({ dashboard: declaring() })
        await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers())
        expect(mod.pane.bandText).toBe('knossos · 1 file → 37 dependents · 1 test · as of 12s ago · reaching core')
    })

    it('still draws without an ok dashboard, naming every boundary reached', async () => {
        const { io } = fakePort({ dashboard: { status: 'error', declared: ['core'] } })
        const tree = await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers())
        expect(partsOf(tree).band.key).toBe('band')
        expect(mod.pane.bandText).toBe('knossos · 1 file → 37 dependents · 1 test · as of 12s ago · reaching core, http')
    })
})

describe('drawBand: stale mocks', () => {
    const withFindings = (definite: number, warning: number, stale = definite) =>
        ({ ...(declaring() as object), test_findings: { definite, stale, warning, by_production_file: {}, by_production_file_truncated: false, list: [], list_truncated: false, suppressions_invalid: null } }) as unknown as Dashboard
    const bandText = async (dashboard: Dashboard | null, over: Partial<TurnBrief> = {}) => {
        const { io } = fakePort({ dashboard, brief: brief(over) })
        await drawBand(io, () => elements as never, { hasSurvey: false, bodyColumns: 200 }, handlers())
        return mod.pane.bandText
    }

    it('counts the definite findings in a chip after the violations and before the tests', async () => {
        const policy = { status: 'evaluated', total: 1, violations: [], truncated: false } as TurnBrief['policy']
        expect(await bandText(withFindings(2, 0), { policy })).toBe('knossos · 1 file → 37 dependents · 1 policy violation · 2 stale mocks · 1 test · as of 12s ago · reaching core')
    })

    it('says one stale mock in the singular', async () => {
        expect(await bandText(withFindings(1, 0))).toContain(' · 1 stale mock · ')
    })

    it('shows each part only when it is non-zero: stale mocks and other test findings', async () => {
        expect(await bandText(withFindings(3, 0, 2))).toContain(' · 2 stale mocks · 1 test finding · ')
        expect(await bandText(withFindings(1, 0, 0))).toContain(' · 1 test finding · ')
        expect(await bandText(withFindings(1, 0, 0))).not.toContain('stale')
        expect(await bandText(withFindings(4, 0, 0))).toContain(' · 4 test findings · ')
    })

    it('draws no chip for none, for warnings alone, or without a dashboard', async () => {
        expect(await bandText(withFindings(0, 0))).not.toContain('stale')
        expect(await bandText(withFindings(0, 0))).not.toContain('test finding')
        expect(await bandText(withFindings(0, 4))).not.toContain('stale')
        expect(await bandText(withFindings(0, 4))).not.toContain('test finding')
        expect(await bandText(null)).not.toContain('stale')
        expect(await bandText(null)).not.toContain('test finding')
    })
})
