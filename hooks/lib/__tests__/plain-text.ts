import { GLYPHS } from '../cards'
import { GUTTER } from '../spacing'
import type { Row } from '../types'

/** The row as the terminal shows it, colours aside, frame and all. */
export const rawText = (row: Row): string => row.segments.map(s => s.text).join('')

/** The row with a panel's edge blanked: it frames the card. The marker, the same glyph, is bold and stays. */
const unframed = (row: Row): string => row.segments.map(s => (s.text === '▎' && s.bold !== true ? ' ' : s.text)).join('')

/** Whether the row is a card's title: keyed for its section, its kind's glyph in the gutter. */
const isTitle = (row: Row): boolean => row.key.endsWith('-head') && Object.values(GLYPHS).includes(rawText(row).trimStart().replace(/^▎/, '')[0] ?? '')

/**
 * The row as the terminal shows it, colours aside, with a card's gutter taken
 * off: a body row loses the cells its card lays before it (its `inset`), a
 * panel's edge and the padding after it, and a card's title row reads as its
 * title, then its note, without the glyph that marks the card's kind. The
 * stat tiles read as their figures, a `│` between two. What a spec compares
 * when it asks what a row says.
 */
export const plainText = (row: Row): string => {
  if (/^tiles-\d+-(label|value)$/.test(row.key)) {
    return rawText(row).split('▎').slice(1).map(tile => tile.trim()).join(' │ ')
  }
  const text = unframed(row)
  if (row.inset !== undefined) {
    const body = text.slice(row.inset).trimEnd()
    return isTitle(row) ? body.slice(GUTTER) : body
  }
  // What draws a frame of its own still has `│ ` and ` │` to take off.
  if (text.startsWith('│ ') && text.endsWith('│')) return text.slice(2, -1).trimEnd()
  // A marked row is tinted to the card's edge: the spaces that carry the tint say nothing.
  return row.tint === undefined ? text : text.trimEnd()
}

/**
 * The row keyed `key`. In the wide grid a row holds a card's row on each
 * side, keyed `left|right`: the half that is `key`'s is returned, its own
 * segments alone, as a narrower pane would draw it.
 */
export const findRow = (rows: Row[], key: string): Row | undefined => {
  const exact = rows.find(r => r.key === key)
  if (exact !== undefined) return exact
  const merged = rows.find(r => r.key.split('|').includes(key))
  if (merged === undefined || merged.split === undefined) return merged
  const left = merged.key.split('|')[0] === key
  const segments = left ? merged.segments.slice(0, merged.split).filter((s, i, all) => i < all.length - 1 || s.text.trim() !== '') : merged.segments.slice(merged.split)
  const inset = left ? merged.inset : merged.insetRight
  return { key, segments, ...(inset === undefined ? {} : { inset }) }
}
