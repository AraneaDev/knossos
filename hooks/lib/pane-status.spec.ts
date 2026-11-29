import { describe, expect, it } from 'vitest'
import type { Dashboard, LiveState, RescanState } from '../../types'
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
