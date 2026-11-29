<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Install;

use Knossos\Runtime\DoctorService;
use Knossos\Tests\Phpunit\KnossosTestCase;

/**
 * install.sh asks a host's PHP for the extensions doctor checks, and no others.
 *
 * Native mode is chosen only on a host that would pass `knossos doctor`, so
 * the extension list in the installer's probe must be DoctorService's list.
 * One that drifts either chooses native mode on a host doctor then fails, or
 * turns a working host away.
 */
final class InstallDetectionTest extends KnossosTestCase
{
    public function testTheInstallerProbesExactlyTheExtensionsDoctorChecks(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/install.sh');

        self::assertSame(1, preg_match('/foreach \(\[([^\]]*)\] as \$e\) \{ if \(!extension_loaded\(\$e\)\)/', $script, $match), 'install.sh has no extension probe');
        preg_match_all('/"([a-z_]+)"/', $match[1], $names);

        self::assertSame(DoctorService::REQUIRED_EXTENSIONS, $names[1]);
    }

    public function testTheInstallerReadsOnlyItsMarkedAnswerAndSendsPhpWarningsToStderr(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/install.sh');

        self::assertStringContainsString("php -d display_errors=stderr -d display_startup_errors=0 -r '\$missing = []; foreach", $script);
        self::assertStringContainsString("sed -n 's/^KNOSSOS-MISSING-EXTENSIONS://p'", $script);
    }

    /**
     * ext-ffi can be loaded and still refuse FFI::cdef (ffi.enable=false), and
     * then every file read starts a process: the probe names that case apart
     * from a missing extension, and the installer says which setting fixes it.
     */
    public function testTheInstallerNamesAnFfiThatRefusesCdef(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/install.sh');
        self::assertSame(1, preg_match("/probe=\\$\\(php -d display_errors=stderr -d display_startup_errors=0 -r '([^']*)'/", $script, $match), 'install.sh has no extension probe');
        self::assertStringContainsString('ffi.enable=true', $script);

        $refused = $this->runProbe($match[1], '0');
        if (preg_match('/^KNOSSOS-MISSING-EXTENSIONS:.*\bffi\b/m', $refused) === 1) {
            self::markTestSkipped('ext-ffi cannot be loaded in this PHP.');
        }
        self::assertStringContainsString("KNOSSOS-FFI-REFUSED:1\n", $refused);
        self::assertStringNotContainsString('KNOSSOS-FFI-REFUSED', $this->runProbe($match[1], '1'));
    }

    /** The probe's output under a PHP with only ext-ffi loaded and ffi.enable set as given. */
    private function runProbe(string $program, string $ffiEnable): string
    {
        $command = [PHP_BINARY, '-n', '-d', 'extension=ffi', '-d', 'ffi.enable=' . $ffiEnable, '-d', 'display_errors=stderr', '-d', 'display_startup_errors=0', '-r', $program];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        return $output;
    }
}
