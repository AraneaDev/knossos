<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\EdgeFact;

/** One resolved site, held until every occurrence competing for the edge is known. */
final readonly class EdgeOccurrence
{
    public function __construct(
        public EdgeFact $edge,
        public string $source,
        public string $target,
        public string $owner,
    ) {}
}
