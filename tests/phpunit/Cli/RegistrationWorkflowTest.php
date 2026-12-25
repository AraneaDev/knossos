<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Cli;

use InvalidArgumentException;
use Knossos\Cli\CliCommandContext;
use Knossos\Cli\CliInputLoader;
use Knossos\Cli\CliOptionParser;
use Knossos\Cli\Command\ClientRepairCommand;
use Knossos\Cli\Command\MaintenanceCommand;
use Knossos\Runtime\ClientDiagnostics;
use Knossos\Runtime\ClientRegistration;
use Knossos\Runtime\RuntimeFactory;
use Knossos\Runtime\Version;
use Knossos\Tests\Phpunit\KnossosTestCase;
use PHPUnit\Framework\Attributes\Group;

/** Exercise both renderers against a private account and a fixed handshake fixture. */
#[Group('cli')]
final class RegistrationWorkflowTest extends KnossosTestCase
{
    private string $home;
    private string $settings;
    private string $launcher;
    private string $original;
    private CliCommandContext $context;
    private array $environment = [];

    protected function setUp(): void
    {
        $this->home = self::scratchDirectory();
        foreach (['HOME' => $this->home, 'CODEX_HOME' => $this->home . '/profile', 'CLAUDE_CONFIG_DIR' => '', 'KNOSSOS_ROOTS_FILE' => $this->home . '/roots.json'] as $name => $value) {
            $this->environment[$name] = getenv($name);
            self::assertTrue(putenv("$name=$value"));
        }
        mkdir($this->home . '/profile', 0700);
        mkdir($this->home . '/tools', 0700);
        $this->settings = $this->home . '/profile/config.toml';
        self::assertSame($this->settings, ClientRegistration::path('codex'));
        self::assertSame($this->home . '/.claude.json', ClientRegistration::path('claude'));
        $this->launcher = $this->home . '/tools/mcp-serve';
        $this->original = <<<TOML
            # confidential
            [mcp_servers.knossos]
            command = '$this->home/old/tools/mcp-serve'
            [mcp_servers.knossos.env]
            KNOSSOS_DATA_DIR = '$this->home'
            KNOSSOS_ROOTS_FILE = '$this->home/roots.json'
            TOML;
        file_put_contents($this->settings, $this->original);
        chmod($this->settings, 0640);
        $this->context = new CliCommandContext(new CliOptionParser(), new CliInputLoader(), new RuntimeFactory($this->home), $this->home . '/knossos.sqlite');
        $this->handshake(Version::CURRENT);
    }

    protected function tearDown(): void
    {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : "$name=$value");
        }
    }

    private function handshake(string $version): void
    {
        file_put_contents($this->launcher, <<<SH
            #!/bin/sh
            read -r init
            echo '{"jsonrpc":"2.0","id":1,"result":{"protocolVersion":"2025-11-25","serverInfo":{"name":"knossos","version":"$version"}}}'
            read -r ready
            read -r info
            echo '{"jsonrpc":"2.0","id":2,"result":{"structuredContent":{"data":{"name":"knossos","version":"$version"}}}}'
            SH);
        chmod($this->launcher, 0700);
    }

    private function report(int $exit, bool $execute = false, bool $doctor = false): string
    {
        ob_start();
        try {
            $code = $doctor
                ? (new MaintenanceCommand())->run('doctor', [], ['clients' => ['']], $this->context)
                : (new ClientRepairCommand())->run('repair-client', ['codex'], $execute ? ['execute' => ['']] : [], $this->context);
            $text = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame($exit, $code, $text);
        self::assertStringNotContainsString($this->home, $text);
        self::assertStringNotContainsString('confidential', $text);
        return $text;
    }

    public function testPreviewAndApplyLeaveAnAuditablePrivateBackup(): void
    {
        self::assertStringContainsString('kind: stale', $this->report(1, doctor: true));
        self::assertStringContainsString('mcp_servers.knossos.command from missing tools/mcp-serve to current tools/mcp-serve', $this->report(0));
        self::assertSame($this->original, file_get_contents($this->settings));
        self::assertSame([], glob($this->settings . '.*'));
        $text = $this->report(0, true);
        self::assertStringContainsString('codex (user) applied', $text);
        $backups = glob($this->settings . '.*');
        self::assertCount(1, $backups);
        self::assertStringContainsString('Backup beside settings file ' . basename($backups[0]), $text);
        self::assertSame(0600, fileperms($backups[0]) & 0777);
        self::assertSame($this->original, file_get_contents($backups[0]));
        self::assertSame(0640, fileperms($this->settings) & 0777);
        self::assertSame(str_replace("'$this->home/old/tools/mcp-serve'", '"' . $this->launcher . '"', $this->original), file_get_contents($this->settings));
        self::assertStringContainsString('version_agreement: match', $this->report(0, doctor: true));
        self::assertStringContainsString('unchanged', $this->report(0, true));
        self::assertSame($backups, glob($this->settings . '.*'));
        self::assertFileDoesNotExist($this->home . '/knossos.sqlite');
    }

    public function testVersionMismatchRestoresOriginalUnlessAnotherWriterIntervenes(): void
    {
        $this->handshake('99999999.0.0');
        self::assertStringContainsString('restored', $this->report(1, true));
        self::assertSame($this->original, file_get_contents($this->settings));
        file_put_contents($this->launcher, "#!/bin/sh\necho concurrent > " . escapeshellarg($this->settings) . "\nexit 1\n");
        self::assertStringContainsString('conflict', $this->report(1, true));
        self::assertSame("concurrent\n", file_get_contents($this->settings));
        $backups = glob($this->settings . '.*.bak');
        self::assertCount(2, $backups);
        foreach ($backups as $backup) {
            self::assertSame($this->original, file_get_contents($backup));
        }
    }

    public function testDeclinesAmbiguousAndUnsafeEditsBeforeCreatingFiles(): void
    {
        $lock = fopen(dirname($this->settings), 'r');
        self::assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            self::assertStringContainsString('conflict', $this->report(1, true));
        } finally {
            fclose($lock);
        }
        chmod($this->settings, 0660);
        self::assertStringContainsString('manual', $this->report(1, true));
        chmod($this->settings, 0600);
        chmod($this->launcher, 0600);
        self::assertStringContainsString('manual', $this->report(1, true));
        chmod($this->launcher, 0700);
        foreach (["# '$this->home/old/tools/mcp-serve'\n", "[invalid\n"] as $prefix) {
            file_put_contents($this->settings, $prefix . $this->original);
            self::assertStringContainsString('manual', $this->report(1, true));
            self::assertSame($prefix . $this->original, file_get_contents($this->settings));
        }
        unlink($this->settings);
        self::assertStringContainsString('manual', $this->report(1, true));
        self::assertSame([], glob($this->settings . '.*'));
    }

    public function testDiagnosticRejectsWrongCheckoutAndInvalidHandshake(): void
    {
        $config = "[mcp_servers.knossos]\ncommand = '$this->launcher'";
        $registration = ClientRegistration::parse('codex', $config, $this->home);
        $db = $this->home . '/knossos.sqlite';
        $other = new ClientDiagnostics($this->home . '/other', $db);
        self::assertSame('failed', $other->inspect($registration)['handshake']);
        $diagnostics = new ClientDiagnostics($this->home, $db);
        $this->handshake('invalid');
        self::assertSame('failed', $diagnostics->inspect($registration)['handshake']);
        file_put_contents($this->launcher, "#!/bin/sh\nread -r init\necho '{\"jsonrpc\":\"2.0\",\"id\":1,\"result\":{}}'\n");
        $reply = (new ClientDiagnostics($this->home, $db))->inspect($registration);
        self::assertSame('failed', $reply['handshake']);
        self::assertNull($reply['server_version']);
        $foreign = ClientRegistration::parse('codex', $config, $this->home . '/other');
        self::assertSame('custom', $foreign->kind);
        self::assertSame('skipped', $diagnostics->inspect($foreign)['handshake']);
    }

    public function testUnsupportedProfilesAndCommandsNeverFallBackToLocalSettings(): void
    {
        putenv('CLAUDE_CONFIG_DIR=' . $this->home . '/other');
        putenv('CODEX_HOME=relative');
        putenv('HOME');
        self::assertNull(RuntimeFactory::homeDatabasePath());
        self::assertSame('unsupported', ClientRegistration::read('claude', $this->home)->kind);
        self::assertSame('unsupported', ClientRegistration::read('codex', $this->home)->kind);
        self::assertNull(ClientRegistration::path('unknown'));
        self::assertSame('unsupported', ClientRegistration::parse('unknown', '', $this->home)->kind);
        self::assertSame('unsupported', ClientRegistration::parse('claude', "\xff", $this->home)->kind);
        foreach (['/custom', '/knossos'] as $suffix) {
            $config = "[mcp_servers.knossos]\ncommand = '$this->home$suffix'";
            self::assertSame('custom', ClientRegistration::parse('codex', $config, $this->home)->kind);
        }
        $this->expectException(InvalidArgumentException::class);
        (new ClientRepairCommand())->run('repair-client', ['codex'], ['execute' => ['false']], $this->context);
    }
}
