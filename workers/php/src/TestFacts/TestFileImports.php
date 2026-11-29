<?php

declare(strict_types=1);

namespace KnossosPhpScanner\TestFacts;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * The classes a test file depends on, as `imports` edges from its module:
 * what the over-mocking rule weighs the classes the file mocks against.
 *
 * A class counts when the file imports it with `use`, even if nothing names
 * it, or names it in class position with or without a `use` (see
 * TestFileClassNames). A `use` alias the file names only as the first part
 * of longer names, as `Models` in `Models\User::class`, imports a namespace,
 * not a class, and sends no edge of its own. Function and constant imports
 * name no class, so they send no edge.
 */
final class TestFileImports
{
    private function __construct() {}

    /**
     * One edge per class the file depends on, a group use expanded to each
     * class it names. A class imported or named twice is sent once, evidenced
     * by its first site.
     *
     * @param list<Node> $ast the file's syntax tree, its names resolved
     * @return list<array<string, mixed>>
     */
    public static function edges(array $ast, string $moduleId, string $relativePath): array
    {
        $named = TestFileClassNames::inClassPosition($ast);
        $whole = array_flip(array_column($named, 0));
        $qualified = TestFileClassNames::qualified($ast);
        $firstLines = [];
        foreach (self::statements($ast) as $statement) {
            foreach (self::classes($statement) as [$class, $line]) {
                if (isset($whole[$class]) || !self::isPrefix($class, $qualified)) {
                    $firstLines[$class] = min($firstLines[$class] ?? $line, $line);
                }
            }
        }
        foreach ($named as [$class, $line]) {
            $firstLines[$class] = min($firstLines[$class] ?? $line, $line);
        }

        $edges = [];
        foreach ($firstLines as $class => $line) {
            $edges[] = TestDoubleCollector::edge('imports', $moduleId, 'php:class:' . $class, ['path' => $relativePath, 'start_line' => $line, 'end_line' => $line]);
        }

        return $edges;
    }

    /**
     * Whether an imported name is the first part of a longer name the file uses.
     *
     * @param list<string> $qualified
     */
    private static function isPrefix(string $import, array $qualified): bool
    {
        foreach ($qualified as $name) {
            if (str_starts_with($name, $import . '\\')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The file's top-level statements, a namespace block's own statements in its place.
     *
     * @param list<Node> $ast
     * @return list<Node>
     */
    private static function statements(array $ast): array
    {
        $statements = [];
        foreach ($ast as $node) {
            if ($node instanceof Stmt\Namespace_) {
                array_push($statements, ...$node->stmts);
            } else {
                $statements[] = $node;
            }
        }

        return $statements;
    }

    /**
     * The classes one statement imports, each with the line its `use` item is on.
     *
     * @return list<array{string, int}>
     */
    private static function classes(Node $statement): array
    {
        $classes = [];
        if ($statement instanceof Stmt\Use_ && $statement->type === Stmt\Use_::TYPE_NORMAL) {
            foreach ($statement->uses as $item) {
                $classes[] = [$item->name->toString(), $item->getStartLine()];
            }
        }
        if ($statement instanceof Stmt\GroupUse) {
            foreach ($statement->uses as $item) {
                if ($statement->type === Stmt\Use_::TYPE_NORMAL || $item->type === Stmt\Use_::TYPE_NORMAL) {
                    $classes[] = [$statement->prefix->toString() . '\\' . $item->name->toString(), $item->getStartLine()];
                }
            }
        }

        return $classes;
    }
}
