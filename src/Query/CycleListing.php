<?php

declare(strict_types=1);

namespace Knossos\Query;

use Knossos\Result\ResultEnvelope;
use LogicException;

/**
 * A `dependency_cycles` listing asked for beside an `architecture_health`
 * answer, and, once that answer is given, the listing itself.
 *
 * The dashboard shows both. Health searches the selected edges for cycles to
 * give its hotspots their cycle signal, and the listing searched them again,
 * reading every edge a third time. Handed to
 * {@see ArchitectureHealthQuery::architectureHealth()}, the listing is built
 * from the graph health read and from health's search of it, when it selects
 * the same edges (kinds, confidence, bounds and facades); otherwise it reads
 * its own, as `dependency_cycles` does. Either way it is the answer
 * {@see DependencyCycleQuery::dependencyCycles()} gives for these arguments,
 * but for a bound: built from health's read, it is cut where that read was.
 */
final class CycleListing
{
    private ?ResultEnvelope $result = null;

    /**
     * The arguments of {@see DependencyCycleQuery::dependencyCycles()} a listing takes, with its defaults.
     *
     * @param list<string> $edgeKinds
     */
    public function __construct(
        public readonly array $edgeKinds = [],
        public readonly string $minConfidence = 'possible',
        public readonly int $limit = 20,
        public readonly int $maxNodes = QueryBounds::MAX_NODES,
        public readonly int $maxEdges = QueryBounds::MAX_EDGES,
        public readonly int $timeoutMs = 1000,
        public readonly bool $withinType = false,
        public readonly bool $includeFacades = false,
        public readonly bool $includeDeferredImports = false,
    ) {}

    /** Record the listing; health does this once it has answered. */
    public function answer(ResultEnvelope $result): void
    {
        $this->result = $result;
    }

    /** The listing, once the health answer it was handed to is given. */
    public function result(): ResultEnvelope
    {
        return $this->result ?? throw new LogicException('The cycle listing has not been answered: hand it to architectureHealth() first.');
    }
}
