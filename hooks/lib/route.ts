/**
 * The path explorer: how one component reaches another (`knossos
 * path-between`), drawn as a chain of boxes down the pane, each hop's
 * arrow labelled with its kind and the file and line it is written at.
 *
 * Pure. A head card says which two were picked and how the search went (in
 * the warning colour when only the other way had a route); every route
 * found is listed under it, each a press that draws it instead; the chosen
 * route is the diagram below that list. Every box is a row the marker walks and `o`
 * opens as its detail.
 */
import type { PathBetween, RouteState } from '../../types'
import { noteOf } from './cards'
import type { Arrangement, Block } from './cards'
import { box, boxWidth, canvas, DIAGRAM_MIN, dotted, doubled, LABEL_MAX, line, toRows, write } from './diagram'
import type { Canvas } from './diagram'
import { boundaryColour, boundaryLabel, FAINT, NO_HUES, SECONDARY, STATUS_COLOURS } from './palette'
import type { Hues } from './palette'
import { button, segmentsWidth, tintedRow } from './rows'
import { chip } from './chips'
import { cells, displayName, fit, placeSegments, plural, spaces } from './text'
import { placeText } from './paths'
import { atBody, bodyText, gutter, GUTTER } from './spacing'
import type { Loc, Row, Segment } from './types'
import { locIn } from './views'
import type { Openable } from './views'
import { CARD_ICON, PLACE, SEVERITY } from './marks'
import { busy } from './motion'

/** One component on a route. */
export type RouteNode = { name: string; canonical: string; kind: string; boundary: string | null }
/**
 * One hop of a route: its kind, where it is written, how sure it is,
 * whether no edge holds it but the graph's reading does (`derived`: an
 * interface method to the one implementing it), whether it only says two
 * names are one thing (`step` `identity`), and where the fact came from
 * (`origin`, `enricher` for one an external enricher added).
 */
export type RouteHop = { kind: string; place: string; loc: Loc | null; confidence?: string; derived?: boolean; step?: string; origin?: string }

/** Whether a hop says its two ends are one thing under two names, rather than one reaching the other. */
const isIdentity = (hop: RouteHop): boolean => hop.step === 'identity'

/**
 * What a hop's label says: its kind (`same as` for an identity hop), how sure
 * it is when it is not certain, whether it is derived or enriched, and where
 * it is written.
 */
const hopText = (hop: RouteHop, place = true): string =>
  [
    isIdentity(hop) ? 'same as' : hop.kind,
    ...(hop.confidence === undefined || hop.confidence === 'certain' ? [] : [hop.confidence]),
    ...(hop.derived === true ? ['derived'] : []),
    ...(hop.origin === 'enricher' ? ['enricher'] : []),
    ...(place && hop.place !== '' ? [hop.place] : []),
  ].join(' · ')

/** The arrow a hop is drawn with as a line of text: doubled for an identity, dotted for a derived hop. */
const hopArrow = (hop: RouteHop): string => (isIdentity(hop) ? '⇓' : hop.derived === true ? '⇣' : '↓')

/** The route view's input. */
export type RouteInput = {
  from: string
  to: string
  loading: boolean
  /** What to say about the search, a sentence each; the last in the warning tone when `warn`. */
  said: string[]
  warn: boolean
  routes: { nodes: RouteNode[]; hops: RouteHop[] }[]
  /** The route drawn, an index into `routes`. */
  index: number
  truncated: boolean
}

/** The route view of the stored answer, for the ends picked (shown by their labels); `root` places each hop's file. */
export function routeInput(state: RouteState | null, from: { name: string; label: string }, to: { name: string; label: string }, index: number, root: string | null): RouteInput {
  const base = { from: from.label, to: to.label, routes: [], index: 0, truncated: false }
  if (state === null || state.from !== from.name || state.to !== to.name || (state.phase === 'loading' && state.answer === null)) return { ...base, loading: true, said: [busy(`Looking for a route from ${from.label} to ${to.label}…`)], warn: false }
  const answer: PathBetween | null = state.answer
  if (answer === null) return { ...base, loading: false, said: ['knossos did not answer; the route is looked for again with the next snapshot.'], warn: true }
  if (answer.status === 'not-found' || answer.status === 'ambiguous') {
    const end = answer.unresolved === 'to' ? to.label : from.label
    return { ...base, loading: false, said: [answer.status === 'not-found' ? `knossos knows no component called ${end}.` : `More than one component goes by ${end}; pick it from the finder by its full name.`], warn: true }
  }
  if (answer.status !== 'ok') return { ...base, loading: false, said: [answer.reason ?? 'knossos did not look for a route.'], warn: true }
  const routes = answer.routes.map(r => ({
    nodes: r.nodes.map(n => ({ name: displayName(n), canonical: n.canonical_name, kind: n.kind, boundary: n.boundary })),
    hops: r.hops.map(h => ({ kind: h.kind, place: placeText(h.path, h.line), loc: locIn(root, h.path, h.line), confidence: h.confidence, derived: h.derived === true, ...(h.step === undefined ? {} : { step: h.step }), ...(h.origin === undefined ? {} : { origin: h.origin }) })),
  }))
  const shown = Math.min(Math.max(0, index), Math.max(0, routes.length - 1))
  const depth = `within ${plural(6, 'hop', 'hops')}`
  if (routes.length === 0 && answer.answer && answer.answer.state !== 'complete') return { ...base, loading: false, said: ['The search could not establish whether a route exists.'], warn: true }
  if (routes.length === 0) return { ...base, loading: false, said: [`No route from ${from.label} to ${to.label}, either way, ${depth}.`], warn: true }
  const found = `${plural(routes.length, 'route', 'routes')}${answer.truncated ? ' (the search stopped at its bounds)' : ''}, the strongest first.`
  const said = answer.reversed && !answer.truncated ? [`No route from ${from.label} to ${to.label} ${depth}; ${to.label} reaches ${from.label}: ${found}`] : [`${found}`]
  return { ...base, loading: state.phase === 'loading', said, warn: answer.reversed, routes, index: shown, truncated: answer.truncated }
}

/** The components of the route drawn: what the marker walks, first to last. */
export const routeList = (input: RouteInput): Openable[] => (input.routes[input.index]?.nodes ?? []).map(n => ({ name: n.name, canonical: n.canonical }))

/** Rows a box and the hop under it take: the box, the line, the arrowhead. */
const STEP = 5

/**
 * One route as boxes down the width, each its component's name in a frame
 * of its boundary's colour, the hop from it to the next an arrow labelled
 * with the kind and the place. The marked box is the accent. Narrower than
 * {@link DIAGRAM_MIN}, the same as lines of text.
 */
export function routeRows(route: { nodes: RouteNode[]; hops: RouteHop[] }, columns: number, selected: number, hues: Hues = NO_HUES): Row[] {
  return routeDiagram(route, columns, selected, hues).rows
}

/** {@link routeRows} with the canvas it was drawn on (null when drawn as text), for the checks every diagram keeps. */
export function routeDiagram(route: { nodes: RouteNode[]; hops: RouteHop[] }, columns: number, selected: number, hues: Hues = NO_HUES): { rows: Row[]; canvas: Canvas | null } {
  if (columns < DIAGRAM_MIN) {
    const rows = route.nodes.flatMap((n, i): Row[] => {
      const own = chip(n.boundary, hues)
      const named: Row = { key: `route-node-${i}`, segments: [...gutter(i === selected), button(`row:${i}`, fit(n.name, Math.max(4, columns - GUTTER - segmentsWidth(own) - 1))), ...(own.length > 0 ? [{ text: ' ' }, ...own] : [])] }
      const hop = route.hops[i]
      // A derived hop is a dotted arrow (no edge holds it), an identity hop a double one: at the body, under the name it leaves.
      return hop === undefined ? [named] : [named, { key: `route-hop-${i}`, segments: atBody([{ text: `${hopArrow(hop)} `, color: FAINT }, { text: fit(hopText(hop), Math.max(1, columns - GUTTER - 2)), dim: true }]) }]
    })
    return { rows, canvas: null }
  }
  const label = Math.min(LABEL_MAX, Math.max(...route.nodes.map(n => cells(n.name))))
  const width = Math.min(columns, boxWidth(label))
  const centre = Math.floor(width / 2)
  const c = canvas(columns, route.nodes.length * STEP - 2)
  route.nodes.forEach((n, i) => {
    const y = i * STEP
    const colour = boundaryColour(n.boundary, hues)
    box(c, 0, y, width, { key: `route-${i}`, label: n.name, ...(colour === undefined ? {} : { color: colour }), press: { id: `row:${i}`, label: n.name }, selected: i === selected })
    // The boundary beside the box, in its colour's swatch, where the width leaves room.
    const own = n.boundary === null ? '' : boundaryLabel(n.boundary, hues)
    const beside = columns - width - 2
    if (own !== '' && beside >= 6) write(c, width + 2, y + 1, [{ text: PLACE.swatch.glyph, ...(colour === undefined ? { dim: true } : { color: colour }) }, { text: ` ${fit(own, beside - 2)}`, dim: true }])
    const hop = route.hops[i]
    if (hop === undefined) return
    line(c, [[centre, y + 2], [centre, y + 4]], { color: FAINT }, true)
    // A derived hop runs dotted down to its arrowhead (no edge holds it), an identity hop doubled.
    if (isIdentity(hop)) for (const at of [y + 2, y + 3]) doubled(c, centre, at)
    else if (hop.derived === true) for (const at of [y + 2, y + 3]) dotted(c, centre, at)
    const room = columns - centre - 3
    if (room > 4) {
      const kind = fit(hopText(hop, false), room)
      // Its place in the pane's one form, cut from its front so the file name and line stay.
      const place = hop.place === '' || cells(kind) + 3 >= room ? [] : [{ text: ' · ', dim: true }, ...placeSegments(hop.place, room - cells(kind) - 3).map(s => ({ ...s, dim: true }))]
      write(c, centre + 2, y + 3, [{ text: kind, color: SECONDARY }, ...place])
    }
  })
  return { rows: toRows(c, 'route'), canvas: c }
}

/**
 * The path explorer's cards: the ends and how the search went, every
 * route found (each a press that draws it), and the route drawn.
 */
export function routeArrangement(input: RouteInput, selected: number, hues: Hues = NO_HUES): Arrangement {
  const head: Block = {
    key: 'route',
    make: columns => ({
      key: 'route',
      named: true,
      title: `${input.from} → ${input.to}`,
      ...(input.loading ? { note: noteOf(busy('looking…')) } : {}),
      // The warning's mark in the gutter, as every warning line's.
      body: input.said.flatMap((text, i) => bodyText(`route-said-${i}`, text, columns, input.warn ? { color: STATUS_COLOURS.warn } : { dim: true }, input.warn ? { text: SEVERITY.warn.glyph, color: STATUS_COLOURS.warn } : undefined)),
    }),
  }
  const route = input.routes[input.index]
  if (route === undefined) return { left: [head] }
  const drawn: Block = {
    key: 'route-drawn',
    // The boxes start on the card's margin, as every diagram does; a pane too narrow for them lists the route, its marker in the gutter.
    make: columns => ({ key: 'route-drawn', title: input.routes.length > 1 ? `Route ${input.index + 1}` : 'Route', note: noteOf(plural(route.hops.length, 'hop', 'hops')), glyph: CARD_ICON.route, body: routeRows(route, columns, selected, hues) }),
  }
  const others: Block = {
    key: 'route-others',
    make: columns =>
      input.routes.length < 2
        ? null
        : {
            key: 'route-others',
            title: 'Every route found',
            note: noteOf(String(input.routes.length)),
            body: input.routes.map((r, i): Row => {
              const on = i === input.index
              // The routes all start alike: each is told from the last component they share, so the list reads by where they part.
              const from = Math.max(0, shared(input.routes) - 1)
              const chain = `${from > 0 ? '… → ' : ''}${r.nodes.slice(from).map(n => n.name).join(' → ')}`
              // Its number in the gutter, where a row's mark stands.
              const lead: Segment[] = gutter(on, { text: `${i + 1}`, dim: true })
              const hops = ` · ${plural(r.hops.length, 'hop', 'hops')}`
              const text = fit(chain, Math.max(4, columns - segmentsWidth(lead) - cells(hops)))
              const segments: Segment[] = [...lead, button(`route-pick:${i}`, text), { text: hops, dim: true }, { text: spaces(columns - segmentsWidth(lead) - cells(text) - cells(hops)) }]
              return tintedRow(`route-other-${i}`, segments, on)
            }),
          },
  }
  // The list of routes first: the route drawn is the card that takes the pane's height.
  return { top: [head], left: [others, drawn] }
}

/** How many components, from the first, every route shares. */
function shared(routes: { nodes: RouteNode[] }[]): number {
  const first = routes[0]?.nodes ?? []
  let n = 0
  while (n < first.length && routes.every(r => r.nodes[n]?.canonical === first[n]!.canonical)) n++
  return routes.length > 1 ? n : 0
}
