<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Install;

use Knossos\Tests\Phpunit\KnossosTestCase;

/** Exercise only disposable accounts, including the verifier's failure paths. */
final class ClientRepairTest extends KnossosTestCase
{
    private string $home;
    private string $path;
    private string $original;
    private const OLD = '/missing PRIVATE/tools/mcp-serve';

    protected function setUp(): void
    {
        $this->home = self::scratchDirectory();
        $this->path = $this->home . '/.claude.json';
        $this->original = json_encode([
            'token' => 'PRIVATE',
            'mcpServers' => ['knossos' => ['command' => self::OLD, 'env' => [
                'KNOSSOS_DATA_DIR' => $this->home . '/PRIVATE',
                'KNOSSOS_ROOTS_FILE' => $this->home . '/PRIVATE.json',
            ]]],
        ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        file_put_contents($this->path, $this->original);
        chmod($this->path, 0640);
    }

    public function testPreviewIsPureAndExecutionIsReversible(): void
    {
        $before = scandir($this->home);
        $preview = $this->repair('claude', false);
        self::assertSame('preview', $preview['status']);
        self::assertSame('mcpServers.knossos.command', $preview['field']);
        self::assertSame($this->original, file_get_contents($this->path));
        self::assertSame($before, scandir($this->home));
        $result = $this->repair('claude');
        self::assertSame('applied', $result['status']);
        self::assertSame('unverified', $result['live_connection']);
        self::assertStringContainsString('Restart', $result['next']);
        $backup = $this->home . '/' . $result['backup'];
        self::assertSame(0600, fileperms($backup) & 0777);
        self::assertSame(0640, fileperms($this->path) & 0777);
        self::assertSame($this->original, file_get_contents($backup));
        self::assertSame(str_replace(self::OLD, self::repositoryRoot() . '/tools/mcp-serve', $this->original), file_get_contents($this->path));
        $after = scandir($this->home);
        self::assertSame('unchanged', $this->repair('claude')['status']);
        self::assertSame($after, scandir($this->home));
    }

    public function testCodexPreservesCommentsAndOtherTables(): void
    {
        mkdir($this->home . '/.codex', 0700);
        $file = $this->home . '/.codex/config.toml';
        $toml = "# PRIVATE\r\n[mcp_servers.other]\ncommand='other'\n[mcp_servers.knossos]\ncommand = \"" . self::OLD . "\" # PRIVATE\n"
            . "[mcp_servers.knossos.env]\nKNOSSOS_DATA_DIR='$this->home'\nKNOSSOS_ROOTS_FILE='$this->home/PRIVATE'\n";
        file_put_contents($file, $toml);
        chmod($file, 0600);
        self::assertSame('applied', $this->repair('codex')['status']);
        self::assertSame(str_replace(self::OLD, self::repositoryRoot() . '/tools/mcp-serve', $toml), file_get_contents($file));
        self::assertSame($this->original, file_get_contents($this->path));
    }

    public function testRefusesUncertainOwnershipAndUnsupportedFormats(): void
    {
        foreach ([
            str_replace('"token": "PRIVATE"', '"token": "' . self::OLD . '"', $this->original),
            '{PRIVATE', str_replace(self::OLD, '/custom PRIVATE', $this->original),
            str_replace('KNOSSOS_DATA_DIR', 'OTHER', $this->original),
            '{"mcpServers":{"knossos":{"command":"' . self::OLD . '"}}}',
            '{"mcpServers":{"knossos":{"url":"https://PRIVATE"}}}',
        ] as $input) {
            file_put_contents($this->path, $input);
            self::assertSame('manual', $this->repair('claude', true, 1)['status']);
            self::assertSame($input, file_get_contents($this->path));
        }
    }

    public function testRejectsSharedProfileBeforeBackup(): void
    {
        foreach ([0660, 0602] as $mode) {
            chmod($this->path, $mode);
            $this->assertNoRepair();
        }
    }

    public function testRejectsSharedParentBeforeBackup(): void
    {
        try {
            foreach ([0770, 0702] as $mode) {
                chmod($this->home, $mode);
                $this->assertNoRepair();
            }
        } finally {
            chmod($this->home, 0700);
        }
    }

    private function assertNoRepair(): void
    {
        $before = scandir($this->home);
        self::assertSame('manual', $this->repair('claude', true, 1)['status']);
        self::assertSame($before, scandir($this->home));
        self::assertSame($this->original, file_get_contents($this->path));
    }

    public function testRejectsInterruptedReadsAndMetadataChangesOnTheSameInode(): void
    {
        // Intercept the snapshot read in a separate process to avoid timing races.
        $fixture = <<<'PHP'
            namespace Knossos\Install;
            function stream_get_contents($stream, $limit) {
                $bytes = \stream_get_contents($stream, $limit);
                if (getenv('CASE_NAME') === 'short') {
                    return substr($bytes, 0, -1);
                }
                $path = getenv('HOME') . '/.claude.json';
                if (getenv('CASE_NAME') === 'mode') {
                    chmod($path, 0600);
                    return $bytes;
                }
                $writer = fopen($path, 'r+');
                fwrite($writer, ' ');
                fclose($writer);
                touch($path, 1000000000);
                return $bytes;
            }
            require $argv[1];
            echo (new ClientRepair($argv[2]))->run('claude')['status'];
            PHP;
        foreach (['edit', 'short', 'mode'] as $case) {
            file_put_contents($this->path, $this->original . "\n");
            [$code, $status] = $this->runFixtureCommandOutput([
                'env', '-i', 'HOME=' . $this->home, 'PATH=' . getenv('PATH'), 'CASE_NAME=' . $case,
                PHP_BINARY, '-r', $fixture, self::repositoryRoot() . '/vendor/autoload.php', self::repositoryRoot(),
            ]);
            self::assertSame(0, $code);
            self::assertSame('manual', $status, $case);
        }
    }

    public function testAnotherWriterBlocksRepairBeforeBackup(): void
    {
        $lock = fopen($this->home, 'r');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $before = scandir($this->home);
            self::assertSame('conflict', $this->repair('claude', true, 1)['status']);
            self::assertSame($before, scandir($this->home));
            self::assertSame($this->original, file_get_contents($this->path));
        } finally {
            fclose($lock);
        }
    }

    public function testRejectsReadOnlySettingsAndSymlink(): void
    {
        chmod($this->path, 0400);
        self::assertSame('manual', $this->repair('claude', true, 1)['status']);
        chmod($this->path, 0600);
        rename($this->path, $this->home . '/target');
        symlink($this->home . '/target', $this->path);
        self::assertSame('manual', $this->repair('claude', true, 1)['status']);
        self::assertTrue(is_link($this->path));
        self::assertSame($this->original, file_get_contents($this->path));
    }

    public function testFailedVerificationRestoresUnlessAnotherWriterIntervened(): void
    {
        mkdir($this->home . '/tools');
        $script = $this->home . '/tools/mcp-serve';
        file_put_contents($script, "#!/bin/sh\nexit 1\n");
        chmod($script, 0700);
        self::assertSame('restored', $this->fixtureRepair());
        self::assertSame($this->original, file_get_contents($this->path));
        self::assertSame(0640, fileperms($this->path) & 0777);
        file_put_contents($script, "#!/bin/sh\necho concurrent > '$this->path'\nexit 1\n");
        self::assertSame('conflict', $this->fixtureRepair());
        self::assertSame("concurrent\n", file_get_contents($this->path));
    }

    /** Substitute a failing checkout launcher without touching the actual checkout. */
    private function fixtureRepair(): string
    {
        [$code, $status] = $this->runFixtureCommandOutput([
            'env', '-i', 'HOME=' . $this->home, 'PATH=' . getenv('PATH'), PHP_BINARY, '-r',
            'require $argv[1]; echo (new Knossos\Install\ClientRepair($argv[2]))->run("claude", true)["status"];',
            self::repositoryRoot() . '/vendor/autoload.php', $this->home,
        ]);
        self::assertSame(0, $code);
        return trim($status);
    }

    /**
     * @phpstan-impure Runs the CLI on the current fixture.
     * @return array<string,string>
     */
    private function repair(string $client, bool $execute = true, int $exit = 0): array
    {
        [$code, $stdout, $stderr] = $this->runFixtureCommandOutput([
            'env', '-i', 'HOME=' . $this->home, 'PATH=' . getenv('PATH'), PHP_BINARY,
            self::repositoryRoot() . '/bin/knossos', 'repair-client', $client, '--json', ...($execute ? ['--execute'] : []),
        ]);
        self::assertStringNotContainsString('PRIVATE', $stdout . $stderr);
        self::assertSame($exit, $code, $stderr . $stdout);
        self::assertSame('', $stderr);
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
    }
}
