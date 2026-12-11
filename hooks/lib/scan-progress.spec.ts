import { describe, expect, it } from 'vitest'
import type { ScanProgress } from '../../types'
import { parseProgress } from './envelopes'
import { mergeProgress, progressLabel, splitLines, stalledReason } from './scan-progress'

const line = (over: Record<string, unknown> = {}) => JSON.stringify({ event: 'progress', stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 95210, ...over })
const at = (over: Partial<ScanProgress> = {}): ScanProgress => ({ stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 95210, ...over })

describe('parseProgress', () => {
  it('reads a progress line as the binary writes it', () => {
    expect(parseProgress(line())).toEqual(at())
    expect(parseProgress(line({ stage: 'discover', language: null, done: 3184, total: null, elapsed_ms: 812 }))).toEqual(at({ stage: 'discover', language: null, done: 3184, total: null, elapsed_ms: 812 }))
  })

  it.each([
    ['an envelope', '{"status":"ok","snapshot_id":"s1"}'],
    ['another event', line({ event: 'scan_started' })],
    ['an unknown stage', line({ stage: 'dreaming' })],
    ['a count that is not a number', line({ done: '812' })],
    ['a negative count', line({ total: -1 })],
    ['no elapsed time', JSON.stringify({ event: 'progress', stage: 'plan', language: null, done: null, total: null })],
    ['a language that is not text', line({ language: 3 })],
    ['not JSON', 'PHP Warning: something'],
    ['an array', '[1,2]'],
    ['nothing', ''],
  ])('reads %s as no progress', (_name, text) => {
    expect(parseProgress(text)).toBeNull()
  })

  it('keeps a language name printable', () => {
    expect(parseProgress(line({ language: 'py\u001b[31mthon' }))?.language).not.toContain('\u001b')
  })
})

describe('splitLines', () => {
  it('splits pieces into lines, keeping what has no newline yet', () => {
    expect(splitLines('', 'a\nb')).toEqual({ lines: ['a'], rest: 'b' })
    expect(splitLines('b', 'c\nd\n')).toEqual({ lines: ['bc', 'd'], rest: '' })
    expect(splitLines('', 'half')).toEqual({ lines: [], rest: 'half' })
  })

  it('drops a carriage return before the newline and skips blank lines', () => {
    expect(splitLines('', 'a\r\n\n\nb\n')).toEqual({ lines: ['a', 'b'], rest: '' })
  })
})

describe('mergeProgress', () => {
  it('takes a new stage as it is', () => {
    expect(mergeProgress(at(), at({ stage: 'commit', language: null, done: null, total: null }))).toEqual(at({ stage: 'commit', language: null, done: null, total: null }))
  })

  it('keeps what a heartbeat follows as it was: outside parse its figures are null', () => {
    const commit = at({ stage: 'commit', language: null, done: null, total: null })
    expect(mergeProgress(commit, at({ stage: 'heartbeat', language: null, done: null, total: null }))).toBe(commit)
    expect(mergeProgress(at(), at({ stage: 'heartbeat', done: 900 }))).toEqual(at())
  })

  it('reads a heartbeat before any stage as no progress yet', () => {
    expect(mergeProgress(null, at({ stage: 'heartbeat' }))).toBeNull()
  })
})

describe('progressLabel', () => {
  it.each([
    [at(), 'python 812/2042'],
    [at({ total: null }), 'python 812'],
    [at({ done: null, total: null }), 'python'],
    [at({ language: null }), 'parsing 812/2042'],
    [at({ language: 'typescript', done: 0, total: 400 }), 'typescript 0/400'],
    [at({ stage: 'discover', language: null, done: 3184, total: null }), 'finding files · 3184'],
    [at({ stage: 'discover', language: null, done: null, total: null }), 'finding files'],
    [at({ stage: 'plan', language: null, done: null, total: null }), 'planning'],
    [at({ stage: 'reconcile', language: null, done: null, total: null }), 'linking the graph'],
    [at({ stage: 'commit', language: null, done: null, total: null }), 'writing the graph'],
    [at({ stage: 'done', language: null, done: null, total: null }), 'finishing'],
    [at({ stage: 'heartbeat', language: null, done: null, total: null }), ''],
  ])('%o reads %s', (p, text) => {
    expect(progressLabel(p)).toBe(text)
  })
})

describe('stalledReason', () => {
  it('says the stage the scan went quiet in', () => {
    expect(stalledReason(at())).toBe('the scan stopped answering after parsing python 812/2042')
    expect(stalledReason(at({ stage: 'commit', language: null, done: null, total: null }))).toBe('the scan stopped answering after writing the graph')
  })

  it('says so for a scan that never said where it was', () => {
    expect(stalledReason(null)).toBe('the scan stopped answering after it started')
    expect(stalledReason(at({ stage: 'heartbeat', language: null, done: null, total: null }))).toBe('the scan stopped answering after it started')
  })
})
