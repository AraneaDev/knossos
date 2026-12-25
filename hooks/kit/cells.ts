// AraneaDev UI kit 0.2.0, a copy from aranea-marketplace/ui-kit. Do not edit it here.
/**
 * Text measured in terminal cells, one character as a person sees it at a
 * time. The brand's marks and most emoji take two cells, and an emoji can be
 * made of several code points, so neither `length` nor a code point will do.
 */
const characters = new Intl.Segmenter(undefined, { granularity: 'grapheme' })

/** Asian scripts in full width, whatever follows them. */
const WIDE = /^[\u1100-\u115f\u2e80-\u303e\u3041-\u33ff\u3400-\u4dbf\u4e00-\u9fff\ua000-\ua4cf\uac00-\ud7a3\uf900-\ufaff\ufe30-\ufe6f\uff00-\uff60\uffe0-\uffe6\u{20000}-\u{3fffd}]/u
/** Drawn as a picture: by itself, or because the text asks for it with U+FE0F. */
const PICTURE = /^\p{Emoji_Presentation}|\ufe0f/u
const NOTHING = /^[\p{M}\p{Cf}\p{Cc}]+$/u
/** What a tool draws itself: letters, lines, blocks, arrows and the signs. One cell each, and measured on every draw. */
const SIMPLE = /^[ -~\u00a1-\u00ac\u00ae-\u02ff\u2010-\u2027\u2030-\u205e\u2190-\u21ff\u2500-\u25fc\u2713\u2715]*$/u

const split = (text: string): string[] => Array.from(characters.segment(text), (s) => s.segment)
const cellsOf = (character: string): number => (NOTHING.test(character) ? 0 : WIDE.test(character) || PICTURE.test(character) ? 2 : 1)

/** How many cells a text takes. */
export function cells(text: string): number {
  return SIMPLE.test(text) ? text.length : split(text).reduce((sum, c) => sum + cellsOf(c), 0)
}

/**
 * Text a tool did not write itself, without what could move the cursor, change
 * colours or turn the direction of a line around. A line break or tab becomes a space.
 */
export function clean(text: string): string {
  return text.replace(/[\t\n\r\u2028\u2029]+/gu, ' ').replace(/[\p{Cc}\u061c\u200e\u200f\u202a-\u202e\u2066-\u2069]/gu, '')
}

/** Text cut or padded to exactly `width` cells. A cut shows as `…`. */
export function fit(text: string, width: number): string {
  if (width <= 0) return ''
  const size = cells(text)
  if (size <= width) return text + ' '.repeat(width - size)
  const room = width < 2 ? width : width - 1
  let out = ''
  let used = 0
  for (const character of split(text)) {
    const next = cellsOf(character)
    if (used + next > room) break
    out += character
    used += next
  }
  if (width >= 2) {
    out += '…'
    used += 1
  }
  return out + ' '.repeat(width - used)
}

/** Text broken into lines at spaces, none wider than `width`. A word that cannot fit is cut. */
export function wrap(text: string, width: number): string[] {
  const lines: string[] = []
  let line = ''
  for (const word of text.split(' ')) {
    if (line !== '' && cells(line) + 1 + cells(word) > width) {
      lines.push(line)
      line = word
    } else {
      line = line === '' ? word : `${line} ${word}`
    }
  }
  return [...lines, line].map((l) => fit(l, Math.min(width, cells(l))))
}
