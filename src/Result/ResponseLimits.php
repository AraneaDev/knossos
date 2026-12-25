<?php

declare(strict_types=1);

namespace Knossos\Result;

/** Effective profile and optional byte limit after input validation. */
abstract readonly class ResponseLimits
{
    public const CEILINGS = ['minimal' => 2000, 'standard' => 6000, 'detailed' => 16000, 'full' => 100000];
    public const DEFAULT_PROFILE = 'standard';
    public const DEFAULT_BYTES = self::CEILINGS[self::DEFAULT_PROFILE];

    protected function __construct(public string $profile, public ?int $maxBytes) {}
}
