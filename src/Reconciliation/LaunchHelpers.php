<?php

declare(strict_types=1);

namespace Knossos\Reconciliation;

use Knossos\Scanner\Protocol\EdgeFact;
use Knossos\Scanner\Protocol\ScanContribution;

/**
 * The path a launch names once the directory of the helper that built it is joined.
 *
 * A test often names the script it runs through a path helper it inherits
 * (`self::guardTool('x.php')`, declared on a base class in another file), so
 * the PHP worker knows only the literal it passes and the helper's name, and
 * marks the launch with the method (`helper`). The worker that read the helper
 * recorded the directory it joins its one parameter below (`path_prefix`,
 * such as `tools/`). Only here are the two together: the helper is found
 * through the caller's inheritance, as a call to it is, and its directory put
 * before the tail, so `x.php` names `tools/x.php` and not another `x.php`, and
 * a bare name (`coverage`, `bare`) names a file at all.
 *
 * One instance serves a whole reconcile, the file components that name the
 * launched files and the graph assembly alike: the method index is built on
 * the first launch that names a helper, and read by every later one. The
 * index reads only the methods and the inheritance edges, which the language
 * contributions alone hold unless an enricher adds an edge of that kind
 * ({@see self::extendedWith()}).
 */
final class LaunchHelpers
{
    /** The reference a launch names its file by, after the language prefix. */
    private const LAUNCHED = ':launched_file:';

    /** @var ?array<string, string> method reference => itself, for the inheritance walk; built on first use */
    private ?array $methods = null;

    /** @var array<string, string> method reference => the directory it joins its parameter below */
    private array $prefixes = [];

    private ?TypeMemberLookup $members = null;

    private int $indexBuilds = 0;

    /** @param list<ScanContribution> $contributions */
    public function __construct(private readonly array $contributions) {}

    /**
     * The helpers of these contributions and the ones that follow them: this
     * instance, with its index, when none of the later ones holds a method or
     * an inheritance edge (the only facts the index reads), else a new one
     * over all of them.
     *
     * @param list<ScanContribution> $later
     */
    public function extendedWith(array $later): self
    {
        foreach ($later as $contribution) {
            foreach ($contribution->nodes as $node) {
                if ($node->kind === 'method') {
                    return new self([...$this->contributions, ...$later]);
                }
            }
            foreach ($contribution->edges as $edge) {
                if (TypeMemberLookup::isInheritanceKind($edge->kind)) {
                    return new self([...$this->contributions, ...$later]);
                }
            }
        }

        return $this;
    }

    /**
     * How many times the method index has been built: once, however many
     * launches and consumers read it.
     *
     * @internal Public only so tests can count the builds; production code has no use for it.
     */
    public function indexBuilds(): int
    {
        return $this->indexBuilds;
    }

    /**
     * The target reference a launch edge names its file by: with the helper's
     * directory before the tail when the helper is found and records one, as
     * written otherwise, and null when the tail is a bare name that names a
     * file only below the helper's directory, which is not known. Any other
     * edge's target is returned unchanged.
     */
    public function reference(EdgeFact $edge): ?string
    {
        $helper = $edge->attributes['helper'] ?? null;
        $at = strpos($edge->targetReference, self::LAUNCHED);
        if ($edge->kind !== 'launches' || !is_string($helper) || $at === false) {
            return $edge->targetReference;
        }
        $prefix = $this->prefix($helper);
        if ($prefix === null) {
            return ($edge->attributes['bare'] ?? false) === true ? null : $edge->targetReference;
        }
        $at += strlen(self::LAUNCHED);

        return substr($edge->targetReference, 0, $at) . $prefix . substr($edge->targetReference, $at);
    }

    /**
     * The directory the method a helper reference names joins its parameter
     * below: the method of that type, else the nearest one it inherits, so an
     * override that records none hides its parent's. A PHP method is found
     * whatever the case of its name, as PHP calls it.
     */
    private function prefix(string $helper): ?string
    {
        if ($this->methods === null) {
            ++$this->indexBuilds;
            $this->methods = [];
            foreach ($this->contributions as $contribution) {
                foreach ($contribution->nodes as $node) {
                    if ($node->kind !== 'method') {
                        continue;
                    }
                    $method = self::key($node->localId);
                    $this->methods[$method] = $method;
                    $prefix = $node->attributes['path_prefix'] ?? null;
                    if (is_string($prefix) && preg_match('#^(?:(?!\.\.?/)[A-Za-z0-9_.-]+/)+$#', $prefix) === 1) {
                        $this->prefixes[$method] = $prefix;
                    }
                }
            }
            $this->members = new TypeMemberLookup($this->methods, TypeMemberLookup::inheritanceSources($this->contributions));
        }
        $helper = self::key($helper);
        $method = $this->methods[$helper] ?? $this->members?->inheritedMemberTarget($helper);

        return $method === null ? null : $this->prefixes[$method] ?? null;
    }

    /** A method reference with a PHP method's name lower-cased, so a call in any case finds it. */
    private static function key(string $reference): string
    {
        $separator = strrpos($reference, '::');

        return str_starts_with($reference, 'php:') && $separator !== false ? substr($reference, 0, $separator + 2) . strtolower(substr($reference, $separator + 2)) : $reference;
    }
}
