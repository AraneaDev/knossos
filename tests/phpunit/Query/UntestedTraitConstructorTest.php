<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Query\ConstructedClasses;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;
use PHPUnit\Framework\Attributes\Group;

/**
 * A constructor a trait declares runs when a class using the trait is
 * built: PHP copies the trait's members into the class. It stands in
 * through those classes the way a class's own constructor stands in
 * through the class.
 */
final class UntestedTraitConstructorTest extends KnossosTestCase
{
    /** @var array<string, string> */
    private const FILES = [
        'src/Compression.php' => "<?php\nnamespace App;\ntrait Compression\n{\n    private function __construct() {}\n    public static function squeeze(): int { return 1; }\n}\n",
        'src/Legend.php' => "<?php\nnamespace App;\nfinal class Legend\n{\n    use Compression;\n    public static function render(): int { return self::squeeze(); }\n}\n",
        'src/Inner.php' => "<?php\nnamespace App;\ntrait Inner\n{\n    private function __construct() {}\n}\n",
        'src/Outer.php' => "<?php\nnamespace App;\ntrait Outer\n{\n    use Inner;\n}\n",
        'src/Deep.php' => "<?php\nnamespace App;\nfinal class Deep\n{\n    use Outer;\n    public static function run(): int { return 2; }\n}\n",
        'src/Owned.php' => "<?php\nnamespace App;\ntrait Owned\n{\n    public function __construct() {}\n}\n",
        'src/Own.php' => "<?php\nnamespace App;\nfinal class Own\n{\n    use Owned;\n    public function __construct() {}\n    public static function go(): int { return 3; }\n}\n",
        'src/Lone.php' => "<?php\nnamespace App;\ntrait Lone\n{\n    private function __construct() {}\n}\n",
        'src/Lonely.php' => "<?php\nnamespace App;\nfinal class Lonely\n{\n    use Lone;\n    public static function alone(): int { return 4; }\n}\n",
        'tests/LegendTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Deep;\nuse App\\Legend;\nuse App\\Own;\nuse PHPUnit\\Framework\\TestCase;\nfinal class LegendTest extends TestCase\n{\n    public function testRender(): void { self::assertSame(6, Legend::render() + Deep::run() + Own::go()); }\n}\n",
    ];

    /**
     * A trait's constructor is reached when a test reaches a class using the
     * trait, directly or through another trait, as a class's own is. One
     * whose using class declares its own constructor, or whose using class no
     * test reaches, stays listed.
     */
    #[Group('query')]
    public function testATraitsConstructorStandsInThroughTheClassesUsingIt(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $names = array_column(
                ArchitectureQueryService::forDatabase($pdo)->services()->untestedQueries->untested($projectId, granularity: 'components', limit: 100)->data['components'],
                'canonical_name',
            );

            foreach (['App\\Compression::__construct', 'App\\Inner::__construct'] as $tested) {
                self::assertNodeExists($pdo, $projectId, $tested);
                self::assertNotContains($tested, $names);
            }
            foreach (['App\\Owned::__construct', 'App\\Lone::__construct', 'App\\Lonely::alone'] as $untested) {
                self::assertContains($untested, $names);
            }
        } finally {
            $this->removeTempTree($root);
        }
    }

    /**
     * The classes a trait's constructor runs for are those using it, never
     * the trait itself, and never a class that declares its own.
     */
    #[Group('query')]
    public function testTheClassesATraitsConstructorRunsForAreTheOnesUsingIt(): void
    {
        [$pdo, $projectId, $root] = $this->scan();
        try {
            $ids = self::ids($pdo, $projectId);
            $classes = ConstructedClasses::of($pdo, $projectId, [$ids['App\\Compression::__construct'], $ids['App\\Inner::__construct'], $ids['App\\Owned::__construct']]);

            self::assertSame([$ids['App\\Legend']], $classes[$ids['App\\Compression::__construct']] ?? null);
            self::assertSame([$ids['App\\Deep']], $classes[$ids['App\\Inner::__construct']] ?? null);
            self::assertSame([], $classes[$ids['App\\Owned::__construct']] ?? null);
        } finally {
            $this->removeTempTree($root);
        }
    }

    private static function assertNodeExists(PDO $pdo, string $projectId, string $name): void
    {
        self::assertArrayHasKey($name, self::ids($pdo, $projectId));
    }

    /** @return array<string, string> canonical name => node id */
    private static function ids(PDO $pdo, string $projectId): array
    {
        $statement = $pdo->prepare('SELECT canonical_name, id FROM nodes WHERE project_id = ?');
        $statement->execute([$projectId]);

        return array_map('strval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
    }

    /** @return array{0: PDO, 1: string, 2: string} */
    private function scan(): array
    {
        $root = self::scratchPath('knossos-stale-trait-constructor');
        foreach (self::FILES as $path => $contents) {
            @mkdir(dirname($root . '/' . $path), 0o777, true);
            file_put_contents($root . '/' . $path, $contents);
        }
        $pdo = $this->freshTestDatabase();
        try {
            $result = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
        } catch (\Throwable $error) {
            $this->removeTempTree($root);
            throw $error;
        }

        return [$pdo, $result->projectId, $root];
    }
}
