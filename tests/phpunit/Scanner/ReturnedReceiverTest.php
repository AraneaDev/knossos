<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Scanner;

use Knossos\Scan\ProjectScanService;
use Knossos\Scan\ScanOptions;
use Knossos\Store\MigrationRunner;
use Knossos\Store\SqliteConnection;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `$x = Factory::make(); $x->use()` is how most PHP reaches a collaborator it did
 * not construct itself, and a scanner reading one file at a time cannot see the
 * return type when the factory lives elsewhere. The call then leaves no edge, and
 * everything it reaches reads as unreferenced: this repository's own
 * `WatchScanAttempt::isTerminal` was reported as dead code while `WatchService`
 * called it in a loop.
 *
 * The scanner names what it knows — the member, and the call whose result it is
 * on — and the reconciler, which sees every file, finishes the resolution using
 * the return types the scanner already reports.
 */
final class ReturnedReceiverTest extends KnossosTestCase
{
    /**
     * `foreach (Feature::cases() as $feature)` hands out the enum's own cases,
     * and `(new Kernel())->server()->run()` calls a method on what a
     * constructed object returns. Neither receiver was typed, so the enum's
     * methods and the server's entry point read as unreferenced.
     */
    #[Group('php-scanner')]
    public function testEnumCasesInAForeachAndACallOnAConstructedObjectsResultResolve(): void
    {
        $root = self::scratchPath('knossos-incremental-cases');
        if (!mkdir($root . '/src', 0o755, true)) {
            throw new \RuntimeException('Unable to create fixture tree.');
        }
        try {
            file_put_contents($root . '/composer.json', json_encode(['name' => 'fixture/cases'], JSON_THROW_ON_ERROR));
            file_put_contents($root . '/src/Feature.php', <<<'PHP'
                <?php

                namespace Fixture;

                enum Feature: string
                {
                    case Search = 'search';

                    public function label(): string
                    {
                        return ucfirst($this->value);
                    }
                }
                PHP);
            file_put_contents($root . '/src/Server.php', <<<'PHP'
                <?php

                namespace Fixture;

                final class Server
                {
                    public function run(): void
                    {
                    }
                }

                final class Kernel
                {
                    public function server(): Server
                    {
                        return new Server();
                    }
                }

                final class Entry
                {
                    public function labels(): array
                    {
                        $labels = [];
                        foreach (Feature::cases() as $feature) {
                            $labels[] = $feature->label();
                        }

                        return $labels;
                    }

                    public function boot(): void
                    {
                        (new Kernel())->server()->run();
                    }
                }
                PHP);
            $pdo = SqliteConnection::open($root . '/graph.sqlite');
            (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'));

            $calls = $pdo->query(
                'SELECT s.canonical_name AS source, t.canonical_name AS target FROM edges e ' .
                'JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id ' .
                "WHERE e.kind = 'calls' AND t.display_name IN ('label', 'run') ORDER BY s.canonical_name",
            )->fetchAll();

            assertSame(
                [
                    ['source' => 'Fixture\\Entry::boot', 'target' => 'Fixture\\Server::run'],
                    ['source' => 'Fixture\\Entry::labels', 'target' => 'Fixture\\Feature::label'],
                ],
                array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['target']], $calls),
            );
        } finally {
            unset($pdo);
            $this->removeFixtureTree($root);
        }
    }

    #[Group('php-scanner')]
    public function testACallOnAValueReturnedByAnotherFileResolvesToTheDeclaringMethod(): void
    {
        $root = self::scratchPath('knossos-incremental-returned');
        if (!mkdir($root . '/src', 0o755, true)) {
            throw new \RuntimeException('Unable to create fixture tree.');
        }
        try {
            file_put_contents($root . '/composer.json', json_encode(['name' => 'fixture/returned'], JSON_THROW_ON_ERROR));
            file_put_contents($root . '/src/Attempt.php', <<<'PHP'
                <?php

                namespace Fixture;

                final class Attempt
                {
                    public static function make(): self
                    {
                        return new self();
                    }

                    public function isTerminal(): bool
                    {
                        return true;
                    }
                }
                PHP);
            file_put_contents($root . '/src/Service.php', <<<'PHP'
                <?php

                namespace Fixture;

                final class Registry
                {
                    public function latest(): Attempt
                    {
                        return Attempt::make();
                    }
                }

                final class Service
                {
                    public function run(): bool
                    {
                        $attempt = Attempt::make();

                        return $attempt->isTerminal();
                    }

                    public function chained(): bool
                    {
                        return Attempt::make()->isTerminal();
                    }

                    public function viaCollaborator(Registry $registry): bool
                    {
                        return $registry->latest()->isTerminal();
                    }
                }
                PHP);
            $pdo = SqliteConnection::open($root . '/graph.sqlite');
            (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'));

            $calls = $pdo->query(
                'SELECT s.canonical_name AS source, t.canonical_name AS target, t.kind AS target_kind FROM edges e ' .
                'JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id ' .
                "WHERE e.kind = 'calls' AND t.display_name = 'isTerminal' ORDER BY s.canonical_name",
            )->fetchAll();

            assertSame(
                [
                    ['source' => 'Fixture\\Service::chained', 'target' => 'Fixture\\Attempt::isTerminal', 'target_kind' => 'method'],
                    ['source' => 'Fixture\\Service::run', 'target' => 'Fixture\\Attempt::isTerminal', 'target_kind' => 'method'],
                    ['source' => 'Fixture\\Service::viaCollaborator', 'target' => 'Fixture\\Attempt::isTerminal', 'target_kind' => 'method'],
                ],
                array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['target'], 'target_kind' => $row['target_kind']], $calls),
            );

        } finally {
            unset($pdo);
            $this->removeFixtureTree($root);
        }
    }

    #[Group('php-scanner')]
    public function testAnInferenceTheGraphCannotConfirmLeavesNoEdgeBehind(): void
    {
        // The deferred reference is a guess about a receiver, so a guess that
        // does not pay off has to disappear: inventing an external symbol for a
        // member that may not exist would put the inference in the graph as if
        // it were an observation.
        $root = self::scratchPath('knossos-incremental-returned');
        try {
            if (!mkdir($root . '/src', 0o755, true)) {
                throw new \RuntimeException('Unable to create fixture tree.');
            }
            file_put_contents($root . '/composer.json', json_encode(['name' => 'fixture/unconfirmed'], JSON_THROW_ON_ERROR));
            file_put_contents($root . '/src/Service.php', <<<'PHP'
                        <?php

                        namespace Fixture;

                        final class Service
                        {
                            public function unknownFactory(): mixed
                            {
                                // Nothing in the project declares Vendor\Client, so the
                                // call it is said to return cannot be resolved.
                                $client = \Vendor\Client::make();

                                return $client->send();
                            }

                            public function untypedFactory(): mixed
                            {
                                // Declared here, but with no return type to follow.
                                $thing = self::build();

                                return $thing->use();
                            }

                            public static function build(): mixed
                            {
                                return null;
                            }
                        }
                        PHP);
            $pdo = SqliteConnection::open($root . '/graph.sqlite');
            (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'));

            // No node, external or otherwise, is invented for the unresolved members.
            assertSame(0, (int) $pdo->query(
                "SELECT COUNT(*) FROM nodes WHERE canonical_name LIKE '%method_of_return%' OR display_name IN ('send', 'use')",
            )->fetchColumn());
            assertSame(0, (int) $pdo->query(
                "SELECT COUNT(*) FROM edges e JOIN nodes t ON t.id = e.target_id WHERE t.display_name IN ('send', 'use')",
            )->fetchColumn());
        } finally {
            unset($pdo);
            $this->removeFixtureTree($root);
        }
    }

    /**
     * A loop over a promoted parameter documented `list<Rule>` and a nullsafe
     * call on what a `?Reader` factory in another file returns both reach the
     * declared member. A docblock naming a template parameter leaves no
     * edge and invents no node; a class nothing here declares, or an
     * imported vendor class, keeps its external edge, as it would anywhere.
     */
    #[Group('php-scanner')]
    public function testADocumentedLoopAndANullsafeCallReachTheDeclaredMember(): void
    {
        $root = self::scratchPath('knossos-incremental-optional');
        if (!mkdir($root . '/src', 0o755, true)) {
            throw new \RuntimeException('Unable to create fixture tree.');
        }
        try {
            file_put_contents($root . '/composer.json', json_encode(['name' => 'fixture/optional'], JSON_THROW_ON_ERROR));
            file_put_contents($root . '/src/Rule.php', <<<'PHP'
                <?php

                namespace Fixture;

                interface Rule
                {
                    public function classify(): array;
                }

                interface Reader
                {
                    public function read(): array;
                }

                final class Readers
                {
                    public static function json(string $kind): ?Reader
                    {
                        return null;
                    }
                }
                PHP);
            file_put_contents($root . '/src/Engine.php', <<<'PHP'
                <?php

                namespace Fixture;

                use Vendor\Orm\Model;

                /** @template T */
                final class Engine
                {
                    /**
                     * @param list<Rule> $rules
                     * @param list<Missing> $missing
                     * @param list<T> $items
                     * @param list<Model> $models
                     */
                    public function __construct(private array $rules, private array $missing, private array $items, private array $models) {}

                    public function run(?string $kind): void
                    {
                        foreach ($this->rules as $rule) {
                            $rule->classify();
                        }
                        foreach ($this->missing as $absent) {
                            $absent->vanish();
                        }
                        foreach ($this->items as $item) {
                            $item->vanish();
                        }
                        foreach ($this->models as $model) {
                            $model->save();
                        }
                        ($kind === null ? null : Readers::json($kind))?->read();
                    }
                }
                PHP);
            $pdo = SqliteConnection::open($root . '/graph.sqlite');
            (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'));

            $calls = $pdo->query(
                'SELECT s.canonical_name AS source, t.canonical_name AS target FROM edges e ' .
                'JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id ' .
                "WHERE e.kind = 'calls' AND t.display_name IN ('classify', 'read', 'vanish', 'save') ORDER BY t.canonical_name",
            )->fetchAll();

            assertSame(
                [
                    // Read in the namespace, as on a vendor parent's member.
                    ['source' => 'Fixture\\Engine::run', 'target' => 'Fixture\\Missing::vanish'],
                    ['source' => 'Fixture\\Engine::run', 'target' => 'Fixture\\Reader::read'],
                    ['source' => 'Fixture\\Engine::run', 'target' => 'Fixture\\Rule::classify'],
                    // An imported vendor class keeps its external edge.
                    ['source' => 'Fixture\\Engine::run', 'target' => 'Vendor\\Orm\\Model::save'],
                ],
                array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['target']], $calls),
            );
            assertSame(0, (int) $pdo->query("SELECT COUNT(*) FROM nodes WHERE canonical_name GLOB 'Fixture\\T*'")->fetchColumn());
        } finally {
            unset($pdo);
            $this->removeFixtureTree($root);
        }
    }

    /**
     * Rust: `make().check()` calls a method on what a free function in another
     * file returns, and `p.evaluate()` on `p: &Alias` names the type the alias
     * does. Both reach `Policy`'s methods once the whole crate is known.
     */
    #[Group('rust-scanner')]
    public function testARustCallOnAFunctionsResultAndAnAliasedReceiverResolve(): void
    {
        $root = self::scratchPath('knossos-incremental-rust-returned');
        if (!mkdir($root . '/src', 0o755, true)) {
            throw new \RuntimeException('Unable to create fixture tree.');
        }
        try {
            file_put_contents($root . '/Cargo.toml', "[package]\nname = \"fixture\"\nversion = \"0.1.0\"\nedition = \"2021\"\n");
            file_put_contents($root . '/src/lib.rs', "pub mod policy;\npub mod usage;\n");
            file_put_contents($root . '/src/policy.rs', <<<'RUST'
                pub struct Policy;

                impl Policy {
                    pub fn check(&self) {}
                    pub fn evaluate(&self) {}
                }

                pub type Alias = Policy;

                pub fn make() -> Policy {
                    Policy
                }
                RUST);
            file_put_contents($root . '/src/usage.rs', <<<'RUST'
                use crate::policy::{make, Alias};

                pub fn by_temporary() {
                    make().check();
                }

                pub fn by_alias(p: &Alias) {
                    p.evaluate();
                }
                RUST);
            $pdo = SqliteConnection::open($root . '/graph.sqlite');
            (new MigrationRunner($pdo, self::repositoryRoot() . '/migrations'))->migrate();

            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root, new ScanOptions(mode: 'full'));

            $calls = $pdo->query(
                'SELECT s.canonical_name AS source, t.canonical_name AS target FROM edges e ' .
                'JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id ' .
                "WHERE e.kind = 'calls' AND t.display_name IN ('check', 'evaluate') ORDER BY s.canonical_name",
            )->fetchAll();

            assertSame(
                [
                    ['source' => 'crate::usage::by_alias', 'target' => 'crate::policy::Policy::evaluate'],
                    ['source' => 'crate::usage::by_temporary', 'target' => 'crate::policy::Policy::check'],
                ],
                array_map(static fn(array $row): array => ['source' => $row['source'], 'target' => $row['target']], $calls),
            );
        } finally {
            unset($pdo);
            $this->removeFixtureTree($root);
        }
    }
}
