<?php

declare(strict_types=1);

namespace Knossos\Cancellation;

/** Read-only clock shared with formatters and page storage. */
interface Deadline
{
    /** Report whether work time has expired, leaving only the formatting reserve. */
    public function spent(): bool;

    /** Return whole milliseconds remaining, including the formatting reserve. */
    public function remainingMs(): int;
}
