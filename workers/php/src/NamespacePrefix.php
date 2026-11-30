<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node\Expr;
use PhpParser\Node\Scalar;

/** The namespace a class name built by concatenation starts in, for `new $card` to name a namespace of candidates. */
final class NamespacePrefix
{
    /**
     * The namespace a concatenation builds a class name in, when it starts with
     * one written out: `'App\\Cards\\' . $name` is `App\\Cards`. A separator
     * written after a runtime part (`'App\\Cards\\' . $segment . '\\' . $name`)
     * puts the class in a namespace below that one, marked `\\**`.
     */
    public static function of(Expr $expression): ?string
    {
        $parts = [];
        $flatten = static function (Expr $part) use (&$flatten, &$parts): void {
            if ($part instanceof Expr\BinaryOp\Concat) {
                $flatten($part->left);
                $flatten($part->right);

                return;
            }
            $parts[] = $part;
        };
        $flatten($expression);
        // The literal parts before the first runtime one are the known prefix.
        $known = '';
        while (($head = $parts[0] ?? null) instanceof Scalar\String_) {
            $known .= $head->value;
            array_shift($parts);
        }
        if (preg_match('/^\\\\?((?:[A-Za-z_][A-Za-z0-9_]*\\\\)+)$/', $known, $match) !== 1) {
            return null;
        }
        $nested = false;
        foreach ($parts as $part) {
            $nested = $nested || ($part instanceof Scalar\String_ && str_contains($part->value, '\\'));
        }

        return rtrim($match[1], '\\') . ($nested ? '\\**' : '');
    }
}
