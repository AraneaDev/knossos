<?php

declare(strict_types=1);

namespace Knossos\Scanner\Protocol;

/**
 * Wire constants for the scanner worker protocol.
 *
 * The versions here gate compatibility: a worker announcing a different protocol
 * or output schema version is refused rather than half-understood. They do not
 * key the contribution cache; a cached contribution is reused only while its
 * file content hash, scanner version and configuration hash all still match,
 * so a change to what a worker emits invalidates the cache by bumping that
 * worker's own version.
 */
final class Protocol
{
    public const VERSION = '1.0';
    public const OUTPUT_SCHEMA_VERSION = '1.0';

    /**
     * A worker declaring this reports, on every contribution for a file whose
     * bytes it read, the SHA-256 of exactly those raw bytes. The core then
     * refuses facts parsed from bytes discovery did not hash.
     */
    public const CAPABILITY_CONTENT_HASH = 'content_hash';

    /**
     * A worker declaring this reports, on every scan result, an `input_hashes`
     * object: the SHA-256 of the raw bytes of every project file it read to
     * derive facts, including the requested files themselves, or null for a
     * read of such a file that failed. The core refuses facts derived from
     * bytes discovery did not hash.
     */
    public const CAPABILITY_INPUT_HASHES = 'input_hashes';

    /**
     * A worker declaring this reports `reads` on every contribution (the files
     * that contribution's facts were derived from, each a SHA-256 or null for a
     * path probed and not found) and may report `reads` on the scan result for
     * reads shared by every file of the request. Every entry must also appear,
     * with the same value, in `input_hashes`.
     */
    public const CAPABILITY_READ_ATTRIBUTION = 'read_attribution';

    /**
     * A worker declaring this says that a file added in one of its languages
     * can change what every file it already scanned produced, as a global
     * script declares names any file may use, so no read could have named it.
     * An added or deleted file then rebuilds every cached contribution of
     * that worker, and each contribution carries its `program` and that
     * program's `environment` so a reused one whose program now declares other
     * globals is rebuilt too; an ordinary edit stays as precise as its reads.
     */
    public const CAPABILITY_ADDED_FILES_AFFECT_ALL = 'added_files_affect_all';

    /**
     * An external enricher declaring this says it takes the native nodes of a
     * scan as input and contributes `ext:` facts about them. Workers of a
     * language never declare it.
     */
    public const CAPABILITY_ENRICHMENT = 'enrichment';

    public const METHOD_INITIALIZE = 'initialize';
    public const METHOD_SCAN = 'scan';
    public const METHOD_CANCEL = 'cancel';
    public const METHOD_SHUTDOWN = 'shutdown';

    /** Notification carrying one contribution while a scan request runs. */
    public const NOTIFICATION_CONTRIBUTION = 'scan/contribution';

    /**
     * Notification carrying part of a scan request's `input_hashes` map, for a
     * map too large for the one frame the final result travels on. The core
     * merges every part with the result's own field.
     */
    public const NOTIFICATION_INPUT_HASHES = 'scan/input_hashes';

    /**
     * Notification a worker sends while a scan request is busy with nothing
     * to report yet, such as building a program. Like every notification it
     * restarts the request's inactivity timeout; it carries nothing.
     */
    public const NOTIFICATION_HEARTBEAT = 'scan/heartbeat';

    /**
     * Notification a worker may send while a scan request runs, saying how
     * far it got before its answers: `checked` and `collected`, how many of
     * the requested files it has type-checked and collected the facts of.
     * Optional and advisory: a core that does not know it ignores it, as it
     * ignores any notification it does not know, and it restarts the
     * request's inactivity timeout like every notification.
     */
    public const NOTIFICATION_PROGRESS = 'scan/progress';

    /**
     * Named in the `accepts` list of `initialize`: the core reads a
     * contribution's reads from a read table. A worker may then send each
     * path and hash once, as a row of a `scan/read_table` notification, and
     * give a contribution `reads_ref`, the rows it read, instead of `reads`.
     */
    public const ACCEPTS_READ_TABLE = 'read_table';

    /**
     * Notification carrying rows of a scan request's read table: each a path
     * and the SHA-256 read there, or null. Rows count from zero across every
     * part of the request, in the order sent.
     */
    public const NOTIFICATION_READ_TABLE = 'scan/read_table';

    private function __construct() {}
}
