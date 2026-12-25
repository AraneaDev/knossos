import { describe, expect, it } from 'vitest'
import * as palette from './palette'
import { blend, HEAT_STRENGTH, RASTER_THEMES } from './raster'
import { CLAUDE_THEMES, THEMES, themeColour } from './themes'

/** Every theme key the pane can colour a segment with: palette.ts's constants and tables, each language chip (from palette.ts's own table, so a language added there needs a web colour), and the diff and page grounds. */
function paneKeys(): string[] {
  const keys = new Set<string>()
  for (const value of Object.values(palette)) {
    if (typeof value === 'string') keys.add(value)
    else if (Array.isArray(value)) value.forEach(v => keys.add(v as string))
    else if (value !== null && typeof value === 'object' && !(value instanceof Map)) Object.values(value).forEach(v => keys.add(v as string))
  }
  for (const key of ['diffAdded', 'diffRemoved', 'diffAddedWord', 'diffRemovedWord', 'selectionBg', 'background']) keys.add(key)
  return [...keys]
}

describe('THEMES', () => {
  it('gives every key the pane emits a colour in both themes', () => {
    const keys = paneKeys()
    expect(keys).toContain('claude')
    expect(keys).toContain('blue_FOR_SUBAGENTS_ONLY')
    for (const theme of ['dark', 'light'] as const) {
      for (const key of keys) expect(themeColour(key, theme), `${theme}.${key}`).toMatch(/^#[0-9a-f]{6}$/)
    }
  })
  it('holds Claude Code values as #rrggbb, and the house colours over them', () => {
    expect(CLAUDE_THEMES.dark.text).toBe('#ffffff')
    expect(CLAUDE_THEMES.light.error).toBe('#ab2b3f')
    expect(THEMES.dark.text).toBe('#edf3f6')
    for (const theme of [...Object.values(THEMES), ...Object.values(CLAUDE_THEMES)]) for (const value of Object.values(theme)) expect(value).toMatch(/^#[0-9a-f]{6}$/)
  })
  it('passes a raw colour through and knows no other', () => {
    expect(themeColour('#7aa2f7', 'light')).toBe('#7aa2f7')
    expect(themeColour('nonsense', 'dark')).toBeUndefined()
    expect(themeColour(undefined, 'dark')).toBeUndefined()
  })
  it('is what the raster draws its dark and light grids with', () => {
    for (const theme of ['dark', 'light'] as const) {
      for (const key of ['text', 'inactive', 'subtle', 'suggestion', 'success', 'warning', 'error', 'userMessageBackground', 'blue_FOR_SUBAGENTS_ONLY']) {
        expect(RASTER_THEMES[theme][key], key).toBe(parseInt(CLAUDE_THEMES[theme][key]!.slice(1), 16))
      }
    }
    expect(RASTER_THEMES.dark.text).toBe(0xffffff)
    expect(RASTER_THEMES.light.userMessageBackground).toBe(0xf0f0f0)
  })
  it("gives each theme the ground the pane is drawn on: the terminal's, which the raster's heat steps start from", () => {
    expect(CLAUDE_THEMES.dark.ground).toBe('#1e1e1e')
    expect(CLAUDE_THEMES.light.ground).toBe('#ffffff')
    // The page and the terminal app draw on the house's own.
    expect(THEMES.dark.ground).toBe('#08090b')
    for (const theme of ['dark', 'light'] as const) {
      const ground = parseInt(CLAUDE_THEMES[theme].ground!.slice(1), 16)
      expect(RASTER_THEMES[theme]['heat-1']).toBe(blend(ground, RASTER_THEMES[theme].suggestion!, HEAT_STRENGTH[0]))
    }
  })
})
