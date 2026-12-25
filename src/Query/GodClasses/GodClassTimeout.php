<?php

declare(strict_types=1);

namespace Knossos\Query\GodClasses;

use RuntimeException;

/** The time for the search ran out: classes measured from half the graph would be measured too small. */
final class GodClassTimeout extends RuntimeException {}
