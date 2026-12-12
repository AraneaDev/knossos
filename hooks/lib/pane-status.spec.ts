import { describe, expect, it } from 'vitest'
import type { Dashboard, LiveState, RescanState, ScanProgress } from '../../types'
import { paneStatus } from './pane-status'

const dash = { status: 'ok', snapshot_id: 's1', freshness: { state: 'fresh', age_seconds: 1, drift_files: 0 } } as unknown as Dashboard
const fetched = { fetchedAt: 0, failed: false }
const idle: RescanState = { phase: 'idle', reason: null }
const NOW = 100_000

describe('the header while no watcher runs', () => {
    it('says the watcher stopped, when it is retried, and why', () => {
        const live: LiveState = { phase: 'stopped', retryAt: NOW + 480_000, reason: 'scan timed out' }
        expect(paneStatus(dash, fetched, idle, NOW, live)).toEqual({ tone: 'warn', text: 'watch stopped · retry in 8m', note: 'scan timed out' })
    })

    it('says plainly that it ended when it gave no reason', () => {
        const live: LiveState = { phase: 'stopped', retryAt: NOW + 30_000, reason: null }
        expect(paneStatus(dash, fetched, idle, NOW, live)).toEqual({ tone: 'warn', text: 'watch stopped · retry in 30s', note: 'the live watcher ended' })
    })

    it('a failed rescan and a failed refresh still say so first', () => {
        const live: LiveState = { phase: 'stopped', retryAt: NOW + 480_000, reason: 'scan timed out' }
        expect(paneStatus(dash, fetched, { phase: 'failed', reason: 'locked' }, NOW, live).text).toBe('scan failed')
        expect(paneStatus(dash, { fetchedAt: 0, failed: true }, idle, NOW, live).text).toMatch(/^refresh failed/)
    })
})

describe('the header while another process scans', () => {
    const failed: RescanState = { phase: 'failed', reason: 'A scan is already running (pid 42, held 73s)' }
    const stale = { ...dash, freshness: { state: 'stale', age_seconds: 60, drift_files: 3 } } as unknown as Dashboard
    const progress: ScanProgress = { stage: 'parse', language: 'python', done: 812, total: 2042, elapsed_ms: 1 }

    it('shows the scan that runs, not the rescan that failed because of it', () => {
        expect(paneStatus(stale, fetched, failed, NOW, { phase: 'scanning', progress }).text).toMatch(/^scanning · python 812\/2042/)
        expect(paneStatus(stale, fetched, failed, NOW, { phase: 'following', external: { pid: 42 } })).toMatchObject({ tone: 'warn', note: 'another process is scanning (pid 42)' })
    })

    it('says the rescan failed again once nothing scans', () => {
        expect(paneStatus(stale, fetched, failed, NOW, { phase: 'live' })).toEqual({ tone: 'alert', text: 'scan failed', note: failed.reason })
    })

    it("a rescan that waits for the watcher's scan says where that scan is", () => {
        expect(paneStatus(stale, fetched, { phase: 'scanning', reason: null }, NOW, { phase: 'scanning', progress }).text).toMatch(/^scanning · python 812\/2042/)
    })
})
