<?php

declare(strict_types=1);

namespace Knossos\Mcp;

use Knossos\Result\BudgetedResult;
use Knossos\Result\ResultEnvelope;

/** Presentation options are separate from filters such as explain_flow.profile. */
final readonly class ResponseOptions
{
    public const CEILINGS = ['minimal' => 2000, 'standard' => 6000, 'detailed' => 16000, 'full' => 100000];
    public const DEFAULT_PROFILE = 'standard';
    public const DEFAULT_BYTES = self::CEILINGS[self::DEFAULT_PROFILE];

    /** @param array<string, mixed> $explicit Normalized options to preserve on same-tool retries. */
    private function __construct(
        public string $profile,
        public ?int $maxBytes,
        public array $explicit,
    ) {}

    /** Fit an already qualified result such as a CLI-only list. */
    public function fit(ResultEnvelope $result): ResultEnvelope
    {
        return BudgetedResult::fit($result, $this->maxBytes ?? self::DEFAULT_BYTES, $this->profile);
    }

    /**
     * Remove only declared presentation options. Preserve the requested cap for
     * retries even when the effective profile ceiling is lower.
     *
     * @param list<string> $declared
     * @param array<string, mixed> $arguments
     * @return array{0: self, 1: array<string, mixed>}
     */
    public static function take(string $tool, array $declared, array $arguments): array
    {
        if (!in_array('response_profile', $declared, true)) {
            return [new self(self::DEFAULT_PROFILE, null, []), $arguments];
        }
        foreach (['verbosity' => 'response_profile', 'max_chars' => 'max_bytes'] as $old => $new) {
            if (array_key_exists($old, $arguments)) {
                $hint = $old === 'verbosity' ? ' Use standard in place of compact.' : '';
                throw new ToolInputException("Replace $old with $new for $tool.$hint");
            }
        }
        $explicit = [];
        $profile = self::DEFAULT_PROFILE;
        if (array_key_exists('response_profile', $arguments)) {
            $profile = ToolArguments::normalized($arguments['response_profile']);
            if (!isset(self::CEILINGS[$profile])) {
                throw new ToolInputException('response_profile must be minimal, standard, detailed, or full.');
            }
            $explicit['response_profile'] = $profile;
            unset($arguments['response_profile']);
        }
        $maxBytes = self::CEILINGS[$profile];
        if (in_array('max_bytes', $declared, true) && array_key_exists('max_bytes', $arguments)) {
            $cap = $arguments['max_bytes'];
            if (!is_int($cap) || $cap < self::CEILINGS['minimal'] || $cap > self::CEILINGS['full']) {
                throw new ToolInputException('max_bytes must be an integer between 2000 and 100000.');
            }
            $explicit['max_bytes'] = $cap;
            $maxBytes = min($maxBytes, $cap);
            unset($arguments['max_bytes']);
        }

        return [new self($profile, $maxBytes, $explicit), $arguments];
    }
}
