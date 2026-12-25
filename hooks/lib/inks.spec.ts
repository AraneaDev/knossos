import { describe, expect, it } from 'vitest'
import { BRAND, inkOf } from './inks'
import { ACCENT, BOUNDARY_COLOURS, CARD_BG, FAINT, FLASH_BG, HEADING, ON_FILL, SECONDARY, SELECTED_BG, STATUS_COLOURS, STRIPE_BG, TITLE } from './palette'
import { colourValue, rasterTheme } from './raster'
import { CLAUDE_THEMES } from './themes'

const channel = (v: number) => (v <= 0.04045 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4)
const light = (hex: string) => [1, 3, 5].map(i => channel(parseInt(hex.slice(i, i + 2), 16) / 255)).reduce((n, v, i) => n + v * [0.2126, 0.7152, 0.0722][i]!, 0)
const contrast = (a: string, b: string) => {
  const [low, high] = [light(a), light(b)].sort((x, y) => x - y) as [number, number]
  return (high + 0.05) / (low + 0.05)
}
const INKS = [HEADING, SECONDARY, FAINT, ACCENT, TITLE, ON_FILL, ...Object.values(STATUS_COLOURS), ...BOUNDARY_COLOURS]
const GROUNDS = [SELECTED_BG, CARD_BG, FLASH_BG, STRIPE_BG]

describe('inkOf', () => {
  it('gives every colour of the palette a brand colour', () => {
    for (const set of ['dark', 'light'] as const) for (const key of [...INKS, ...GROUNDS]) expect(BRAND[set][key], `${set}.${key}`).toMatch(/^#[0-9a-f]{6}$/)
  })
  it('gives Claude Code only keys its theme has', () => {
    for (const key of [...INKS, ...GROUNDS]) {
      const ink = inkOf(key, 'claude')
      if (key === STRIPE_BG) expect(ink).toBeUndefined()
      else expect(CLAUDE_THEMES.dark, key).toHaveProperty(ink!)
    }
  })
  it('passes a raw colour and nothing through, and draws an unknown key as text', () => {
    expect(inkOf('#7aa2f7', 'dark')).toBe('#7aa2f7')
    expect(inkOf(undefined, 'light')).toBeUndefined()
    expect(inkOf('merged', 'dark')).toBe('#edf3f6')
  })
  it('keeps text and boundaries readable on every ground', () => {
    for (const set of ['dark', 'light'] as const) {
      for (const ground of ['ground', SELECTED_BG, CARD_BG, STRIPE_BG]) {
        for (const key of BOUNDARY_COLOURS) expect(contrast(BRAND[set][key]!, BRAND[set][ground]!), `${set} ${key} on ${ground}`).toBeGreaterThanOrEqual(3)
        for (const key of [HEADING, ACCENT, TITLE, ...Object.values(STATUS_COLOURS)]) expect(contrast(BRAND[set][key]!, BRAND[set][ground]!), `${set} ${key} on ${ground}`).toBeGreaterThanOrEqual(4.5)
      }
    }
  })
  it('is what the raster draws with', () => {
    for (const set of ['dark', 'light'] as const) {
      for (const key of [HEADING, ACCENT, CARD_BG, ...BOUNDARY_COLOURS]) expect(colourValue(key, rasterTheme(set, true)), key).toBe(parseInt(BRAND[set][key]!.slice(1), 16))
    }
    expect(colourValue(CARD_BG, rasterTheme('dark'))).toBe(0x373737)
  })
})
