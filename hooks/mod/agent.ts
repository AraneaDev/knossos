/**
 * What the model is told: the note on a Read or an edit, the note after a
 * turn and after a commit, and how a note is delivered.
 */
import { coverageCaption, retryGuidance, snapshotCaution } from '../lib/coverage'
import { commitNote, cyclesSinceStart, REFLOG_READ, stillReported } from '../lib/agent'
import { unreadablePolicies } from '../lib/policies'
import { betweenTypes } from '../lib/envelopes'
import type { Dashboard, TurnBrief } from '../lib/envelopes'
import { editNote, fanInIndex, freshViolations, readNote, testFindingsReadLine, testFindingsTurnNote, testsNote, violationKey, violationNote } from '../lib/notes'
import { declaredOf } from '../lib/palette'
import { relativise } from '../lib/paths'
import { keepEdit, placed, shownChanges } from './port'
import type { Port } from './port'
import { mod, ownChange, takeNoteSlot } from './state'

/** How long git may take to name HEAD or print its reflog around a shell command. */
const GIT_PROBE_TIMEOUT_MS = 2_000

/** The repository a commit note speaks for: the graph's project root, else the session's. */
export async function projectRoot(io: Port): Promise<string> {
  const d = await io.state.dashboard.read()
  return d?.status === 'ok' && d.project_root !== null ? d.project_root : await io.session.root()
}

/**
 * HEAD in `repo`: the commit, '' on a branch with no commit yet, null when
 * `repo` is no repository or git did not answer. Run around a shell command
 * in its hook, never in a render.
 */
export async function headAt(io: Port, repo: string): Promise<string | null> {
  try {
    const { exitCode, stdout } = await io.process.run(['git', '--no-optional-locks', '-C', repo, 'rev-parse', '-q', '--verify', 'HEAD'], { timeoutMs: GIT_PROBE_TIMEOUT_MS })
    if (exitCode === 1) return ''
    const head = stdout.trim()
    return exitCode === 0 && /^[0-9a-f]{40,64}$/.test(head) ? head : null
  } catch {
    return null
  }
}

/** HEAD's newest reflog entries in `repo`, `<sha>\x1f<subject>` a line; '' when there is none or git did not answer. */
export async function reflogAt(io: Port, repo: string): Promise<string> {
  try {
    const { exitCode, stdout } = await io.process.run(['git', '--no-optional-locks', '-C', repo, 'reflog', '-n', String(REFLOG_READ), '--format=%H%x1f%gs', 'HEAD'], { timeoutMs: GIT_PROBE_TIMEOUT_MS })
    return exitCode === 0 ? stdout : ''
  } catch {
    return ''
  }
}

/**
 * The note after a commit in `loop`, or null when there is nothing new to
 * say: of this session's own changes (its files, not ones changed outside
 * it since it began), the violations its turns introduced that the policy
 * check still reports, the files no test reaches, and the cycles new since
 * the session began. A cycle is named new only when the graph listed every
 * cycle it held as the session began; otherwise only the count that grew
 * is said. With policies enforced, policies knossos could not read are said
 * too.
 */
export async function commitNoteFor(io: Port, loop: string): Promise<string | null> {
  const d = await io.state.dashboard.read()
  if (!mod.agent.notesOn || d?.status !== 'ok') return null
  const session = await shownChanges(io, d.project_root)
  const untested = Object.entries(session.files)
    .filter(([path, f]) => f.status !== 'deleted' && f.tests === 0 && ownChange(session, path))
    .map(([path]) => path)
    .sort()
  const start = await io.state.startCycles.read()
  const { count, fresh } = cyclesSinceStart(start, { count: d.cycles.count, largest: betweenTypes(d.cycles.largest) })
  const chains = fresh.map(c => `${c.members.slice(0, 4).join(' → ')}${c.members.length > 4 ? ' → …' : ''}`)
  const note = commitNote(mod.session.enforce ? stillReported(session.violations, session.violation_snapshots, d) : [], untested, { count, chains }, mod.session.enforce ? unreadablePolicies(d.policy) : null)
  if (note === null) return null
  const key = `${loop}\u0000${note}`
  if (mod.agent.commitNoted.has(key) || !takeNoteSlot(loop)) return null
  mod.agent.commitNoted.add(key)
  return snapshotCaution(d) + note
}

/**
 * The one note the model reads after a scanned turn: the violations it
 * introduced that were not reported before (when policies are enforced), and
 * the tests that reach its changes that it did not run and no note named,
 * with pytest run by the interpreter of `pythons` nearest them (`testsNote`).
 * Null when there is nothing new, or notes are off.
 */
export function turnEndNote(parsed: TurnBrief, cd: string | null, debug: (line: string) => void = () => undefined, pythons: ReadonlySet<string> = new Set()): string | null {
  if (!mod.agent.notesOn) return null
  const parts: string[] = []
  if (mod.session.enforce) {
    const fresh = freshViolations(parsed, mod.agent.violationsSeen)
    const quietCut = fresh.policy.total === 0 && fresh.policy.truncated
    const violations = quietCut && mod.agent.truncationSaid ? null : violationNote(fresh)
    if (violations !== null) parts.push(violations)
    if (quietCut) mod.agent.truncationSaid = true
    for (const v of parsed.policy.violations) mod.agent.violationsSeen.add(violationKey(v))
  }
  const findings = testFindingsNote(parsed, debug)
  if (findings !== null) parts.push(findings)
  const tests = testsNote(parsed.tests, mod.turn.ran, mod.agent.testsNamed, cd, pythons)
  if (tests !== null) {
    parts.push(tests.text)
    for (const t of tests.tests) mod.agent.testsNamed.add(t)
  }
  const coverage = coverageCaption(parsed.sections?.tests, parsed.presentation?.tests)
  if (coverage) parts.unshift([`Test search · ${coverage}`, retryGuidance(parsed.sections?.tests)].filter(Boolean).join(' · '))
  if (parsed.freshness?.state === 'stale') parts.push('Refresh the graph only if a scan is allowed.')
  return parts.length === 0 ? null : snapshotCaution(parsed) + parts.join('\n\n')
}

/**
 * The part of the turn-end note on stale mocks and other test findings the turn introduced that no
 * earlier note named (a finding's key is said once a session, wherever its
 * line moves). Null with `testChecks` off, for a brief that did not evaluate
 * them (said once in the debug log), or when none is new.
 */
function testFindingsNote(parsed: TurnBrief, debug: (line: string) => void): string | null {
  const found = parsed.test_findings
  if (!mod.agent.testChecksOn || found === undefined) return null
  if (found.status !== 'ok') {
    if (!mod.agent.testNotEvaluatedLogged) {
      mod.agent.testNotEvaluatedLogged = true
      debug('knossos: the turn brief did not evaluate test findings; no note about test findings this turn')
    }
    return null
  }
  const fresh = found.introduced.filter(f => !mod.agent.testFindingsSeen.has(f.key))
  for (const f of found.introduced) mod.agent.testFindingsSeen.add(f.key)
  // Nothing unseen is listed: the rest of an over-cap total is unnamed, so there is nothing to say again.
  if (fresh.length === 0) return null
  // The head counts the total less the listed findings already said; the unlisted rest stays in it.
  const total = Math.max(fresh.length, found.total - (found.introduced.length - fresh.length))
  // The same for the stale ones; a brief that sends no `total_stale` counts the stale among the listed.
  const freshStale = fresh.filter(f => f.stale).length
  const seenStale = found.introduced.filter(f => f.stale).length - freshStale
  const stale = Math.max(freshStale, (found.total_stale ?? found.introduced.filter(f => f.stale).length) - seenStale)
  return testFindingsTurnNote(fresh, total, stale)
}

/**
 * Appends the turn-end note as a user-role row the model reads. A refusal
 * (a plugin above, or a run no plugin may shape) leaves a debug line with the
 * note, so a lost note is never silent.
 */
export async function deliverNote(io: Port, note: string): Promise<void> {
  let reason: string | null
  try {
    const appended = await io.session.append({ message: { type: 'user', content: [{ type: 'text', text: note }] } })
    reason = appended.deny ?? null
  } catch (err) {
    reason = err instanceof Error ? err.message : String(err)
  }
  if (reason !== null) io.ui.log(`knossos: the note did not reach the model (${reason}): ${note}`, { to: 'debug' })
}

/**
 * Records an edit that landed inside the project, with `base` (the snapshot
 * from before it) as the turn's start when the turn has none yet. Resolves
 * to the fan-in note for the model with the file it is about, or null when
 * the file is quiet or outside.
 */
export async function noteEdit(io: Port, reported: string, base: string | null): Promise<{ text: string; path: string } | null> {
  const path = await placed(io, reported)
  const current = await io.state.dashboard.read()
  const root = current?.project_root ?? null
  if (root === null) {
    // No dashboard yet: the project root is unknown, so keep the absolute
    // path (the brief accepts those) when it lies under the session's root.
    if (relativise(await placed(io, await io.session.root()), path) === null) return null
    mod.turn.dirty = true
    mod.turn.edited.add(path)
    mod.turn.base ??= base
    await keepEdit(io, path)
    return null
  }
  const relative = relativise(root, path)
  if (relative === null) return null
  mod.turn.dirty = true
  mod.turn.edited.add(relative)
  mod.turn.base ??= base
  await keepEdit(io, relative)
  const entry = fanInIndex(current).get(relative)
  return entry === undefined || entry.dependent_files < mod.session.threshold ? null : { text: snapshotCaution(current ?? {}) + editNote(entry), path: relative }
}

/**
 * The tool result with the note `add` gives it, or `ran` unchanged when that
 * throws: a note is never worth a failed tool call. The first failure of a
 * session leaves one debug line; later ones are as quiet as the first.
 */
export async function noteSafely<T>(io: Port, ran: T, add: () => Promise<T>): Promise<T> {
  try {
    return await add()
  } catch (err) {
    if (!mod.agent.noteFailureLogged) {
      mod.agent.noteFailureLogged = true
      io.ui.log(`knossos: a note after a tool call failed and was left out (${err instanceof Error ? err.message : String(err)})`, { to: 'debug' })
    }
    return ran
  }
}

/**
 * The note for a Read of `reported` in `loop`: the file's dependents, its
 * boundary and the rules that bind it, before the model edits it. Null when
 * there is nothing new to say, the file lies outside the project, notes are
 * off, or this turn's notes are spent (then it is said on a later Read).
 */
export async function noteRead(io: Port, reported: string, loop: string): Promise<string | null> {
  const d = await io.state.dashboard.read()
  if (!mod.agent.notesOn || d?.status !== 'ok' || d.project_root === null) return null
  const relative = relativise(d.project_root, await placed(io, reported))
  if (relative === null) return null
  const prefix = `${loop}\u0000`
  const note = mod.agent.noted.has(`${prefix}${relative}`) ? null : fileNote(d, relative, prefix)
  const group = mod.agent.testChecksOn && !mod.agent.testNoted.has(`${prefix}${relative}`) ? d.test_findings?.by_production_file?.[relative] : undefined
  const line = group === undefined ? null : testFindingsReadLine(relative, group)
  if (note === null && line === null) return null
  if (!takeNoteSlot(loop)) return null
  if (note !== null) {
    mod.agent.noted.add(`${prefix}${relative}`)
    for (const b of note.ruled) mod.agent.ruled.add(`${prefix}${b}`)
  }
  if (line !== null) mod.agent.testNoted.add(`${prefix}${relative}`)
  return snapshotCaution(d) + [note?.text ?? null, line].filter(t => t !== null).join(' ')
}

/** The fan-in and policy note for `relative` in the loop `prefix` names, or null when there is nothing new to say. */
function fileNote(d: Dashboard, relative: string, prefix: string): ReturnType<typeof readNote> {
  const ruled = new Set([...mod.agent.ruled].filter(k => k.startsWith(prefix)).map(k => k.slice(prefix.length)))
  const declared = declaredOf(d)
  return readNote(relative, fanInIndex(d).get(relative), mod.session.threshold, d.policy, ruled, declared)
}
