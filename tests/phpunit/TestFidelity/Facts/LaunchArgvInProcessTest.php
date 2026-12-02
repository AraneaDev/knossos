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
        // A method of the class given the one literal is the launch's helper.
        $guard = $suffix + ['helper' => 'php:method:App\\Launches::guard'];
        $plain = ['speculative' => true];
        assertSame([
            'guarded' => [['a.php', $guard]],
            'ruby' => [['job.rb', $guard]],
            'function' => [['js/w.js', $suffix]],
            'wrapped' => [['lint.php', $guard]],
            'unwrapped' => [['plain.php', $plain]],
            'prefixedCall' => [['c.php', $guard]],
            'program' => [['target/release/tool', $plain]],
            'env' => [['tools/x.php', $plain]],
            'chain' => [['tools/y.php', $plain]],
            'timeoutOnly' => [['js/t.js', $plain]],
            'shell' => [['tools/run.sh', $plain]],
            'shellHelper' => [['s.sh', $guard]],
            'prepended' => [['tools/x.php', $plain], ['tools/pre.php', $plain]],
            'prependedLiteral' => [['tools/x.php', $plain], ['tools/lit.php', $plain]],
            'inline' => [['tools/run.php', $plain], ['tools/pre2.php', $plain]],
            'otherIni' => [['tools/x.php', $plain]],
            'iniNotPrepend' => [['tools/x.php', $plain]],
            'debug' => [['tools/debug.rb', $plain]],
            'spread' => [['tools/after.php', $plain]],
        ], $launched);
    }

    /**
     * A path helper that joins its one parameter below a literal directory
     * (`$root . '/tools' . '/' . $relative`, or either branch of a ternary
     * whose other branch is a root read at run time) records that directory on
     * its method node, and a launch through a method of the class marks the
     * helper, a bare name included. Any other helper shape records nothing.
     */
    public function testAPathHelperRecordsItsDirectoryAndALaunchNamesItsHelper(): void
    {
        $helpers = [
            'tool' => "\$t = getenv('T');\n        return (is_string(\$t) ? rtrim(\$t, '/') : self::root() . '/tools') . '/' . \$p;",
            'lib' => "return __DIR__ . '/tools/lib/' . \$p;",
            'short' => "return (getenv('T') ?: __DIR__ . '/bin') . '/' . \$p;",
            'same' => "return (\$x ? \$a . '/w' : \$b . '/w') . '/' . \$p;",
            // Silent: two directories, a parent step, no root, a second return, another value last.
            'two' => "return (\$x ? \$a . '/w' : \$b . '/v') . '/' . \$p;",
            'parent' => "return __DIR__ . '/../tools/' . \$p;",
            'rootless' => "return 'tools/' . \$p;",
            'returns' => "if (\$p === '') {\n            return '';\n        }\n        return __DIR__ . '/tools/' . \$p;",
            'other' => "return __DIR__ . '/tools/' . \$q;",
            'unjoined' => 'return $p;',
            'nothing' => 'echo $p;',
        ];
        $body = '';
        foreach ($helpers as $name => $code) {
            $body .= "    protected static function {$name}(string \$p): string\n    {\n        {$code}\n    }\n";
        }
        $scan = $this->scan('src/Helpers.php', <<<PHP
            <?php
            namespace App;

            abstract class Helpers
            {
            {$body}    protected static function pair(string \$a, string \$p): string { return __DIR__ . '/tools/' . \$p; }
                public function script(): array { return [PHP_BINARY, self::tool('x.php')]; }
                public function bare(\$root): array { return ['sh', '-c', 'exec sh "\$2"', 'sh', \$root, static::tool('coverage'), self::lib('y.sh')]; }
                public function bareFirst(): array { return ['php', \$this->tool('quiet'), 'tools/z.php']; }
                public function paired(): array { return [PHP_BINARY, self::pair('a', 'p.php'), self::pair('a', 'bare')]; }
                public function named(): array { return [PHP_BINARY, self::lib(p: 'n.php')]; }
                public function fromFunction(): array { return [PHP_BINARY, helper('bare')]; }
            }
            PHP);

        $prefixes = [];
        foreach ($scan['nodes'] as $node) {
            $attributes = (array) $node['attributes'];
            if ($node['kind'] === 'method' && isset($attributes['path_prefix'])) {
                $prefixes[$node['display_name']] = $attributes['path_prefix'];
            }
        }
        assertSame(['tool' => 'tools/', 'lib' => 'tools/lib/', 'short' => 'bin/', 'same' => 'w/'], $prefixes);

        $launched = [];
        foreach ($scan['edges'] as $edge) {
            if ($edge['kind'] === 'launches') {
                $source = substr($edge['source'], (int) strrpos($edge['source'], '::') + 2);
                $launched[$source][] = [substr($edge['target'], strlen('php:launched_file:')), (array) $edge['attributes']];
            }
        }
        $through = static fn(string $helper, bool $bare = false): array => ['speculative' => true, 'suffix' => true, 'helper' => 'php:method:App\\Helpers::' . $helper] + ($bare ? ['bare' => true] : []);
        assertSame([
            'script' => [['x.php', $through('tool')]],
            'bare' => [['coverage', $through('tool', true)], ['y.sh', $through('lib')]],
            'bareFirst' => [['quiet', $through('tool', true)], ['tools/z.php', ['speculative' => true]]],
            'paired' => [['p.php', ['speculative' => true, 'suffix' => true]]],
            'named' => [['n.php', ['speculative' => true, 'suffix' => true]]],
        ], $launched);

        // Outside a class no helper is named, so a bare name is dropped and a script kept by its tail.
        $scan = $this->scan('src/run.php', "<?php\nfunction run(\$root): array { return ['sh', '-c', 'x', 'sh', \$root, self::tool('coverage'), self::tool('x.php')]; }\n");
        $edges = array_map(static fn(array $edge): array => [$edge['target'], (array) $edge['attributes']], array_values(array_filter($scan['edges'], static fn(array $edge): bool => $edge['kind'] === 'launches')));
        assertSame([['php:launched_file:x.php', ['speculative' => true, 'suffix' => true]]], $edges);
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
