<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Runtime;

use Knossos\Runtime\ClientDiagnostics;
use Knossos\Runtime\ClientRegistration;
use Knossos\Runtime\Version;
use Knossos\Tests\Phpunit\KnossosTestCase;

final class ClientDiagnosticsTest extends KnossosTestCase
{
    private string $home;
    private const SECRET = 'NEVER_PRINT_OR_EXECUTE';

    protected function setUp(): void
    {
        $this->home = self::scratchDirectory();
        mkdir($this->home . '/.codex');
    }

    public function testStalePathAndVersionSkew(): void
    {
        $launcher = $this->home . '/tools/mcp-serve';
        $this->claude($launcher);
        file_put_contents($this->home . '/.codex/config.toml', '[invalid ' . self::SECRET);
        $clients = $this->doctor(1);
        self::assertSame('malformed', $clients['codex']['kind']);
        self::assertSame('stale', $clients['claude']['kind']);
        self::assertSame('missing', $clients['claude']['launcher']);
        self::assertSame('different', $clients['claude']['roots']);
        self::assertSame('different', $clients['claude']['data']);
        self::assertSame('skipped', $clients['claude']['handshake']);

        mkdir(dirname($launcher));
        file_put_contents($launcher, "#!/bin/sh\nexec sleep 10\n");
        $unusable = $this->doctor(1)['claude'];
        self::assertSame('not_executable', $unusable['launcher']);
        self::assertSame('launcher_denied', $unusable['permissions']);
        self::assertSame('skipped', $unusable['handshake']);
        self::assertSame('error', $this->trustedFixture(100)['status']);
        chmod($launcher, 0700);
        self::assertSame('timeout', $this->trustedFixture(100)['handshake']);
        file_put_contents($launcher, <<<'SH'
            #!/bin/sh
            read -r line
            echo '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-11-25","serverInfo":{"name":"knossos","version":"0.1.0"}}}'
            read -r line
            read -r line
            echo '{"jsonrpc":"2.0","id":2,"result":{"structuredContent":{"data":{"name":"knossos","version":"0.1.0"}}}}'
            SH);
        $skew = $this->trustedFixture(3000);
        self::assertSame('0.1.0', $skew['server_version']);
        self::assertSame('mismatch', $skew['version_agreement']);
        self::assertSame('error', $skew['status']);
        file_put_contents($launcher, "#!/bin/sh\nread -r line\necho NEVER_PRINT_OR_EXECUTE >&2\necho NEVER_PRINT_OR_EXECUTE\n");
        $failed = $this->trustedFixture(3000);
        self::assertSame('failed', $failed['handshake']);
        self::assertStringNotContainsString(self::SECRET, json_encode($failed, JSON_THROW_ON_ERROR));
    }

    public function testIsolatedHandshakeLeavesTheConfiguredGraphAndSettingsAlone(): void
    {
        $launcher = self::repositoryRoot() . '/tools/mcp-serve';
        $home = $this->home;
        file_put_contents($home . '/.codex/config.toml', <<<TOML
            [mcp_servers.other]
            command = "NEVER_PRINT_OR_EXECUTE"
            [mcp_servers.knossos]
            command = "$launcher"
            [mcp_servers.knossos.env]
            KNOSSOS_DATA_DIR = "$home"
            KNOSSOS_ROOTS_FILE = "$home/roots.json"
            TOML);
        file_put_contents($home . '/roots.json', '{"roots":[]}');
        $clients = $this->doctor(0);
        self::assertSame('absent', $clients['claude']['kind']);
        $local = $clients['codex'];
        self::assertSame('local', $local['kind']);
        self::assertSame('executable', $local['launcher']);
        self::assertSame('isolated_ok', $local['handshake']);
        self::assertSame('unverified', $local['live_connection']);
        self::assertSame(Version::CURRENT, $local['server_version']);
        self::assertSame('match', $local['version_agreement']);
        self::assertSame('aligned', $local['roots']);
        self::assertSame('aligned', $local['data']);
    }

    public function testDatabaseInTheSameDirectoryWithADifferentFilenameIsNotAligned(): void
    {
        $this->configuredGraph($this->home);
        $client = $this->doctor(1, [], ['--db=' . $this->home . '/other.sqlite'])['claude'];
        self::assertSame('different', $client['data']);
        self::assertSame('aligned', $client['roots']);
        self::assertSame('error', $client['status']);
    }

    public function testGraphMustBeAReadableWritableRegularFile(): void
    {
        $this->configuredGraph($this->home);
        $graph = $this->home . '/knossos.sqlite';
        mkdir($graph);
        $client = $this->doctor(1)['claude'];
        self::assertSame('database_denied', $client['permissions']);
        self::assertSame('isolated_ok', $client['handshake']);
        self::assertSame([], array_diff(scandir($graph) ?: [], ['.', '..']));
        rmdir($graph);
        file_put_contents($graph, self::SECRET);
        chmod($graph, 0400);
        if (!is_writable($graph)) {
            self::assertSame('database_denied', $this->doctor(1)['claude']['permissions']);
        }
    }

    public function testMissingDirectoryRequiresASearchableWritableAncestor(): void
    {
        $parent = self::scratchDirectory();
        $data = $parent . '/missing/data';
        $this->configuredGraph($data);
        chmod($parent, 0400);
        try {
            // A privileged test process can bypass mode bits. A regular file
            // also prevents traversal and exercises the same missing-child case.
            if (is_executable($parent)) {
                rmdir($parent);
                touch($parent);
            }
            $client = $this->doctor(1, ['KNOSSOS_DATA_DIR=' . $data])['claude'];
            self::assertSame('data_denied', $client['permissions']);
            self::assertSame('aligned', $client['data']);
        } finally {
            chmod($parent, 0700);
        }
        self::assertFileDoesNotExist($parent . '/missing');
    }

    private function configuredGraph(string $data): void
    {
        $this->claude(self::repositoryRoot() . '/tools/mcp-serve', [
            'KNOSSOS_DATA_DIR' => $data, 'KNOSSOS_ROOTS_FILE' => $data . '/roots.json',
        ]);
    }

    public function testDataAndRootsPermissionsAreCheckedIndependentlyOfTheIsolatedProbe(): void
    {
        $command = self::repositoryRoot() . '/bin/knossos';
        $home = $this->home;
        $settings = $home . '/.codex/config.toml';
        foreach (['roots_denied' => $home, 'data_denied' => $settings] as $expected => $data) {
            file_put_contents($settings, <<<TOML
                [mcp_servers.knossos]
                command = "$command"
                args = ["serve"]
                env = { KNOSSOS_DATA_DIR = "$data", KNOSSOS_ROOTS_FILE = "$home" }
                TOML);
            $registration = ClientRegistration::parse('codex', (string) file_get_contents($settings), self::repositoryRoot());
            $report = (new ClientDiagnostics(self::repositoryRoot(), $home . '/knossos.sqlite'))->inspect($registration);
            self::assertSame('isolated_ok', $report['handshake']);
            self::assertSame($expected, $report['permissions']);
            self::assertSame('error', $report['status']);
            self::assertFileDoesNotExist($home . '/knossos.sqlite');
        }
    }

    public function testAnAlternateClaudeProfileNeverFallsBackToDefaultSettings(): void
    {
        $this->claude($this->home . '/tools/mcp-serve');
        $clients = $this->doctor(0, ['CLAUDE_CONFIG_DIR=' . $this->home . '/other']);
        self::assertSame('unsupported', $clients['claude']['kind']);
        self::assertSame('manual', $clients['claude']['status']);
        self::assertSame('skipped', $clients['claude']['handshake']);
        self::assertSame('absent', $clients['codex']['kind']);
    }

    public function testRefusesAmbiguousAndIndirectRegistrations(): void
    {
        file_put_contents($this->home . '/.claude.json', '{"mcpServers":{}, "mcpServers":{"knossos":{"command":"NEVER_PRINT_OR_EXECUTE"}}}');
        symlink($this->home . '/.claude.json', $this->home . '/.codex/config.toml');
        $clients = $this->doctor(1);
        self::assertSame('malformed', $clients['claude']['kind']);
        self::assertSame('unsupported', $clients['codex']['kind']);
    }

    public function testManualRegistrationsAreNeverRun(): void
    {
        $fake = $this->home . '/tools/mcp-serve';
        mkdir(dirname($fake));
        file_put_contents($fake, "#!/bin/sh\ntouch '{$this->home}/executed'\n");
        chmod($fake, 0700);
        $this->claude($fake);
        file_put_contents($this->home . '/.codex/config.toml', "[mcp_servers.knossos]\nurl = 'https://example.test/NEVER_PRINT_OR_EXECUTE'");
        $clients = $this->doctor(0);
        self::assertSame('custom', $clients['claude']['kind']);
        self::assertSame('remote', $clients['codex']['kind']);
        foreach ($clients as $client) {
            self::assertSame('manual', $client['status']);
            self::assertSame('skipped', $client['handshake']);
        }
        $this->claude(self::repositoryRoot() . '/tools/mcp-serve', ['PATH' => self::SECRET]);
        self::assertSame('custom', $this->doctor(0)['claude']['kind']);
    }

    /** @param array<string,string> $extra */
    private function claude(string $launcher, array $extra = []): void
    {
        $env = $extra + ['KNOSSOS_DATA_DIR' => '/other', 'KNOSSOS_ROOTS_FILE' => '/other/' . self::SECRET];
        file_put_contents($this->home . '/.claude.json', json_encode(['token' => self::SECRET, 'mcpServers' => [
            'knossos' => ['command' => $launcher, 'env' => $env, 'args' => [], 'type' => 'stdio'],
        ]], JSON_THROW_ON_ERROR));
    }

    /** @return array<string,string|null> */
    private function trustedFixture(int $timeout): array
    {
        $registration = ClientRegistration::parse('claude', (string) file_get_contents($this->home . '/.claude.json'), $this->home);
        return (new ClientDiagnostics($this->home, $this->home . '/knossos.sqlite', $timeout))->inspect($registration);
    }

    /**
     * @param list<string> $overrides
     * @param list<string> $options
     * @return array<string,array<string,string|null>>
     */
    private function doctor(int $exit, array $overrides = [], array $options = []): array
    {
        $before = $this->snapshot();
        [$code, $stdout, $stderr] = $this->runFixtureCommandOutput([
            'env', '-i', 'PATH=' . getenv('PATH'), 'HOME=' . $this->home, 'KNOSSOS_DATA_DIR=' . $this->home,
            ...$overrides, PHP_BINARY, self::repositoryRoot() . '/bin/knossos', 'doctor', '--clients', '--json', ...$options,
        ]);
        self::assertSame($before, $this->snapshot());
        self::assertStringNotContainsString(self::SECRET, $stdout . $stderr);
        self::assertSame($exit, $code, $stderr . $stdout);
        self::assertSame('', $stderr);
        return json_decode($stdout, true, flags: JSON_THROW_ON_ERROR)['clients'];
    }

    /** @return array<string,array{int|false,string|false}> */
    private function snapshot(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->home, \FilesystemIterator::SKIP_DOTS)) as $path => $file) {
            $files[$path] = [filemtime($path), hash_file('sha256', $path)];
        }
        return $files;
    }
}
