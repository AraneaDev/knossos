-- The last dashboard read for each project, so the pane opens on it at once.
--
-- A dashboard of a large project takes tens of seconds to read when the graph
-- is not in the page cache. The pane draws the stored picture first, with its
-- age and drift checked when it is handed out, and replaces it once the real
-- read lands. It may be an older snapshot's: `scan_id` says whose, with no
-- reference, since the picture outlives the scan's row.
--
-- One row per project, replaced by every read. `options_json` is what the
-- read was asked (the fan-in threshold and the boundary axes): a picture only
-- answers the same question. `format` is the shape the code wrote it in.
-- `stored_at` is a Unix time. Removing the project removes it.
CREATE TABLE dashboard_pictures (
    project_id TEXT PRIMARY KEY REFERENCES projects(id) ON DELETE CASCADE,
    scan_id TEXT NOT NULL,
    format INTEGER NOT NULL,
    options_json TEXT NOT NULL,
    stored_at INTEGER NOT NULL,
    payload_json TEXT NOT NULL
);
