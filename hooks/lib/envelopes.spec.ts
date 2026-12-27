import { paneFacts } from '../__tests__/coverage'
import { describe, expect, it } from 'vitest'
import { paneCaption } from './coverage'
import { dashboard } from '../__tests__/watcher-port'
import { parsePage, coverageCaption, parseStoredDashboard, countLabel, detailLines, fileDetailLines, parseAllowRoot, parseBlastRadius, parseBranchDiff, parseComponentDetail, parseCouplings, parseDashboard, parseFileDetail, parseNotesExport, parseNotesImport, parsePathBetween, parseRescan, parseSessionHead, parseTurnBrief, rescanReason, wrapperRefusal } from './envelopes'

it.each([
  ['fresh', 'unverified', 'unverified'],
  ['unverified', 'fresh', 'unverified'],
  ['stale', 'unverified', 'stale'],
  ['unverified', 'stale', 'stale'],
])('keeps the stronger freshness warning for %s plus %s', (before, after, expected) => {
  const cursor = 'a'.repeat(64)
  const d = dashboard({ project_id: 'p1', freshness: { state: before, age_seconds: 1, drift_files: 0 }, hubs: [], presentation: { hubs: { shown: 0, found: 1, more: true } } })
  const rows = [{ name: 'A', canonical_name: 'A', kind: 'class', in_degree: 1, out_degree: 0, cross_boundary_degree: 0 }]
  const page = { ...paneFacts, project_id: 'p1', snapshot_id: 's0', status: 'ok', cursor, section: 'hubs', offset: 0, total: 1, rows, next: null }
  const reply = JSON.stringify({ ...page, freshness: { state: after, age_seconds: 50 } })
  expect(parsePage(reply, d, 'hubs', cursor)?.freshness.state).toBe(expected)
})

describe("the wrapper's refusal", () => {
  it('names the reason the wrapper gave', () => expect(wrapperRefusal('{"status":"refused","by":"wrapper","reason":"graph-search does not take these arguments"}\n')).toBe('graph-search does not take these arguments'))
  it('says so when it gave none', () => expect(wrapperRefusal('{"status":"refused","by":"wrapper"}')).toBe('no reason given'))
  it("is not the binary's own refusal", () => expect(wrapperRefusal('{"status":"refused","reason":"the note is too long"}')).toBeNull())
  it('is not an answer, silence or garbage', () => {
    expect(wrapperRefusal('{"status":"ok","results":[]}')).toBeNull()
    expect(wrapperRefusal('')).toBeNull()
    expect(wrapperRefusal('{"status":"refused",')).toBeNull()
  })
  it('draws a reason carrying an escape sequence inert', () => expect(wrapperRefusal('{"status":"refused","by":"wrapper","reason":"a\\u001bb"}')).toBe('a�b'))
})

describe('envelopes', () => {
  it('a path carrying an escape sequence is drawn inert', () =>
    expect(
      (parseTurnBrief('{"status":"unscanned","path":"/r\\u001b]52;c;Zm9v\\u0007","changed_files":[],"added_files":[],"deleted_files":[],"impact":{},"tests":[],"policy":{"status":"not_evaluated","total":0,"violations":[]},"project_root":null,"scanned_at":null,"roots_file":null}') as { path?: string } | null)?.path,
    ).toBe('/r�]52;c;Zm9v�'))
  it('empty stdout is no data', () => expect(parseTurnBrief('')).toBeNull())
  it('garbage is no data', () => expect(parseTurnBrief('PHP Warning: x')).toBeNull())
  it('an object without a known status is no data', () => expect(parseDashboard('{"x":1}')).toBeNull())
  it('a valid brief parses', () => expect(parseTurnBrief('{"status":"unscanned","path":"/r","changed_files":[],"added_files":[],"deleted_files":[],"impact":{},"tests":[],"policy":{"status":"not_evaluated","total":0,"violations":[]},"project_root":null,"scanned_at":null,"roots_file":null}')?.status).toBe('unscanned'))
  it('a valid dashboard parses', () => expect(parseDashboard('{"pane_format":2,"answer":{"state":"complete","reasons":[]},"sections":{},"presentation":{},"status":"ok","hubs":[],"hotspots":[],"trend":[],"fan_in":[],"cycles":{"count":0},"freshness":{}}')?.status).toBe('ok'))
  it('an ok brief missing its fields is no data', () => expect(parseTurnBrief('{"status":"ok"}')).toBeNull())
  it('an ok dashboard missing its fields is no data', () => expect(parseDashboard('{"status":"ok"}')).toBeNull())
  it('a dashboard status is not a brief status', () => expect(parseDashboard('{"status":"missing"}')).toBeNull())
  it('a non-object is no data', () => expect(parseTurnBrief('[1]')).toBeNull())
  it("the wrapper's no-binary answer parses on every envelope", () => {
    const answer = '{"status":"no-binary"}'
    expect(parseTurnBrief(answer)?.status).toBe('no-binary')
    expect(parseDashboard(answer)?.status).toBe('no-binary')
    expect(parseComponentDetail(answer)?.status).toBe('no-binary')
    expect(parseFileDetail(answer)?.status).toBe('no-binary')
  })
  it('a bare null is no data', () => expect(parseTurnBrief('null')).toBeNull())
})

describe('countLabel', () => {
  it('marks a truncated count', () => expect(countLabel(50, true)).toBe('50+'))
  it('leaves an exact count alone', () => expect(countLabel(50, false)).toBe('50'))
})

describe('component detail', () => {
  const related = (names: string[], truncated = false) => ({ count: names.length, truncated, names: names.slice(0, 5) })
  const envelope = (over: Record<string, unknown> = {}) => ({
    ...paneFacts, status: 'ok',
    path: '/r',
    name: 'Router',
    project_id: 'p1',
    snapshot_id: 's1',
    component: {
      name: 'App\\Router',
      kind: 'class',
      path: 'src/Router.php',
      line: 12,
      boundaries: ['Http'],
      used_by: related(['Kernel', 'Console']),
      uses: related(['Route']),
    },
    candidates: [],
    ...over,
  })
  const parsed = (over: Record<string, unknown> = {}) => parseComponentDetail(JSON.stringify(envelope(over)))

  it('silence is no detail', () => expect(parseComponentDetail('')).toBeNull())
  it('an unknown status is no detail', () => expect(parseComponentDetail('{"status":"missing"}')).toBeNull())
  it('an ok detail without its component is no detail', () => expect(parsed({ component: null })).toBeNull())
  it('an ok detail without candidates is no detail', () => expect(parsed({ candidates: null })).toBeNull())
  it('an error envelope parses', () => expect(parseComponentDetail('{"status":"error"}')?.status).toBe('error'))

  it('a found component lists where it is and who it touches', () => {
    const d = parsed()
    expect(d === null ? null : detailLines(d, 'Router')).toEqual([
      'class App\\Router',
      'at src/Router.php:12',
      'boundaries: Http',
      'used by 2: Kernel, Console',
      'uses 1: Route',
    ])
  })
  it('a cut list reads as a floor and a long one ends in an ellipsis', () => {
    const many = { count: 6, truncated: true, names: ['A', 'B', 'C', 'D', 'E'] }
    const component = { ...envelope().component, path: null, line: null, boundaries: [], used_by: many, uses: related([]) }
    const d = parsed({ component, sections: { used_by: { state: 'partial', reasons: ['relationship_limit'] } } })
    expect(d === null ? null : detailLines(d, 'Router')).toEqual(['class App\\Router', 'used by 6+: A, B, C, D, E …', 'uses 0'])
  })
  it('an unmatched name says so', () => {
    const d = parsed({ status: 'not-found', component: null })
    expect(d === null ? null : detailLines(d, 'Nope')).toEqual(['No component matched "Nope".'])
  })
  it('an ambiguous name lists the candidates', () => {
    const d = parsed({ status: 'ambiguous', component: null, candidates: ['App\\One\\Dup', 'App\\Two\\Dup'] })
    expect(d === null ? null : detailLines(d, 'Dup')).toEqual(['"Dup" names more than one component: App\\One\\Dup, App\\Two\\Dup'])
  })
  it('an unscanned project says how to get data', () =>
    expect(detailLines({ status: 'unscanned' } as never, 'Router')).toEqual([
      'No Knossos data for this project. Scan it with knossos scan.',
    ]))
  it('an error says knossos could not read it', () =>
    expect(detailLines({ status: 'error' } as never, 'Router')).toEqual(['knossos could not read Router.']))
})

describe('parseRescan and rescanReason', () => {
  it('reads every status the scan subcommand answers', () => {
    for (const status of ['ok', 'not-allowed', 'missing', 'unscanned', 'scan-failed', 'killed', 'timed-out', 'crashed', 'error', 'no-binary']) {
      expect(parseRescan(JSON.stringify({ status }))?.status).toBe(status)
    }
  })
  it('treats silence and other statuses as no answer', () => {
    expect(parseRescan('')).toBeNull()
    expect(parseRescan('{"status":"fresh"}')).toBeNull()
  })
  it('says in a few words why a rescan did not land', () => {
    expect(rescanReason(null)).toBe('knossos said nothing')
    expect(rescanReason({ status: 'not-allowed' })).toBe('not an allowed root')
    expect(rescanReason({ status: 'missing' })).toBe('the project is gone')
    expect(rescanReason({ status: 'unscanned' })).toBe('never scanned')
    expect(rescanReason({ status: 'scan-failed', reason: 'disk full' })).toBe('disk full')
    expect(rescanReason({ status: 'scan-failed' })).toBe('the scan failed')
    expect(rescanReason({ status: 'error' })).toBe('knossos could not run it')
  })
  it('reads a scan the wrapper stopped for going quiet as stopped answering, never as too long', () => {
    const stalled = parseRescan('{"status":"timed-out","limit_s":60,"stalled":true}')
    expect(stalled).toEqual({ status: 'timed-out', limit_s: 60, stalled: true })
    expect(rescanReason(stalled)).toBe('the scan stopped answering after it started')
    expect(rescanReason({ status: 'timed-out', limit_s: 60 })).toBe('Took longer than 1 minute')
  })
  it('says what the wrapper saw end a scan from outside', () => {
    expect(rescanReason({ status: 'killed', signal: 15 })).toBe('Stopped by the system, probably low on memory')
    expect(rescanReason({ status: 'timed-out' })).toBe('Took longer than 5 minutes')
    expect(rescanReason({ status: 'killed', signal: 9 })).toBe('Stopped by the system, probably low on memory')
    expect(rescanReason({ status: 'killed', signal: 11 })).toBe('Ended by signal 11')
    expect(rescanReason({ status: 'crashed', exit: 255 })).toBe('Knossos stopped unexpectedly (exit 255); see knossos doctor')
    expect(rescanReason({ status: 'error', reason: 'file is not a database' })).toBe('file is not a database')
  })
  it('keeps the class a failed scan reports, and the reason a degraded one gives', () => {
    expect(parseRescan('{"status":"scan-failed","reason":"x","failure_class":"lock"}')?.failure_class).toBe('lock')
    expect(parseRescan('{"status":"ok","degraded_reason":"y"}')?.degraded_reason).toBe('y')
    expect(parseRescan('{"status":"killed","signal":15}')?.signal).toBe(15)
  })
  it('says how long the bound was that a timed-out scan ran into, as the wrapper gave it', () => {
    expect(rescanReason({ status: 'timed-out', limit_s: 540 })).toBe('Took longer than 9 minutes')
    expect(rescanReason({ status: 'timed-out', limit_s: 300 })).toBe('Took longer than 5 minutes')
    expect(rescanReason({ status: 'timed-out', limit_s: 60 })).toBe('Took longer than 1 minute')
    expect(rescanReason({ status: 'timed-out', limit_s: 90 })).toBe('Took longer than 90 seconds')
    expect(rescanReason({ status: 'timed-out', limit_s: 1 })).toBe('Took longer than 1 second')
    expect(parseRescan('{"status":"timed-out","limit_s":540}')?.limit_s).toBe(540)
  })
})

describe('parseAllowRoot', () => {
  it('reads a grant, and a root that was already allowed', () => {
    expect(parseAllowRoot('{"path":"/w/p","roots_file":"/d/roots.json","roots_file_source":"named","added":true}')).toEqual({
      path: '/w/p',
      added: true,
      roots_file: '/d/roots.json',
    })
    expect(parseAllowRoot('{"path":"/w/p","roots_file":"/d/roots.json","added":false}')).toEqual({ path: '/w/p', added: false, roots_file: '/d/roots.json' })
  })
  it('passes no-binary through and reads silence, a preview or anything else as nothing', () => {
    expect(parseAllowRoot('{"status":"no-binary"}')).toEqual({ status: 'no-binary' })
    expect(parseAllowRoot('')).toBeNull()
    expect(parseAllowRoot('{"path":"/w/p","added":false,"preview":true}')).toBeNull()
    expect(parseAllowRoot('[1]')).toBeNull()
    expect(parseAllowRoot('{"path":3,"added":true}')).toBeNull()
  })
})

describe('file detail', () => {
  const file = {
    path: 'src/Router.php',
    language: 'php',
    lines: 120,
    boundary: 'Http',
    dependents: { count: 2, truncated: false, boundaries: ['Core'], items: [{ path: 'src/Kernel.php', edges: 3, boundary: 'Core' }] },
    components: { count: 1, truncated: false, items: [{ name: 'Router', canonical_name: 'App\\Router', kind: 'class', line: 7, boundary: 'Http', used_by: 4 }] },
  }
  const envelope = (over: Record<string, unknown> = {}) => JSON.stringify({ ...paneFacts, status: 'ok', path: '/r/src/Router.php', project_id: 'p1', snapshot_id: 's1', file, ...over })

  it('an ok answer parses with its lists', () => expect(parseFileDetail(envelope())?.file?.dependents.items[0]?.path).toBe('src/Kernel.php'))
  it('an ok answer without its file is no data', () => expect(parseFileDetail(envelope({ file: null }))).toBeNull())
  it('an ok answer whose lists are missing is no data', () => expect(parseFileDetail(envelope({ file: { ...file, components: {} } }))).toBeNull())
  it('keeps what the file depends on, and drops it alone when misshapen', () => {
    const uses = { count: 1, truncated: false, items: [{ path: 'src/Core.php', edges: 2, boundary: 'core' }] }
    expect(parseFileDetail(envelope({ file: { ...file, uses } }))?.file?.uses?.items[0]?.path).toBe('src/Core.php')
    const odd = parseFileDetail(envelope({ file: { ...file, uses: { count: 1 } } }))
    expect(odd?.file?.dependents.items[0]?.path).toBe('src/Kernel.php')
    expect(odd?.file?.uses).toBeUndefined()
  })
  it('a component status that is no file status is no data', () => expect(parseFileDetail('{"status":"ambiguous"}')).toBeNull())
  it('not-found and unscanned parse without a file', () => {
    expect(parseFileDetail(envelope({ status: 'not-found', file: null }))?.status).toBe('not-found')
    expect(parseFileDetail(envelope({ status: 'unscanned', file: null }))?.status).toBe('unscanned')
  })
  it('says why there is no detail, by status', () => {
    const not = parseFileDetail(envelope({ status: 'not-found', file: null }))!
    expect(fileDetailLines(not, 'src/Gone.php')).toEqual(['src/Gone.php is not in the graph: never scanned, ignored, or gone before the snapshot.'])
    expect(fileDetailLines({ ...not, status: 'unscanned' }, 'a.php')).toEqual(['No Knossos data for this project. Scan it with knossos scan.'])
    expect(fileDetailLines({ ...not, status: 'error' }, 'a.php')).toEqual(['knossos could not read a.php.'])
  })
})

describe('parseSessionHead', () => {
  const rev = '610c7731cafe0000000000000000000000000000'
  it('reads the commit and the branch, a detached head as no branch, and no git as null', () => {
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev, branch: 'feat/claude-code-mod' }))).toEqual({ rev, branch: 'feat/claude-code-mod' })
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev, branch: null }))).toEqual({ rev, branch: null })
    // An older knossos names no branch.
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev }))).toEqual({ rev, branch: null })
    expect(parseSessionHead(JSON.stringify({ status: 'no-git', rev: null }))).toBeNull()
  })
  it('reads silence, nonsense, a commit that is no hex id and a branch with control characters as nothing said', () => {
    expect(parseSessionHead('')).toBeUndefined()
    expect(parseSessionHead('{')).toBeUndefined()
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev: 'HEAD' }))).toBeUndefined()
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev, branch: 'a\u001bb' }))).toEqual({ rev, branch: null })
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev, branch: 'a\tb' }))).toEqual({ rev, branch: null })
    expect(parseSessionHead(JSON.stringify({ status: 'ok', rev, branch: 'a\nb' }))).toEqual({ rev, branch: null })
  })
})

describe('parseCouplings', () => {
  const pair = { source: { name: 'scan', canonical_name: 'T::scan', kind: 'method' }, target: { name: 'S', canonical_name: 'App\\S', kind: 'class' }, edges: 3 }
  it('reads a cell spelled out, and an unscanned or no-binary answer as it is', () => {
    expect(parseCouplings(JSON.stringify({ ...paneFacts, status: 'ok', from: 'tests', to: 'core', edges: 9, couplings: [pair], truncated: false }))).toMatchObject({ edges: 9, couplings: [pair], truncated: false })
    expect(parseCouplings(JSON.stringify({ ...paneFacts, status: 'ok', edges: 9, couplings: [pair] }))?.truncated).toBe(false)
    expect(parseCouplings(JSON.stringify({ status: 'unscanned', edges: 0, couplings: [] }))?.status).toBe('unscanned')
    expect(parseCouplings('{"status":"no-binary"}')?.status).toBe('no-binary')
  })
  it('refuses silence and a malformed pair', () => {
    expect(parseCouplings('')).toBeNull()
    expect(parseCouplings(JSON.stringify({ ...paneFacts, status: 'ok', edges: 9, couplings: [{ ...pair, edges: '3' }] }))).toBeNull()
    expect(parseCouplings(JSON.stringify({ ...paneFacts, status: 'ok', edges: 9, couplings: [{ ...pair, source: null }] }))).toBeNull()
    expect(parseCouplings(JSON.stringify({ ...paneFacts, status: 'ok', couplings: [] }))).toBeNull()
  })
})

describe('parseBranchDiff', () => {
  const at = (over: Record<string, unknown>) => parseBranchDiff(JSON.stringify({ ...paneFacts, status: 'no-snapshot', comparison: null, ...over }))
  it('reads the touched files, with or without a comparison', () => {
    const files = { count: 3, items: [{ path: 'src/A.php', added: 4, deleted: 1, dependents: 9, boundary: null }] }
    expect(at({ files })?.files).toEqual(files)
    expect(at({ files: null })?.files).toBeNull()
    expect(at({})?.status).toBe('no-snapshot')
  })
  it('a touched file without its figures is no data', () => {
    expect(at({ files: { count: 1, items: [{ path: 'src/A.php', added: 4 }] } })).toBeNull()
    expect(at({ files: { items: [] } })).toBeNull()
    expect(at({ files: 'x' })).toBeNull()
  })
  it('a comparison list that names nothing is no data', () => {
    const empty = { count: 0, items: [] }
    expect(at({ ...paneFacts, status: 'ok', comparison: { crossing: empty, cycles: empty, hubs: empty, dead_code: empty, violations: null } })?.status).toBe('ok')
    expect(at({ ...paneFacts, status: 'ok', comparison: { crossing: { count: 1, items: [{ source: {} }] }, cycles: empty, hubs: empty, dead_code: empty, violations: null } })).toBeNull()
    expect(at({ ...paneFacts, status: 'ok', comparison: { crossing: empty, cycles: empty, hubs: empty, violations: null } })).toBeNull()
  })
})

describe('the notes export and import answers', () => {
  const exported = { status: 'ok', executed: true, file: '/work/app/knossos-notes.json', total: 3, replaced: false }
  const imported = { status: 'ok', executed: false, file: '/work/app/knossos-notes.json', sha256: 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', origin: { exported_at: '2026-11-04T10:00:00Z', root: '/other/app' }, total: 5, new: 2, replaced: 1, kept: 1, unmatched: 1, stale: 0 }
  it('reads an export answer, and refuses one without its flag or count', () => {
    expect(parseNotesExport(JSON.stringify(exported))?.total).toBe(3)
    expect(parseNotesExport(JSON.stringify({ ...exported, executed: 'yes' }))).toBeNull()
    expect(parseNotesExport(JSON.stringify({ ...exported, total: 'x' }))).toBeNull()
    expect(parseNotesExport(JSON.stringify({ status: 'refused', reason: 'no' }))?.status).toBe('refused')
    expect(parseNotesExport(JSON.stringify({ status: 'weird' }))).toBeNull()
    expect(parseNotesExport('')).toBeNull()
  })
  it('reads an import answer, and refuses one without its flag or counts', () => {
    expect(parseNotesImport(JSON.stringify(imported))?.new).toBe(2)
    expect(parseNotesImport(JSON.stringify({ ...imported, executed: null }))).toBeNull()
    expect(parseNotesImport(JSON.stringify({ ...imported, kept: 'x' }))).toBeNull()
    // Without its hash, y could not say which file the person saw.
    expect(parseNotesImport(JSON.stringify({ ...imported, sha256: undefined }))).toBeNull()
    expect(parseNotesImport(JSON.stringify({ status: 'error', code: 'KNOSSOS_DATABASE_BUSY' }))?.code).toBe('KNOSSOS_DATABASE_BUSY')
    expect(parseNotesImport('not json')).toBeNull()
  })
})

describe('pane format', () => {
  const legacy = { status: 'ok', hubs: [], hotspots: [], trend: [], fan_in: [], cycles: { count: 0 }, freshness: {} }
  it('rejects incompatible live results', () => {
    for (const pane_format of [undefined, 1, 3]) {
      const stdout = JSON.stringify({ ...legacy, pane_format })
      expect(parseDashboard(stdout)).toMatchObject({ status: 'error', reason: expect.stringMatching(/upgrade/i) })
      expect(parseStoredDashboard(stdout)).toBeNull()
    }
  })
  it.each(['not-found', 'ambiguous'])('checks the format before reporting %s', status => {
    for (const parse of [parseBlastRadius, parseComponentDetail, parsePathBetween, ...(status === 'not-found' ? [parseFileDetail] : [])]) {
      for (const pane_format of [undefined, 1, 3]) {
        expect(parse(JSON.stringify({ status, pane_format }))).toMatchObject({ status: 'error', reason: expect.stringMatching(/upgrade/i) })
      }
      expect(parse(JSON.stringify({ status: 'no-binary' }))?.status).toBe('no-binary')
    }
  })
  it('keeps complete rows quiet and separates search limits from display cuts', () => {
    const complete = { state: 'complete', reasons: [] } as const
    expect(coverageCaption(complete)).toBe('')
    expect(coverageCaption({ state: 'partial', reasons: ['depth_horizon'] })).toContain('Partial')
    expect(coverageCaption(complete, { shown: 3, found: 5, more: true })).toBe('Showing 3 of 5')
    expect(coverageCaption(complete, { shown: 50, found: 11695, more: true })).toBe('Showing 50 of 11,695')
  })
  it('names a list that was cut as a reader would', () => {
    const cut = { shown: 8, found: 25, more: true }
    const caption = (name: string, tab?: 'boundaries' | 'cycles'): string => paneCaption({ answer: { state: 'complete', reasons: [] }, presentation: { [name]: cut } }, tab)
    expect(caption('boundaries.items', 'boundaries')).toBe('boundaries · Showing 8 of 25')
    expect(caption('cycles.largest', 'cycles')).toBe('cycles · Showing 8 of 25')
    expect(caption('comparison.crossing.items')).toBe('cross-boundary dependencies · Showing 8 of 25')
  })
})
