import { bodyLine, GUTTER, wrapValue } from './spacing'
import { plural } from './text'
import type { Block } from './cards'
import type { FileDetail, PaneList } from '../../types'

export type HistoryInput = {
  historical?: FileDetail['historical']
  leadCounts?: PaneList
  historyFailure?: string
}

/** Keep quoted paths reversible when wrapValue reduces each whitespace run to one space. */
function quotedPath(path: string): string {
  return JSON.stringify(path).replace(/\s+/gu, run => run === ' ' ? run :
    Array.from(run, char => '\\u' + char.charCodeAt(0).toString(16).padStart(4, '0')).join(''))
}

/** History is an independent page of observations. It never enters the dependency walk. */
export function historyBlocks(detail: HistoryInput): Block[] {
  const { historical: result, leadCounts: counts, historyFailure } = detail
  if (!result && !historyFailure) return []
  const lines: string[] = []
  if (!result?.history.available) {
    const requested = result?.history.requested_days
    lines.push(['History unavailable', historyFailure || result?.history.state || 'unreadable', requested && `${requested} days requested`].filter(Boolean).join(' · '))
  } else {
    const { history: h, activity: a, related } = result
    const days = h.requested_days === h.covered_days ? h.covered_days : `${h.covered_days} of ${h.requested_days}`
    const why = h.reasons.join(', ').replaceAll('_', ' ')
    lines.push([typeof days === 'number' ? plural(days, 'day', 'days') : `${days} days`, why, 'Co-edits alone establish no dependency'].filter(Boolean).join(' · '))
    lines.push(a.commit_count === null ? 'Activity unknown' : [
      plural(a.commit_count, 'commit', 'commits'), a.author_count === null ? '' : plural(a.author_count, 'author', 'authors'),
      a.last_changed_at ? 'last ' + a.last_changed_at.slice(0, 10) : '',
    ].filter(Boolean).join(' · '))
    const x = h.exclusions
    if (x) {
      lines.push(`Excluded ${plural(x.bulk_commits, 'bulk commit', 'bulk commits')}, ${plural(x.formatting_edits, 'formatting edit', 'formatting edits')}`)
      if (x.unclassified_edits) lines.push(plural(x.unclassified_edits, 'unclassified edit', 'unclassified edits'))
    }
    if (counts && related.length) {
      const first = counts.shown - related.length + 1
      lines.push(`Co-edits ${first === counts.shown ? first : first + '–' + counts.shown} of ${counts.found} observed · shared / union`)
      for (const pair of related) {
        lines.push(`${quotedPath(pair.path)} · ${pair.shared_commits} shared · seed ${pair.seed_commits} · other ${pair.related_commits} · ${pair.shared_commits}/${pair.union_commits}`)
      }
      if (counts.more && !result.next) lines.push(result.expired ? 'Page expired · reopen file to restart' : 'More unavailable · rerun file-history with --limit=100')
    } else lines.push('No pairs observed with 3+ shared commits')
  }
  return [{
    key: 'history',
    make: width => ({
      key: 'history', title: 'Historical leads',
      body: lines.flatMap((line, i) => wrapValue(line, width - GUTTER).map((part, j) =>
        bodyLine(`lead-${i}-${j}`, part, width, { dim: !line.startsWith('"') }))),
    }),
  }]
}
