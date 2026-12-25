<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query\GodClasses;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/** The gate's `new_god_classes`: classes that carry too much now and did not at the baseline. */
#[Group('query')]
final class GodClassGateTest extends KnossosTestCase
{
    private const SETTINGS = ['god_class_limits' => ['lines' => 9, 'methods' => 5, 'fan_out' => 2]];

    private string $root;

    private PDO $pdo;

    private ProjectScanService $scans;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-god-class-gate');
        mkdir($this->root . '/src', 0o700, true);
        $this->pdo = $this->freshTestDatabase();
        $this->scans = new ProjectScanService($this->pdo, self::repositoryRoot(), [$this->root]);
        $this->settings(self::SETTINGS);
    }

    public function testAClassThatGrowsPastTheLimitsIsNewAndNamed(): void
    {
        $this->class('Old', 20);
        $this->class('Growing', 3);
        $baseline = $this->scan();
        $this->class('Growing', 12);
        // The one the baseline had may grow; it is not new.
        $this->class('Old', 30);
        $this->scan();

        $gate = $this->gate($baseline);

        self::assertFalse($gate['passed']);
        self::assertSame(1, $gate['metrics']['new_god_classes']);
        self::assertSame([['component' => 'App\Growing', 'path' => 'src/Growing.php', 'line' => 3, 'lines' => 15, 'methods' => 12, 'fan_out' => 0, 'reached' => ['lines', 'methods']]], $gate['new_god_class_members']);
    }

    public function testARemovedASuppressedAndAMovedOneAreNotNew(): void
    {
        $this->class('Gone', 20);
        $this->class('Moved', 20);
        $baseline = $this->scan();
        unlink($this->root . '/src/Gone.php');
        unlink($this->root . '/src/Moved.php');
        mkdir($this->root . '/src/Sub');
        $this->class('Moved', 20, 'App\Sub', 'src/Sub/Moved.php');
        $this->class('Table', 20);
        $this->settings(self::SETTINGS + ['god_class_suppressions' => [['component' => 'App\Table', 'reason' => 'one method per opcode']]]);
        $this->scan();

        $gate = $this->gate($baseline);

        self::assertTrue($gate['passed'], json_encode($gate['new_god_class_members'], JSON_THROW_ON_ERROR));
        self::assertSame(0, $gate['metrics']['new_god_classes']);
    }

    /** Under another name it cannot be told from a class that was added while another went. */
    public function testARenamedOneIsNew(): void
    {
        $this->class('Before', 20);
        $baseline = $this->scan();
        unlink($this->root . '/src/Before.php');
        $this->class('After', 20);
        $this->scan();

        self::assertSame(1, $this->gate($baseline)['metrics']['new_god_classes']);
    }

    /** Both graphs are judged by today's limits, so tightening them adds no class a change did not. */
    public function testStricterLimitsDoNotMakeExistingClassesNew(): void
    {
        $this->class('Middling', 4);
        $baseline = $this->scan();
        $this->class('Other', 1);
        $this->scan();
        self::assertSame(0, $this->gate($baseline)['metrics']['new_god_classes']);

        $this->settings(['god_class_limits' => ['lines' => 2, 'methods' => 2, 'fan_out' => 2]]);

        self::assertSame(0, $this->gate($baseline)['metrics']['new_god_classes']);
    }

    private function class(string $name, int $methods, string $namespace = 'App', ?string $path = null): void
    {
        file_put_contents($this->root . '/' . ($path ?? "src/$name.php"), "<?php\nnamespace $namespace;\nclass $name\n{\n"
            . implode('', array_map(static fn(int $i): string => "    public function m$i(): void {}\n", range(1, $methods))) . "}\n");
    }

    /** @param array<string, mixed> $settings */
    private function settings(array $settings): void
    {
        file_put_contents($this->root . '/knossos.json', json_encode(['version' => 1] + $settings, JSON_THROW_ON_ERROR));
    }

    private function scan(): string
    {
        return (string) $this->scans->scan($this->root, new ScanOptions(mode: 'full'))->snapshotId;
    }

    /** @return array<string, mixed> */
    private function gate(string $baseline): array
    {
        $projectId = (string) $this->pdo->query('SELECT id FROM projects')->fetchColumn();

        return ArchitectureQueryService::forDatabase($this->pdo)->services()->gateQueries->qualityGate($projectId, $baseline, ['new_god_classes' => 0])->data;
    }
}
