<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PDO;

use function PHPUnit\Framework\assertCount;
use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Acceptance against the tools test fidelity replaces, for PHP: a real scan
 * of the Momus and Nemesis PHP fixtures stores what those tools report on
 * them, mapped onto Knossos's categories as `category/sub_rule/confidence@file:line`.
 *
 * Momus has no PHP golden list, so the lists come from running both tools on
 * copies of the fixtures (Momus-MCP 9fe7283, Nemesis-MCP bf9be27):
 *
 * - Momus over `momus/` (its `packages/parser-php/test/fixtures`), with a
 *   `.momusrc` of `{"languages":{"php":true},"cache":{"enabled":false}}` in
 *   the copy, since Momus audits PHP only when told to:
 *   `npx tsx packages/cli/src/index.ts audit --root <copy> --max-issues 1000`.
 * - Nemesis over each Nemesis fixture (`nemesis/` is `fixtures/php`,
 *   `nemesis-magic/` is `fixtures/magic-php` without its `fixtures/*.json`,
 *   `nemesis-experiments/<name>/` is `fixtures/experiments/php/<name>`), run
 *   from inside the copy, as its CLI resolves paths under the working
 *   directory: `node dist/cli/main.js audit . --strictness=all`.
 * - Each tool was also run over the other's fixtures, to find where they disagree.
 *
 * Momus's DRIFT-001 is `GHOST_MEMBER/missing_member`, DRIFT-003
 * `RETURN_DRIFT/return_type`, TAUT-001 and TAUT-003 `TAUTOLOGY/self_comparison`,
 * TAUT-002 `mock_echo`, TAUT-004 `mock_only` and TAUT-005 `zero_reach`;
 * Nemesis's GHOST_METHOD is `GHOST_MEMBER/missing_member`, and an
 * ARITY_MISMATCH is `call_arity` for a `with()`, `signature` for a callback and
 * `enum_case` for a `with()` literal that is none of an enum's cases.
 *
 * Disagreements, where Knossos deliberately differs from both, and the gaps
 * (cases a tool reports that Knossos has no rule for yet: items 6, 7, 14 and 15):
 *
 * 1. `momus` `Drift003Test.php:14`, `:21`, `:28`, `PartialMockTest.php:13`,
 *    `:19`: Momus warns, Nemesis reports definite drift; both sides carry
 *    declared types, so Nemesis's `definite` is expected.
 * 2. `momus` `InvoiceTest.php:22`, `SetUpMockTest.php:25`: Momus warns; Nemesis
 *    does not resolve these doubles (an aliased import, a `setUp()` property).
 *    An `int` pinned on a method returning `Invoice` is definite, as Nemesis
 *    judges the same stub at `Drift003Test.php:21`. Where Nemesis resolves no
 *    double it reports no outcome, so Momus's findings stand there, as the
 *    ghost at `MockeryPestTest.php:33` (a string target Nemesis does not see).
 * 3. `momus` `InvoiceTest.php:16`: Momus reports TAUT-001 and TAUT-003 on one
 *    assertion; Knossos gives one finding, `self_comparison`.
 * 4. `momus` `SetUpMockTest.php:26`: Momus reports a mock echo through a
 *    `setUp()` property. A double held in a `$this` property never answers
 *    with its pin (Ruling R14), so there is none.
 * 5. `momus` `DocblockTest.php:14`, `:21`: Momus warns from `@return`
 *    docblocks; Nemesis warns at `:14`, `:21`, `:28`, `:29` and `:30` that no
 *    return type is declared, so the contract cannot be verified. Knossos holds a pin
 *    against the native return type only, and says nothing where there is
 *    none, on the healthy twin (`:28`-`:30`) as on the planted stubs.
 * 6. A gap: `momus` `AnonymousTest.php:13`: Momus reports an anonymous subclass of
 *    `InvoiceRepository` adding a method; Nemesis does not see the construct.
 *    Knossos reads no anonymous class as a double yet: silent.
 * 7. A gap: `momus` `ConstructorTest.php:13`: Momus reports constructor drift on
 *    `getMockBuilder()->enableOriginalConstructor()`; Nemesis does not see it.
 *    Knossos has no constructor-drift rule yet: silent.
 * 8. `momus` `BrokenTest.php:10`: Nemesis reports drift in a file that does
 *    not parse; Momus and Knossos read no facts from it.
 * 9. `momus` `InvoiceTest.php:14`, `:29`, `Drift003Test.php:35`,
 *    `MockeryPestTest.php:20`, `:26`: warnings neither tool gives. These files
 *    do not import `App\Invoice`, so `new Invoice()` in namespace `App\Tests`
 *    is `App\Tests\Invoice`, as PHP resolves it. The scan holds no such class,
 *    so the fit is in doubt, a warning (those tests would fail on a missing class).
 * 10. `momus` `ReassignTest.php:14`, `SetUpMockTest.php:31`: definite drift
 *    neither tool gives, `willReturn(null)` on a `void` method. Both tools
 *    take it for healthy, but PHPUnit refuses it ("Method save may not return
 *    value of type null, its declared return type is "void"", checked on
 *    PHPUnit 12.5), so the strict PHPUnit judgement holds (Ruling R17).
 * 11. `mock_only` warnings neither tool gives: `momus` `EdgeCasesTest.php:33`,
 *    `nemesis-magic` `BagTest.php:17`, and every experiment's
 *    `assertNotNull($double)` or `expect($double)->not->toBeNull()`. Each
 *    asserts on a double alone in a test that runs no production code, which
 *    is TAUT-004; Momus reads only `assertSame()`, `assertEquals()` and
 *    `assertNotSame()` as PHP assertions, and Nemesis has no tautology rules.
 *    Momus reports MOCK-002 (info) on the experiments' tests instead.
 * 12. `nemesis` `BillingServiceTest.php:20`, `:27`, `:34`: Momus's zero-reach
 *    warnings are expected, as Nemesis has no tautology rules. The
 *    `assertTrue(true)` beside them is silent, as in both tools (Ruling R10).
 * 13. `nemesis-magic` `BagTest.php:15`: Momus reports a ghost, Nemesis nothing;
 *    `Bag` declares `__call()`, so Nemesis's silence is expected.
 * 14. A gap: `nemesis-experiments/final`: Nemesis reports a final class (`:14`), a
 *    final method (`:17`) and a constructor (`:20`) as definite breaches, a
 *    static method (`:18`) as a warning, and warns at `:20` that the
 *    constructor declares no return type. Knossos has no rule yet for whether
 *    a class or member can be doubled at all (final, static, `__construct`),
 *    and is silent where no return type is declared. At `:18` it reports
 *    definite drift instead, `willReturn(null)` for `build(): self`, which
 *    PHPUnit 12.5 refuses ("may not return value of type null"). Momus's
 *    zero-reach at `:16` is expected.
 * 15. `nemesis-experiments/fluent` `QueryTest.php:17`: Nemesis reports
 *    `Order::Random`, a case the enum lacks (RETURN_DRIFT). Knossos reports it
 *    as `ARITY_MISMATCH/enum_case`, definite (G3-19): the pin's type is
 *    unknown, but `Order`'s case list is closed and lacks the name.
 * 16. Momus's MOCK-001 (over-mocking, `pest` `FeatureFlagTest.php:1`) is the
 *    on-request OVER_MOCKING, which `OnRequestAcceptanceTest` compares (its
 *    departures 2, the test frameworks are no dependency, and 4, G6-02 fixed).
 *    MOCK-002 (info, `nemesis-magic` `BagTest.php:14` and each experiment)
 *    is not `MOCKS_SUBJECT` here, since these tests run no production code.
 * 17. `nemesis-experiments/fluent` `QueryTest.php:15`: Nemesis reports
 *    `willReturnSelf()` on a `void` method as definite drift; Knossos
 *    deliberately gives a warning (Ruling R18): the void method's generated
 *    body returns nothing, so neither PHPUnit nor Mockery fails on it.
 * 18. `nemesis-experiments/enum-value` `ShipmentTest.php:15`: Nemesis
 *    reports `with('rail')` for a `Leg` parameter, whose cases are `air` and
 *    `sea`, as definite arity drift, and so does Knossos, as
 *    `ARITY_MISMATCH/enum_case` (G3-19): the string is `Leg`'s backing type
 *    and its case list is closed. Momus is silent there. At `:14` all three
 *    report `willReturn('rail')` for `leg(): Leg`; Momus warns (item 1),
 *    Nemesis and Knossos give definite drift, Knossos as `return_type`.
 *
 * The frozen output of every run above is in
 * `tests/Fixtures/test-fidelity/goldens/{momus,nemesis}/php.json`.
 *
 * Rulings these fixtures hold no case of, pinned by their own tests instead:
 * R2 (PHPUnit `with()` judged only for too many), R11 and R12 (what a property
 * or helper call may write), R15 (`self` in a trait), R16 and Decision 4
 * (which doubles reach protected methods), the warning for a relation only
 * `vendor/` holds, and the silence on a Laravel facade double.
 */
#[Group('test-fidelity')]
#[Group('php-scanner')]
final class PhpAcceptanceTest extends KnossosTestCase
{
    use FrozenGoldens;
    private const FIXTURES = '/tests/Fixtures/test-fidelity/php';

    /**
     * What the frozen Momus run over each fixture reports (`goldens/momus/php.json`),
     * as `RULE/severity@file:line`: the runs this docblock describes.
     */
    private const MOMUS_GOLDEN = [
        'momus' => [
            'DRIFT-001/error@tests/AbstractMockTest.php:13',
            'DRIFT-001/error@tests/AnonymousTest.php:13',
            'DRIFT-001/error@tests/InvoiceTest.php:15',
            'DRIFT-001/error@tests/MockeryPestTest.php:13',
            'DRIFT-001/error@tests/MockeryPestTest.php:33',
            'DRIFT-001/error@tests/MockeryPestTest.php:42',
            'DRIFT-001/error@tests/SetUpMockTest.php:19',
            'DRIFT-003/warning@tests/DocblockTest.php:14',
            'DRIFT-003/warning@tests/DocblockTest.php:21',
            'DRIFT-003/warning@tests/Drift003Test.php:14',
            'DRIFT-003/warning@tests/Drift003Test.php:21',
            'DRIFT-003/warning@tests/Drift003Test.php:28',
            'DRIFT-003/warning@tests/InvoiceTest.php:22',
            'DRIFT-003/warning@tests/PartialMockTest.php:13',
            'DRIFT-003/warning@tests/PartialMockTest.php:19',
            'DRIFT-003/warning@tests/SetUpMockTest.php:25',
            'DRIFT-004/error@tests/ConstructorTest.php:13',
            'TAUT-001/error@tests/InvoiceTest.php:16',
            'TAUT-002/error@tests/InvoiceTest.php:23',
            'TAUT-002/error@tests/SetUpMockTest.php:26',
            'TAUT-003/error@tests/InvoiceTest.php:16',
            'TAUT-005/warning@tests/Drift003Test.php:36',
            'TAUT-005/warning@tests/InvoiceTest.php:13',
            'TAUT-005/warning@tests/MockeryPestTest.php:41',
            'TAUT-005/warning@tests/ReassignTest.php:13',
        ],
        'nemesis' => [
            'TAUT-005/warning@tests/BillingServiceTest.php:20',
            'TAUT-005/warning@tests/BillingServiceTest.php:27',
            'TAUT-005/warning@tests/BillingServiceTest.php:34',
        ],
        'nemesis-magic' => [
            'DRIFT-001/error@tests/BagTest.php:15',
            'MOCK-002/info@tests/BagTest.php:14',
        ],
        'nemesis-experiments/callback' => [
            'MOCK-002/info@tests/CourierTest.php:12',
        ],
        'nemesis-experiments/enum-value' => [
            'DRIFT-003/warning@tests/ShipmentTest.php:14',
            'MOCK-002/info@tests/ShipmentTest.php:12',
        ],
        'nemesis-experiments/final' => [
            'MOCK-002/info@tests/SealedTest.php:13',
            'TAUT-005/warning@tests/SealedTest.php:16',
        ],
        'nemesis-experiments/fluent' => [
            'MOCK-002/info@tests/QueryTest.php:13',
        ],
        'nemesis-experiments/mockery' => [
            'MOCK-002/info@tests/NotifierTest.php:13',
        ],
        'nemesis-experiments/partial-mock' => [
            'DRIFT-001/error@tests/LedgerTest.php:15',
            'DRIFT-001/error@tests/LedgerTest.php:24',
            'DRIFT-003/warning@tests/LedgerTest.php:23',
            'MOCK-002/info@tests/LedgerTest.php:15',
            'MOCK-002/info@tests/LedgerTest.php:22',
        ],
        'nemesis-experiments/pest' => [
            'DRIFT-001/error@tests/FeatureFlagTest.php:7',
            'MOCK-001/warning@tests/FeatureFlagTest.php:1',
            'MOCK-002/info@tests/FeatureFlagTest.php:6',
        ],
        'nemesis-experiments/phpunit-stub' => [
            'MOCK-002/info@tests/InvoiceGatewayTest.php:12',
        ],
    ];

    /** The same for the frozen Nemesis run (`goldens/nemesis/php.json`), as `TYPE/confidence@file:line`. */
    private const NEMESIS_GOLDEN = [
        'momus' => [
            'GHOST_METHOD/definite@tests/AbstractMockTest.php:13',
            'GHOST_METHOD/definite@tests/MockeryPestTest.php:13',
            'GHOST_METHOD/definite@tests/MockeryPestTest.php:42',
            'RETURN_DRIFT/definite@tests/BrokenTest.php:10',
            'RETURN_DRIFT/definite@tests/Drift003Test.php:14',
            'RETURN_DRIFT/definite@tests/Drift003Test.php:21',
            'RETURN_DRIFT/definite@tests/Drift003Test.php:28',
            'RETURN_DRIFT/definite@tests/PartialMockTest.php:13',
            'RETURN_DRIFT/definite@tests/PartialMockTest.php:19',
            'RETURN_DRIFT/warning@tests/DocblockTest.php:14',
            'RETURN_DRIFT/warning@tests/DocblockTest.php:21',
            'RETURN_DRIFT/warning@tests/DocblockTest.php:28',
            'RETURN_DRIFT/warning@tests/DocblockTest.php:29',
            'RETURN_DRIFT/warning@tests/DocblockTest.php:30',
        ],
        'nemesis' => [
            'ARITY_MISMATCH/definite@tests/BillingServiceTest.php:21',
            'GHOST_METHOD/definite@tests/BillingServiceTest.php:14',
            'RETURN_DRIFT/definite@tests/BillingServiceTest.php:28',
        ],
        'nemesis-magic' => [],
        'nemesis-experiments/callback' => [
            'ARITY_MISMATCH/definite@tests/CourierTest.php:15',
        ],
        'nemesis-experiments/enum-value' => [
            'ARITY_MISMATCH/definite@tests/ShipmentTest.php:15',
            'RETURN_DRIFT/definite@tests/ShipmentTest.php:14',
        ],
        'nemesis-experiments/final' => [
            'RETURN_DRIFT/warning@tests/SealedTest.php:20',
            'VISIBILITY_BREACH/definite@tests/SealedTest.php:14',
            'VISIBILITY_BREACH/definite@tests/SealedTest.php:17',
            'VISIBILITY_BREACH/definite@tests/SealedTest.php:20',
            'VISIBILITY_BREACH/warning@tests/SealedTest.php:18',
        ],
        'nemesis-experiments/fluent' => [
            'RETURN_DRIFT/definite@tests/QueryTest.php:15',
            'RETURN_DRIFT/definite@tests/QueryTest.php:17',
        ],
        'nemesis-experiments/mockery' => [
            'ARITY_MISMATCH/definite@tests/NotifierTest.php:14',
        ],
        'nemesis-experiments/partial-mock' => [
            'GHOST_METHOD/definite@tests/LedgerTest.php:15',
            'GHOST_METHOD/definite@tests/LedgerTest.php:18',
            'GHOST_METHOD/definite@tests/LedgerTest.php:24',
            'RETURN_DRIFT/definite@tests/LedgerTest.php:23',
        ],
        'nemesis-experiments/pest' => [
            'GHOST_METHOD/definite@tests/FeatureFlagTest.php:7',
        ],
        'nemesis-experiments/phpunit-stub' => [
            'GHOST_METHOD/definite@tests/InvoiceGatewayTest.php:13',
            'RETURN_DRIFT/definite@tests/InvoiceGatewayTest.php:14',
        ],
    ];

    /**
     * A project made of a copy of one fixture directory, scanned once.
     *
     * @return array{0: PDO, 1: ProjectScanService, 2: string}
     */
    private function scanned(string $fixture): array
    {
        $root = self::scratchPath('php-acceptance');
        $this->copyTree(self::repositoryRoot() . self::FIXTURES . '/' . $fixture, $root);
        $pdo = $this->freshTestDatabase();
        $service = new ProjectScanService($pdo, self::repositoryRoot(), [$root]);
        $service->scan($root);

        return [$pdo, $service, $root];
    }

    /**
     * Every finding of the active scan as `category/sub_rule/confidence@file:line`, sorted.
     *
     * @return list<string>
     */
    private static function findings(PDO $pdo): array
    {
        $rows = $pdo->query(
            'SELECT f.category, f.sub_rule, f.confidence, fl.relative_path, f.start_line FROM test_findings f '
            . 'JOIN projects p ON p.id = f.project_id AND f.last_scan_id = p.active_scan_id JOIN files fl ON fl.id = f.file_id',
        )->fetchAll(PDO::FETCH_NUM);

        return self::sorted(array_map(static fn(array $row): string => vsprintf('%s/%s/%s@%s:%d', $row), $rows));
    }

    /**
     * @param list<string> $list
     * @return list<string>
     */
    private static function sorted(array $list): array
    {
        sort($list);

        return $list;
    }

    public function testMomusPhpFixtures(): void
    {
        [$pdo] = $this->scanned('momus');

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_member/definite@tests/AbstractMockTest.php:13',
            'RETURN_DRIFT/return_type/definite@tests/Drift003Test.php:14',
            'RETURN_DRIFT/return_type/definite@tests/Drift003Test.php:21',
            'RETURN_DRIFT/return_type/definite@tests/Drift003Test.php:28',
            'RETURN_DRIFT/return_type/warning@tests/Drift003Test.php:35',
            'TAUTOLOGY/zero_reach/warning@tests/Drift003Test.php:36',
            'TAUTOLOGY/mock_only/warning@tests/EdgeCasesTest.php:33',
            'TAUTOLOGY/zero_reach/warning@tests/InvoiceTest.php:13',
            'RETURN_DRIFT/return_type/warning@tests/InvoiceTest.php:14',
            'GHOST_MEMBER/missing_member/definite@tests/InvoiceTest.php:15',
            'TAUTOLOGY/self_comparison/definite@tests/InvoiceTest.php:16',
            'RETURN_DRIFT/return_type/definite@tests/InvoiceTest.php:22',
            'TAUTOLOGY/mock_echo/definite@tests/InvoiceTest.php:23',
            'RETURN_DRIFT/return_type/warning@tests/InvoiceTest.php:29',
            'GHOST_MEMBER/missing_member/definite@tests/MockeryPestTest.php:13',
            'RETURN_DRIFT/return_type/warning@tests/MockeryPestTest.php:20',
            'RETURN_DRIFT/return_type/warning@tests/MockeryPestTest.php:26',
            'GHOST_MEMBER/missing_member/definite@tests/MockeryPestTest.php:33',
            'TAUTOLOGY/zero_reach/warning@tests/MockeryPestTest.php:41',
            'GHOST_MEMBER/missing_member/definite@tests/MockeryPestTest.php:42',
            'RETURN_DRIFT/return_type/definite@tests/PartialMockTest.php:13',
            'RETURN_DRIFT/return_type/definite@tests/PartialMockTest.php:19',
            'TAUTOLOGY/zero_reach/warning@tests/ReassignTest.php:13',
            'RETURN_DRIFT/return_type/definite@tests/ReassignTest.php:14',
            'GHOST_MEMBER/missing_member/definite@tests/SetUpMockTest.php:19',
            'RETURN_DRIFT/return_type/definite@tests/SetUpMockTest.php:25',
            'RETURN_DRIFT/return_type/definite@tests/SetUpMockTest.php:31',
        ]), self::findings($pdo));
    }

    public function testNemesisPhpFixtures(): void
    {
        [$pdo] = $this->scanned('nemesis');

        assertSame(self::sorted([
            'GHOST_MEMBER/missing_member/definite@tests/BillingServiceTest.php:14',
            'TAUTOLOGY/zero_reach/warning@tests/BillingServiceTest.php:20',
            'ARITY_MISMATCH/call_arity/definite@tests/BillingServiceTest.php:21',
            'TAUTOLOGY/zero_reach/warning@tests/BillingServiceTest.php:27',
            'RETURN_DRIFT/return_type/definite@tests/BillingServiceTest.php:28',
            'TAUTOLOGY/zero_reach/warning@tests/BillingServiceTest.php:34',
        ]), self::findings($pdo));
    }

    /** A name stubbed on a class that answers `__call()` is no ghost; the one finding is about the assertion, not the double's contract. */
    public function testNemesisMagicHasNoContractFinding(): void
    {
        [$pdo] = $this->scanned('nemesis-magic');
        $findings = self::findings($pdo);

        assertSame([], array_values(array_filter($findings, static fn(string $finding): bool => !str_starts_with($finding, 'TAUTOLOGY/'))));
        assertSame(['TAUTOLOGY/mock_only/warning@tests/BagTest.php:17'], $findings);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function experiments(): array
    {
        return [
            'callback' => ['callback', [
                'ARITY_MISMATCH/signature/definite@tests/CourierTest.php:15',
                'TAUTOLOGY/mock_only/warning@tests/CourierTest.php:21',
            ]],
            'enum-value' => ['enum-value', [
                'RETURN_DRIFT/return_type/definite@tests/ShipmentTest.php:14',
                'ARITY_MISMATCH/enum_case/definite@tests/ShipmentTest.php:15',
                'TAUTOLOGY/mock_only/warning@tests/ShipmentTest.php:17',
            ]],
            'final' => ['final', [
                'RETURN_DRIFT/return_type/definite@tests/SealedTest.php:18',
                'TAUTOLOGY/mock_only/warning@tests/SealedTest.php:22',
                'TAUTOLOGY/zero_reach/warning@tests/SealedTest.php:16',
            ]],
            'fluent' => ['fluent', [
                'ARITY_MISMATCH/enum_case/definite@tests/QueryTest.php:17',
                'RETURN_DRIFT/return_type/warning@tests/QueryTest.php:15',
                'TAUTOLOGY/mock_only/warning@tests/QueryTest.php:19',
            ]],
            'mockery' => ['mockery', [
                'ARITY_MISMATCH/call_arity/definite@tests/NotifierTest.php:14',
                'TAUTOLOGY/mock_only/warning@tests/NotifierTest.php:15',
            ]],
            'partial-mock' => ['partial-mock', [
                'GHOST_MEMBER/missing_member/definite@tests/LedgerTest.php:15',
                'GHOST_MEMBER/missing_member/definite@tests/LedgerTest.php:18',
                'RETURN_DRIFT/return_type/definite@tests/LedgerTest.php:23',
                'GHOST_MEMBER/missing_member/definite@tests/LedgerTest.php:24',
                'TAUTOLOGY/mock_only/warning@tests/LedgerTest.php:27',
                'TAUTOLOGY/mock_only/warning@tests/LedgerTest.php:28',
                'TAUTOLOGY/mock_only/warning@tests/LedgerTest.php:29',
            ]],
            'pest' => ['pest', [
                'GHOST_MEMBER/missing_member/definite@tests/FeatureFlagTest.php:7',
                'TAUTOLOGY/mock_only/warning@tests/FeatureFlagTest.php:8',
            ]],
            'phpunit-stub' => ['phpunit-stub', [
                'GHOST_MEMBER/missing_member/definite@tests/InvoiceGatewayTest.php:13',
                'RETURN_DRIFT/return_type/definite@tests/InvoiceGatewayTest.php:14',
                'TAUTOLOGY/mock_only/warning@tests/InvoiceGatewayTest.php:15',
            ]],
        ];
    }

    /** @param list<string> $expected */
    #[DataProvider('experiments')]
    public function testNemesisExperiments(string $experiment, array $expected): void
    {
        [$pdo] = $this->scanned('nemesis-experiments/' . $experiment);

        assertSame(self::sorted($expected), self::findings($pdo));
    }

    public function testFindingsAreDeterministic(): void
    {
        $ids = static fn(PDO $pdo): array => $pdo->query('SELECT id FROM test_findings ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        [$first, , $root] = $this->scanned('momus');
        $second = $this->freshTestDatabase();
        (new ProjectScanService($second, self::repositoryRoot(), [$root]))->scan($root);

        self::assertGreaterThan(20, count(self::findings($first)));
        assertCount(count(self::findings($first)), $ids($first));
        self::assertNotEmpty($ids($first), 'A determinism test over zero findings proves nothing.');
        assertSame($ids($first), $ids($second));
    }

    /**
     * Renaming a stubbed method in the production interface makes the
     * Mockery double's member a ghost, and renaming it back clears it; the
     * test file is never edited, and every other finding stays as it was.
     */
    public function testARenameInTheTargetMakesAndClearsAGhost(): void
    {
        [$pdo, $service, $root] = $this->scanned('nemesis');
        $before = self::findings($pdo);
        $production = $root . '/src/PaymentGateway.php';
        $test = (string) file_get_contents($root . '/tests/BillingServiceTest.php');
        $original = (string) file_get_contents($production);

        file_put_contents($production, str_replace('function refund(', 'function refundTransaction(', $original));
        $renamed = $service->scan($root);

        // Only the edited file is parsed again; the test file's contribution is reused and judged against it.
        assertSame([1, 1], [$renamed->data['parsed_files'], $renamed->data['unchanged_files']]);
        assertSame(self::sorted([...$before, 'GHOST_MEMBER/missing_member/definite@tests/BillingServiceTest.php:35']), self::findings($pdo));

        file_put_contents($production, $original);
        $service->scan($root);

        assertSame($before, self::findings($pdo));
        assertSame($test, (string) file_get_contents($root . '/tests/BillingServiceTest.php'));
    }

    /** `audit_tests` lists the PHP findings, and counts them for PHP rather than saying it has no test facts. */
    public function testAuditTestsListsPhpFindings(): void
    {
        [$pdo] = $this->scanned('nemesis');
        $projectId = (string) $pdo->query('SELECT id FROM projects')->fetchColumn();
        $audit = ArchitectureQueryService::forDatabase($pdo)->services()->testFidelityQueries->auditTests($projectId);

        assertSame(6, $audit->data['total']);
        assertSame(['tests/BillingServiceTest.php'], array_values(array_unique(array_column($audit->data['items'], 'file'))));
        assertSame(['definite' => 3, 'warning' => 3], $audit->data['summary']['by_language']['php']);
    }

    /**
     * The frozen goldens still hold the tool runs this docblock describes;
     * `OnRequestAcceptanceTest` checks each against its fixture and commit.
     */
    public function testTheFrozenGoldensHoldWhatThisDocblockDescribes(): void
    {
        assertSame(self::MOMUS_GOLDEN, self::goldenFindings('momus', 'php'));
        assertSame(self::NEMESIS_GOLDEN, self::goldenFindings('nemesis', 'php'));
        assertSame([self::MOMUS_COMMIT, self::NEMESIS_COMMIT], [self::golden('momus', 'php')['commit'], self::golden('nemesis', 'php')['commit']]);
    }
}
