<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Discovery\Manifest;

use Knossos\Discovery\Manifest\CargoManifest;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * The `[[example]]`, `[[test]]` and `[[bench]]` targets a `Cargo.toml`
 * builds are entry points like its binaries: Cargo runs their `fn main`, and
 * nothing in the project calls it. They are declared by hand, with or
 * without a `path`, or discovered from `examples/`, `tests/` and `benches/`
 * by the same rules as `src/bin/`.
 */
#[Group('discovery')]
final class CargoTargetEntryPointsTest extends KnossosTestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-stale-cargo-targets');
        mkdir($this->root);
    }

    protected function tearDown(): void
    {
        $this->removeTempTree($this->root);
        parent::tearDown();
    }

    /** A declared target is at its `path`, else at Cargo's default for its kind. */
    public function testDeclaredTargetsAreEntryPoints(): void
    {
        $entryPoints = $this->entryPoints(<<<'TOML'
            [package]
            name = "demo"
            autobins = false

            [[example]]
            name = "tour"

            [[example]]
            name = "custom"
            path = "demos/custom.rs"

            [[test]]
            name = "it"

            [[bench]]
            name = "speed"
            path = "perf/speed.rs"
            TOML);

        self::assertSame(['demos/custom.rs', 'examples/tour.rs', 'perf/speed.rs', 'tests/it.rs'], $entryPoints);
    }

    /**
     * Discovery reads `examples/`, `tests/` and `benches/` off the file
     * system: a file there, or a directory's `main.rs`. A module beside them
     * (`tests/common/mod.rs`, `examples/tour/helper.rs`) is no target, nor is
     * a file of another language.
     */
    public function testDiscoveredTargetsAreEntryPoints(): void
    {
        $this->files([
            'examples/tour.rs', 'examples/multi/main.rs', 'examples/multi/helper.rs', 'examples/notes.md',
            'tests/it.rs', 'tests/common/mod.rs', 'tests/suite/main.rs',
            'benches/speed.rs',
        ]);

        $entryPoints = $this->entryPoints("[package]\nname = \"demo\"\nedition = \"2021\"\nautobins = false\n");

        self::assertSame(
            ['benches/speed.rs', 'examples/multi/main.rs', 'examples/tour.rs', 'tests/it.rs', 'tests/suite/main.rs'],
            $entryPoints,
        );
    }

    /**
     * `autoexamples`, `autotests` and `autobenches` turn each kind's discovery
     * off, and on the 2015 edition a hand-written target of a kind does too,
     * for that kind only.
     */
    public function testEachKindsDiscoveryIsTurnedOffOnItsOwn(): void
    {
        $this->files(['examples/tour.rs', 'tests/it.rs', 'benches/speed.rs']);

        $flags = $this->entryPoints("[package]\nname = \"demo\"\nedition = \"2021\"\nautobins = false\nautoexamples = false\nautobenches = false\n");
        self::assertSame(['tests/it.rs'], $flags);

        $handWritten = $this->entryPoints("[package]\nname = \"demo\"\nautobins = false\n\n[[test]]\nname = \"other\"\n");
        self::assertSame(['benches/speed.rs', 'examples/tour.rs', 'tests/other.rs'], $handWritten);

        $edition2018 = $this->entryPoints("[package]\nname = \"demo\"\nedition = \"2018\"\nautobins = false\n\n[[test]]\nname = \"other\"\n");
        self::assertSame(['benches/speed.rs', 'examples/tour.rs', 'tests/it.rs', 'tests/other.rs'], $edition2018);
    }

    /** A virtual workspace builds no target of its own, whatever sits beside it. */
    public function testAVirtualWorkspaceHasNoTargets(): void
    {
        $this->files(['examples/tour.rs', 'tests/it.rs', 'benches/speed.rs']);

        self::assertSame([], $this->entryPoints("[workspace]\nmembers = [\"a\"]\n"));
    }

    /**
     * Only a target's `fn main` is Cargo's to run, so the targets are kept
     * apart from the binaries, every declaration of which is an entry
     * point: a helper beside an example's `main` is an ordinary function.
     */
    public function testTargetsAreKeptApartFromBinaries(): void
    {
        $this->files(['src/main.rs', 'examples/tour.rs', 'benches/speed.rs']);
        $toml = "[package]\nname = \"demo\"\nedition = \"2021\"\n";
        file_put_contents($this->root . '/Cargo.toml', $toml);

        $read = (new CargoManifest())->read('Cargo.toml', $this->root . '/Cargo.toml', $toml);

        self::assertSame(['src/main.rs'], $read['entry_points']);
        self::assertSame(['benches/speed.rs', 'examples/tour.rs'], $read['main_entry_points']);
    }

    /**
     * The example, test and benchmark files `CargoManifest` reads from a
     * manifest at the scratch root.
     *
     * @return list<string>
     */
    private function entryPoints(string $toml): array
    {
        file_put_contents($this->root . '/Cargo.toml', $toml);
        $read = (new CargoManifest())->read('Cargo.toml', $this->root . '/Cargo.toml', $toml);

        return $read['main_entry_points'];
    }

    /**
     * Create each file, empty, below the scratch root.
     *
     * @param list<string> $paths
     */
    private function files(array $paths): void
    {
        foreach ($paths as $path) {
            $absolute = $this->root . '/' . $path;
            if (!is_dir(dirname($absolute))) {
                mkdir(dirname($absolute), 0o700, true);
            }
            file_put_contents($absolute, "fn main() {}\n");
        }
    }
}
