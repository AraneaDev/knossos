-- Every column the snapshot listing reads, without the payload.
--
-- A snapshot's payload is stored in the row before the columns the listing
-- wants, so reading them walked the payload's pages: seconds for a project
-- with twenty large snapshots. The listing names this index, because left to
-- itself SQLite prefers the primary key's.
CREATE INDEX scan_snapshots_listing_idx
    ON scan_snapshots(scan_id, config_hash, complete, fact_count, byte_size, captured_at);
