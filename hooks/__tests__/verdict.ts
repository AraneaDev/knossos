import { paneFacts } from './coverage'

/** `session-verdict`'s answer for a session that began at `s1`, with nothing to report. */
export const verdict = (over: Record<string, unknown> = {}): string =>
  JSON.stringify({
    ...paneFacts,
    status: 'ok',
    since: 's1',
    snapshot_id: 's1',
    began: 1,
    exact: true,
    worse: [],
    better: [],
    reach: [],
    untested: [],
    totals: { worse: 0, better: 0, reach: 0, untested: 0 },
    partial: [],
    ...over,
  })
