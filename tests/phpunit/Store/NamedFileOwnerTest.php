<?php

declare(strict_types=1);

namespace Knossos\Tests\Store;

use Knossos\Reconciliation\NamedFiles;
use Knossos\Store\NamedFileOwner;
use PHPUnit\Framework\TestCase;

/**
 * The named-file owner key is spelled twice, once on each side of the Store boundary:
 * reconciliation writes nodes under {@see NamedFiles::OWNER} and store reads find them by
 * {@see NamedFileOwner::KEY}. A store read that missed the written nodes would drop shell
 * tests from test_impact without any error, so the two must stay equal.
 */
final class NamedFileOwnerTest extends TestCase
{
    public function testReconciliationWritesUnderTheKeyStoreReadsFindBy(): void
    {
        self::assertSame(NamedFileOwner::KEY, NamedFiles::OWNER);
    }
}
