/**
 * The lists the mouse wheel scrolls: the list under the pointer, where a
 * tick moves it, and the cards handed where their lists were scrolled to.
 */
import type { Arrangement, Block } from './cards'
import { rowsHeight } from './rows'
import type { ListSpan, Row } from './types'

/**
 * The list the wheel is over: in `rows` as drawn (a diff element takes a row
 * for each of its lines), the card's list at row `row`, cell `column`; null
 * over no list (a row of none, the gap between cards, past the rows).
 */
export function wheelTarget(rows: readonly Row[], row: number, column: number): ListSpan | null {
  if (row < 0) return null
  let at = 0
  for (const r of rows) {
    const tall = rowsHeight([r])
    if (row < at + tall) return r.lists?.find(span => column >= span.from && column < span.to) ?? null
    at += tall
  }
  return null
}

/**
 * Where a wheel tick of `by` rows moves a list: the list under the pointer
 * (`pointer.row` in the window that shows the drawn rows from `offset`) and
 * the first item its window shows next, held inside the list. Null when the
 * page takes the tick instead: over no list, a list that shows whole, or a
 * list already at the end the tick moves toward.
 */
export function wheelMove(rows: readonly Row[], offset: number, pointer: { row: number; column: number }, by: number): { key: string; start: number } | null {
  const span = wheelTarget(rows, offset + pointer.row, pointer.column)
  if (span === null || span.length <= span.shown) return null
  const start = Math.min(Math.max(0, span.start + by), span.length - span.shown)
  return start === span.start ? null : { key: span.key, start }
}

/**
 * `arrangement` with each card handed the first item the wheel scrolled its
 * list to (`scrolls`, by the card's key), for {@link windowOf}; a card
 * the view holds none for windows round the marker.
 */
export function scrolledTo(arrangement: Arrangement, scrolls: Readonly<Record<string, number>>): Arrangement {
  if (Object.keys(scrolls).length === 0) return arrangement
  const each = (blocks: Block[] | undefined): Block[] | undefined =>
    blocks?.map(block => (scrolls[block.key] === undefined ? block : { ...block, make: (inner: number, limit: number) => block.make(inner, limit, scrolls[block.key]) }))
  return {
    ...arrangement,
    left: each(arrangement.left)!,
    ...(arrangement.top === undefined ? {} : { top: each(arrangement.top)! }),
    ...(arrangement.right === undefined ? {} : { right: each(arrangement.right)! }),
    ...(arrangement.float === undefined ? {} : { float: each(arrangement.float)! }),
    ...(arrangement.bottom === undefined ? {} : { bottom: each(arrangement.bottom)! }),
    ...(arrangement.order === undefined ? {} : { order: each(arrangement.order)! }),
    ...(arrangement.rows === undefined ? {} : { rows: arrangement.rows.map(line => each(line)!) }),
  }
}
