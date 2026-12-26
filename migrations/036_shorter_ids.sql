-- migrate:no-transaction
-- Shorten every stored id to its prefix and the first 24 of the 64 characters
-- of its hash.
--
-- An edge names its project, both ends, its file and its scan, and seven
-- indexes repeat some of them: on a database of 940,000 edges the ids were
-- most of the nodes, edges and memberships, 2.4 GB that 1.1 GB can hold.
-- Cutting an id keeps its order, and an id written down earlier can always be
-- cut the same way. A value that is not a whole hash after a prefix (an
-- imported graph's) is left as it is.
--
-- The indexes on the large tables go first and come back afterwards, which is
-- much faster than changing them a row at a time. Memberships are their
-- primary key, so they lose the rowid; the path index on the read groups was
-- used by no query and stays away.
--
-- What a scan result read is rebuilt too: every column but the hash is in the
-- primary key, so the table and the key's index held the same text, and no
-- query looks a read up by its path alone. Reads left behind by a cache entry
-- that is gone would be refused by the foreign key and are dropped. The cached
-- results are rewritten in any case, so they are compressed on the way
-- (knossos_cached is CachedPayload::encode(), given by the migration runner).
--
-- A classification's id hashes the ids of its project and component, so it is
-- made again from the cut ones: the id the next scan gives the same row.
--
-- Sorting goes to a file, or the indexes of a large graph need a gigabyte of
-- memory. The runner puts these settings back afterwards.
--
-- The transaction is left open for the runner, which records the version in it.
PRAGMA foreign_keys = OFF;
PRAGMA cache_size = -262144;
PRAGMA secure_delete = OFF;
PRAGMA temp_store = FILE;
PRAGMA analysis_limit = 1000;
BEGIN;
DROP INDEX contribution_read_groups_by_path;
DROP INDEX files_project_language_idx;
DROP INDEX files_project_hash_idx;
DROP INDEX classifications_project_role_idx;
DROP INDEX classifications_project_node_idx;
DROP INDEX classifications_project_rule_idx;
DROP INDEX boundary_memberships_project_boundary_idx;
DROP INDEX edges_project_kind_idx;
DROP INDEX edges_project_owner_idx;
DROP INDEX edges_file_idx;
DROP INDEX nodes_project_canonical_idx;
DROP INDEX nodes_project_display_idx;
DROP INDEX nodes_project_kind_idx;
DROP INDEX nodes_project_owner_idx;
DROP INDEX nodes_parent_idx;
DROP INDEX nodes_file_idx;
DROP INDEX classifications_node_idx;
DROP INDEX boundary_memberships_node_idx;
DROP INDEX edges_source_idx;
DROP INDEX edges_target_idx;
DROP INDEX edges_project_source_idx;
DROP INDEX edges_project_target_idx;
DROP INDEX boundary_memberships_project_node_idx;
UPDATE projects SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    active_scan_id = CASE WHEN length(active_scan_id) > 65 AND substr(active_scan_id, -65, 1) = '_' AND substr(active_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(active_scan_id, 1, length(active_scan_id) - 40) ELSE active_scan_id END;
UPDATE scans SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE files SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
UPDATE diagnostics SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END,
    file_id = CASE WHEN length(file_id) > 65 AND substr(file_id, -65, 1) = '_' AND substr(file_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(file_id, 1, length(file_id) - 40) ELSE file_id END;
UPDATE boundaries SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
UPDATE classifications SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*'
        THEN knossos_classification(CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END, CASE WHEN length(node_id) > 65 AND substr(node_id, -65, 1) = '_' AND substr(node_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(node_id, 1, length(node_id) - 40) ELSE node_id END, role, rule_id) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    node_id = CASE WHEN length(node_id) > 65 AND substr(node_id, -65, 1) = '_' AND substr(node_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(node_id, 1, length(node_id) - 40) ELSE node_id END,
    file_id = CASE WHEN length(file_id) > 65 AND substr(file_id, -65, 1) = '_' AND substr(file_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(file_id, 1, length(file_id) - 40) ELSE file_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
CREATE TABLE contribution_reads_short (
    project_id TEXT NOT NULL,
    owner_key TEXT NOT NULL,
    read_path TEXT NOT NULL,
    read_hash TEXT,
    PRIMARY KEY (project_id, owner_key, read_path),
    FOREIGN KEY (project_id, owner_key) REFERENCES contribution_cache(project_id, owner_key) ON DELETE CASCADE
) WITHOUT ROWID;
INSERT INTO contribution_reads_short(project_id, owner_key, read_path, read_hash)
    SELECT CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END, owner_key, read_path, read_hash
    FROM contribution_reads r
    WHERE EXISTS (SELECT 1 FROM contribution_cache c WHERE c.project_id = r.project_id AND c.owner_key = r.owner_key)
    ORDER BY project_id, owner_key, read_path;
DROP TABLE contribution_reads;
ALTER TABLE contribution_reads_short RENAME TO contribution_reads;
UPDATE contribution_cache SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    payload_json = CASE WHEN typeof(payload_json) = 'text' THEN CAST(knossos_cached(payload_json) AS BLOB) ELSE payload_json END;
UPDATE scan_locks SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE scan_snapshots SET
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE edges SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    source_id = CASE WHEN length(source_id) > 65 AND substr(source_id, -65, 1) = '_' AND substr(source_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(source_id, 1, length(source_id) - 40) ELSE source_id END,
    target_id = CASE WHEN length(target_id) > 65 AND substr(target_id, -65, 1) = '_' AND substr(target_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(target_id, 1, length(target_id) - 40) ELSE target_id END,
    file_id = CASE WHEN length(file_id) > 65 AND substr(file_id, -65, 1) = '_' AND substr(file_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(file_id, 1, length(file_id) - 40) ELSE file_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
UPDATE nodes SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    parent_id = CASE WHEN length(parent_id) > 65 AND substr(parent_id, -65, 1) = '_' AND substr(parent_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(parent_id, 1, length(parent_id) - 40) ELSE parent_id END,
    file_id = CASE WHEN length(file_id) > 65 AND substr(file_id, -65, 1) = '_' AND substr(file_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(file_id, 1, length(file_id) - 40) ELSE file_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
UPDATE snapshot_metrics SET
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END;
UPDATE scan_ledger SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    from_snapshot = CASE WHEN length(from_snapshot) > 65 AND substr(from_snapshot, -65, 1) = '_' AND substr(from_snapshot, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(from_snapshot, 1, length(from_snapshot) - 40) ELSE from_snapshot END,
    to_snapshot = CASE WHEN length(to_snapshot) > 65 AND substr(to_snapshot, -65, 1) = '_' AND substr(to_snapshot, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(to_snapshot, 1, length(to_snapshot) - 40) ELSE to_snapshot END;
UPDATE contribution_read_groups SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE folder_facts SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE folder_companions SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
UPDATE test_findings SET
    id = CASE WHEN length(id) > 65 AND substr(id, -65, 1) = '_' AND substr(id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(id, 1, length(id) - 40) ELSE id END,
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    node_id = CASE WHEN length(node_id) > 65 AND substr(node_id, -65, 1) = '_' AND substr(node_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(node_id, 1, length(node_id) - 40) ELSE node_id END,
    target_node_id = CASE WHEN length(target_node_id) > 65 AND substr(target_node_id, -65, 1) = '_' AND substr(target_node_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(target_node_id, 1, length(target_node_id) - 40) ELSE target_node_id END,
    file_id = CASE WHEN length(file_id) > 65 AND substr(file_id, -65, 1) = '_' AND substr(file_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(file_id, 1, length(file_id) - 40) ELSE file_id END,
    last_scan_id = CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END;
UPDATE snapshot_test_findings SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END;
UPDATE snapshot_gate_figures SET
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END;
UPDATE live_snapshot_metrics SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
    scan_id = CASE WHEN length(scan_id) > 65 AND substr(scan_id, -65, 1) = '_' AND substr(scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(scan_id, 1, length(scan_id) - 40) ELSE scan_id END;
UPDATE annotations SET
    project_id = CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END;
CREATE TABLE boundary_memberships_short (
    boundary_id TEXT NOT NULL,
    project_id TEXT NOT NULL,
    node_id TEXT NOT NULL,
    last_scan_id TEXT NOT NULL,
    PRIMARY KEY (boundary_id, node_id),
    FOREIGN KEY (boundary_id) REFERENCES boundaries(id) ON DELETE CASCADE,
    FOREIGN KEY (project_id) REFERENCES projects(id) ON DELETE CASCADE,
    FOREIGN KEY (node_id) REFERENCES nodes(id) ON DELETE CASCADE,
    FOREIGN KEY (last_scan_id) REFERENCES scans(id) ON DELETE RESTRICT
) WITHOUT ROWID;
INSERT INTO boundary_memberships_short(boundary_id, project_id, node_id, last_scan_id)
    SELECT CASE WHEN length(boundary_id) > 65 AND substr(boundary_id, -65, 1) = '_' AND substr(boundary_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(boundary_id, 1, length(boundary_id) - 40) ELSE boundary_id END,
        CASE WHEN length(project_id) > 65 AND substr(project_id, -65, 1) = '_' AND substr(project_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(project_id, 1, length(project_id) - 40) ELSE project_id END,
        CASE WHEN length(node_id) > 65 AND substr(node_id, -65, 1) = '_' AND substr(node_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(node_id, 1, length(node_id) - 40) ELSE node_id END,
        CASE WHEN length(last_scan_id) > 65 AND substr(last_scan_id, -65, 1) = '_' AND substr(last_scan_id, -64) NOT GLOB '*[^0-9a-f]*' THEN substr(last_scan_id, 1, length(last_scan_id) - 40) ELSE last_scan_id END
    FROM boundary_memberships ORDER BY boundary_id, node_id;
DROP TABLE boundary_memberships;
ALTER TABLE boundary_memberships_short RENAME TO boundary_memberships;
-- Kept answers hold ids inside; they are made again after the next scan.
DELETE FROM stored_answers;
DELETE FROM dashboard_pictures;
CREATE INDEX files_project_language_idx ON files(project_id, language);
CREATE INDEX files_project_hash_idx ON files(project_id, content_hash);
CREATE INDEX classifications_project_role_idx ON classifications(project_id, role);
CREATE INDEX classifications_project_node_idx ON classifications(project_id, node_id);
CREATE INDEX classifications_project_rule_idx ON classifications(project_id, rule_id);
CREATE INDEX boundary_memberships_project_boundary_idx ON boundary_memberships(project_id, boundary_id);
CREATE INDEX edges_project_kind_idx ON edges(project_id, kind);
CREATE INDEX edges_project_owner_idx ON edges(project_id, owner_key);
CREATE INDEX edges_file_idx ON edges(file_id);
CREATE INDEX nodes_project_canonical_idx ON nodes(project_id, canonical_name);
CREATE INDEX nodes_project_display_idx ON nodes(project_id, display_name);
CREATE INDEX nodes_project_kind_idx ON nodes(project_id, kind);
CREATE INDEX nodes_project_owner_idx ON nodes(project_id, owner_key);
CREATE INDEX nodes_parent_idx ON nodes(parent_id);
CREATE INDEX nodes_file_idx ON nodes(file_id);
CREATE INDEX classifications_node_idx ON classifications(node_id);
CREATE INDEX boundary_memberships_node_idx ON boundary_memberships(node_id);
CREATE INDEX edges_source_idx ON edges(source_id);
CREATE INDEX edges_target_idx ON edges(target_id);
CREATE INDEX edges_project_source_idx ON edges(project_id, source_id, kind, origin);
CREATE INDEX edges_project_target_idx ON edges(project_id, target_id, kind, origin);
CREATE INDEX boundary_memberships_project_node_idx ON boundary_memberships(project_id, node_id, boundary_id);
-- The estimates went with the indexes, and queries plan by them.
ANALYZE;
-- A session still running an earlier version would add a project under its
-- whole hash, whose graph this version could not match.
CREATE TRIGGER projects_short_id BEFORE INSERT ON projects WHEN length(NEW.id) > 64
BEGIN
    SELECT RAISE(ABORT, 'Knossos was updated while this session was running. Restart it to use the new version.');
END;
