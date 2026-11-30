<?php

declare(strict_types=1);

namespace Knossos\Discovery\Manifest;

/**
 * Blanks the text a shell line only prints.
 */
final class ShellPrintedText
{
    /**
     * The line with each `printf` and `echo` command blanked: its arguments
     * are printed data, not programs, also after `then`, `do`, `else`, `!`,
     * `command` or `builtin`. Commands are split at the separators
     * outside quotes (`;`, `&`, `|`), so a command after a pipe stays.
     */
    public static function mask(string $line): string
    {
        $masked = '';
        $segment = '';
        $quote = null;
        $flush = static function () use (&$masked, &$segment): void {
            $masked .= preg_match('/^\s*(?:(?:then|do|else|!|command|builtin)\s+)*(?:[A-Za-z_][A-Za-z0-9_]*=\S*\s+)*(?:printf|echo)(?:\s|$)/', $segment) === 1 ? '' : $segment;
            $segment = '';
        };
        for ($at = 0, $length = strlen($line); $at < $length; ++$at) {
            $char = $line[$at];
            if ($quote !== null) {
                $segment .= $char;
                if ($char === '\\' && $quote === '"' && $at + 1 < $length) {
                    $segment .= $line[++$at];
                } elseif ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '\'' || $char === '"') {
                $quote = $char;
                $segment .= $char;
            } elseif ($char === ';' || $char === '&' || $char === '|') {
                $flush();
                $masked .= ' ';
            } else {
                $segment .= $char;
            }
        }
        $flush();

        return $masked;
    }
}
