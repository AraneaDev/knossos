<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;
use PhpParser\Node\Stmt;
use PhpParser\NodeFinder;

/**
 * Reads class names out of docblocks the way the code around them would.
 *
 * A docblock names its types through the file's imports and namespace, but
 * the parser resolves only names in code, so the imports are read here once
 * per namespace block and every annotation is resolved against them. The
 * type grammar itself is the subset a receiver needs: a `@param`'s element
 * type, and what a returned closure yields.
 */
final class DocblockTypes
{
    /** One docblock type, generic arguments, shapes (one nested in another too) and callable signatures included. */
    private const DOC_TYPE = '(?:[^\\s<>{}()]|<(?:[^<>]|<[^<>]*>)*>|\\{(?:[^{}]|\\{[^{}]*\\})*\\}|\\([^()]*\\))+';

    /** Docblock types that name no class. */
    private const DOC_PSEUDO_TYPES = [
        'array', 'array-key', 'bool', 'boolean', 'callable', 'callable-string', 'class-string', 'double', 'false', 'float',
        'int', 'integer', 'iterable', 'list', 'mixed', 'negative-int', 'never', 'non-empty-array', 'non-empty-list',
        'non-empty-string', 'null', 'numeric', 'numeric-string', 'object', 'positive-int', 'resource', 'scalar', 'string',
        'true', 'void',
    ];

    /**
     * The file's class imports, per namespace block: its node id (0 for a file
     * without one) => lower-cased alias => imported name.
     *
     * A file may declare several namespaces, each importing its own classes
     * under one alias.
     *
     * @var array<int, array<string, string>>
     */
    private array $imports = [];

    /**
     * Marks a class {@see self::documentedClass()} read from a `@template`
     * parameter, `~App\T` for `T` in `App`. The mark travels with the name
     * to where a variable is bound ({@see VariableTypeScope::set()}), so a
     * template counts only where it was declared, never for a class of the
     * same name read elsewhere in the file.
     */
    private const TEMPLATE_MARK = '~';

    /**
     * Record the class imports one namespace block's statements declare.
     *
     * Function and constant imports are skipped: a docblock type names a class.
     *
     * @param array<Node> $statements
     */
    public function readImports(int $scope, array $statements): void
    {
        $finder = new NodeFinder();
        foreach ($finder->findInstanceOf($statements, Stmt\Use_::class) as $use) {
            if ($use->type === Stmt\Use_::TYPE_NORMAL) {
                foreach ($use->uses as $item) {
                    $this->imports[$scope][strtolower($item->getAlias()->toString())] = $item->name->toString();
                }
            }
        }
        foreach ($finder->findInstanceOf($statements, Stmt\GroupUse::class) as $group) {
            foreach ($group->uses as $item) {
                if ($group->type === Stmt\Use_::TYPE_NORMAL || $item->type === Stmt\Use_::TYPE_NORMAL) {
                    $this->imports[$scope][strtolower($item->getAlias()->toString())] = $group->prefix->toString() . '\\' . $item->name->toString();
                }
            }
        }
    }

    /**
     * The class a relative name reaches through a namespace block's imports:
     * its first segment is the alias, the rest is appended. Null when nothing
     * imports that alias.
     */
    public function imported(int $scope, string $written): ?string
    {
        [$head, $rest] = array_pad(explode('\\', $written, 2), 2, null);
        $imported = $this->imports[$scope][strtolower($head)] ?? null;
        if ($imported === null) {
            return null;
        }

        return $rest === null ? $imported : $imported . '\\' . $rest;
    }

    /**
     * The class a docblock names, read the way the code would read it: fully
     * qualified, through the namespace block's imports, or in its namespace.
     * Null for a scalar or pseudo type, or for anything that is not one name.
     *
     * $templates are the `@template` parameters the enclosing class and
     * callable declare ({@see self::templates()}): a name that is one of
     * them is read in the namespace and marked as a template
     * ({@see self::TEMPLATE_MARK}).
     *
     * @param list<string> $templates
     */
    public function documentedClass(string $written, int $scope, string $namespace, ?string $class, array $templates = []): ?string
    {
        $written = ltrim($written, '?');
        if (preg_match('/^\\\\?[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $written) !== 1) {
            return null;
        }
        if (str_starts_with($written, '\\')) {
            return substr($written, 1);
        }
        $lower = strtolower($written);
        if ($lower === 'self' || $lower === 'static') {
            return $class;
        }
        if (in_array($lower, self::DOC_PSEUDO_TYPES, true)) {
            return null;
        }
        $resolved = $namespace === '' ? $written : $namespace . '\\' . $written;
        if (in_array($written, $templates, true)) {
            // A template parameter shadows any class of that name.
            return self::TEMPLATE_MARK . $resolved;
        }

        return $this->imported($scope, $written) ?? $resolved;
    }

    /**
     * Whether a class {@see self::documentedClass()} returned is a `@template`
     * parameter: it names no class, so a call on it is only as good as the
     * member the reconciler finds. Any other name, one nothing declares or
     * one whose member a vendor parent supplies included, is read as written.
     */
    public static function isTemplate(string $class): bool
    {
        return str_starts_with($class, self::TEMPLATE_MARK);
    }

    /** The class name a {@see self::documentedClass()} result reads as, without its template mark. */
    public static function className(string $class): string
    {
        return ltrim($class, self::TEMPLATE_MARK);
    }

    /**
     * The `@template` parameters a class or callable docblock declares
     * (`@template T`, `@template T of X`, `@psalm-template`,
     * `@phpstan-template`, and their covariant and contravariant forms).
     *
     * @return list<string>
     */
    public static function templates(string $docComment): array
    {
        preg_match_all('/@(?:phpstan-|psalm-)?template(?:-covariant|-contravariant)?\s+([A-Za-z_][A-Za-z0-9_]*)/', $docComment, $matches);

        return $matches[1];
    }

    /**
     * Each `@param` tag's type by parameter name, wherever the tag sits on its
     * line: a docblock may put several on one.
     *
     * @return array<string, string>
     */
    public static function documentedParameters(string $docComment): array
    {
        preg_match_all('/@(?:phpstan-|psalm-)?param\s+(' . self::DOC_TYPE . ')\s+&?(?:\.\.\.)?\$([A-Za-z_][A-Za-z0-9_]*)/', $docComment, $tags, PREG_SET_ORDER);
        $types = [];
        foreach ($tags as [, $type, $name]) {
            $types[$name] = $type;
        }

        return $types;
    }

    /**
     * Each `@var` tag's type by the variable it names, `@var list<X> $items`,
     * as a docblock on a statement types a local variable: `@phpstan-var`
     * or `@psalm-var` over a plain `@var` for the same one.
     *
     * @return array<string, string>
     */
    public static function documentedVariables(string $docComment): array
    {
        preg_match_all('/@((?:phpstan-|psalm-)?)var\s+(' . self::DOC_TYPE . ')\s+\$([A-Za-z_][A-Za-z0-9_]*)/', $docComment, $tags, PREG_SET_ORDER);
        $types = [];
        $analysed = [];
        foreach ($tags as [, $analyser, $type, $name]) {
            // An analyser's own tag wins over a plain `@var` for the same variable.
            if ($analyser !== '' || !isset($analysed[$name])) {
                $types[$name] = $type;
            }
            if ($analyser !== '') {
                $analysed[$name] = true;
            }
        }

        return $types;
    }

    /**
     * The type a property's docblock gives it, `@var list<X>` or `@var array<K, X>`,
     * or null when it gives none.
     */
    public static function documentedVar(string $docComment): ?string
    {
        if (preg_match('/@(?:(?:phpstan|psalm)-)?var\s+(' . self::DOC_TYPE . ')/', $docComment, $matches) !== 1) {
            return null;
        }

        return $matches[1];
    }

    /**
     * The element type of an array or iterable type as a docblock writes it:
     * `list<X>`, `array<K, X>`, `iterable<X>` or `X[]`.
     */
    public static function elementType(string $type): ?string
    {
        if (preg_match('/^(?:list|non-empty-list|array|non-empty-array|iterable)<(?:[^<>,]+,\s*)?([^<>,]+)>$/i', $type, $matches) === 1
            || preg_match('/^([^<>\[\]|{}()]+)\[\]$/', $type, $matches) === 1) {
            return trim($matches[1]);
        }

        return null;
    }

    /**
     * Each key's type in an array shape as a docblock writes it,
     * `array{template: X, 'owner'?: ?Y}`, keyed by the key without its quotes.
     * A shape of positions alone, `array{X, ?Y}`, is keyed by index; in one
     * that mixes positions and keys, only the keys are read. Empty for any
     * other type.
     *
     * @return array<string, string>
     */
    public static function shapeTypes(string $type): array
    {
        if (preg_match('/^(?:non-empty-)?array\{(.*)\}$/is', trim($type), $matches) !== 1) {
            return [];
        }
        $types = [];
        $positions = [];
        foreach (self::topLevelItems($matches[1]) as $item) {
            if (preg_match('/^([\'"]?)([A-Za-z0-9_-]+)\1\??\s*:\s*(.+)$/s', $item, $entry) === 1) {
                $types[$entry[2]] = trim($entry[3]);
            } else {
                $positions[] = $item;
            }
        }

        return $types === [] ? array_map(strval(...), $positions) : $types;
    }

    /**
     * Each key's type in the shape a list's element is, as
     * {@see self::shapeTypes()} reads one: `list<array{X, Y}>`,
     * `array<K, array{k: X}>`, `iterable<array{…}>` or `array{…}[]`.
     * Empty when the element is no shape.
     *
     * @return array<string, string>
     */
    public static function elementShapeTypes(string $type): array
    {
        $type = ltrim(trim($type), '?');
        if (preg_match('/^(?:non-empty-)?(?:list|array|iterable)<(.*)>$/is', $type, $matches) === 1) {
            $arguments = self::topLevelItems($matches[1]);

            return count($arguments) > 2 ? [] : self::shapeTypes((string) end($arguments));
        }

        return preg_match('/^(.*)\[\]$/s', $type, $matches) === 1 ? self::shapeTypes($matches[1]) : [];
    }

    /**
     * The class each key of a shape's types names, read as
     * {@see self::documentedClass()} reads one. A key naming no class is left out.
     *
     * @param array<string, string> $types
     * @param list<string> $templates
     * @return array<string, string>
     */
    public function documentedShape(array $types, int $scope, string $namespace, ?string $class, array $templates = []): array
    {
        $classes = [];
        foreach ($types as $key => $type) {
            $resolved = $this->documentedClass($type, $scope, $namespace, $class, $templates);
            if ($resolved !== null) {
                $classes[$key] = $resolved;
            }
        }

        return $classes;
    }

    /**
     * What a docblock's return tag declares, as written: an analyser's own
     * (`@phpstan-return`, `@psalm-return`) over a plain `@return`, which
     * often says only `array` beside it.
     */
    public static function documentedReturn(string $docComment): ?string
    {
        foreach (['(?:phpstan|psalm)-return', 'return'] as $tag) {
            if (preg_match('/@' . $tag . '\s+(' . self::DOC_TYPE . ')/', $docComment, $matches) === 1) {
                return $matches[1];
            }
        }

        return null;
    }

    /**
     * The comma-separated items of a shape's body, splitting only where no
     * generic, shape or signature is open.
     *
     * @return list<string>
     */
    private static function topLevelItems(string $body): array
    {
        $items = [];
        $depth = 0;
        $current = '';
        foreach (str_split($body) as $character) {
            $depth += match ($character) {
                '<', '{', '(' => 1,
                '>', '}', ')' => -1,
                default => 0,
            };
            if ($character === ',' && $depth === 0) {
                $items[] = trim($current);
                $current = '';
                continue;
            }
            $current .= $character;
        }
        $items[] = trim($current);

        return array_values(array_filter($items, static fn(string $item): bool => $item !== ''));
    }

    /** What a docblock's `@return \Closure(): X` (or `callable(): X`) says calling the returned closure yields. */
    public static function documentedClosureResult(string $docComment): ?string
    {
        return preg_match('/@(?:phpstan-|psalm-)?return\s+\\\\?(?:Closure|callable)\s*\([^()]*\)\s*:\s*(\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*)/i', $docComment, $matches) === 1
            ? $matches[1]
            : null;
    }
}
