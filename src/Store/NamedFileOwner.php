<?php

declare(strict_types=1);

namespace Knossos\Store;

/**
 * The owner key of the file components a scan names itself.
 *
 * A file that discovery leaves to no worker (a shell script a manifest or a
 * test names) is still stored as a `file` component, but it has no file row:
 * its canonical name is its path. Reconciliation writes these nodes under this
 * owner and store reads find them by it, so the key lives here, below both.
 */
final class NamedFileOwner
{
    /** The owner of the named-file contribution, and so the scanner name its nodes carry. */
    public const KEY = 'knossos.files:named';

    private function __construct() {}
}
