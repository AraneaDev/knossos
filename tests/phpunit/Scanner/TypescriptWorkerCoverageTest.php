<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\ScanLimits;
use PHPUnit\Framework\Attributes\Group;

#[Group('typescript-scanner')]
final class TypescriptWorkerCoverageTest extends KnossosTestCase
{
    public function testShutdownWaitsForCoverageFromBothThreadsEvenWhenTheScannerExitsSlowly(): void
    {
        $root = self::scratchDirectory();
        $coverage = self::scratchDirectory();
        file_put_contents($root . '/subject.ts', 'export const value = 42;');
        // Force the scan thread past the supervisor's 100 ms grace period.
        file_put_contents($root . '/delay.cjs', <<<'JS'
            if (!require('node:worker_threads').isMainThread) {
                process.on('exit', () => Atomics.wait(new Int32Array(new SharedArrayBuffer(4)), 0, 0, 250));
            }
            JS);
        $previous = getenv('KNOSSOS_JS_COVERAGE_DIR');
        putenv('KNOSSOS_JS_COVERAGE_DIR=' . $coverage);
        try {
            $client = $this->typescriptWorkerClient(['NODE_OPTIONS' => '--require="' . $root . '/delay.cjs"']);
            iterator_to_array($client->scan(['limits' => ScanLimits::DEFAULT, 'root' => $root, 'files' => ['subject.ts']]));
            $client->shutdown();
        } finally {
            putenv($previous === false ? 'KNOSSOS_JS_COVERAGE_DIR' : 'KNOSSOS_JS_COVERAGE_DIR=' . $previous);
        }

        $scripts = [];
        foreach (glob($coverage . '/coverage-*.json') ?: [] as $file) {
            $profile = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
            foreach ($profile['result'] as $entry) {
                $scripts[basename($entry['url'])] = true;
            }
        }
        self::assertArrayHasKey('scan-thread.js', $scripts);
        self::assertArrayHasKey('worker.js', $scripts);
    }
}
