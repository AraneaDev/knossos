<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use InvalidArgumentException;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\ConfigCommand;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Tests\Phpunit\KnossosTestCase;
use Knossos\Tests\Phpunit\Support\Scratch;
use PHPUnit\Framework\Attributes\Group;

/** `knossos config`: the listing, a change previewed and made, and what a refusal looks like to a person and to the pane. */
#[Group('cli')]
final class ConfigCommandTest extends KnossosTestCase
{
    private string $root;
    private string|false $savedRoots;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = self::scratchPath('knossos-config-cli');
        mkdir($this->root . '/src', 0o755, true);
        file_put_contents($this->root . '/knossos.json', "{\n  \"version\": 1,\n  \"ignores\": [\"dist\"]\n}\n");
        $this->savedRoots = getenv('KNOSSOS_ALLOWED_ROOTS');
        putenv('KNOSSOS_ALLOWED_ROOTS=' . $this->root);
    }

    protected function tearDown(): void
    {
        putenv($this->savedRoots === false ? 'KNOSSOS_ALLOWED_ROOTS' : 'KNOSSOS_ALLOWED_ROOTS=' . $this->savedRoots);
        Scratch::remove($this->root);
        parent::tearDown();
    }

    private function invoke(string ...$arguments): string
    {
        [$positionals, $options] = (new CliOptionParser())->parse(array_values($arguments));
        $context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory(self::repositoryRoot()), $this->root . '/graph.sqlite');
        ob_start();
        try {
            self::assertSame(0, (new ConfigCommand())->run('config', $positionals, $options, $context));
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }

    public function testItListsEverySetting(): void
    {
        self::assertTrue((new ConfigCommand())->supports('config'));
        $listing = $this->invoke($this->root);

        self::assertStringContainsString("Settings in {$this->root}/knossos.json", $listing);
        self::assertStringContainsString('god_class_limits.lines                     500 (default)', $listing);
        self::assertStringContainsString("ignores                                    1\n", $listing);
        self::assertStringContainsString('0  dist', $listing);
    }

    public function testItFindsTheProjectAboveTheWorkingDirectory(): void
    {
        $here = (string) getcwd();
        chdir($this->root . '/src');
        try {
            self::assertStringContainsString("Settings in {$this->root}/knossos.json", $this->invoke());
        } finally {
            chdir($here);
        }
    }

    public function testAChangeIsShownFirstAndMadeWithExecute(): void
    {
        $before = file_get_contents($this->root . '/knossos.json');
        $shown = $this->invoke($this->root, '--set=ignores.+', '--value=out');
        self::assertStringContainsString('Would change ignores.+', $shown);
        self::assertStringContainsString('less strict', $shown);
        self::assertStringContainsString('from the next scan', $shown);
        self::assertStringContainsString('--execute', $shown);
        self::assertSame($before, file_get_contents($this->root . '/knossos.json'));

        self::assertStringContainsString('Changed ignores.+', $this->invoke($this->root, '--set=ignores.+', '--value=out', '--execute'));
        self::assertStringContainsString('"ignores": ["dist", "out"]', (string) file_get_contents($this->root . '/knossos.json'));
        self::assertStringContainsString('nothing to change', $this->invoke($this->root, '--set=ignores.1', '--value=out', '--execute'));
        $this->invoke($this->root, '--unset=ignores.1', '--execute');
        self::assertSame($before, file_get_contents($this->root . '/knossos.json'));
    }

    public function testThePaneGetsARefusalAsAnAnswer(): void
    {
        $refused = json_decode($this->invoke($this->root, '--set=limits.max_files', '--value=0', '--execute', '--json'), true);
        self::assertSame(['status' => 'refused', 'reason' => 'max_files must be between 1 and 100000.'], $refused);

        file_put_contents($this->root . '/knossos.json', '{"version": 1, "nope": 1}');
        self::assertSame('refused', json_decode($this->invoke($this->root, '--json'), true)['status']);
        self::assertSame('refused', json_decode($this->invoke(dirname($this->root), '--json'), true)['status']);
    }

    public function testAPersonGetsItAsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max_files must be between 1 and 100000.');
        $this->invoke($this->root, '--set=limits.max_files', '--value=0');
    }

    public function testAKeyNeedsItsValue(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Usage');
        $this->invoke($this->root, '--set=limits.max_files');
    }
}
