<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * The project files an argv the code builds runs: `[PHP_BINARY, ..., $root . '/bin/worker']`,
 * `['node', 'js/worker.js']`, or `[$root . '/target/release/tool', ...]`. Its script (the
 * first path after an interpreter) or its program (a path in first place) is a file the
 * process runs, and so is a file `-d auto_prepend_file=` loads before the script.
 *
 * A leading `env`, `nice`, `timeout`, `exec` or `nohup` runs the command after it, and
 * `sh -c SCRIPT NAME ARGS…` the files its ARGS name. A path a call builds
 * (`self::guardTool('x.php')`) is known only by its tail, the literal the call is given
 * last; a method of the class that only returns such a call is read through, one level.
 * A method called with that one literal is named as the launch's helper, whose directory
 * ({@see directory()}) the core puts before the tail, since the helper may be inherited
 * from another file.
 */
final class LaunchArgv
{
    /** Programs that run the script named after them, by basename: an argv starting with one launches that script. */
    // BEGIN GENERATED worker-constants:launch_interpreters
    private const INTERPRETERS = ['php', 'node', 'nodejs', 'bun', 'deno', 'python', 'python3', 'ruby', 'perl', 'bash', 'sh', 'zsh'];
    // END GENERATED worker-constants:launch_interpreters

    /** Programs that run the command after them, by basename: `env A=1 php x.php` launches what `php x.php` does. */
    // BEGIN GENERATED worker-constants:launch_prefixes
    private const PREFIXES = ['env', 'nice', 'timeout', 'exec', 'nohup'];
    // END GENERATED worker-constants:launch_prefixes

    /** Shells whose `-c SCRIPT NAME ARGS…` runs SCRIPT with ARGS as `$1`, `$2`…. */
    private const SHELLS = ['sh', 'bash'];

    /** The ini setting that names a file PHP runs before the script. */
    private const PREPEND = 'auto_prepend_file=';

    /** @var list<array<string, Expr>> per enclosing class, what each method that is one `return <expr>;` returns, by lower-cased name */
    private array $returns = [];

    /** Index what the methods of a class the traversal enters return, for the wrappers its argvs call. */
    public function enterClass(Stmt\ClassLike $node): void
    {
        $returns = [];
        foreach ($node->getMethods() as $method) {
            $body = $method->stmts ?? [];
            if (count($body) === 1 && $body[0] instanceof Stmt\Return_ && $body[0]->expr !== null) {
                $returns[$method->name->toLowerString()] = $body[0]->expr;
            }
        }
        $this->returns[] = $returns;
    }

    /** Forget the class the traversal leaves. */
    public function leaveClass(): void
    {
        array_pop($this->returns);
    }

    /**
     * The directory a path helper joins its one parameter below, as `tools/`: the method
     * returns, as its one `return` and last statement, `<root> . '/tools' . '/' . $p` or
     * `<root> . '/tools/' . $p`, the root part possibly a ternary one of whose branches
     * ends in the directory, so a stand-in root read at run time does not hide it. A
     * directory must be joined to something and must not step up (`..`).
     */
    public static function directory(Stmt\ClassMethod $method): ?string
    {
        $parameter = count($method->params) === 1 ? $method->params[0] : null;
        $body = $method->stmts ?? [];
        $return = end($body);
        if ($parameter === null || $parameter->variadic || $parameter->byRef || !$return instanceof Stmt\Return_ || count((new NodeFinder())->findInstanceOf($body, Stmt\Return_::class)) !== 1) {
            return null;
        }
        $value = $return->expr;
        if (!$value instanceof Expr\BinaryOp\Concat || !$value->right instanceof Expr\Variable || !$parameter->var instanceof Expr\Variable || $value->right->name !== $parameter->var->name) {
            return null;
        }
        $joint = $value->left instanceof Expr\BinaryOp\Concat ? self::literal($value->left->right) : null;
        if ($joint === null || !str_ends_with($joint, '/')) {
            return null;
        }

        return $joint === '/' ? self::joinedDirectory($value->left->left) : self::directoryLiteral($joint);
    }

    /** The directory a root expression ends in: `<root> . '/tools'`, or the one a ternary's branches agree on. */
    private static function joinedDirectory(Expr $value): ?string
    {
        if ($value instanceof Expr\BinaryOp\Concat) {
            $literal = self::literal($value->right);

            return $literal === null ? null : self::directoryLiteral($literal);
        }
        if (!$value instanceof Expr\Ternary) {
            return null;
        }
        $directories = array_unique(array_filter([self::joinedDirectory($value->if ?? $value->cond), self::joinedDirectory($value->else)]));

        return count($directories) === 1 ? reset($directories) : null;
    }

    /** `/tools` or `/tools/lib/` as `tools/` or `tools/lib/`: a joined literal of plain directory names. */
    private static function directoryLiteral(string $literal): ?string
    {
        $directory = trim($literal, '/') . '/';

        return str_starts_with($literal, '/') && preg_match('#^(?:(?!\.\.?/)[A-Za-z0-9_.-]+/)+$#', $directory) === 1 ? $directory : null;
    }

    /**
     * What the argv launches, the script or program first: each path, whether only its
     * tail is known, the argument after it, when that is known to follow it, the method of
     * the class that built it, and whether it is a bare name that names a file only below
     * that helper's directory. A bare name does not end the search for the script.
     *
     * @return list<array{0: string, 1: bool, 2: ?Expr, 3: ?string, 4: bool}>
     */
    public function launches(Expr\Array_ $array): array
    {
        $values = [];
        // Values that follow a spread: what comes right after the spread is unknown.
        $afterSpread = [];
        $spread = false;
        foreach ($array->items as $item) {
            if ($item === null || $item->key !== null) {
                return [];
            }
            if ($item->unpack) {
                $spread = true;

                continue;
            }
            $afterSpread[count($values)] = $spread;
            $spread = false;
            $values[] = $item->value;
        }
        $start = self::afterPrefixes($values);
        $first = $values[$start] ?? null;
        if ($first === null) {
            return [];
        }
        $word = self::literal($first);
        if ($word !== null && in_array(basename($word), self::SHELLS, true) && self::literal($values[$start + 1] ?? null) === '-c') {
            // SCRIPT and its `$0` name come first; the files are in what follows.
            $launches = [];
            foreach (array_slice($values, $start + 4) as $value) {
                $path = $this->path($value, false);
                if ($path !== null) {
                    $launches[] = [$path[0], $path[1], null, $path[2], $path[3]];
                    if (!$path[3]) {
                        break;
                    }
                }
            }

            return $launches;
        }
        $php = ($first instanceof Expr\ConstFetch && $first->name->toString() === 'PHP_BINARY') || ($word !== null && basename($word) === 'php');
        $interpreter = $php || ($word !== null && in_array(basename($word), self::INTERPRETERS, true));
        if (!$interpreter) {
            // A call in first place builds a path only behind a prefix (`env A=1 self::bin('x')`):
            // at the head of any other array it is just a value, and not a program at all.
            $literal = $start > 0 ? null : self::argvPath($first, true);
            $path = $start > 0 ? $this->path($first, true) : ($literal === null ? null : [$literal, false, null, false]);

            return $path === null ? [] : [[$path[0], $path[1], self::following($values, $afterSpread, $start + 1), $path[2], $path[3]]];
        }
        $launches = [];
        $prepended = [];
        for ($at = $start + 1, $count = count($values); $at < $count; $at++) {
            if ($php && self::literal($values[$at]) === '-d') {
                // PHP's ini setting, never the script; another interpreter's `-d` takes no value.
                $at++;
                $prepended[] = self::prepended($values[$at] ?? null, self::PREPEND);

                continue;
            }
            $prepend = $php ? self::prepended($values[$at], '-d' . self::PREPEND) : null;
            if ($prepend !== null) {
                $prepended[] = $prepend;

                continue;
            }
            $path = $this->path($values[$at], false);
            if ($path !== null) {
                $launches[] = [$path[0], $path[1], self::following($values, $afterSpread, $at + 1), $path[2], $path[3]];
                if (!$path[3]) {
                    break;
                }
            }
        }
        foreach (array_filter($prepended) as $prepend) {
            $launches[] = [$prepend, false, null, null, false];
        }

        return $launches;
    }

    /**
     * Where the command starts once the leading prefixes are skipped: each prefix, then its
     * options and `NAME=value` words, and the duration `timeout` takes.
     *
     * @param list<Expr> $values
     */
    private static function afterPrefixes(array $values): int
    {
        $at = 0;
        while (in_array($prefix = basename(self::literal($values[$at] ?? null) ?? ''), self::PREFIXES, true)) {
            $at++;
            while (preg_match('/^(?:-|[A-Za-z_][A-Za-z0-9_]*=)/', self::leading($values[$at] ?? null) ?? '') === 1) {
                $at++;
            }
            if ($prefix === 'timeout') {
                $at++;
            }
        }

        return $at;
    }

    /**
     * The path a value names and whether only its tail is known: a literal or a concatenation
     * ending in one ({@see argvPath()}), else a call given a path-shaped literal last. A
     * method of this class called with nothing is read through its one `return`, once. A
     * method called with one literal is the helper (third), and through it a bare name
     * (`coverage`) is kept, marked (fourth) as naming a file only below its directory.
     *
     * @return ?array{0: string, 1: bool, 2: ?string, 3: bool}
     */
    private function path(Expr $value, bool $program, bool $unwrap = true): ?array
    {
        $literal = self::argvPath($value, $program);
        if ($literal !== null) {
            return [$literal, false, null, false];
        }
        $call = self::helperCall($value);
        if ($call === null || $call->isFirstClassCallable()) {
            return null;
        }
        $arguments = $call->getArgs();
        $last = end($arguments);
        if ($last !== false) {
            $given = $last->value instanceof Node\Scalar\String_ && !$last->unpack ? $last->value->value : null;
            $helper = $given !== null && count($call->args) === 1 && $last->name === null && $call->name instanceof Node\Identifier && !$call instanceof Expr\FuncCall ? $call->name->toString() : null;
            $tail = $given === null ? null : self::shaped($given);
            if ($tail !== null) {
                return [$tail, true, $helper, false];
            }

            return $helper !== null && preg_match('#^[A-Za-z0-9_][A-Za-z0-9_.-]*$#', (string) $given) === 1 ? [(string) $given, true, $helper, true] : null;
        }
        $name = $call instanceof Expr\FuncCall ? null : $call->name;
        $returned = $unwrap && $name instanceof Node\Identifier ? (end($this->returns) ?: [])[$name->toLowerString()] ?? null : null;

        return $returned === null ? null : $this->path($returned, $program, false);
    }

    /** A call that may build a path: a function, or a method of this class (`self::`, `static::`, `$this->`). */
    private static function helperCall(Expr $value): Expr\FuncCall|Expr\StaticCall|Expr\MethodCall|null
    {
        return match (true) {
            $value instanceof Expr\FuncCall && $value->name instanceof Node\Name,
            $value instanceof Expr\StaticCall && $value->class instanceof Node\Name && in_array($value->class->toLowerString(), ['self', 'static'], true),
            $value instanceof Expr\MethodCall && $value->var instanceof Expr\Variable && $value->var->name === 'this' => $value,
            default => null,
        };
    }

    /**
     * The file an ini setting value prepends: `auto_prepend_file=` (after `$prefix`) followed
     * by a path, in one literal or as a concatenation ending in one.
     */
    private static function prepended(?Expr $value, string $prefix): ?string
    {
        if ($value instanceof Node\Scalar\String_) {
            return str_starts_with($value->value, $prefix) ? self::shaped(substr($value->value, strlen($prefix))) : null;
        }
        if (!$value instanceof Expr\BinaryOp\Concat || !str_starts_with(self::leading($value) ?? '', $prefix)) {
            return null;
        }

        return $value->right instanceof Node\Scalar\String_ ? self::shaped($value->right->value) : null;
    }

    /**
     * The value at `$at`, unless a spread comes before it, which leaves what follows unknown.
     *
     * @param list<Expr> $values
     * @param array<int, bool> $afterSpread
     */
    private static function following(array $values, array $afterSpread, int $at): ?Expr
    {
        return ($afterSpread[$at] ?? true) ? null : $values[$at] ?? null;
    }

    /** A string literal's value. */
    private static function literal(?Expr $value): ?string
    {
        return $value instanceof Node\Scalar\String_ ? $value->value : null;
    }

    /** The literal a value starts with: itself, or the leftmost of a concatenation. */
    private static function leading(?Expr $value): ?string
    {
        while ($value instanceof Expr\BinaryOp\Concat) {
            $value = $value->left;
        }

        return self::literal($value);
    }

    /**
     * The project-relative path an argv element names: a string literal, or the literal a
     * concatenation ends with (`$root . '/bin/worker'`), when it reads as a path to a file.
     * A program in first place must be joined to something, since a bare literal there is a
     * command looked up on PATH.
     */
    private static function argvPath(Expr $value, bool $program): ?string
    {
        if ($value instanceof Expr\BinaryOp\Concat && $value->right instanceof Node\Scalar\String_) {
            return self::shaped($value->right->value);
        }

        return !$program && $value instanceof Node\Scalar\String_ ? self::shaped($value->value) : null;
    }

    /**
     * A literal as a path, when it reads as one to a file: an option (`-d`, `--flag`) is never
     * a path, and a name with no directory is one only with a script's extension (`run.py`).
     */
    private static function shaped(string $literal): ?string
    {
        $path = ltrim(preg_replace('#^\./#', '', $literal) ?? $literal, '/');
        // `artisan` is a script by name: Laravel's entry point has no extension
        // and sits at the root, where a bare word would otherwise be taken for
        // an argument rather than a file.
        $script = preg_match('#\.(?:py|js|mjs|cjs|ts|php|rb|pl|sh)$#', $path) === 1 || $path === 'artisan';
        if (str_starts_with($path, '-') || (!str_contains($path, '/') && !$script) || str_ends_with($path, '/') || preg_match('#[\s=:]#', $path) === 1) {
            return null;
        }

        return $path;
    }
}
