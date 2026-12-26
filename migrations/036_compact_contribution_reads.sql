-- Keep what each scan result read once instead of three times.
--
-- Every column but the hash is in the primary key, so the table and the
-- key's own index held the same text, and no query looks a read up by its
-- path alone. Without a rowid the key is the table; the path index goes.
-- Reads left behind by a cache entry that is gone, which a database written
-- without foreign keys can hold, would be refused here and are dropped.
CREATE TABLE contribution_reads_compact (
    project_id TEXT NOT NULL,
    owner_key TEXT NOT NULL,
    read_path TEXT NOT NULL,
    read_hash TEXT,
    PRIMARY KEY (project_id, owner_key, read_path),
    FOREIGN KEY (project_id, owner_key) REFERENCES contribution_cache(project_id, owner_key) ON DELETE CASCADE
) WITHOUT ROWID;
INSERT INTO contribution_reads_compact(project_id, owner_key, read_path, read_hash)
    SELECT project_id, owner_key, read_path, read_hash FROM contribution_reads r
    WHERE EXISTS (SELECT 1 FROM contribution_cache c WHERE c.project_id = r.project_id AND c.owner_key = r.owner_key)
    ORDER BY project_id, owner_key, read_path;
DROP TABLE contribution_reads;
ALTER TABLE contribution_reads_compact RENAME TO contribution_reads;
