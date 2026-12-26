/** A made-up verdict over the dashboard's real files, one line of each kind the pane's "This session" card has. */
export function sampleVerdict(dashboard) {
  const [a, b, c] = (dashboard.fan_in ?? []).map(f => f.path)
  const at = (path, over) => ({ name: `${path}#sample`, path, line: 12, ...over })
  return {
    worse: [at(b, { type: 'cycle', change: 'new', members: [`${a}#Reader`, `${b}#Writer`] }), at(a, { type: 'long', change: 'grew', from: 214, to: 268 }), at(c, { type: 'dead', change: 'new' })],
    better: [at(c, { type: 'god', change: 'gone' })],
    untested: [at(b, { name: `${b}#settle` })],
    reach: [at(a, { type: 'dependents', change: 'grew', from: 8, to: 14 })],
    aside: 2,
    cut: new Set(),
    from: null,
    partial: [],
    mixed: false,
  }
}
