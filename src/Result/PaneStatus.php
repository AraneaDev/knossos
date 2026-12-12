<?php

declare(strict_types=1);

namespace Knossos\Result;

/**
 * The statuses each envelope the pane reads may carry, by envelope.
 *
 * The pane accepts an envelope only when its `status` is one it knows
 * (`hooks/lib/envelopes.ts`); any other makes the parser answer null, and the
 * pane drops the answer without a word. A status added here without the
 * pane, or there without the core, is that silent drop, so these lists are
 * the contract: each constant is named as the set in `envelopes.ts` that
 * reads it, and a test holds the two to the same members.
 *
 * `error` and `no-binary` belong to every envelope: the first is the CLI's
 * answer when a command fails, the second the shell wrapper's when there is
 * no binary to run.
 */
final class PaneStatus
{
    /** The turn brief (`knossos brief`). */
    public const BRIEF = ['ok', 'not-allowed', 'missing', 'unscanned', 'scan-failed', 'error', 'no-binary'];

    /** The dashboard, and the envelopes shaped like it (couplings, search). */
    public const DASH = ['ok', 'unscanned', 'error', 'no-binary'];

    /** The stored dashboard the pane opens on (`dashboard-stored`); `none` for a scanned project without one. */
    public const STORED = ['ok', 'none', 'unscanned', 'no-binary'];

    /** A component's detail and its blast radius. */
    public const DETAIL = ['ok', 'unscanned', 'not-found', 'ambiguous', 'error', 'no-binary'];

    /** A file's detail. */
    public const FILE = ['ok', 'unscanned', 'not-found', 'error', 'no-binary'];

    /** The changes since the session began; a working-tree read may find no git. */
    public const LEDGER = [...self::DASH, 'no-git'];

    /** A rescan the pane asked for; `killed` and `timed-out` are said by the wrapper, which saw the process end. */
    public const RESCAN = ['ok', 'not-allowed', 'missing', 'unscanned', 'scan-failed', 'killed', 'timed-out', 'crashed', 'error', 'no-binary'];

    /** A file's change since the session began. */
    public const DIFF = ['ok', 'no-git', 'unknown-rev', 'error', 'no-binary'];

    /** The commit and branch the session began at (`session-head`). */
    public const HEAD = ['ok', 'no-git'];

    /** Which snapshot the graph is at (`active-scan`), asked while no live watcher runs; `none` for a path no graph scanned. */
    public const ACTIVE = ['ok', 'none', 'error', 'no-binary'];

    /** The Branch tab's comparison (`knossos branch-diff`). */
    public const BRANCH = ['ok', 'no-snapshot', 'on-default', 'no-git', 'no-default', 'unscanned', 'error', 'no-binary'];

    /** The Notes tab's notes. */
    public const NOTES = ['ok', 'refused', 'unscanned', 'error', 'no-binary'];

    /** The Churn tab's hotspots. */
    public const CHURN = ['ok', 'no-git', 'unreadable', 'unscanned', 'error', 'no-binary'];

    /** The routes between two components. */
    public const PATH = ['ok', 'not-found', 'ambiguous', 'unscanned', 'error', 'no-binary'];

    /** A note's preview, record or write. */
    public const NOTE = ['ok', 'refused', 'unscanned', 'error', 'no-binary'];

    /** The `stage` of a scan's progress line (`--progress`, {@see \Knossos\Scan\ScanProgress}), and `read` of a dashboard's ({@see \Knossos\Query\ReadProgress}). */
    public const STAGES = ['discover', 'plan', 'parse', 'reconcile', 'commit', 'heartbeat', 'done', 'read'];

    /**
     * The `status` of a policy verdict inside an envelope: the turn brief's
     * and the dashboard's `policy`. `disabled` only in a brief run without
     * policies; `config_invalid`, with a `message`, when the project's
     * `knossos.json` cannot be read. Kept in step with `PolicyStatus` in
     * `types/index.d.ts`.
     */
    public const POLICY = [self::POLICY_EVALUATED, self::POLICY_NOT_EVALUATED, self::POLICY_DISABLED, self::POLICY_CONFIG_INVALID];

    /** The policies were checked; the verdict counts what they found. */
    public const POLICY_EVALUATED = 'evaluated';

    /** No policies were checked: none declared, or nothing to check them against. */
    public const POLICY_NOT_EVALUATED = 'not_evaluated';

    /** A turn brief run without policies. */
    public const POLICY_DISABLED = 'disabled';

    /** The project's `knossos.json` cannot be read; the verdict carries a `message`. */
    public const POLICY_CONFIG_INVALID = 'config_invalid';
}
