-- What a project's graph found wrong when a session began, compactly, so the
-- pane can say at the end of a turn what got worse and what got better. The
-- snapshot itself is long gone by then on a project scanned often.
--
-- `start` is the snapshot the session began at, `scan_id` the one the findings
-- were read from: the same, unless a scan landed between the two. `version` is
-- the Knossos that read them, since another one may judge the same code
-- otherwise. `findings` is gzipped JSON.
CREATE TABLE session_findings (
    project_id TEXT NOT NULL,
    start TEXT NOT NULL,
    scan_id TEXT NOT NULL,
    version TEXT NOT NULL,
    findings BLOB NOT NULL,
    created_at INTEGER NOT NULL,
    PRIMARY KEY (project_id, start),
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE
) WITHOUT ROWID;
