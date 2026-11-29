<?php

declare(strict_types=1);

namespace KnossosPhpScanner\TestFacts;

use PhpParser\Node;
use PhpParser\Node\Stmt;

/**
 * A test file's class imports, as `imports` edges from its module: what the
 * over-mocking rule weighs the classes the file mocks against.
 *
 * Function and constant imports name no class, so they send no edge.
 */
final class TestFileImports
{
    private function __construct() {}

    /**
     * One edge per class the file's top-level statements and namespace bodies
     * import, a group use expanded to each class it names. A class imported
     * twice is sent once, evidenced by its first `use`.
     *
     * @param list<Node> $ast the file's syntax tree
     * @return list<array<string, mixed>>
     */
    public static function edges(array $ast, string $moduleId, string $relativePath): array
    {
        $edges = [];
        foreach (self::statements($ast) as $statement) {
            foreach (self::classes($statement) as [$class, $line]) {
                $edges['php:class:' . $class] ??= TestDoubleCollector::edge('imports', $moduleId, 'php:class:' . $class, ['path' => $relativePath, 'start_line' => $line, 'end_line' => $line]);
            }
        }

        return array_values($edges);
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
