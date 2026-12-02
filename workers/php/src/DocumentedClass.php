<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

/**
 * A class a docblock names, as {@see DocblockTypes::documentedClass()} reads
 * it: the name, and whether it is a `@template` parameter of the class or
 * callable that declares it.
 *
 * A template names no class, so a call on a variable typed by one is only as
 * good as the member the reconciler finds. The flag travels with the name to
 * where a variable is bound ({@see VariableTypeScope::setDocumented()}), so a
 * template counts only where it was declared, and no consumer can read it as
 * a plain class name by mistake.
 */
final readonly class DocumentedClass
{
    public function __construct(
        public string $name,
        public bool $template = false,
    ) {}
}
