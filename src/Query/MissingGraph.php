<?php

declare(strict_types=1);

namespace Knossos\Query;

use InvalidArgumentException;
use Knossos\Result\Answer;
use Knossos\Result\ResultEnvelope;
use Knossos\Result\ResultFactory;

/** A known project has no active snapshot to query. */
final class MissingGraph extends InvalidArgumentException
{
    /** Preserve the native message for non-analytical callers. */
    public function __construct(private readonly string $projectId)
    {
        parent::__construct(sprintf('Project has no active snapshot: %s', $projectId));
    }

    /** Explain how to acquire the graph without implying a successful empty search. */
    public function result(): ResultEnvelope
    {
        return ResultFactory::analysis(
            $this->projectId,
            '',
            'No active snapshot. Run knossos scan <project-path> or scan_project on an allowed root first.',
            [],
            answer: Answer::inconclusive('missing_graph'),
        );
    }
}
