<?php

declare(strict_types=1);

namespace Knossos\Scan;

use RuntimeException;

/**
 * A scan that ran in a process of its own failed. Carries the stable code
 * that process printed, so whoever started it reports the failure as it
 * would have reported the same one in its own process.
 */
final class ScanProcessException extends RuntimeException
{
    /**
     * @param string $output what the process wrote to stderr, or a sentence saying how it ended
     * @param string|null $diagnosticCode the `KNOSSOS_...` code it printed; null when it printed none
     * @param string $detail the message printed beside the code, without it
     */
    private function __construct(string $output, public readonly ?string $diagnosticCode, public readonly string $detail)
    {
        parent::__construct($output);
    }

    /** The scan process was ended by `$signal`, which left it no chance to say why. */
    public static function killed(int $signal): self
    {
        $detail = sprintf(
            'The scan process was ended by signal %d. A memory guard such as earlyoom, or the kernel, does this when memory runs low; the last complete graph is unchanged.',
            $signal,
        );

        return new self($detail, 'KNOSSOS_SCAN_KILLED', $detail);
    }

    /**
     * Reads the failure out of what the process left behind.
     *
     * The CLI prints its failure as `CODE: message`, after any warnings PHP
     * or a worker wrote before it. The message may span lines.
     */
    public static function fromOutput(string $stderr, int $exitCode): self
    {
        $stderr = trim($stderr);
        if ($stderr === '') {
            $ended = sprintf('The scan process failed (exit %d).', $exitCode);

            return new self($ended, null, $ended);
        }
        if (preg_match_all('/^([A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+): /m', $stderr, $matches, PREG_OFFSET_CAPTURE) < 1) {
            return new self($stderr, null, $stderr);
        }
        $last = count($matches[0]) - 1;
        [$prefix, $offset] = $matches[0][$last];

        return new self($stderr, $matches[1][$last][0], substr($stderr, $offset + strlen($prefix)));
    }
}
