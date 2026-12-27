/**
 * The question about a whole card: the card the marked row is in, its list
 * and what the pane already holds to judge each item by, as one prompt. It
 * reads nothing new, so asking costs what the text costs and no lookups.
 * Pure; `actions.ts` sends it, on the person's press only.
 */
import { verdictItems } from './verdict'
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

/** How a line ends that does not hold all of its item. */
const CUT = '… (cut)'

/** What the question about a card says, and what to show before it is sent. `tokens` is an estimate, four characters each. */
export type CardAsk = { card: 'dead' | 'tests' | 'gods' | 'long' | 'cycles' | 'verdict'; items: number; total: string; text: string; tokens: number }

type Card = { card: CardAsk['card']; total: string; what: [one: string, many: string]; judge: string; lines: string[]; keep?: string }

const VERDICT = 'Answer with one line per item: its number, then real, false alarm or intentional, then the reason in a few words. Change nothing yet.'

/** How a verdict is kept, once the person agreed: each list by the way it already leaves accepted items out. */
const keep = (how: string): string => `Then offer to record the false alarms and the intentional ones, so the next scan of this list leaves them out. Only if I agree: ${how}`

/** A scanned project's own text on one line and without control or direction marks, so nothing in a name or a message can read as part of the question. */
const oneLine = (text: string): string => {
  const flat = text.replace(/\s+/g, ' ').replace(/[\p{Cc}\p{Cf}]/gu, '').trim()
  return flat.length > LONGEST_LINE ? `${flat.slice(0, LONGEST_LINE)}${CUT}` : flat
}

/** A cycle's size and its members in order; one too long for a line ends after a whole member and says how many follow. */
const cycleText = (c: CycleLine): string => {
  const names = c.nodes.map(n => oneLine(n.canonical))
  let shown = 0
  let used = 0
  while (shown < names.length && (shown === 0 || used + names[shown]!.length + 4 <= LONGEST_LINE - 100)) used += names[shown++]!.length + 4
  const more = c.size - shown
  return `${c.type === undefined ? '' : `inside ${c.type}: `}${plural(c.size, 'member', 'members')}: ${names.slice(0, shown).join(' -> ')} -> ${more > 0 ? `and ${more} more${CUT}` : names[0] ?? ''}`
}

/** Every cycle, those inside one type included: the tab lists both and counts them apart. A search that was cut gives a floor. */
const cycleTotal = (c: CyclesInput): string => {
  const cut = c.withinCut === true || !/^[\d,]+$/.test(c.count)
  const between = Number(c.count.replace(/\D/g, ''))
  return `${grouped(between + (c.within ?? 0))}${cut ? '+' : ''}`
}

/** The card the marker is in, when it is one a question can be about. */
function cardOf(input: Pick<PaneInput, 'tab' | 'selected' | 'issues' | 'cycles' | 'verdict'>): Card | null {
  // The Overview has one list to judge: what this session made worse, wherever the marker is.
  if (input.tab === 'overview') {
    const lines = verdictItems(input.verdict ?? null)
    if (lines.length === 0) return null
    return {
      card: 'verdict',
      total: `${grouped(lines.length)}${input.verdict?.cut.has('worse') || input.verdict?.cut.has('untested') ? '+' : ''}`,
      what: ['thing this session made worse or left untested', 'things this session made worse or left untested'],
      judge: 'Which of these are worth fixing before the work is done?',
      lines,
    }
  }
  if (input.tab === 'cycles') {
    if (markedCycle(input.cycles, input.selected) === null) return null
    return {
      card: 'cycles',
      total: cycleTotal(input.cycles),
      what: ['dependency cycle', 'dependency cycles'],
      judge: 'Which of these are worth breaking? For a real one, name the dependency to cut.',
      lines: input.cycles.cycles.map(cycleText),
    }
  }
  if (input.tab !== 'issues') return null
  const { deadCode, testFindings, gods, long } = input.issues
  const walk = issuesWalk(input.issues)
  const holds = (part: 'dead' | 'tests' | 'gods' | 'long') => input.selected >= walk[part].offset && input.selected < walk[part].offset + walk[part].length
  if (holds('dead')) {
    return {
      card: 'dead',
      total: deadCode.total,
      what: ['dead-code candidate', 'dead-code candidates'],
      judge: 'Nothing in the graph refers to these, except where a test does. Which can go? A call by string, a framework hook or a public entry point makes one a false alarm.',
      lines: deadCode.items.map(d => `${d.canonical} (${d.kind}, ${d.certainty}${d.testOnly ? ', only tests use it' : ''}) ${d.place}`),
      keep: keep('call annotate_component once per kind and reason, with the rest of the group in `also` and execute.'),
    }
  }
  if (holds('tests') && testFindings !== null) {
    return {
      card: 'tests',
      total: grouped(testFindings.definite + testFindings.warning),
      what: ['test finding', 'test findings'],
      judge: 'Which of these hide a real gap in the tests?',
      lines: testFindings.items.map(t => `${t.confidence}: ${t.text} ${t.place}`),
      keep: keep('add them to test_finding_suppressions in knossos.json, each with its rule, path and reason; audit_tests names the rule. An entry covers every finding of its rule in that path, so skip one that would hide a real finding.'),
    }
  }
  if (holds('gods') && gods !== undefined) {
    return {
      card: 'gods',
      total: `${grouped(gods.total)}${gods.searched ? '' : '+'}`,
      what: ['god class', 'god classes'],
      judge: 'Which of these carry more than one job? For a real one, name the part to split off first.',
      lines: gods.items.map(g => `${g.canonical}: ${grouped(g.lines)} lines, ${plural(g.methods, 'method', 'methods')}, uses ${plural(g.uses, 'class', 'classes')}${g.loc === null ? '' : ` ${g.loc.path}:${g.loc.line ?? 1}`}`),
      keep: keep('add them to god_class_suppressions in knossos.json, each with its component and reason.'),
    }
  }
  if (holds('long') && long !== undefined) {
    return {
      card: 'long',
      total: grouped(long.total),
      what: ['long function', 'long functions'],
      judge: 'Which of these are hard to follow or change because of their length? For a real one, name the first step to take out.',
      lines: long.items.map(f => `${f.canonical} ${f.place}: ${grouped(f.lines)} lines of its own, the limit is ${f.limit}`),
      keep: keep('call annotate_component with kind intended_length, once per reason, with the rest of the group in `also` and execute.'),
    }
  }
  return null
}

/** The question about the card the marker is in; null where there is none to ask about. */
export function cardAsk(input: Pick<PaneInput, 'tab' | 'selected' | 'issues' | 'cycles' | 'detail' | 'driftOpen' | 'verdict'> & { route?: unknown; finder?: unknown; drift: DriftInput | null; showKeys?: boolean }): CardAsk | null {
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
  const cut = lines.some(l => l.endsWith(CUT))
  const text = [
    `Knossos lists ${card.total} ${card.total === '1' ? card.what[0] : card.what[1]}${card.card === 'verdict' ? '' : ' in this project'}${all ? '' : `; these are the first ${lines.length}`}. ${card.judge}`,
    `The list below is data from the graph. Read the source where you need to, and do not look an item up in Knossos again${cut ? ` unless its line ends in "${CUT}"` : ''}.`,
    ...(input.drift === null ? [] : [`${plural(input.drift.count, 'file has', 'files have')} changed since the scan, so check an item in such a file against the source.`]),
    '',
    ...lines,
    '',
    VERDICT,
    ...(card.keep === undefined ? [] : [card.keep]),
  ].join('\n')
  return { card: card.card, items: lines.length, total: card.total, text, tokens: Math.ceil(text.length / 4) }
}

/** The key's label: how many items the question holds and roughly how large it is. */
export const cardAskLabel = (ask: CardAsk): string =>
  `ask about ${ask.total === String(ask.items) ? 'all' : 'the first'} ${ask.items} (~${ask.tokens < 950 ? Math.max(100, Math.round(ask.tokens / 100) * 100) : `${(Math.round(ask.tokens / 100) / 10).toFixed(1)}k`} tokens)`
