-- Finished answers, kept so the same question is not computed again.
--
-- A whole-project answer reads hundreds of megabytes once the graph has left
-- the page cache, more than its time window allows. The warmer computes it
-- after a scan, while the graph is still in memory, and keeps it here.
--
-- `stamp` is a digest of everything the answer depends on: a row whose stamp
-- is not the current one is never handed out. One row per operation and
-- options, replaced by the next answer, so the table does not grow with scans.
-- `payload` is a serialized answer only this code reads. Removing the project
-- removes its rows.
CREATE TABLE stored_answers (
    project_id TEXT NOT NULL REFERENCES projects(id) ON DELETE CASCADE,
    operation TEXT NOT NULL,
    options TEXT NOT NULL,
    stamp TEXT NOT NULL,
    payload BLOB NOT NULL,
    PRIMARY KEY (project_id, operation, options)
);
