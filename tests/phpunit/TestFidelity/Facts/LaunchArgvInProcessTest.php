<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\TestFidelity\Facts;

use Knossos\Tests\Phpunit\KnossosTestCase;

use function PHPUnit\Framework\assertSame;

use PHPUnit\Framework\Attributes\Group;

/**
 * The PHP scanner reads an argv the code builds as the files it launches. This drives
 * the scanner in-process, so the coverage run measures each launch form: each method of
 * the scanned class builds one argv, and the `launches` edges it gives are asserted by
 * target and `suffix` attribute.
 */
#[Group('php-scanner')]
final class LaunchArgvInProcessTest extends KnossosTestCase
{
    public function testEachLaunchFormGivesItsEdges(): void
    {
        $methods = [
            // A helper call after PHP_BINARY or an interpreter: known by its tail only.
            'guarded' => "[PHP_BINARY, self::guard('a.php'), '--check']",
            'ruby' => "['ruby', static::guard('job.rb')]",
            'function' => "['node', tool_path('js/w.js')]",
            // One level of wrapper: a method that only returns a helper call.
            'wrapped' => '[PHP_BINARY, $this->tool()]',
            'unwrapped' => '[PHP_BINARY, $this->plain()]',
            'unknownWrapper' => '[PHP_BINARY, $this->missing()]',
            // A call in first place: nothing without a prefix, a launch behind one.
            'headed' => "[self::guard('c.php'), 'x']",
            'prefixedCall' => "['env', self::guard('c.php')]",
            'program' => "[\$root . '/target/release/tool', '--go']",
            'bareProgram' => "['tools/tool', 'x']",
            // Prefixes, with options, NAME=value and a timeout duration.
            'env' => "['env', '-i', 'A=1', 'B=2', PHP_BINARY, 'tools/x.php']",
            'chain' => "['nice', '-n5', 'timeout', '--foreground', '30', 'exec', 'nohup', 'php', 'tools/y.php']",
            'timeoutOnly' => "['timeout', '10', 'node', 'js/t.js']",
            // sh -c SCRIPT NAME ARGS.
            'shell' => "['sh', '-c', 'exec sh \"\$1\"', 'sh', 'tools/run.sh']",
            'shellHelper' => "['bash', '-c', 'x', 'bash', '--flag', self::guard('s.sh')]",
            'shellNone' => "['sh', '-c', 'echo hi']",
            // auto_prepend_file, both spellings, and -d for another interpreter.
            'prepended' => "[PHP_BINARY, '-d', 'auto_prepend_file=' . \$root . '/tools/pre.php', 'tools/x.php']",
            'prependedLiteral' => "[PHP_BINARY, '-d', 'auto_prepend_file=tools/lit.php', 'tools/x.php']",
            'inline' => "[PHP_BINARY, '-dauto_prepend_file=' . \$root . '/tools/pre2.php', 'tools/run.php']",
            'otherIni' => "[PHP_BINARY, '-d', 'memory_limit=1G', '-d', \$ini, 'tools/x.php']",
            'iniNotPrepend' => "[PHP_BINARY, '-d', 'auto_prepend_file=' . \$root . '/tools/pre3.php' . \$x, 'tools/x.php']",
            'iniDangling' => "[PHP_BINARY, '-d']",
            'debug' => "['ruby', '-d', 'tools/debug.rb']",
            // The silent cases.
            'envAlone' => "['env']",
            'dynamic' => '[PHP_BINARY, self::guard($name)]',
            'firstClass' => '[PHP_BINARY, self::guard(...)]',
            'otherClass' => "[PHP_BINARY, Other::guard('o.php')]",
            'spread' => "[PHP_BINARY, ...\$args, 'tools/after.php']",
            'spreadFirst' => "[...\$args, 'tools/z.php']",
            'keyed' => "['k' => 'tools/x.php']",
            'empty' => '[]',
            'notPath' => "[PHP_BINARY, 'plain', 'a b.php']",
        ];
        $body = '';
        foreach ($methods as $name => $argv) {
            $body .= "    public function {$name}(\$root = '', \$name = '', \$args = [], \$ini = '', \$x = ''): array { return {$argv}; }\n";
        }
        $scan = $this->scan('src/Launches.php', <<<PHP
            <?php
            namespace App;

            abstract class Launches
            {
                protected static function guard(string \$relative): string { return \$relative; }
            {$body}    private function tool(): string { return self::guard('lint.php'); }
                private function plain(): string { return 'plain.php'; }
            }
            PHP);

        $launched = [];
        foreach ($scan['edges'] as $edge) {
            if ($edge['kind'] === 'launches') {
                $source = substr($edge['source'], (int) strrpos($edge['source'], '::') + 2);
                $launched[$source][] = [substr($edge['target'], strlen('php:launched_file:')), (array) $edge['attributes']];
            }
        }
        $suffix = ['speculative' => true, 'suffix' => true];
        $plain = ['speculative' => true];
        assertSame([
            'guarded' => [['a.php', $suffix]],
            'ruby' => [['job.rb', $suffix]],
            'function' => [['js/w.js', $suffix]],
            'wrapped' => [['lint.php', $suffix]],
            'unwrapped' => [['plain.php', $plain]],
            'prefixedCall' => [['c.php', $suffix]],
            'program' => [['target/release/tool', $plain]],
            'env' => [['tools/x.php', $plain]],
            'chain' => [['tools/y.php', $plain]],
            'timeoutOnly' => [['js/t.js', $plain]],
            'shell' => [['tools/run.sh', $plain]],
            'shellHelper' => [['s.sh', $suffix]],
            'prepended' => [['tools/x.php', $plain], ['tools/pre.php', $plain]],
            'prependedLiteral' => [['tools/x.php', $plain], ['tools/lit.php', $plain]],
            'inline' => [['tools/run.php', $plain], ['tools/pre2.php', $plain]],
            'otherIni' => [['tools/x.php', $plain]],
            'iniNotPrepend' => [['tools/x.php', $plain]],
            'debug' => [['tools/debug.rb', $plain]],
            'spread' => [['tools/after.php', $plain]],
        ], $launched);
    }

    /** @return array{nodes: list<array<string, mixed>>, edges: list<array<string, mixed>>} */
    private function scan(string $relativePath, string $source): array
    {
        require_once self::repositoryRoot() . '/workers/php/vendor/autoload.php';
        $root = self::scratchPath('knossos-stale-php-launch-argv');
        mkdir(dirname($root . '/' . $relativePath), 0777, true);
        file_put_contents($root . '/' . $relativePath, $source);
        try {
            $contribution = (new \KnossosPhpScanner\PhpScanner())->scan($root, $root . '/' . $relativePath, $relativePath);
        } finally {
            $this->removeTempTree($root);
        }

        return ['nodes' => $contribution['nodes'], 'edges' => $contribution['edges']];
    }
}
