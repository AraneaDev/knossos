<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit;

use function PHPUnit\Framework\assertArrayHasKey;
use function PHPUnit\Framework\assertFileDoesNotExist;
use function PHPUnit\Framework\assertSame;
use function PHPUnit\Framework\assertStringContainsString;
use function PHPUnit\Framework\assertStringEndsWith;

/**
 * tools/supply-chain-report.php writes the in-toto statement that ties the two
 * built images to the lock files they were built from. It runs in place here:
 * it reads the checkout's own lock files and needs no docker or trivy.
 */
final class SupplyChainReportTest extends KnossosTestCase
{
    private const MATERIALS = [
        'Dockerfile',
        'composer.lock',
        'package-lock.json',
        'workers/php/composer.lock',
        'workers/typescript/package-lock.json',
        'workers/rust/Cargo.toml',
        'workers/rust/Cargo.lock',
    ];

    private string $directory = '';

    protected function setUp(): void
    {
        $this->directory = self::scratchPath('knossos-stale-supply-chain');
        mkdir($this->directory, 0o700, true);
    }

    protected function tearDown(): void
    {
        if ($this->directory !== '' && is_dir($this->directory)) {
            $this->runFixtureCommand(['rm', '-rf', $this->directory]);
        }
    }

    public function testTheWrongNumberOfArgumentsExitsTwoWithUsageAndWritesNothing(): void
    {
        $output = $this->directory . '/out.json';
        foreach ([[], ['sha256:aa'], ['sha256:aa', 'sha256:bb'], ['a', 'b', $output, 'extra']] as $arguments) {
            [$exit, $stdout, $stderr] = $this->report($arguments);

            assertSame(2, $exit);
            assertSame('', $stdout);
            assertStringContainsString('usage: supply-chain-report.php RUNTIME_ID QUALITY_ID OUTPUT', $stderr);
        }
        assertFileDoesNotExist($output);
    }

    public function testItWritesAStatementWhoseSubjectsDropTheDigestPrefix(): void
    {
        $output = $this->directory . '/statement.json';

        [$exit, , $errors] = $this->report(['sha256:' . str_repeat('a', 64), str_repeat('b', 64), $output]);

        assertSame(0, $exit, $errors);
        $contents = (string) file_get_contents($output);
        assertStringEndsWith("}\n", $contents);
        $statement = $this->statement($output);
        assertSame('https://in-toto.io/Statement/v1', $statement['_type']);
        assertSame('https://slsa.dev/provenance/v1', $statement['predicateType']);
        assertSame(
            [
                ['name' => 'knossos:runtime', 'digest' => ['sha256' => str_repeat('a', 64)]],
                ['name' => 'knossos:quality', 'digest' => ['sha256' => str_repeat('b', 64)]],
            ],
            $statement['subject'],
        );
        assertSame(hash('sha256', 'sha256:' . str_repeat('a', 64) . "\n" . str_repeat('b', 64)), $statement['predicate']['runDetails']['metadata']['invocationId']);
        assertSame('https://knossos.local/pinned-quality-container', $statement['predicate']['runDetails']['builder']['id']);
        assertStringContainsString('"https://in-toto.io/Statement/v1"', $contents, 'slashes are written unescaped');
    }

    public function testTheMaterialsHashTheListedLockFiles(): void
    {
        $output = $this->directory . '/statement.json';

        [$exit, , $errors] = $this->report(['sha256:aa', 'sha256:bb', $output]);

        assertSame(0, $exit, $errors);
        $dependencies = $this->statement($output)['predicate']['buildDefinition']['resolvedDependencies'];
        $expected = [];
        foreach (self::MATERIALS as $path) {
            $expected[] = ['uri' => $path, 'digest' => ['sha256' => hash_file('sha256', self::repositoryRoot() . '/' . $path)]];
        }
        assertSame($expected, $dependencies);
        assertSame(
            ['runtime_target' => 'runtime', 'quality_target' => 'quality'],
            $this->statement($output)['predicate']['buildDefinition']['externalParameters'],
        );
    }

    /** @param list<string> $arguments @return array{0: int, 1: string, 2: string} */
    private function report(array $arguments): array
    {
        return $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('supply-chain-report.php'), ...$arguments]);
    }

    /** @return array<string, mixed> */
    private function statement(string $path): array
    {
        $statement = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        assertArrayHasKey('predicate', $statement);

        return $statement;
    }
}
