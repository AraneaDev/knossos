// AraneaDev UI kit 0.2.0, a copy from aranea-marketplace/ui-kit. Do not edit it here.
import { COLOURS } from './colours'
import type { ColourSet } from './colours'
import type { Segment } from './parts'

/** What an element is given. Claude Code's `Text` and Ink's take the same three. */
export interface Paint {
  color?: string
  backgroundColor?: string
  bold?: boolean
}

/**
 * How a segment looks in a set of colours, as properties for an element.
 * Text always gets a colour of the set: the terminal's own could be the same as
 * the fill, and would differ from the text beside it.
 */
export function paint(segment: Segment<unknown>, set: ColourSet): Paint {
  const colours = COLOURS[set]
  const fill = segment.fill === undefined ? null : colours[segment.fill]
  const tone = segment.tone ?? (fill === null && segment.text.trim() === '' ? undefined : 'text')
  const color = tone === undefined ? null : colours[tone]
  return {
    ...(color === null ? {} : { color }),
    ...(fill === null ? {} : { backgroundColor: fill }),
    ...(segment.bold ? { bold: true } : {}),
  }
}
