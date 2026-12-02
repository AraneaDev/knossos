-- What the quality gate compares of a retained snapshot, computed once.
--
-- The gate reduces its baseline archive to a few figures (the quality
-- metrics, the public surface, and which cycle each cycle member is in) and
-- compares the active graph against them. Decoding and analysing the whole
-- archive again on every call took most of a review_diff on a real project,
-- for figures that cannot change: a retained archive is never updated.
--
-- Kept the way snapshot_metrics keeps the trend's figures (migration 018), in
-- a table of its own because the two figure sets are computed on different
-- calls. A row answers only while `fingerprint` (the code that computes the
-- figures), `captured_at` and `byte_size` (the archive row they came from)
-- all still match. Deleting the archive deletes the row with it.
CREATE TABLE snapshot_gate_figures (
    scan_id TEXT PRIMARY KEY,
    fingerprint TEXT NOT NULL,
    captured_at TEXT NOT NULL,
    byte_size INTEGER NOT NULL CHECK (byte_size >= 0),
    payload_json TEXT NOT NULL,
    FOREIGN KEY (scan_id) REFERENCES scan_snapshots(scan_id) ON DELETE CASCADE
);
