<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit;

use function PHPUnit\Framework\assertDirectoryDoesNotExist;
use function PHPUnit\Framework\assertDirectoryExists;
use function PHPUnit\Framework\assertFileExists;
use function PHPUnit\Framework\assertSame;

/**
 * tools/reset-coverage.php empties coverage/ before a run so one run's data
 * cannot leak into the next. It derives the repository root from __DIR__, so
 * each test runs a copy of it in a temporary tree and never touches the
 * checkout's own coverage/.
 */
final class ResetCoverageTest extends KnossosTestCase
{
    private string $tree = '';

    protected function setUp(): void
    {
        $this->tree = self::scratchPath('knossos-stale-reset-coverage');
        mkdir($this->tree . '/tools', 0o700, true);
        copy(self::guardTool('reset-coverage.php'), $this->tree . '/tools/reset-coverage.php');
    }

    protected function tearDown(): void
    {
        if ($this->tree !== '' && is_dir($this->tree)) {
            $this->runFixtureCommand(['rm', '-rf', $this->tree]);
        }
    }

    public function testItEmptiesNestedDirectoriesAndFilesButKeepsCoverageItself(): void
    {
        mkdir($this->tree . '/coverage/php/deep/er', 0o700, true);
        mkdir($this->tree . '/coverage/js', 0o700, true);
        file_put_contents($this->tree . '/coverage/summary.json', '{}');
        file_put_contents($this->tree . '/coverage/php/deep/er/a.json', '{}');
        file_put_contents($this->tree . '/coverage/js/.hidden', 'x');
        file_put_contents($this->tree . '/keep.txt', 'outside coverage');

        [$exit, , $errors] = $this->resetCoverage();

        assertSame(0, $exit, $errors);
        assertDirectoryExists($this->tree . '/coverage');
        assertSame([], array_values(array_diff(scandir($this->tree . '/coverage') ?: [], ['.', '..'])));
        assertFileExists($this->tree . '/keep.txt');
    }

    public function testItExitsCleanWhenThereIsNoCoverageDirectory(): void
    {
        [$exit, $output, $errors] = $this->resetCoverage();

        assertSame(0, $exit, $errors);
        assertSame('', $output);
        assertDirectoryDoesNotExist($this->tree . '/coverage');
    }

    /** @return array{0: int, 1: string, 2: string} */
    private function resetCoverage(): array
    {
        return $this->runFixtureCommandOutput([PHP_BINARY, $this->tree . '/tools/reset-coverage.php']);
    }
}
