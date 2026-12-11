<?php

declare(strict_types=1);

namespace Knossos\Scan;

use Knossos\Scanner\Worker\WorkerErrorCode;

/**
 * The plain reason a language was dropped from a scan, for the pane: which
 * scanner failed and why, in one sentence such as "typescript scanner failed:
 * the worker request timed out". The worker diagnostic it comes from keeps
 * the detail, the worker's stderr and the remedy included.
 */
final class DegradedReason
{
    /** Longest reason, in bytes: a sentence for a status line, not a log. */
    private const MAX_BYTES = 300;

    /** What every language failure message starts with after the language. */
    private const OPENING = ' scanner failed: ';

    /**
     * The reason for one worker diagnostic.
     *
     * @param array{owner: string, code: string, message: string} $diagnostic
     */
    public static function of(array $diagnostic): string
    {
        $message = $diagnostic['message'];
        $at = strpos($message, self::OPENING);
        $language = $at === false ? $diagnostic['owner'] : substr($message, 0, $at);
        $detail = $at === false ? $message : substr($message, $at + strlen(self::OPENING));
        $why = match ($diagnostic['code']) {
            WorkerErrorCode::Timeout->value => 'the worker request timed out',
            WorkerErrorCode::StartFailed->value => 'the worker did not start',
            WorkerErrorCode::Exited->value, WorkerErrorCode::PipeBroken->value => 'the worker exited before it answered',
            default => rtrim(trim(explode(' Worker stderr', $detail, 2)[0]), '.'),
        };

        return mb_strcut($language . self::OPENING . $why, 0, self::MAX_BYTES);
    }
}
