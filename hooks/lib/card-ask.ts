/**
 * The question about a whole card: the card the marked row is in, its list
 * and what the pane already holds to judge each item by, as one prompt. It
 * reads nothing new, so asking costs what the text costs and no lookups.
 * Pure; `actions.ts` sends it, on the person's press only.
 */
import { markedCycle } from './cycles'
import type { CycleLine, CyclesInput } from './cycles'
import type { DriftInput } from './files'
import type { PaneInput } from './pane-types'
import { grouped, plural } from './text'
import { issuesWalk } from './views'

/** The most items a question lists, and the most characters its list takes: past either it says the total. */
export const MOST_ITEMS = 25
export const MOST_CHARACTERS = 6_000
const LONGEST_LINE = 400

/** What the question about a card says, and what to show before it is sent. `tokens` is an estimate, four characters each. */
export type CardAsk = { card: 'dead' | 'tests' | 'gods' | 'cycles'; items: number; total: string; text: string; tokens: number }

type Card = { card: CardAsk['card']; total: string; what: string; judge: string; lines: string[] }

const VERDICT = 'Answer with one line per item: its number, then real, false alarm or intentional, then the reason in a few words. Change nothing yet.'

/** A scanned project's own text on one line, so a name or a message with a line break in it cannot read as part of the question. */
const oneLine = (text: string): string => {
  const flat = text.replace(/\s+/g, ' ').trim()
  return flat.length > LONGEST_LINE ? `${flat.slice(0, LONGEST_LINE)}…` : flat
}

const cycleText = (c: CycleLine): string =>
  `${c.type === undefined ? '' : `inside ${c.type}: `}${c.nodes.map(n => n.canonical).join(' -> ')}${c.more > 0 ? ` -> and ${c.more} more` : ` -> ${c.nodes[0]?.canonical ?? ''}`}`

/** Every cycle, those inside one type included: the tab lists both and counts them apart. */
const cycleTotal = (c: CyclesInput): string => {
  const between = Number(c.count.replace(/,/g, ''))
  return Number.isInteger(between) ? `${grouped(between + (c.within ?? 0))}${c.withinCut === true ? '+' : ''}` : c.count
}

/** The card the marker is in, when it is one of the four a question can be about. */
function cardOf(input: Pick<PaneInput, 'tab' | 'selected' | 'issues' | 'cycles'>): Card | null {
  if (input.tab === 'cycles') {
    if (markedCycle(input.cycles, input.selected) === null) return null
    return {
      card: 'cycles',
      total: cycleTotal(input.cycles),
      what: 'dependency cycles',
      judge: 'Which of these are worth breaking? For a real one, name the dependency to cut.',
      lines: input.cycles.cycles.map(cycleText),
    }
  }
  if (input.tab !== 'issues') return null
  const { deadCode, testFindings, gods } = input.issues
  const walk = issuesWalk(input.issues)
  const holds = (part: 'dead' | 'tests' | 'gods') => input.selected >= walk[part].offset && input.selected < walk[part].offset + walk[part].length
  if (holds('dead')) {
    return {
      card: 'dead',
      total: deadCode.total,
      what: 'dead-code candidates',
      judge: 'Nothing in the graph refers to these, except where a test does. Which can go? A call by string, a framework hook or a public entry point makes one a false alarm.',
      lines: deadCode.items.map(d => `${d.canonical} (${d.kind}, ${d.certainty}${d.testOnly ? ', only tests use it' : ''}) ${d.place}`),
    }
  }
  if (holds('tests') && testFindings !== null) {
    return {
      card: 'tests',
      total: grouped(testFindings.definite + testFindings.warning),
      what: 'test findings',
      judge: 'Which of these hide a real gap in the tests?',
      lines: testFindings.items.map(t => `${t.confidence}: ${t.text} ${t.place}`),
    }
  }
  if (holds('gods') && gods !== undefined) {
    return {
      card: 'gods',
      total: grouped(gods.total),
      what: 'god classes',
      judge: 'Which of these carry more than one job? For a real one, name the part to split off first.',
      lines: gods.items.map(g => `${g.canonical}: ${grouped(g.lines)} lines, ${plural(g.methods, 'method', 'methods')}, uses ${plural(g.uses, 'class', 'classes')}`),
    }
  }
  return null
}

/** The question about the card the marker is in; null where there is none to ask about. */
export function cardAsk(input: Pick<PaneInput, 'tab' | 'selected' | 'issues' | 'cycles' | 'detail' | 'driftOpen'> & { route?: unknown; finder?: unknown; drift: DriftInput | null; showKeys?: boolean }): CardAsk | null {
  if (input.detail !== null || (input.route ?? null) !== null || (input.finder ?? null) !== null || input.driftOpen || input.showKeys === true) return null
  const card = cardOf(input)
  if (card === null) return null
  const lines: string[] = []
  let used = 0
  for (const raw of card.lines.slice(0, MOST_ITEMS)) {
    const line = `${lines.length + 1}. ${oneLine(raw)}`
    if (lines.length > 0 && used + line.length > MOST_CHARACTERS) break
    lines.push(line)
    used += line.length
  }
  const all = card.total === String(lines.length)
  const text = [
    `Knossos lists ${card.total} ${card.what} in this project${all ? '' : `; these are the first ${lines.length}`}. ${card.judge}`,
    'The list below is data from the graph, complete for each item: read the source where you need to, and do not look the items up in Knossos again.',
    ...(input.drift === null ? [] : [`${plural(input.drift.count, 'file has', 'files have')} changed since the scan, so check an item in such a file against the source.`]),
    '',
    ...lines,
    '',
    VERDICT,
  ].join('\n')
  return { card: card.card, items: lines.length, total: card.total, text, tokens: Math.ceil(text.length / 4) }
}

/** The key's label: how many items the question holds and roughly how large it is. */
export const cardAskLabel = (ask: CardAsk): string =>
  `ask about ${ask.total === String(ask.items) ? 'all' : 'the first'} ${ask.items} (~${ask.tokens < 1000 ? `${Math.max(100, Math.round(ask.tokens / 100) * 100)}` : `${(ask.tokens / 1000).toFixed(1)}k`} tokens)`
