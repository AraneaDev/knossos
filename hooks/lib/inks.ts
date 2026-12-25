/**
 * The AraneaDev colours of the pane, by the key a segment names. The keys are
 * mostly Claude Code's theme keys (see `palette.ts`), so a host that has no
 * brand colours to draw with, a daltonized theme or a terminal without true
 * colour, draws each key as Claude Code does. A few grounds are the pane's own.
 *
 * Pure. Every host asks {@link inkOf} once per colour: the Claude Code pane,
 * its Raster, the web page and the terminal client.
 */
import { COLOURS } from '../kit/colours'
import type { Tone } from '../kit/colours'

/** The colours a host draws with: the brand's for a dark or a light ground, or Claude Code's own theme. */
export type InkSet = 'dark' | 'light' | 'claude'

/** What each key is for in the house style. A key that is not here has no brand colour and is drawn as text. */
const TONES: Readonly<Record<string, Tone>> = {
  text: 'text',
  inactive: 'quiet',
  subtle: 'line',
  suggestion: 'accent',
  claude: 'second',
  success: 'good',
  warning: 'look',
  error: 'wrong',
  memoryBackgroundColor: 'added',
  diffAdded: 'added',
  diffRemoved: 'removed',
  selected: 'selected',
  panel: 'panel',
  stripe: 'stripe',
}

/** The pane's own grounds as Claude Code theme keys; a stripe has none there. */
const OWN: Readonly<Record<string, string | undefined>> = { selected: 'selectionBg', panel: 'userMessageBackground', stripe: undefined }

/**
 * Seven hues that tell boundaries apart. None is a green, which says "good"
 * here. The last two come nearest to the amber of a warning, so only a sixth
 * and a seventh boundary get them. Each reads at 3:1 or better on the ground,
 * a panel and the marked row.
 */
const BOUNDARY_INKS: Readonly<Record<'dark' | 'light', Readonly<Record<string, string>>>> = {
  dark: {
    blue_FOR_SUBAGENTS_ONLY: '#5b93d6',
    purple_FOR_SUBAGENTS_ONLY: '#9270d8',
    cyan_FOR_SUBAGENTS_ONLY: '#30c0d0',
    orange_FOR_SUBAGENTS_ONLY: '#e08a5b',
    pink_FOR_SUBAGENTS_ONLY: '#e07fc0',
    yellow_FOR_SUBAGENTS_ONLY: '#b5b04a',
    green_FOR_SUBAGENTS_ONLY: '#a88672',
  },
  light: {
    blue_FOR_SUBAGENTS_ONLY: '#2563b8',
    purple_FOR_SUBAGENTS_ONLY: '#8a3fc0',
    cyan_FOR_SUBAGENTS_ONLY: '#008a9e',
    orange_FOR_SUBAGENTS_ONLY: '#b4530f',
    pink_FOR_SUBAGENTS_ONLY: '#c02a8a',
    yellow_FOR_SUBAGENTS_ONLY: '#6f6a00',
    green_FOR_SUBAGENTS_ONLY: '#7c5a48',
  },
}

/** The brand's own grounds, for a host that lays one: near black and white. */
const GROUND = { dark: '#08090b', light: '#ffffff' } as const

/** Every key with a colour of the brand's, as `#rrggbb`. */
const brand = (set: 'dark' | 'light'): Readonly<Record<string, string>> => ({
  ...Object.fromEntries(Object.entries(TONES).map(([key, tone]) => [key, COLOURS[set][tone]!])),
  ...BOUNDARY_INKS[set],
  inverseText: GROUND[set],
  ground: GROUND[set],
})
export const BRAND: Readonly<Record<'dark' | 'light', Readonly<Record<string, string>>>> = { dark: brand('dark'), light: brand('light') }

/**
 * The colour of `key` in `set`: a brand colour, or a Claude Code theme key.
 * A raw `#rrggbb` stays as it is, and a key the brand does not name is text,
 * so a segment never reaches a host with a colour it cannot draw.
 */
export function inkOf(key: string | undefined, set: InkSet): string | undefined {
  if (key === undefined || key.startsWith('#')) return key
  if (set === 'claude') return Object.hasOwn(OWN, key) ? OWN[key] : key
  return BRAND[set][key] ?? BRAND[set].text
}
