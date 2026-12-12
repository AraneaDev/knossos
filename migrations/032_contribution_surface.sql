-- The digest of what other files can learn from each cached file.
--
-- A rebuilt file used to count as a change to every file that read it, and
-- those to their own readers, so one edit to a widely imported Python module
-- analysed most of the project again. `surface` is the digest the worker gave
-- for everything an importer can take from the file without reading its bytes
-- (docs/reference/scanner-protocol-v1.md, `surface`). A scan compares the
-- rebuilt file's digest with this one and rebuilds its readers only when they
-- differ. NULL for a worker that reports none: its readers are always rebuilt.
ALTER TABLE contribution_cache ADD COLUMN surface TEXT;
