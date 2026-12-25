<?php

declare(strict_types=1);

namespace Knossos\Query;

/** Abort an incomplete snapshot calculation before any of its figures reach the cache. */
final class MetricsLimit extends \RuntimeException {}
