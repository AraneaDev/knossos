<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Reconciliation;

use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * `$line->product` runs `Line::product()` where the class declares no such
 * property, as an Eloquent relation does. Where it does declare one, also in a
 * base class, the read is the property's and the method is not a caller's.
 */
#[Group('reconciliation')]
final class PropertyReadTargetTest extends KnossosTestCase
{
    public function testAReadOfADeclaredPropertyIsNoReferenceToTheMethodOfThatName(): void
    {
        $root = self::scratchPath('knossos-stale-property-read');
        mkdir($root . '/src', 0o777, true);
        file_put_contents($root . '/src/Base.php', "<?php\nnamespace App;\n\nabstract class Base\n{\n    public array \$held = [];\n}\n");
        file_put_contents($root . '/src/Line.php', <<<'PHP'
            <?php
            namespace App;

            final class Line extends Base
            {
                public function __construct(public readonly array $excluded = []) {}

                public function excluded(): array
                {
                    return [];
                }

                public function held(): array
                {
                    return [];
                }

                public function product(): array
                {
                    return [];
                }
            }
            PHP);
        file_put_contents($root . '/src/Reader.php', <<<'PHP'
            <?php
            namespace App;

            final class Reader
            {
                public function read(Line $line): array
                {
                    return [$line->excluded, $line->held, $line->product];
                }
            }
            PHP);
        try {
            $pdo = $this->freshTestDatabase();
            (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root);
            $read = $pdo->query(
                "SELECT t.canonical_name FROM edges e JOIN nodes s ON s.id = e.source_id JOIN nodes t ON t.id = e.target_id
                 WHERE e.kind = 'references' AND s.canonical_name = 'App\\Reader::read' AND t.kind IN ('method', 'property') ORDER BY t.canonical_name",
            )->fetchAll(\PDO::FETCH_COLUMN);
        } finally {
            $this->removeTempTree($root);
        }

        self::assertSame(['App\Base::$held', 'App\Line::$excluded', 'App\Line::product'], $read);
    }
}
