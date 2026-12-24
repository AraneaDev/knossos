/**
 * The key list `h` opens and the key table in the pane's documentation say
 * the same thing: the same keys in the same order, each with the same words.
 * The documentation may link a phrase or set a key in code; the words stay
 * the pane's.
 */
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { describe, expect, it } from 'vitest'
import { besideRows } from './cards'
import { keysBlock, padded } from './chrome'

const DOCS = fileURLToPath(new URL('../../docs/claude-code/pane/index.md', import.meta.url))

/** The pane's key list for the Claude Code host, one [key, action] a key, on a pane wide enough that nothing wraps. */
function paneRows(): [string, string][] {
  const section = keysBlock().make(10_000, 10_000)
  expect(section).not.toBeNull()
  // The key rows; the note under them, after a blank row, is no key.
  const body = (section!.body as { key: string; segments: { text: string }[] }[]).filter(row => row.key.startsWith('help-'))
  return body.map(row => [row.segments[1]!.text.trim(), row.segments[2]!.text] as [string, string]).filter(([key]) => key !== '')
}

/** The rows of the documentation's key table, with links reduced to their text and code marks dropped. */
function docRows(): [string, string][] {
  const text = readFileSync(DOCS, 'utf8')
  const start = text.indexOf('| key ')
  expect(start).toBeGreaterThan(-1)
  const plain = (cell: string): string => cell.replace(/\[([^\]]*)\]\([^)]*\)/g, '$1').replace(/`/g, '').trim()
  return text
    .slice(start)
    .split('\n')
    .slice(2)
    .filter((_, i, lines) => lines.slice(0, i + 1).every(line => line.startsWith('|')))
    .map(line => line.split('|').slice(1, -1).map(plain) as [string, string])
}

describe('the key list and the key table in the documentation', () => {
  it('name the same keys in the same order, each with the same words', () => {
    const pane = paneRows()
    expect(pane.length).toBeGreaterThan(15)
    expect(docRows()).toEqual(pane)
  })

  it('say the back press leaves a route as well as a detail', () => {
    expect(paneRows().find(([key]) => key === 'b')?.[1]).toBe('back from a detail or a route')
  })

  it('lists z and i on Notes', () => {
    const rows = paneRows()
    expect(rows.find(([key]) => key === 'z')?.[1]).toBe('on Notes: write every note to knossos-notes.json in the project root')
    expect(rows.find(([key]) => key === 'i')?.[1]).toBe('on Notes: import knossos-notes.json from the project root; shows what changes, y imports')
  })

  it('binds no key to two different actions', () => {
    const seen = new Map<string, string>()
    for (const [keys, what] of paneRows()) {
      // Rows like "n s x" list several keys; the same letter may recur only where the tab differs ("on Hubs" / "on Notes").
      const scope = /^on (\w+)/.exec(what)?.[1] ?? ''
      for (const key of keys.split(' ')) {
        const id = `${scope}:${key}`
        expect(seen.has(id), `${id} is bound twice`).toBe(false)
        seen.set(id, what)
      }
    }
  })
})

describe('padded', () => {
  it('keeps an empty field, the note about to be typed, and drops only empty text', () => {
    const field = { text: '', field: { id: 'note', value: '', placeholder: 'what to remember' } }
    expect(padded({ key: 'note-field', segments: [{ text: 'note' }, { text: '' }, field] }, 2).segments).toEqual([{ text: '  ' }, { text: 'note' }, field])
  })
})

describe('besideRows', () => {
  it('keeps an empty field in the left column', () => {
    const field = { text: '', field: { id: 'filter', value: '', placeholder: 'part of a name' } }
    const [row] = besideRows([{ key: 'l', segments: [field] }], [{ key: 'r', segments: [{ text: 'right' }] }], 10, 1)
    expect(row!.segments[0]).toEqual(field)
  })
})
