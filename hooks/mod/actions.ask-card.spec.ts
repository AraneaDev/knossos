import { describe, expect, it, vi } from 'vitest'
import type { Dashboard } from '../../types'
import { cardAsk } from '../lib/card-ask'
import { cyclesInput } from '../lib/cycles'
import type { PaneInput } from '../lib/pane-types'
import { issuesInput } from '../lib/views'
import { PRESSES } from './actions'
import { currentInput } from './input'
import type { Port } from './port'

vi.mock('./input', async importOriginal => ({ ...(await importOriginal<typeof import('./input')>()), currentInput: vi.fn() }))

const node = (name: string) => ({ name, canonical_name: `App\\${name}`, kind: 'class', boundary: null })
const dash = { project_root: '/work/p', dead_code_candidates: 0, dead_code_truncated: false, cycles: { count: 1, truncated: false, truncation_reasons: [], largest: [{ size: 2, truncated: false, nodes: [node('A'), node('B')] }] } } as unknown as Dashboard
const input = (over: Partial<PaneInput> = {}) => ({ tab: 'cycles', selected: 0, issues: issuesInput(dash), cycles: cyclesInput(dash), detail: null, route: null, finder: null, drift: null, driftOpen: false, ...over }) as unknown as PaneInput

const pressed = async (shown: PaneInput | null): Promise<string[]> => {
    vi.mocked(currentInput).mockResolvedValue(shown)
    const prompts: string[] = []
    await PRESSES.get('ask-card')!({ prompt: { submit: async ({ text }: { text: string }) => void prompts.push(text) } } as unknown as Port, '', undefined, 'ask-card')
    return prompts
}

describe('asking about the whole list', () => {
    it('submits the question its key described, once', async () => {
        expect(await pressed(input())).toEqual([cardAsk(input())!.text])
    })

    it('submits nothing where there is no list to ask about, nor on the web', async () => {
        expect(await pressed(null)).toEqual([])
        expect(await pressed(input({ tab: 'hubs' }))).toEqual([])
        expect(await pressed(input({ host: 'web' }))).toEqual([])
    })
})
