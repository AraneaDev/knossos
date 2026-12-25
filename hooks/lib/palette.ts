/**
 * The pane's colours by name. A name is a Claude Code theme key or a ground of
 * the pane's own; `inks.ts` says what each looks like. In the dark and light
 * themes with true colour that is the AraneaDev house style. Everywhere else
 * it is the person's own theme (daltonized, ANSI).
 *
 * Colour marks what matters: a boundary, a status, the selection. Titles are
 * violet, the selection and the keys mint, a warning amber, an error red.
 * Secondary text stays `inactive`, tracks, rules and empty cells `subtle`.
 *
 * Kept apart from the layout so every view colours a boundary the same way.
 */
import type { Dashboard } from '../../types'

/** Headings and numbers. */
export const HEADING = 'text'
/** Secondary text: notes, column titles, labels before a value. */
export const SECONDARY = 'inactive'
/** The faintest ink: bar tracks, rules, an empty heat cell. */
export const FAINT = 'subtle'
/** The selection marker, the active tab and the heat map's hue. */
export const ACCENT = 'suggestion'

/**
 * The few backgrounds the pane lays: the marked row's and the open tab's
 * ground, a panel's, and a changed row's. `ON_FILL` is text on a solid fill.
 */
export const SELECTED_BG = 'selected'
/** The ground a row changed by the latest scan is lit on for a moment: a cool tint, apart from the marked row's and the footer bar's. */
export const FLASH_BG = 'memoryBackgroundColor'
/** The ground of a panel: a tile, a card of text, a hover card. */
export const CARD_BG = 'panel'
/** Every second row of a list with columns. */
export const STRIPE_BG = 'stripe'
export const ON_FILL = 'inverseText'

export const STATUS_COLOURS = { ok: 'success', warn: 'warning', alert: 'error' } as const
export type Tone = keyof typeof STATUS_COLOURS

/** A card's title and the names of columns: violet. */
export const TITLE = 'claude'

/**
 * The edge of a stat tile when nothing is wrong with it, for the figures that
 * are a status: no cycles and no issues is good. A tone (some above zero)
 * still wins; every other tile's edge is a title's violet.
 */
export const STAT_HUES = { cycles: STATUS_COLOURS.ok, issues: STATUS_COLOURS.ok } as const

/** Cool to hot, the order {@link heat} steps through. */
const HEAT = [ACCENT, STATUS_COLOURS.ok, STATUS_COLOURS.warn, STATUS_COLOURS.alert] as const

/** Bucket `bucket` of `of`, shaded cool to hot: the first in the accent, the last in the error colour. */
export function heat(bucket: number, of: number): string {
  if (of <= 1) return HEAT[0]
  return HEAT[Math.round((Math.max(0, Math.min(bucket, of - 1)) * (HEAT.length - 1)) / (of - 1))]!
}

/**
 * Seven of the eight colours Claude Code tells subagents apart by, themed
 * per theme, blue first: the largest boundaries get the colours least like a
 * status. Red is left out: on this pane red means an error or a policy
 * violation, so no boundary is ever drawn in it. Pink, the one nearest the
 * error colour in the dark themes, comes last, so only a seventh boundary
 * gets it.
 */
export const BOUNDARY_COLOURS = [
  'blue_FOR_SUBAGENTS_ONLY',
  'purple_FOR_SUBAGENTS_ONLY',
  'cyan_FOR_SUBAGENTS_ONLY',
  'orange_FOR_SUBAGENTS_ONLY',
  'green_FOR_SUBAGENTS_ONLY',
  'yellow_FOR_SUBAGENTS_ONLY',
  'pink_FOR_SUBAGENTS_ONLY',
] as const

/**
 * Each boundary's colour by its full name (the project's largest
 * boundaries, largest first), the labels that had to be told apart
 * (`labels`, by full name; see {@link labelsOf}), and the names the project
 * declared (`declared`): a declared name may look inferred (`ns:Cli`).
 */
export type Hues = ReadonlyMap<string, string> & { readonly labels?: ReadonlyMap<string, string>; readonly declared?: ReadonlySet<string> }
export const NO_HUES: Hues = new Map()

/** Whether a boundary was inferred: its name carries the source it came from (`namespace:`, `module:`). */
const inferred = (name: string): boolean => /^[a-z][a-z0-9-]*:/.test(name)

/**
 * The names of the project's declared boundaries: every one the dashboard
 * names as declared, and those its short list marks so (all an older
 * knossos sends).
 */
export function declaredOf(d: Pick<Dashboard, 'boundaries'>): Set<string> {
  return new Set([...(d.boundaries?.declared ?? []), ...(d.boundaries?.items ?? []).filter(b => b.source === 'explicit').map(b => b.name)])
}

/**
 * The two figures the Overview's boundaries tile and the Boundaries tab say:
 * how many boundaries the project declares, and how many inferred ones label
 * a component (together, what the heat map lists), each with whether it is a
 * floor. Null when the knossos that answered does not count the inferred
 * ones (an older one): then neither place splits its figure, rather than
 * read a missing count as none.
 */
export function boundaryCounts(d: Pick<Dashboard, 'boundaries'>): { declared: number; declaredMore: boolean; inferred: number; inferredMore: boolean } | null {
  const b = d.boundaries
  if (b?.inferred === undefined) return null
  return { declared: declaredOf(d).size, declaredMore: b.declared_truncated === true, inferred: b.inferred.length, inferredMore: b.inferred_truncated === true }
}

/**
 * The project's boundaries in a stable order, the first eight each given a
 * colour of their own: declared boundaries first (the ones a person named
 * and counts), then inferred ones, each group largest first, ties by name.
 * Sizes come from the boundary list and the dependency matrix, whichever
 * counts more.
 */
export function huesOf(d: Pick<Dashboard, 'boundaries' | 'boundary_matrix'>): Hues {
  const sizes = new Map<string, number>()
  const add = (name: string, members: number) => sizes.set(name, Math.max(members, sizes.get(name) ?? 0))
  d.boundaries?.items.forEach(b => add(b.name, b.members))
  d.boundary_matrix?.boundaries.forEach((name, i) => add(name, d.boundary_matrix?.members[i] ?? 0))
  const declared = declaredOf(d)
  const rank = (name: string) => (declared.has(name) ? 0 : 1)
  const order = [...sizes.entries()].sort((a, b) => rank(a[0]) - rank(b[0]) || b[1] - a[1] || a[0].localeCompare(b[0])).map(([name]) => name)
  const hues: Map<string, string> & { labels?: ReadonlyMap<string, string>; declared?: ReadonlySet<string> } = new Map(order.slice(0, BOUNDARY_COLOURS.length).map((name, i) => [name, BOUNDARY_COLOURS[i]!]))
  hues.labels = labelsOf([...order, ...declared])
  hues.declared = declared
  return hues
}

/**
 * The labels that would read as one boundary, told apart: when two names
 * shorten to labels that differ at most in case (`namespace:Knossos` and
 * `composer:knossos/core` both to "knossos"), each inferred one keeps its
 * source (`namespace:Knossos`, `composer:knossos`), and a declared one stays
 * as written. Labels that collide on nothing are not listed.
 */
export function labelsOf(names: Iterable<string>): Map<string, string> {
  const groups = new Map<string, Set<string>>()
  for (const name of names) {
    const key = boundaryLabel(name).toLowerCase()
    if (key !== '') groups.set(key, (groups.get(key) ?? new Set()).add(name))
  }
  const labels = new Map<string, string>()
  for (const group of groups.values()) {
    if (group.size < 2) continue
    for (const name of group) {
      if (inferred(name)) labels.set(name, `${name.slice(0, name.indexOf(':'))}:${boundaryLabel(name)}`)
    }
  }
  return labels
}

/** FNV-1a over the UTF-16 code units: stable across runs and machines. */
function hash(text: string): number {
  let h = 0x811c9dc5
  for (let i = 0; i < text.length; i++) {
    h ^= text.charCodeAt(i)
    h = Math.imul(h, 0x01000193) >>> 0
  }
  return h
}

/**
 * A boundary's colour, by its full name: its place among the project's
 * largest; else, for a declared boundary past them or one the dashboard did
 * not list, one picked by its name. An inferred boundary that got no place
 * of its own, and none at all, are drawn neutral (undefined): a colour
 * shared by chance would claim a kinship that is not there.
 */
export function boundaryColour(name: string | null | undefined, hues: Hues = NO_HUES): string | undefined {
  if (name === null || name === undefined || name === '') return undefined
  const own = hues.get(name)
  if (own !== undefined || (inferred(name) && hues.declared?.has(name) !== true)) return own
  return BOUNDARY_COLOURS[hash(name) % BOUNDARY_COLOURS.length]
}

/**
 * A boundary's name as the pane prints it. Inferred boundaries carry their
 * source and any merged siblings (`module:hooks (+typescript:hooks/tsconfig.json)`,
 * `node:@scope/scanner`); the label keeps the part a person recognises
 * (`hooks`, `scanner`). Declared names have neither and print as written.
 * With `hues`, a label the project has two of keeps its source ({@link labelsOf}).
 */
export function boundaryLabel(name: string | null | undefined, hues: Hues = NO_HUES): string {
  if (name === null || name === undefined) return ''
  const told = hues.labels?.get(name)
  if (told !== undefined) return told
  const bare = name.replace(/\s*\(\+.*\)$/, '').replace(/^[a-z][a-z0-9-]*:/, '')
  const last = bare.slice(bare.lastIndexOf('/') + 1)
  return last === '' ? bare : last
}
