<?php

declare(strict_types=1);

namespace Knossos\Classification;

use Knossos\Scanner\Protocol\Confidence;

/**
 * Implements AbstractFrameworkRoleRule::confidence() for rules whose worker reads
 * framework roles from a syntax tree, so every emitted fact is certain.
 */
trait CertainConfidence
{
    /** {@inheritDoc} */
    protected function confidence(): Confidence
    {
        return Confidence::Certain;
    }
}
