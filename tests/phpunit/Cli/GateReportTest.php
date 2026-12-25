<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The gate lane says which budget it failed on. `knossos quality-gate` prints
 * one line, "Architecture quality budgets failed.", and a CI log that says only
 * that leaves the reader to reproduce the whole lane to learn which budget
 * broke. tools/gate-report.php reads the gate's JSON and prints every check's
 * value against its limit; CommandsTest feeds it the command's real output.
 */
#[Group('quality')]
final class GateReportTest extends KnossosTestCase
{
    private string $file = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->file = self::scratchPath('knossos-gate-report') . '.json';
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
    }

    public function testEachFailingCheckIsNamedWithItsValueAndLimit(): void
    {
        [$exit, $output, $errors] = $this->report(false, [
            ['metric' => 'new_cycles', 'actual' => 0, 'limit' => 0, 'passed' => true],
            ['metric' => 'unreferenced_candidates', 'actual' => 158, 'limit' => 110, 'passed' => false],
            ['metric' => 'warning_diagnostics', 'actual' => 9, 'limit' => 4, 'passed' => false],
        ]);

        assertSame(1, $exit, $errors);
        assertContains("gate: new_cycles 0, limit 0: pass\n", $output);
        assertContains("gate: unreferenced_candidates 158, limit 110: FAIL\n", $output);
        assertContains("gate: warning_diagnostics 9, limit 4: FAIL\n", $output);
        assertContains('gate: 2 of 3 budgets failed: unreferenced_candidates, warning_diagnostics.', $errors);
    }

    /** A failed new_cycles names each new cycle's members, so the log says which cycle to break. */
    public function testAFailedNewCyclesCheckNamesEachNewCycle(): void
    {
        $member = static fn(string $name, string $path): array => ['name' => $name, 'canonical_name' => 'crate::' . $name, 'kind' => 'module', 'path' => $path, 'line' => 1];
        [$exit, $output] = $this->report(false, [['metric' => 'new_cycles', 'actual' => 1, 'limit' => 0, 'passed' => false]], [
            ['size' => 3, 'members' => [$member('a', 'src/a.rs'), $member('b', 'src/b.rs')]],
        ]);

        assertSame(1, $exit);
        assertContains("gate: new cycle of 3: crate::a (src/a.rs:1), crate::b (src/b.rs:1), and 1 more\n", $output);
    }

    /** A passing new_cycles prints no members, though the result may list some under a higher limit. */
    public function testAPassingNewCyclesCheckNamesNoCycle(): void
    {
        [, $output] = $this->report(true, [['metric' => 'new_cycles', 'actual' => 1, 'limit' => 1, 'passed' => true]], [
            ['size' => 2, 'members' => [['name' => 'a', 'canonical_name' => 'crate::a', 'kind' => 'module', 'path' => null, 'line' => null]]],
        ]);

        self::assertStringNotContainsString('new cycle of', $output);
    }

    /** A failed new_god_classes names each class, so the log says which one to split or accept. */
    public function testAFailedNewGodClassesCheckNamesEachClass(): void
    {
        [$exit, $output] = $this->report(false, [['metric' => 'new_god_classes', 'actual' => 1, 'limit' => 0, 'passed' => false]], godClasses: [
            ['component' => 'App\Big', 'path' => 'src/Big.php', 'line' => 3, 'lines' => 640, 'methods' => 31, 'fan_out' => 4, 'reached' => ['lines', 'methods']],
        ]);

        assertSame(1, $exit);
        assertContains("gate: new god class App\Big (src/Big.php:3): 640 lines, 31 methods, uses 4 classes\n", $output);
    }

    public function testAnIndeterminateCheckFailsAndSaysWhy(): void
    {
        [$exit, $output] = $this->report(false, [
            ['metric' => 'boundary_violations', 'actual' => 0, 'limit' => 5, 'passed' => false, 'answer' => ['state' => 'partial', 'reasons' => ['edge_limit']]],
        ]);

        assertSame(1, $exit);
        assertContains('gate: boundary_violations 0, limit 5: FAIL (indeterminate: edge_limit)', $output);
    }

    public function testAPassingGatePasses(): void
    {
        [$exit, $output, $errors] = $this->report(true, [
            ['metric' => 'new_cycles', 'actual' => 0, 'limit' => 0, 'passed' => true],
            ['metric' => 'hub_degree_growth', 'actual' => 1, 'limit' => 3, 'passed' => true],
        ]);

        assertSame(0, $exit, $errors);
        assertContains('gate: all 2 budgets passed.', $output);
    }

    public function testAGateThatCheckedNothingIsRefused(): void
    {
        [$exit, , $errors] = $this->report(true, []);

        assertSame(1, $exit);
        assertContains('no budget was checked', $errors);
    }

    public function testAFailureNoCheckAccountsForIsStillAFailure(): void
    {
        [$exit, , $errors] = $this->report(false, [['metric' => 'new_cycles', 'actual' => 0, 'limit' => 0, 'passed' => true]]);

        assertSame(1, $exit);
        assertContains('no check accounts for', $errors);
    }

    public function testAFileThatIsNotAGateResultIsAnError(): void
    {
        file_put_contents($this->file, 'Architecture quality budgets failed.');
        [$exit, , $errors] = $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('gate-report.php'), $this->file]);
        assertSame(2, $exit);
        assertContains('is not a gate result', $errors);

        file_put_contents($this->file, '{"data": {}}');
        [$exit, , $errors] = $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('gate-report.php'), $this->file]);
        assertSame(2, $exit);
        assertContains('holds no data.passed and data.checks', $errors);
    }

    /**
     * @param list<array<string, mixed>> $checks
     * @param list<array<string, mixed>>|null $newCycleMembers
     * @param list<array<string, mixed>> $godClasses
     * @return array{0: int, 1: string, 2: string}
     */
    private function report(bool $passed, array $checks, ?array $newCycleMembers = null, array $godClasses = []): array
    {
        file_put_contents($this->file, json_encode([
            'summary' => $passed ? 'Architecture quality budgets passed.' : 'Architecture quality budgets failed.',
            'data' => ['passed' => $passed, 'checks' => $checks] + ($newCycleMembers === null ? [] : ['new_cycle_members' => $newCycleMembers]) + ['new_god_class_members' => $godClasses],
        ], JSON_THROW_ON_ERROR));

        return $this->runFixtureCommandOutput([PHP_BINARY, self::guardTool('gate-report.php'), $this->file]);
    }
}
