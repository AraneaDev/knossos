<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Git;

use Knossos\Git\HistoryGeneration;

/** Reads the raw rows of a history generation, for tests that compare two of them. */
final class HistoryRows
{
    /**
     * The rows inside the window, which {@see HistoryGeneration::lifetimes()} walks with older ones.
     *
     * @return list<array<string, mixed>>
     */
    public static function of(HistoryGeneration $view): array
    {
        $rows = [];
        foreach ($view->lifetimes() as [$row]) {
            if ($row['timestamp'] >= $view->cutoff) {
                unset($row['coupling']);
                $rows[] = $row;
            }
        }

        return $rows;
    }
}
