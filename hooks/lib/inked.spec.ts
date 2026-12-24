import { describe, expect, it } from 'vitest'
import { inkedRow } from './inked'
import { SELECTED_BG, STRIPE_BG } from './palette'
import { button } from './rows'

const one = (segment: Parameters<typeof inkedRow>[0]['segments'][number], set: 'dark' | 'light' | 'claude') => inkedRow({ key: 'r', segments: [segment], tint: SELECTED_BG }, set).segments[0]!

describe('inkedRow', () => {
  it('gives every text a house colour, secondary text the quiet one', () => {
    expect(one({ text: 'shop' }, 'dark')).toEqual({ text: 'shop', color: '#edf3f6' })
    expect(one({ text: 'shop', dim: true }, 'light')).toEqual({ text: 'shop', color: '#5a6572' })
    expect(one({ text: 'shop', bg: SELECTED_BG }, 'dark').bg).toBe('#16352d')
  })
  it('shows a key in the accent and its words in their own colour', () => {
    expect(one(button('rescan', 'rescan', 'r', { dim: true }), 'dark')).toMatchObject({ face: { text: 'rescan', color: '#8b96a6' } })
    expect(one(button('more', 'more'), 'dark')).toMatchObject({ face: { text: 'more', color: '#edf3f6' } })
  })
  it('leaves Claude Code its theme keys, and no ground where it has none', () => {
    expect(one({ text: 'x', color: 'warning', dim: true }, 'claude')).toEqual({ text: 'x', color: 'warning', dim: true })
    expect(one({ text: 'x', bg: SELECTED_BG }, 'claude').bg).toBe('selectionBg')
    expect(one({ text: 'x', bg: STRIPE_BG }, 'claude')).toEqual({ text: 'x' })
  })
  it('keeps the name of the tint', () => expect(inkedRow({ key: 'r', segments: [], tint: SELECTED_BG }, 'dark').tint).toBe(SELECTED_BG))
})
