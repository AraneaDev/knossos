/** The pane's rescan while a scan it did not start runs: it waits for that one. */
import { scansElsewhere } from '../lib/live'
import { sleep } from './port'
import type { Port } from './port'
import { withoutProgress } from './scan-stream'
import { mod } from './state'

/** How often a rescan that waits for another scan looks whether that one is done, and the longest it waits. */
const OTHER_SCAN_POLL_MS = 1_000
const OTHER_SCAN_MAX_MS = 900_000

/**
 * Waits while a scan the pane did not start runs, as the watcher tells it:
 * `none` when there was none, `landed` when the graph moved on meanwhile (the
 * watcher's event reloads the dashboard), `ended` when it did not.
 */
export async function outwaitOther(io: Port): Promise<'none' | 'landed' | 'ended'> {
  if (!scansElsewhere(await io.state.live.read())) return 'none'
  const before = mod.session.snapshot
  const until = (await io.clock.now()) + OTHER_SCAN_MAX_MS
  // Where a scan of its own got to before it met the lock says nothing about the one it waits for.
  await io.state.rescan.update(withoutProgress)
  do await sleep(io, OTHER_SCAN_POLL_MS)
  while (!mod.session.disabled && (await io.clock.now()) < until && scansElsewhere(await io.state.live.read()))
  return mod.session.snapshot === before ? 'ended' : 'landed'
}
