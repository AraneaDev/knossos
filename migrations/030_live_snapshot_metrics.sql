-- The trend figures of each project's active snapshot, computed once per scan.
--
-- snapshot_metrics (migration 018) keeps the figures of retained archives
-- only: the active snapshot is the live tables, and the trend recomputed its
-- point on every read, a quarter of a warm dashboard on a large project. The
-- live tables a trend point is counted from (files, nodes, edges, roles,
-- diagnostics, boundaries) change only in the transaction that moves the
-- project's active_scan_id, so the figures hold while it names `scan_id`.
--
-- One row per project, replaced whenever another scan's figures are stored.
-- A row answers only while `scan_id` is still the project's active scan and
-- `fingerprint` (the code that computes the figures) still matches; anything
-- else is a miss, recomputed by the reader. Removing the project removes it.
CREATE TABLE live_snapshot_metrics (
    project_id TEXT PRIMARY KEY REFERENCES projects(id) ON DELETE CASCADE,
    scan_id TEXT NOT NULL,
    fingerprint TEXT NOT NULL,
    payload_json TEXT NOT NULL
) WITHOUT ROWID;
