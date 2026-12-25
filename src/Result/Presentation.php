<?php

declare(strict_types=1);

namespace Knossos\Result;

use InvalidArgumentException;

/** Counts observed matches only. Unexplored paths belong to Answer. */
final class Presentation
{
    /** @return array{found: int, shown: int, more: bool} */
    public static function list(int $found, int $shown): array
    {
        if ($shown < 0 || $shown > $found) {
            throw new InvalidArgumentException('Shown must be between zero and found.');
        }
        return ['found' => $found, 'shown' => $shown, 'more' => $shown < $found];
    }
}
