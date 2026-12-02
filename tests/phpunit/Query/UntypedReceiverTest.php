<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Query;

use Knossos\Query\ArchitectureQueryService;
use Knossos\Scan\ProjectScanService;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A method called on a receiver no scanner can type (an untyped parameter)
 * gets no edge, so it read as probably dead however often it runs. Each
 * scanner records the member names called that way, and a method by one of
 * those names is reported as only possibly dead. A method nothing calls by
 * name keeps its probable verdict.
 */
#[Group('query')]
final class UntypedReceiverTest extends KnossosTestCase
{
    public function testAMethodNamedByAnUntypedCallIsOnlyPossiblyDeadInEachLanguage(): void
    {
        $root = self::scratchPath('knossos-stale-untyped');
        mkdir($root . '/src', 0o777, true);
        $files = [
            'src/Mode.php' => "<?php\nfinal class Mode\n{\n    public function phpLabel(): string { return ''; }\n    public function phpUnused(): string { return ''; }\n    public function phpCased(): string { return ''; }\n}\n",
            'src/Loop.php' => "<?php\nfinal class Loop\n{\n    public function run(\$mode): string { return \$mode->phpLabel() . \$mode->PHPCASED(); }\n}\n",
            'src/mode.js' => "export class Mode {\n    jsLabel() {}\n    jsUnused() {}\n    jsCased() {}\n}\n",
            'src/loop.js' => "export function loop(mode) {\n    mode.jsLabel();\n    mode.JSCASED();\n}\n",
            'src/mode.py' => "class Mode:\n    def py_label(self):\n        pass\n\n    def py_unused(self):\n        pass\n",
            'src/loop.py' => "def loop(mode):\n    mode.py_label()\n",
        ];
        foreach ($files as $relative => $contents) {
            file_put_contents($root . '/' . $relative, $contents);
        }

        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $data = ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($projectId, limit: 100, includeUntypedReceiver: true)->data;
        } finally {
            $this->removeTempTree($root);
        }

        $confidence = [];
        foreach ($data['dead_code_candidates'] as $candidate) {
            $confidence[$candidate['component']['display_name']] = $candidate['confidence'];
        }
        // PHP reads a method name without regard to case; JavaScript does not.
        foreach (['phpLabel', 'phpCased', 'jsLabel', 'py_label'] as $called) {
            self::assertSame('possible', $confidence[$called] ?? null, $called);
        }
        foreach (['phpUnused', 'jsUnused', 'jsCased', 'py_unused'] as $unused) {
            self::assertSame('probable', $confidence[$unused] ?? null, $unused);
        }
    }

    /**
     * A test calling a member on a receiver it never typed cannot make the
     * product reach that member, so for a candidate only tests reach, the
     * doubt counts only untyped calls outside tests: `findByName`, which
     * tests alone call untyped, stays probable. `incoming`, which product
     * code also calls untyped, and `orphan`, which nothing references but a
     * test calls untyped, stay possible.
     */
    public function testAnUntypedCallFromATestLeavesATestOnlyCandidateProbable(): void
    {
        $root = self::scratchPath('knossos-stale-untyped-test-only');
        mkdir($root . '/src', 0o777, true);
        mkdir($root . '/tests', 0o777, true);
        $files = [
            'src/Store.php' => "<?php\nnamespace App;\nfinal class Store\n{\n    public function findByName(): int { return 1; }\n    public function incoming(): int { return 2; }\n    public function orphan(): int { return 3; }\n}\n",
            'src/Loop.php' => "<?php\nnamespace App;\nfinal class Loop\n{\n    public function run(\$any): int { return \$any->incoming(); }\n}\n",
            'tests/StoreTest.php' => "<?php\nnamespace App\\Tests;\nuse App\\Store;\nuse PHPUnit\\Framework\\TestCase;\nfinal class StoreTest extends TestCase\n{\n"
                . "    public function testTyped(): void { \$store = new Store(); self::assertSame(3, \$store->findByName() + \$store->incoming()); }\n"
                . "    public function testUntyped(): void { \$this->check(\$this->make()); }\n"
                . "    private function check(\$any): void { self::assertSame(6, \$any->findByName() + \$any->incoming() + \$any->orphan()); }\n"
                . "    private function make(): object { return new Store(); }\n}\n",
        ];
        foreach ($files as $relative => $contents) {
            file_put_contents($root . '/' . $relative, $contents);
        }

        try {
            $pdo = $this->freshTestDatabase();
            $projectId = (new ProjectScanService($pdo, self::repositoryRoot(), [$root]))->scan($root)->projectId;
            $data = ArchitectureQueryService::forDatabase($pdo)->services()->healthQueries->architectureHealth($projectId, limit: 100, includeUntypedReceiver: true)->data;
        } finally {
            $this->removeTempTree($root);
        }

        $byName = [];
        foreach ($data['dead_code_candidates'] as $candidate) {
            $byName[$candidate['component']['display_name']] = [$candidate['reachability'], $candidate['confidence'], $candidate['reason_code']];
        }
        self::assertSame(['test_only', 'probable', 'test_only'], $byName['findByName'] ?? null);
        self::assertSame(['test_only', 'possible', 'untyped_receiver'], $byName['incoming'] ?? null);
        self::assertSame(['unreferenced', 'possible', 'untyped_receiver'], $byName['orphan'] ?? null);
    }
}
