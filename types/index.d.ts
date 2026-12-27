/**
 * One file's fan-in: how many files depend on it and the boundaries those
 * dependents sit in (`boundaries`, where a change reaches), and the file's
 * own boundary label (`boundary`, where it sits; null when none of its
 * components is in a boundary, absent from a knossos older than the mod).
 * In a turn brief, `tests` says how many test files reach the file, where
 * that is known.
 */
export type FanIn = { path: string; dependent_files: number; boundaries: string[]; boundary?: string | null; top_dependents?: string[]; tests?: number }
export type BoundaryRef = { id: string; name: string; source: string }
export type Violation = {
  policy_id: string
  source: string
  target: string
  source_boundaries: BoundaryRef[]
  target_boundaries: BoundaryRef[]
}
/** Only these analytical reads have a pane retry. */
export type RetrySource = 'dashboard' | 'detail' | 'rings' | 'route' | 'couplings' | 'notes' | 'branch' | 'churn' | 'search'
export type RecoveryId = `retry:${RetrySource}` | 'refresh' | 'find'
/** Age and origin of the answer still on display, even if a later read failed. */
export type Evidence = { fetchedAt?: number; failed?: boolean; project?: string; evidenceSnapshot?: string | null }
export type PaneAnswer = { state: 'complete' | 'partial' | 'inconclusive' | 'not_evaluated'; reasons: readonly string[] }
export type PaneList = { found: number; shown: number; more: boolean }
/** Required on analytical reads. Lifecycle replies and local pending states have no verdict. */
export type PaneFacts = {
  pane_format: 2
  answer: PaneAnswer
  sections: Record<string, PaneAnswer>
  presentation: Record<string, PaneList>
  freshness: { state: string; age_seconds?: number | null }
  bounds?: Record<string, unknown>
  unresolved_files?: string[]
  reason?: string | null
}
export type TurnBrief = Partial<PaneFacts> & {
  status: 'ok' | 'not-allowed' | 'missing' | 'unscanned' | 'scan-failed' | 'error' | 'no-binary'
  project_root: string | null
  project_id: string | null
  snapshot_id: string | null
  scanned_at: number | null
  scan_ms: number | null
  /** Whether the brief scanned itself (absent from an older knossos): false when a watcher's scan already held its files. */
  scanned?: boolean
  reason: string | null
  roots_file: string | null
  /** With `not-allowed`: the root to allow, the path itself or the ancestor project root that would be scanned. */
  refused_root: string | null
  path: string
  changed_files: string[]
  added_files: string[]
  deleted_files: string[]
  impact: Record<string, FanIn>
  /** `js_runner` on a JavaScript test: the runner its nearest package.json names, null when that is unknown. */
  tests: { path: string; distance: number; js_runner?: JsRunner | null }[]
  /** Whether `tests` is cut: more reach the files than it lists, or the search ran out of time (absent from an older knossos). */
  tests_truncated?: boolean
  test_ranking_warning?: string
  /**
   * Violations this turn introduced; `truncated` when the check hit its cap or time limit, so `total` is a bound.
   * `message` with status `config_invalid`: why the project's knossos.json could not be read (absent otherwise).
   */
  policy: { status: PolicyStatus; total: number; violations: Violation[]; truncated: boolean; message?: string }
  /**
   * The test findings this turn introduced (definite findings only; `stale` marks a double that no longer matches its target, `total_stale` counts those among `total`): `introduced` is at most 10, by file then
   * line, `total` is uncapped. `not_evaluated` when there was no baseline to compare with. Absent from an older knossos.
   */
  test_findings?: { status: 'ok' | 'not_evaluated'; introduced: { key: string; file: string; line: number; message: string; stale: boolean }[]; total: number; total_stale: number; truncated: boolean; suppressions_invalid: string | null }
}
/**
 * Where a policy verdict stands: checked, not checked (no policies, or no baseline to compare with), turned off
 * for the run, or not checked because the project's knossos.json could not be read. Kept in step with
 * `PaneStatus::POLICY` in the core.
 */
export type PolicyStatus = 'evaluated' | 'not_evaluated' | 'disabled' | 'config_invalid'
/** A component the pane lists: `name` to show, `canonical_name` to look it up by. */
export type Listed = { name: string; canonical_name: string; kind: string }
/**
 * A ranked component's degrees and the boundary the pane labels it with.
 * Optional: a knossos older than the mod sends hotspots without them.
 */
export type Ranked = Listed & {
  /** How many other files reference it; absent from a knossos older than the pane's wide tables. */
  dependent_files?: number
  /** The files that reference it most, at most three (absent from a knossos older than the pane's hover cards). */
  top_dependents?: string[]
  boundary?: string | null
  /** Where it is declared, relative to the project root; absent from a knossos older than the mod's live watcher. */
  path?: string | null
  line?: number | null
  in_degree?: number
  out_degree?: number
  cross_boundary_degree?: number
}
/** A cycle member as the pane colours it; `name` to show, `canonical_name` to look it up by. */
export type CycleNode = Listed & { boundary: string | null }
/** A dead-code candidate with where it is declared. */
export type DeadCode = Listed & {
  boundary: string | null
  reachability: string
  confidence: string
  path: string | null
  line: number | null
}
/** What the project holds; `*_truncated` when a breakdown lists fewer categories than exist. */
export type Summary = {
  components: number
  kinds: { kind: string; count: number }[]
  kinds_truncated: boolean
  files: number
  languages: { language: string; files: number }[]
  languages_truncated: boolean
}
/** `source`: the scanner or enricher that recorded it, null when unknown (absent from an older knossos); `cut`: the message was shortened. */
export type Diagnostic = { severity: string; code: string; message: string; path: string | null; line: number | null; cut?: boolean; source?: string | null }
/** A JavaScript test runner the mod can hand a command for. */
export type JsRunner = 'vitest' | 'jest'

/**
 * A declared policy as a rule: `from` may not depend on `deny`, or (with
 * `allow`) only on itself and `allow`; `@unassigned` stands for code in no
 * boundary; `edge_kinds` narrows it to those dependencies when not empty.
 */
export type PolicyRule = { id: string; from: string; deny: string[]; allow: string[]; edge_kinds: string[] }
export type PolicyViolation = {
  policy_id: string
  source: string
  source_kind: string
  source_boundary: string | null
  target: string
  target_kind: string
  target_boundary: string | null
  path: string | null
  line: number | null
}
/** A dead-code mark: the annotation that keeps a component out of the dead-code total, and why. */
export type DeadCodeMark = {
  name: string
  canonical_name: string
  kind: 'intentional' | 'false_positive'
  value: string
  author: string
  /** Its component is gone from the graph (renamed or moved): it hides nothing now. */
  lost: boolean
  /** Its component's node kind, null when lost: a method is named with its owner, as a candidate is. */
  component_kind: string | null
  path: string | null
  line: number | null
}
export type PageSection = 'hubs' | 'hotspots'
export type PageAction = `${'page' | 'restart' | 'rerun'}:${PageSection}` | 'page:history'
export type Dashboard = Partial<PaneFacts> & {
  /** A retained dashboard rank, null when storage declined it. Never used as a command name. */
  pages?: Partial<Record<PageSection, string | null>>
  pageExpired?: Partial<Record<PageSection, true>>
  pageComplete?: PageSection
  /** `none` only from `dashboard-stored`: a scanned project with no stored picture to open on. */
  status: 'ok' | 'unscanned' | 'error' | 'no-binary' | 'none'
  /** The last dashboard read, shown until this session's own read lands; its freshness is current. */
  stored?: true
  path: string
  project_root: string | null
  project_id: string | null
  snapshot_id: string | null
  /**
   * `drifted` (absent from an older knossos): the first files that changed
   * since the snapshot, by path, each with how (`changed`, `added`,
   * `deleted`) and its own boundary label; `drifted_truncated` when there are
   * more than it names.
   */
  freshness: { state: string; age_seconds: number | null; drift_files: number; drifted?: Drifted[]; drifted_truncated?: boolean; added_files_lower_bound?: boolean }
  hubs: (Ranked & { in_degree: number; out_degree: number; cross_boundary_degree: number })[]
  /** The degree walk stopped at a node, edge or time limit: hubs and hotspots rank only what it reached. */
  hubs_truncated: boolean
  hubs_truncation_reasons: string[]
  hotspots: (Ranked & { score: number })[]
  dead_code_candidates: number
  /** How many of `dead_code_candidates` are probably dead; the rest only possibly. Absent from an older knossos. */
  dead_code_probable?: number
  /** How many of `dead_code_candidates` only tests reach. Absent from an older knossos. */
  dead_code_test_only?: number
  dead_code_truncated: boolean
  /**
   * The components a person or the model marked `intentional` or
   * `false_positive`: `intentional` and `false_positive` count the
   * candidates each kind took out of `dead_code_candidates` (a mark on a type
   * hides its members too), `lost` the marks whose component the graph no
   * longer holds, `total` how many marks there are, and `items` the marks,
   * lost ones first, at most 200 (`truncated` past that). Absent from an
   * older knossos.
   */
  dead_code_marked?: { intentional: number; false_positive: number; lost: number; total: number; items: DeadCodeMark[]; truncated: boolean }
  cycles: {
    count: number
    truncated: boolean
    truncation_reasons: string[]
    /** The cycles whose members are all in one type, which `count` leaves out. Absent from an older knossos. */
    within_type?: number
    /** Whether the search stopped listing them at its limit, so `within_type` is a floor. */
    within_type_truncated?: boolean
    /**
     * `nodes` and `nodes_truncated` are optional: a knossos older than the mod
     * sends names only. `within_type` marks a cycle inside one type, `type`
     * names that type; both absent from an older knossos.
     */
    largest: { size: number; members: string[]; nodes?: CycleNode[]; nodes_truncated?: boolean; within_type?: boolean; type?: string | null }[]
  }
  /**
   * Oldest first, ending at the active snapshot. `dead_code` (the candidates
   * nothing references), `diagnostics` (errors and warnings) and
   * `components` are absent from a knossos older than the Overview's charts.
   */
  /** A snapshot past the row cap counts no cycles, max degree or dead code: those are null in its point. */
  trend: { snapshot_id: string; cycles: number | null; max_degree: number | null; dead_code?: number | null; diagnostics?: number; components?: number }[]
  /** Why the live graph has only counted figures: the table past the row cap, its rows and the cap (absent from an older knossos). */
  trend_limit?: { code: string; table: string; rows: number; limit: number } | null
  /** Retained snapshots the read had no time to count are left out of `trend`; a later read adds them (absent from an older knossos). */
  trend_truncated?: boolean
  fan_in: FanIn[]
  fan_in_truncated: boolean
  // Optional from here on: a knossos older than the mod sends none of them.
  /** How many notes the project holds, and how many need the person: the Overview's line about them. */
  notes?: NoteCounts
  /** The first dead-code candidates; `dead_code_candidates` counts them all. */
  dead_code?: DeadCode[]
  summary?: Summary
  /**
   * The largest boundaries with their member counts, and (absent from an
   * older knossos) the name of every declared one, at most 200
   * (`declared_truncated` past that), whether or not the short list has room.
   * `inferred` (absent from a knossos older still) names the inferred
   * boundaries that label at least one component, at most 200
   * (`inferred_truncated` past that): with the declared ones that label a
   * component, the boundaries the heat map lists.
   */
  boundaries?: { items: { name: string; source: string; members: number }[]; truncated: boolean; declared?: string[]; declared_truncated?: boolean; inferred?: string[]; inferred_truncated?: boolean }
  diagnostics?: { total: number; errors: number; warnings: number; infos: number; items: Diagnostic[] }
  /**
   * The files a change is riskiest in: lines times dependent files, the
   * highest first (absent from an older knossos).
   */
  complexity_hotspots?: { path: string; language: string; lines: number; dependent_files: number; score: number }[]
  /** The classes that reach the project's `god_class_limits`, the furthest past them first (absent from an older knossos). */
  god_classes?: { component: string; path: string | null; line: number; lines: number; methods: number; fan_out: number; commits?: number }[]
  /**
   * The functions over their limit, the furthest past it first (absent from an older knossos). `lines` are a
   * function's own, without the functions inside it; `limit` is 150, or 300 for a UI component.
   */
  long_functions?: { total: number; items: { component: string; path: string; line: number; lines: number; limit: number }[] }
  /**
   * The files holding a PHP function longer than the project's
   * `max_php_function_lines` budget (`source`, at its root), the longest
   * first, `total` counting them all; null when the project declares no such
   * budget, absent from an older knossos.
   */
  over_budget?: { source: string; max_function_lines: number; total: number; files: { path: string; functions: number; longest: number; line: number | null }[] } | null
  /**
   * What the scan found wrong in the project's tests: test doubles that no
   * longer match the code they replace, and assertions that cannot fail.
   * `definite` counts every definite finding; `stale` the ones that are a
   * double that no longer matches its target, the rest being other test
   * findings. `by_production_file` groups the `stale` findings by the file of the
   * code their double replaces (`doubles` distinct doubles, the owner's short
   * `target` name, up to 3 `reasons` as `member(): category`, and the finding
   * `keys`); a `warning` is only ever in `list`, which holds the definite
   * findings first and at most 200 (`list_truncated`). `suppressions_invalid`
   * says why a knossos.json that could not be read suppressed nothing. Absent
   * from an older knossos.
   */
  test_findings?: {
    definite: number
    stale: number
    warning: number
    by_production_file: Record<string, { doubles: number; target: string; reasons: string[]; keys: string[] }>
    by_production_file_truncated: boolean
    list: { key: string; category: string; sub_rule: string; confidence: 'definite' | 'warning'; message: string; file: string | null; line: number | null; target_file: string | null }[]
    list_truncated: boolean
    suppressions_invalid: string | null
  }
  /**
   * `truncated` when the check stopped at its edge or time limit, so `total`
   * is a floor. `rules`, `boundaries` and `files` (absent from an older
   * knossos): the declared policies with boundary names, each policed
   * boundary, and each file a rule binds through a boundary no path prefix
   * places, with the boundaries it binds it through; `files_truncated` when
   * that list stopped at its cap.
   */
  policy?: {
    /** One of {@link PolicyStatus} from this knossos (never `disabled` here); typed open, as an older or newer knossos may send another. */
    status: string
    /** With status `config_invalid`: why the project's knossos.json could not be read. */
    message?: string
    total: number
    truncated: boolean
    truncation_reasons: string[]
    items: PolicyViolation[]
    rules?: PolicyRule[]
    /**
     * Each policed boundary by name: the ids of the rules that bind it, the
     * path prefixes that place its files, and `listed` when some of its files
     * are placed otherwise (by namespace) and so come only through `files`.
     */
    boundaries?: Record<string, { rules: string[]; path_prefixes: string[]; listed: boolean }>
    files?: Record<string, string[]>
    files_truncated?: boolean
  }
  boundary_matrix?: BoundaryMatrix
  /**
   * How the newest snapshot moved since the one retained before it (`against`),
   * each figure the newer less the older; null with one snapshot only.
   */
  deltas?: Deltas | null
  /**
   * Every component the hub ranking could hold (tests and external code left
   * out), bucketed by how many depend on it; `to` null for the open top
   * bucket, `truncated` when the walk stopped early.
   */
  in_degree?: { buckets: InDegreeBucket[]; truncated: boolean }
}

/** How the newest snapshot's figures moved since `against`, the snapshot retained before it. */
export type Deltas = { against: string; components: number; cycles: number | null; max_degree: number | null; dead_code: number | null; diagnostics: number }

/** One bucket of the in-degree histogram: the in-degrees it spans (`to` null for no upper end) and how many components. */
export type InDegreeBucket = { from: number; to: number | null; components: number }

/**
 * How much each boundary depends on each other one: `cells[from][to]` counts
 * the dependency edges from a component labelled `boundaries[from]` to one
 * labelled `boundaries[to]`. `forbidden` lists the [from, to] cells a declared
 * policy forbids; `truncated` when the count stopped at its edge or time
 * limit, so the cells are floors; `boundaries_truncated` when more boundaries
 * label components than the axes hold.
 */
export type BoundaryMatrix = {
  boundaries: string[]
  members: number[]
  boundaries_truncated: boolean
  cells: number[][]
  forbidden: [number, number][]
  /** Every component that carries a label, the axes' or not (absent from an older knossos). */
  labelled?: number
  /** The strongest cells off the diagonal, by axis index, most edges first (absent from an older knossos). */
  flows?: { from: number; to: number; edges: number; forbidden: boolean }[]
  edges: number
  truncated: boolean
  truncation_reasons: string[]
}

/** A component on the other end of some relationships: how many of them, and its boundary. */
export type Counterpart = Listed & { boundary: string | null; edges: number }
/**
 * One direction of a component's relationships: how many distinct components,
 * the first distinct names, the most connected few (`items`, absent from an
 * older knossos), and `truncated` when the counts are floors.
 */
export type Related = { count: number; truncated: boolean; names: string[]; items?: Counterpart[] }
export type ComponentDetail = Partial<PaneFacts> & {
  status: 'ok' | 'unscanned' | 'not-found' | 'ambiguous' | 'error' | 'no-binary'
  path: string
  name: string
  project_id: string | null
  snapshot_id: string | null
  component: {
    name: string
    display_name?: string
    kind: string
    path: string | null
    line: number | null
    /** How a function or method is called, as one line; absent for anything else and from a knossos older than the mod. */
    signature?: string | null
    /** The one boundary the pane labels it with, as the dashboard does. */
    boundary?: string | null
    boundaries: string[]
    used_by: Related
    uses: Related
    /** `author` is `user` (written in the pane) or `model` (by an agent); absent from a knossos older than the mod, read as the person's. */
    annotations?: { kind: string; value: string; author?: string }[]
  } | null
  candidates: string[]
}

/** A file that drifted since the snapshot, and how. */
export type Drifted = { path: string; change: 'changed' | 'added' | 'deleted'; boundary: string | null }

/**
 * One file as `file-detail` answers: the files that depend on it (exact
 * `count`, the boundaries they sit in, the most connected few with their
 * relationship counts) and the components it declares (the most used few,
 * each with how many components in other files use it). `truncated` when a
 * list holds fewer than its count.
 */
export type FileDetail = Partial<PaneFacts> & {
  warnings?: string[]
  historical?: FileHistory & { next: string | null; expired?: boolean }
  status: 'ok' | 'unscanned' | 'not-found' | 'error' | 'no-binary'
  path: string
  project_id: string | null
  snapshot_id: string | null
  file: {
    path: string
    language: string
    lines: number | null
    boundary: string | null
    dependents: { count: number; truncated: boolean; boundaries: string[]; items: { path: string; edges: number; boundary: string | null }[] }
    /** The files it depends on, most connected first; absent from an older knossos. */
    uses?: { count: number; truncated: boolean; items: { path: string; edges: number; boundary: string | null }[] }
    components: { count: number; truncated: boolean; items: (Listed & { line: number | null; boundary: string | null; used_by: number })[] }
  } | null
}

/**
 * The pane's detail for one component or, with `file`, one file (`name` its
 * project-relative path): loading, or done with what knossos answered (null
 * when it said nothing), in `detail` for a component and `fileDetail` for a file.
 */
export type DetailState = Evidence & { snapshot_id: string | null; name: string; file?: true; detail: ComponentDetail | null; fileDetail?: FileDetail | null; phase: 'loading' | 'done' }

export type JobState = { phase: 'idle' | 'scanning' | 'failed'; lastAttemptAt: number | null }

/** When the dashboard was last stored (mod clock, ms), whether the latest refresh since failed, and whether one is on its way now. */
export type RefreshState = { upgrade?: string; fetchedAt: number | null; failed: boolean; loading?: boolean; progress?: ScanProgress }

/** The component (or, with `file`, the file) the pane shows: `name` is what it is looked up by, `label` what the pane prints. */
export type Inspected = {
  name: string
  label: string
  file?: true
  /** Opened from the session's changes: the detail shows the file's change since the session began, below its dependents. */
  changed?: true
}

/**
 * The `session-diff` subcommand's answer: how one file changed since the
 * commit the session began at. `diff` holds unified-diff hunks only (no
 * headers), at most 2,000 lines; `lines` is how many the whole diff had.
 * `kind` is `renamed` with `from` and `to` for a file git moved, `absent`
 * for one git never had, `unchanged` for one put back as it was.
 */
export type SessionDiff = {
  status: 'ok' | 'no-git' | 'unknown-rev' | 'error' | 'no-binary'
  file?: string
  kind?: 'changed' | 'added' | 'deleted' | 'renamed' | 'unchanged' | 'absent' | null
  from?: string | null
  to?: string | null
  binary?: boolean
  diff?: string
  lines?: number
  truncated?: boolean
  /** Git would not print the diff within its bounds, or failed. */
  unreadable?: boolean
}

/** The commit the session began at, from `session-head`: its id, or that the project has no git history. */
export type SessionRev = { status: 'ok'; rev: string } | { status: 'no-git' }

/** Where the project's checkout stands, as the header names it: the commit and the branch (null on a detached head); null when it is no git checkout. */
export type GitHead = { rev: string; branch: string | null } | null

/**
 * The `boundary-couplings` subcommand's answer: one heat map cell spelled
 * out, the component pairs from boundary `from` to boundary `to` with the
 * most dependency edges first, and how many edges the cell holds.
 */
export type BoundaryCouplings = Partial<PaneFacts> & {
  status: 'ok' | 'unscanned' | 'error' | 'no-binary'
  from?: string
  to?: string
  snapshot_id?: string | null
  edges: number
  /** Each side's file and first line (absent from an older knossos). */
  couplings: { source: Listed & { path?: string | null; line?: number | null }; target: Listed & { path?: string | null; line?: number | null }; edges: number }[]
  truncated: boolean
}

/**
 * The `graph-search` subcommand's answer: search_architecture's components
 * first, in its order, then the other components and files whose name holds
 * the typed letters in order, the closest first (at most 20). `notes` are
 * the notes on names no component holds that the words match. `truncated`
 * when a read stopped at its bound.
 */
export type GraphSearch = Partial<PaneFacts> & {
  status: 'ok' | 'unscanned' | 'error' | 'no-binary'
  query?: string
  results: { type: 'component' | 'file'; name: string; canonical_name: string; kind: string; path: string | null; line: number | null; boundary: string | null }[]
  notes?: { canonical_name: string; kind: string; author: string; text: string; written: string; component_status: 'missing' }[]
  truncated: boolean
}

/** The finder's search: what was typed, and the answer for the query last read (`for`), null until one lands. */
export type SearchState = Evidence & { query: string; for: string | null; phase: 'idle' | 'searching'; answer: GraphSearch | null }

/** One component (or file) as the Branch tab lists it. */
export type BranchItem = { name: string; canonical_name: string; kind: string; path: string | null; line: number | null; boundary: string | null }

/**
 * The `branch-diff` subcommand's answer: the checked-out branch against the
 * retained snapshot at (or nearest before) its merge base with the default
 * branch. `base.match`: `exact`, `before` (`commits` before the merge base)
 * or `after` (`commits` of the branch already in it: a partial comparison,
 * status `no-snapshot`). Each list counts all and names the first few.
 * `files`: what the branch's commits touched since the merge base, the
 * files the graph holds the most depended on first; it needs no snapshot,
 * and is null on the default branch or when git cannot say.
 */
export type BranchDiff = Partial<PaneFacts> & {
  status: 'ok' | 'no-snapshot' | 'on-default' | 'no-git' | 'no-default' | 'unscanned' | 'error' | 'no-binary'
  branch?: string | null
  default_branch?: string | null
  merge_base?: { rev: string; at: number } | null
  ahead?: number | null
  base?: { snapshot_id: string; rev: string; at: string; match: 'exact' | 'before' | 'after'; commits: number } | null
  comparison?: {
    crossing: { count: number; items: { source: BranchItem; target: BranchItem }[] }
    cycles: { count: number; items: { size: number; members: BranchItem[] }[] }
    hubs: { count: number; items: { component: BranchItem; before: number; after: number }[] }
    dead_code: { count: number; items: BranchItem[] }
    /**
     * The new policy violations; null when the project declares no policies. `status` (absent from an older
     * knossos, read as `evaluated`) is `config_invalid` with a `message` when the project's knossos.json could
     * not be read, so nothing was checked. `truncated` when the check stopped at its edge or time limit, so
     * `count` is a floor.
     */
    violations: { status?: 'evaluated' | 'config_invalid'; message?: string; count: number; items: { policy_id: string; source: string; source_kind: string; target: string; target_kind: string }[]; truncated: boolean } | null
  } | null
  /**
   * The files the branch touched: every one up to the cap (`truncated` past
   * it), each in or out of the graph, and by boundary with the files each
   * reaches counted once (`boundary` null for the files outside the graph).
   * `in_graph`, `truncated`, `reach` and `boundaries` are absent from an older knossos.
   */
  files?: {
    count: number
    truncated?: boolean
    /** The lines of every touched file, listed or not. */
    added?: number
    deleted?: number
    reach?: number
    items: { path: string; added: number; deleted: number; dependents: number; boundary: string | null; in_graph?: boolean }[]
    /** `outside` for the files the graph does not hold; `boundary` null and not outside for files no boundary claims. */
    boundaries?: { boundary: string | null; files: number; added: number; deleted: number; reach: number; outside?: boolean }[]
  } | null
}

/** The Branch tab's comparison as last read, for the snapshot it was read at; loading until it lands. */
export type BranchState = Evidence & { snapshot: string | null; phase: 'loading' | 'done'; answer: BranchDiff | null }

/** Local history availability and observed scope, independent of graph freshness. */
export type HistoryCoverage = {
  state: 'absent' | 'disabled' | 'unavailable' | 'stale' | 'building' | 'interrupted' | 'busy' | 'capped' | 'current'
  generation: string | null
  head: string | null
  requested_days: number
  covered_days: number | null
  cutoff: number | null
  max_commits: number
  max_files: number
  reasons: string[]
}

/** The data section of file_history. Co-change rows are separate from graph evidence. */
export type FileHistory = {
  path: string
  activity: { commit_count: number | null; author_count: number | null; last_changed_at: string | null }
  history: Pick<HistoryCoverage, 'generation' | 'covered_days' | 'cutoff' | 'reasons'> & {
    state: HistoryCoverage['state'] | 'excluded'
    available: boolean
    requested_days: number | null
    commits_examined: number | null
    seed_commits: number | null
    exclusions: { bulk_commits: number; formatting_edits: number; unclassified_edits: number } | null
  }
  related: {
    path: string
    seed_commits: number
    related_commits: number
    shared_commits: number
    union_commits: number
    score: number
  }[]
}

/** The `churn` command ranks indexed commits times dependents. Missing counts remain unknown. */
export type Churn = Partial<PaneFacts> & {
  status: 'ok' | 'no-git' | 'unreadable' | 'unscanned' | 'error' | 'no-binary'
  days?: number
  head?: string | null
  history?: HistoryCoverage
  commits?: number | null
  truncated?: boolean
  files: { path: string; commits: number; dependents: number; score: number; boundary: string | null }[]
}

/** The Churn tab's answer as last read, for the commit (`head`) it was read at; loading until it lands. */
export type ChurnState = Evidence & { head: string | null; phase: 'loading' | 'done'; answer: Churn | null }

/** One component a ring or a route names. */
export type RingItem = { name: string; canonical_name: string; kind: string; path?: string | null; line?: number | null; boundary: string | null }

/** How sure a path through the graph is: its weakest edge's confidence. */
export type Confidence = 'certain' | 'probable' | 'possible'

/**
 * The `blast-radius` subcommand's answer: what depends on one component in
 * rings (one hop, two hops, three and more), each with how many of its
 * components a test reaches, the first few of them (the untested first) and
 * the test files that reach the ring, nearest first. The members are
 * impact_analysis's dependants: each item carries its path confidence and,
 * when the walk reached it through one of the component's members, that
 * member (`via_member`); each ring counts its members by confidence.
 * `truncated` is the core's: a bound cut the walk, named in
 * `truncation_reasons`.
 */
export type BlastRadius = Partial<PaneFacts> & {
  status: 'ok' | 'not-found' | 'unscanned' | 'error' | 'no-binary'
  component: RingItem | null
  rings: {
    hop: number
    count: number
    tested: number
    by_confidence?: Record<Confidence, number>
    items: (RingItem & { tested: boolean; confidence?: Confidence; via_member?: string | null })[]
    tests: { count: number; items: { path: string; hop: number }[] }
  }[]
  truncated: boolean
  truncation_reasons?: string[]
  /** The tests' own searches ran out of time: a member marked untested may have a test no search reached. */
  tests_partial?: boolean
}

/** The rings of the component the detail shows, read for its name and snapshot; loading until they land. */
export type RingsState = Evidence & { name: string; snapshot: string | null; phase: 'loading' | 'done'; answer: BlastRadius | null }

/**
 * The `path-between` subcommand's answer, explain_flow's routes: from one
 * component to another, the strongest first, each its components and the
 * hops between them (kind, step (`identity` for a hop that is the same
 * thing under another name), confidence, origin (`enricher` for a fact an
 * external enricher added), whether it is derived, such as an
 * interface method to the one implementing it, its explanation, and where
 * the hop is written). `reversed` when only the other way had a route:
 * `from` and `to` stay as asked.
 */
export type PathBetween = Partial<PaneFacts> & {
  status: 'ok' | 'not-found' | 'ambiguous' | 'unscanned' | 'error' | 'no-binary'
  unresolved?: 'from' | 'to'
  from: RingItem | null
  to: RingItem | null
  reversed: boolean
  routes: { nodes: RingItem[]; hops: { kind: string; step?: string; confidence: string; origin?: string; derived?: boolean; explanation?: string; path: string | null; line: number | null }[] }[]
  truncated: boolean
  truncation_reasons?: string[]
}

/** The route the pane draws: its two ends as picked, and the answer read for them at a snapshot. */
export type RouteState = Evidence & { from: string; to: string; snapshot: string | null; phase: 'loading' | 'done'; answer: PathBetween | null }

/** The `annotate` subcommand's answer: the note previewed (`executed` false) or recorded, and the one it replaces; `refused` with why. */
export type Annotate = {
  status: 'ok' | 'refused' | 'unscanned' | 'error' | 'no-binary'
  component?: string
  kind?: string
  action?: string
  executed?: boolean
  value?: string | null
  previous?: string | null
  reason?: string
  /** With `error`: its code, `KNOSSOS_DATABASE_BUSY` while a scan commits. */
  code?: string
}

/**
 * A note being added to the component the detail shows: typed (`editing`),
 * checked with knossos (`previewing`), waiting for the person's yes
 * (`confirming`), being recorded (`saving`), or refused with why (`failed`).
 */
export type NoteState = { component: string; phase: 'editing' | 'previewing' | 'confirming' | 'saving' | 'failed'; value: string; previous: string | null; reason: string | null }

/** The cell the pane spelled out, loading until its answer lands (null: nothing answered). */
export type CouplingState = Evidence & { snapshot: string | null; from: string; to: string; phase: 'loading' | 'done'; answer: BoundaryCouplings | null }

/** What the pane says for a moment after an action in it: `✓ copied`, `✗ no editor`; drawn until `until` (mod clock, ms). */
export type Feedback = { text: string; tone: 'ok' | 'alert'; until: number }

/** The diff the file detail shows: of `name` against `rev` at `snapshot`, loading until it lands (null: nothing answered). */
export type DiffState = { name: string; rev: string; snapshot: string | null; phase: 'loading' | 'done'; diff: SessionDiff | null }

/**
 * How far the file detail's diff is opened, for the diff of `name` against `rev` at `snapshot`: the
 * hunks shown whole (`open`, by index) and the first hunk shown (`from`). A diff read again starts closed.
 */
export type DiffFold = { name: string; rev: string; snapshot: string | null; open: number[]; from: number }

/** The pane's tabs, in their hotkey order (1 to 9). */
export type PaneTab = 'overview' | 'hubs' | 'boundaries' | 'cycles' | 'issues' | 'changes' | 'branch' | 'churn' | 'notes' | 'config'

/** What the Notes tab narrows to: every note, the person's, the model's, the stale, those on a missing name, the flagged. */
export type NotesFilter = 'all' | 'yours' | 'model' | 'stale' | 'missing' | 'flagged'

/**
 * One annotation as the Notes tab lists it: its component and whether the
 * graph still holds it, who wrote it, its kind and text, when, whether a
 * model note's files changed since (`stale`, with why) and whether the
 * person flagged it for the model (`checked`, with the reason), and for a
 * note on a missing name where its component likely went.
 */
export type NoteRow = {
  component: string
  kind: string
  author: 'user' | 'model'
  value: string
  updated_at: string
  component_status: 'present' | 'missing'
  stale: boolean
  stale_reason: string | null
  checked: boolean
  check_reason: string | null
  /** On a missing name, the component it likely moved to (the one added since that matches it); null when none does or the name is there, absent from an older knossos. */
  suggested_component?: string | null
  /** The file its component is in and that component's boundary; absent from an older knossos, null for a missing name. */
  path?: string | null
  boundary?: string | null
}

/** How many notes the project holds, and how many need the person: on a missing name, stale, flagged. */
export type NoteCounts = { total: number; missing: number; stale: number; flagged: number }

/**
 * The `notes` subcommand's answer: every note, grouped so what needs the
 * person comes first (missing, then stale, then the rest, the person's
 * before the model's), narrowed by `filter` and `text`; the counts never
 * narrow. `refused` with why for a filter it does not know.
 */
export type Notes = Partial<PaneFacts> & {
  status: 'ok' | 'refused' | 'unscanned' | 'error' | 'no-binary'
  filter?: NotesFilter
  text?: string
  groups: { missing: NoteRow[]; stale: NoteRow[]; rest: NoteRow[] }
  counts: NoteCounts
  truncated: boolean
  reason?: string
}

/** One setting of `knossos.json` as `knossos config` lists it: a value with its default and bounds, or a list's entries. */
export type ConfigSetting = {
  key: string
  group: string
  type: 'integer' | 'boolean' | 'strings' | 'objects' | 'map'
  about: string
  /** Whether the project's file names it; else the default holds. */
  set: boolean
  next_scan: boolean
  /** Why it is only changed in the file itself, or null. */
  read_only: string | null
  value?: number | boolean | null
  default?: number | boolean | null
  /** What holds without it, in words, when no fixed value does. */
  unset?: string
  minimum?: number | null
  maximum?: number | null
  unit?: string
  entries?: { text: string; value: unknown }[]
}

/** What `knossos config` answered: every setting, and the file by its hash, or why there is none to list. */
export type Config = {
  status: 'ok' | 'refused' | 'error' | 'no-binary'
  reason?: string
  file: string
  exists: boolean
  hash: string
  read_only: string | null
  groups: Record<string, string>
  settings: ConfigSetting[]
}

/** The Config tab's settings as last read; `version` moves with each change the pane makes. */
export type ConfigState = Evidence & { snapshot: string | null; version: number; phase: 'loading' | 'done'; answer: Config | null }

/** What a change to one setting does, or did (`executed`), or why it cannot be made. */
export type ConfigChange = {
  status: 'ok' | 'refused' | 'error' | 'no-binary'
  reason?: string
  executed?: boolean
  changed?: boolean
  hash?: string
  before?: string | null
  after?: string | null
  /** Whether it lets more through a check than before. */
  looser?: boolean
  next_scan?: boolean
  creates?: boolean
}

/** A change under way on the Config tab: which setting, the fields filled so far, and once it was previewed what it does. */
export type ConfigEdit = {
  setting: string
  /** Where it goes: the setting's own key, `<list>.2` for an entry or `<list>.+` for a new one. */
  key: string
  /** The file and, for an entry, what stood there when the change began: it is made to that, or refused. */
  hash: string
  was?: unknown
  step: number
  values: Record<string, string>
  /** What `knossos config` is asked to write; null takes the setting or the entry out. */
  value?: string | null
  change?: ConfigChange
  running?: boolean
}

/** The Notes tab's answer as last read, for the snapshot, filter and text it was read for (and `version`, moved by each write); loading until it lands. */
export type NotesState = Evidence & { snapshot: string | null; filter: NotesFilter; text: string; version: number; phase: 'loading' | 'done'; answer: Notes | null }

/** How a file this session touched stands now: the last turn that named it decides. */
export type TouchStatus = 'changed' | 'added' | 'deleted'

/**
 * Everything this session's turn briefs reported, accumulated: each file
 * touched with its latest dependents and the boundaries they are in, every
 * test that reached a change (by its nearest distance), and the policy
 * violations introduced, by `source → target`. `truncated` when a cap
 * stopped a list growing, so the counts are floors.
 */
export type SessionChanges = Partial<PaneFacts> & {
  turns: number
  /** `boundaries` are the dependents' (where a change reaches), `boundary` the file's own label; `tests` how many test files reach it, absent when not known. */
  files: Record<string, { status: TouchStatus; dependents: number; boundaries: string[]; boundary: string | null; tests?: number }>
  tests: Record<string, number>
  /** The runner of each JavaScript test as its brief said; absent or null when unknown. */
  js_runners?: Record<string, JsRunner | null>
  violations: string[]
  /** The snapshot of the latest turn brief that reported each violation, by `source → target`; absent for one reported without a snapshot. */
  violation_snapshots?: Record<string, string>
  truncated: boolean
  /**
   * Set when the files and tests come from the scan ledger (every change in
   * the project since the session began, whoever made it) rather than from
   * the turn briefs: where each file's change came from, `session` for the
   * session's own edit tools (main loop or subagent), `outside` otherwise.
   */
  origins?: Record<string, 'session' | 'outside'>
  /** What the view says about where its files start (no live watcher, a ledger that does not reach back far enough, an approximate start); absent when there is nothing to say. */
  fallback?: string
  /** Where the ledger's files start when it is not where the session began, as the header says it (`since 2026-10-04 09:14`). */
  since?: string
  /** The session's scans, oldest first, each by whose changes it took in; `timeline_truncated` when older ones were left out. */
  timeline?: { snapshot: string; origin: 'session' | 'outside' }[]
  timeline_truncated?: boolean
}

/**
 * One thing a session changed about the graph's findings: its `type`, what
 * became of it (`change`), and where. A cycle names its `members`; a
 * component more files came to depend on, and a cycle, the `files` involved.
 * `removed` when the code went rather than what was wrong with it.
 */
export type VerdictLine = {
  type: 'cycle' | 'boundary' | 'god' | 'long' | 'dead' | 'dependents'
  change: 'new' | 'grew' | 'gone' | 'shrank'
  name: string
  path: string | null
  line: number | null
  from?: number
  to?: number
  members?: string[]
  files?: string[]
  removed?: boolean
  /** Of code now unused: its tests still use it. */
  tests?: boolean
}

/**
 * The `session-verdict` subcommand's answer: what got worse and better since
 * the session's start (`since`), whose findings were kept at `began`
 * (seconds); `exact` when they are those of that very snapshot. `untested` is null when git could not say what changed;
 * `partial` names the lists cut short, or read with other settings, and so
 * not compared.
 */
export type SessionVerdict = Partial<PaneFacts> & {
  status: 'ok' | 'unscanned' | 'error' | 'no-binary'
  since: string
  snapshot_id: string | null
  began: number | null
  exact: boolean
  worse: VerdictLine[]
  better: VerdictLine[]
  reach: VerdictLine[]
  untested: { name: string; path: string; line: number }[] | null
  totals: { worse: number; better: number; reach: number; untested: number }
  partial: string[]
}

/**
 * The `session-changes` subcommand's answer: every file a recorded scan
 * changed since the session's first snapshot, as the graph holds it now, with
 * its dependents and boundaries, and the tests that reach them. `complete`
 * false (and no files) when the ledger cannot account for every scan since.
 */
export type SessionLedger = Partial<PaneFacts> & {
  /** `no-git` only for the working tree (`--working-tree`): the project is in no git work tree. */
  status: 'ok' | 'unscanned' | 'error' | 'no-binary' | 'no-git'
  since?: string
  snapshot_id?: string | null
  complete: boolean
  /** `scans`: the snapshots the recorded scans that changed the file produced, the newest last; `tests`: how many test files reach it, where known (both absent from an older knossos). */
  files: Record<string, { status: TouchStatus; dependents: number; boundaries: string[]; boundary: string | null; scans?: string[]; tests?: number }>
  files_truncated: boolean
  tests: { path: string; distance: number; js_runner?: JsRunner | null }[]
  tests_truncated: boolean
  test_ranking_warning?: string
  /** The recorded scans since the session began, oldest first: each one's snapshot, when (Unix seconds) and how many files it changed; `merged` for scans the ledger keeps as one (absent from an older knossos). */
  scans?: { snapshot_id: string; at: number; files: number; merged?: number }[]
  scans_truncated?: boolean
  /** With `complete` false: the oldest snapshot the ledger still answers for and when (Unix seconds); the files are the changes since it. Null or absent when there is none (or from an older knossos). */
  reached?: { snapshot_id: string; at: number } | null
  /** Whether the session began among scans the ledger keeps merged, so a file changed just before it may be listed. */
  start_approximate?: boolean
}

/** The degree the hubs tab sorts by, most first. */
export type HubSort = 'in' | 'out' | 'cross'

/**
 * What the pane shows: a component's detail, or a tab with the row under the
 * selection marker (an index into that tab's list), and the key help line.
 * The hubs tab keeps its filter text, whether its field is open, and its sort.
 */
export type KnossosView = {
  inspect: Inspected | null
  isBandHidden: boolean
  tab: PaneTab
  selected: number
  showKeys: boolean
  filter: string
  filtering: boolean
  sort: HubSort
  /** Whether the files drifted since the snapshot are listed under the header (absent: not). */
  drift?: boolean
  /** Where the tab's marker stood when a detail opened from it: `b` puts it back there. */
  opened?: number
  /** On the Boundaries tab, the boundary the marked one's heat map cell runs to (its top dependency when absent or gone). */
  target?: string
  /** On the Cycles tab, the cycles whose folded middle the person opened, by index. */
  unfolded?: number[]
  /** On the Hubs tab, the in-degree range the list is narrowed to (an Overview bucket's), `to` null for no upper end. */
  degree?: { from: number; to: number | null } | null
  /** The groups a tab folds that the person opened (`branch:<boundary>`): absent, all folded. */
  folds?: string[]
  /** The first item the wheel scrolled each list's window to, by its card's key; absent, each window follows the marker. */
  scrolls?: Record<string, number>
  /** Whether the finder is open over the pane (`f`): its field and what it found. */
  finding?: boolean
  /** The component a route starts at, while the finder picks where it ends (`p`). */
  picking?: Inspected | null
  /** The route on show, from one component to another, instead of a tab or a detail; `back` is what `b` returns to. */
  route?: { from: Inspected; to: Inspected; index: number; back: Inspected | null } | null
  /** On the Notes tab, what the list is narrowed to (absent: every note) and the text it holds (absent: none). */
  notesFilter?: NotesFilter
  notesText?: string
  /** On the Notes tab, the write the tab asks the person to confirm (with `check`, the reason typed so far). */
  notesAsk?: NotesAsk | null
  /** On the Notes tab, the preview of a notes file the person is asked to import (`i`), or null. */
  notesImport?: NotesImport | null
  /** On the Config tab, the change under way, or null. */
  configEdit?: ConfigEdit | null
  /** The snapshot that stood when a setting was saved that counts from the next scan: the tab says so until another lands. */
  configDue?: string | null
  /** While the finder picks where a note on a missing name moves to (`o` on it): that note. */
  moving?: { component: string; author: 'user' | 'model'; kind: string } | null
}

/** A write on the Notes tab waiting for the person: removing a note, flagging it for the model or taking that back, moving it. */
/** A note write from the Notes tab: `confirm` (v, still true) is made at once; the others are asked first. */
export type NotesAsk = { action: 'remove' | 'check' | 'uncheck' | 'move' | 'confirm'; component: string; author: 'user' | 'model'; kind: string; to?: string; value?: string }

/** What `notes-export` answered: the file written, or why not. */
export type NotesExport = { status: 'ok' | 'refused' | 'unscanned' | 'error' | 'no-binary'; executed?: boolean; file?: string; total?: number; replaced?: boolean; reason?: string; code?: string; message?: string }

/** What `notes-import` answered: what the file would change (or did), or why not. */
export type NotesImport = {
  status: 'ok' | 'refused' | 'unscanned' | 'error' | 'no-binary'
  executed?: boolean
  file?: string
  /** The file's hash as previewed; `y` passes it back so a file changed since is refused. */
  sha256?: string
  origin?: { exported_at: string; root: string }
  total?: number
  new?: number
  replaced?: number
  kept?: number
  unmatched?: number
  stale?: number
  /** Pane only: the import is being made, so a second yes does nothing. */
  running?: boolean
  reason?: string
  code?: string
  message?: string
}

/** What a note write from the pane answered: done, refused with why, or an error with its code (`KNOSSOS_DATABASE_BUSY` while a scan commits). */
export type NoteWrite = { status: 'ok' | 'refused' | 'unscanned' | 'error' | 'no-binary'; executed?: boolean; reason?: string; code?: string; message?: string }

/** The `scan` subcommand's answer: an incremental rescan the person asked for from the pane. */
export type Rescan = {
  status: 'ok' | 'not-allowed' | 'missing' | 'unscanned' | 'scan-failed' | 'killed' | 'timed-out' | 'crashed' | 'error' | 'no-binary'
  snapshot_id?: string | null
  reason?: string | null
  /** With `scan-failed`: `killed`, `lock`, `worker` or `other`; `lock` is worth one more try. */
  failure_class?: string | null
  /** With `ok`: why a language is missing from the graph, when a worker was killed during the scan. */
  degraded_reason?: string | null
  /** With `killed`, or a `scan-failed` of class `killed`, or an `ok` that lost a worker: the signal that ended the scan or the worker. */
  signal?: number | null
  /** With `crashed`: the exit status of the process that died without an answer. */
  exit?: number
  /** With `timed-out`: the wrapper's bound in seconds, which the scan ran into. */
  limit_s?: number
  /** With `timed-out`: true when the wrapper stopped a streamed scan for writing no progress line for `limit_s` seconds. */
  stalled?: boolean
  /** With `not-allowed`: the root to allow and the roots file the refusal read. */
  refused_root?: string | null
  roots_file?: string | null
}

/**
 * One progress line of a scan the wrapper streams (`scan --stream`, the
 * binary's `--progress`): the stage it is in, the language a `parse` is at,
 * and that language's files done and in all, when known. A `heartbeat`
 * repeats the last stage's figures; the pane keeps the stage it repeats.
 */
export type ScanProgress = {
  stage: 'discover' | 'plan' | 'parse' | 'reconcile' | 'commit' | 'heartbeat' | 'done' | 'read'
  /** For `read` (a dashboard read): the step it began, `done` of `total`. */
  step?: string
  language: string | null
  done: number | null
  total: number | null
  elapsed_ms: number
}

/**
 * The pane's rescan: running, or failed with why (null when knossos said
 * nothing). `refusedRoot` is the root a `not-allowed` answer named.
 * `progress` is the last progress a streamed scan reported while it runs.
 */
export type RescanState = { phase: 'idle' | 'scanning' | 'failed'; reason: string | null; refusedRoot?: string | null; progress?: ScanProgress }

/**
 * The live watcher (`knossos watch --shared`) as the pane and band show it:
 * `starting` until it says it is ready, `live` while it watches,
 * `scanning` while its scan runs, `following` while another session's
 * watcher leads (this one only reads the snapshot), `off` when there is
 * none (switched off, refused, not offered, or stopped). `stale` while
 * following a leader whose heartbeat stopped (its watcher is stuck or gone
 * quiet).
 */
/** `external`: another process (the model's `scan_project`, `knossos scan`) holds the scan lock; its pid, when its lease names one. */
/**
 * The live watcher as the header shows it. `stopped`: it ended on its own and
 * is started again at `retryAt` (mod clock, ms); `reason` is the last error it
 * gave, null when it gave none. `off`: none runs and none will (switched off,
 * refused, or not started yet).
 */
export type LiveState = { phase: 'off' | 'starting' | 'live' | 'scanning' | 'following' | 'stopped'; stale?: true; external?: { pid: number | null; host?: string }; retryAt?: number; reason?: string | null; progress?: ScanProgress }

/** One event of the live watcher, one JSON object per line on its stdout; `no-binary` comes from the wrapper. */
export type WatchEvent = {
  /**
   * `leader_scanning`: while following, the leading session's watcher began a scan.
   * `external_scan` / `external_scan_ended`: another process took / let go of the project's scan lock.
   */
  event?:
    | 'ready'
    | 'refused'
    | 'following'
    | 'leading'
    | 'changes'
    | 'scan_started'
    | 'scan_progress'
    | 'scan_completed'
    | 'absorbed'
    | 'snapshot'
    | 'leader_scanning'
    | 'external_scan'
    | 'external_scan_ended'
    | 'overflow'
    | 'error'
    | 'stopped'
  status?: string
  /** With status `refused`: `wrapper` when the wrapper refused the watcher's call (the reason says why). */
  by?: string
  snapshot_id?: string | null
  retryable?: boolean
  /** On `error`: `scan_timeout` when a scan ran past its time limit (the watcher stops after 3 in a row). */
  code?: string
  /** On `error`: what went wrong, in words. */
  message?: string
  reason?: string
  /** The watcher's own process id (on `ready`, `leading`, `following`): what a session end signals. */
  pid?: number
  /** On `following`: whether the leader's heartbeat stopped, and whether the leader was started by this same process. */
  stale?: boolean
  same_process?: boolean
  /** On `external_scan`: the process holding the scan lock (null for a lease that names none), and how long it has held it. */
  holder_pid?: number | null
  /** On `external_scan` from a writer on another host (a container among them): that host, and no pid. */
  holder_host?: string
  held_seconds?: number
}

/** The `allow-root` subcommand's answer: the root granted and the roots file it now stands in. */
export type AllowRoot = { status?: 'no-binary'; path?: string; roots_file?: string; added?: boolean }

/**
 * What `knossos claim` answers for the folder Knossos was started in: `added`
 * and `present` are allowed, `would-add` is a preview, `ask` is a folder too
 * broad to allow unasked, `fixed` is a setup the person has to change, and
 * `error` is a roots file that cannot be used, with why in `reason`.
 */
export type Claim = { status: 'added' | 'would-add' | 'present' | 'ask' | 'fixed' | 'error'; root: string; reason: string | null } | { status: 'no-binary' }

/**
 * The pane's allow-root action for `root`: asking the person to confirm, then
 * running, then done (the first scan under way) or failed with why. `scan-failed`
 * is a root that is allowed but whose first scan ended without landing, `reason`
 * saying how. `idle` draws only the offer.
 */
export type AllowState = { phase: 'idle' | 'confirming' | 'running' | 'done' | 'failed' | 'scan-failed'; root: string | null; reason: string | null }

declare module 'claude-code' {
  interface PluginState {
    knossos: {
      brief: TurnBrief | null
      dashboard: Dashboard | null
      job: JobState
      view: KnossosView
      detail: DetailState | null
      refresh: RefreshState
      rescan: RescanState
      allow: AllowState
      theme: string
      /** How many colours the terminal draws: the house colours need `full`. `basic` until it is read. */
      depth: 'full' | '256' | 'basic'
      changes: SessionChanges
      /** The session's root with its links followed, or null before it is known: where a copied command runs. */
      sessionRoot: string | null
      live: LiveState
      /** What the scan ledger says changed since the session began, as last read; null before the first read. */
      sessionLedger: SessionLedger | null
      /** What the session made worse and better, as of the last turn that changed code; null until read. */
      sessionVerdict: SessionVerdict | null
      /** The snapshot the graph was at when the session began: what `session-changes` reads since. */
      sessionStart: string | null
      /** When the session began (milliseconds), as its stored baseline says; null until read. */
      sessionBegan: number | null
      /** The paths the session's own edit tools wrote (project-relative, or absolute before the root was known). */
      sessionEdits: string[]
      /** The snapshots of the scans that took in changes made while the session's tools ran: whose a ledgered change was. */
      sessionScans: string[]
      /** The commit the project was at when the session began; null when it was not (yet) read. */
      sessionRev: SessionRev | null
      /** The change since the session began of the file the detail shows. */
      fileDiff: DiffState | null
      /** How far the detail's diff is opened: its hunks shown whole, and the first one shown. */
      diffFold: DiffFold | null
      /** Whether the Changes list holds only the changed files no test reaches. */
      untestedOnly: boolean
      /** Where the checkout stands now, for the header; null until read, and when there is no git. */
      gitHead: GitHead
      /** The heat map cell spelled out on the Boundaries tab, as last read. */
      couplings: CouplingState | null
      /** The footer's word after an action, until it fades. */
      feedback: Feedback | null
      /** The finder's search: what was typed and what was found. */
      search: SearchState
      /** The Branch tab's comparison with the merge base, as last read. */
      branch: BranchState | null
      /** The marked row's detail drawn beside the tab on a wide pane: what is shown, and its lookup. */
      peek: { shown: Inspected; detail: DetailState } | null
      /** The rows the latest scan changed (`hub:`, `file:`, `tile:`, `boundary:`, `change:` keys), lit until `until` (mod clock, ms). */
      flash: { keys: string[]; until: number } | null
      /** When the last scan landed (mod clock, ms; null before any) and the frames the pane's motion has drawn since. */
      motion: { since: number | null; frame: number }
      /** The Churn tab's hotspots, as last read for a commit. */
      churn: ChurnState | null
      /** The Notes tab's notes, as last read for a snapshot, filter and text. */
      notes: NotesState | null
      config: ConfigState | null
      /** The blast radius of the component the detail shows. */
      rings: RingsState | null
      /** The route the path explorer draws. */
      route: RouteState | null
      /** A note being added on the detail, until it is recorded or dropped. */
      note: NoteState | null
      /** The cycles the graph held when the session began: how many, each listed one by its members, and whether the list held them all. */
      startCycles: { count: number; keys: string[]; complete: boolean } | null
    }
  }
}
