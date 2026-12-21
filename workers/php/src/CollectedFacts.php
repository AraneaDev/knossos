<?php

declare(strict_types=1);

namespace KnossosPhpScanner;

use PhpParser\Node;

/**
 * The node and edge facts {@see FactCollector} gathers from one file, each with the
 * file and line span that proves it, and the member names called on receivers nothing types.
 */
final class CollectedFacts
{
    /** @var list<array<string, mixed>> */
    private array $nodes = [];

    /** @var list<array<string, mixed>> */
    private array $edges = [];

    /**
     * Member names called on a receiver nothing types, keyed by the calling node's id.
     *
     * @var array<string, array<string, true>>
     */
    private array $untypedCalls = [];

    /** Whether this file's module node has been declared; see {@see self::moduleId()}. */
    private bool $moduleDeclared = false;

    public function __construct(private readonly string $relativePath) {}

    /**
     * The node facts collected from this file.
     *
     * @return list<array<string, mixed>>
     */
    public function nodes(): array
    {
        $nodes = $this->nodes;
        foreach ($nodes as $index => $node) {
            $names = $this->untypedCalls[$node['local_id']] ?? null;
            if ($names === null) {
                continue;
            }
            $names = array_keys($names);
            sort($names);
            $attributes = (array) $node['attributes'];
            $attributes['unresolved_member_calls'] = $names;
            $nodes[$index]['attributes'] = (object) $attributes;
        }

        return $nodes;
    }

    /**
     * The edge facts collected from this file.
     *
     * @return list<array<string, mixed>>
     */
    public function edges(): array
    {
        return $this->edges;
    }

    /** Record that `$source` calls a member named `$name` on a receiver nothing types, for dead-code confidence. */
    public function untypedCall(string $source, string $name): void
    {
        $this->untypedCalls[$source][$name] = true;
    }

    /**
     * Record a node fact with its evidence location.
     *
     * @param array<string, mixed> $attributes
     */
    public function addNode(
        string $localId,
        string $kind,
        string $canonicalName,
        string $displayName,
        Node $evidence,
        array $attributes = [],
    ): void {
        $this->nodes[] = [
            'local_id' => $localId,
            'kind' => $kind,
            'canonical_name' => $canonicalName,
            'display_name' => $displayName,
            'origin' => 'ast',
            'confidence' => 'certain',
            'evidence' => $this->evidence($evidence),
            'attributes' => (object) $attributes,
        ];
    }

    /**
     * Record an edge fact with its evidence location, defaulting to `certain`
     * because most edges here are proven by syntax.
     *
     * @param array<string, mixed> $attributes
     */
    public function addEdge(string $kind, string $source, string $target, Node $evidence, string $confidence = 'certain', array $attributes = []): void
    {
        // Nested calls can start at the same byte. Their closing tokens differ.
        if (in_array($kind, ['calls', 'constructs'], true) && $evidence->getEndFilePos() >= 0) {
            $attributes['_call_end'] = $evidence->getEndFilePos();
        }
        $this->edges[] = [
            'kind' => $kind,
            'source' => $source,
            'target' => $target,
            'origin' => 'ast',
            'confidence' => $confidence,
            'evidence' => $this->evidence($evidence),
            'attributes' => (object) $attributes,
        ];
    }

    /**
     * The file's own module node, declared the first time file-scope code needs it.
     *
     * Declared lazily so a file that only declares types — which is most of
     * them — contributes no module, keeping the graph free of a node per file
     * that nothing could ever reference.
     */
    public function moduleId(): string
    {
        $id = self::reference('module', $this->relativePath);
        if (!$this->moduleDeclared) {
            $this->moduleDeclared = true;
            $this->nodes[] = [
                'local_id' => $id,
                'kind' => 'module',
                'canonical_name' => $this->relativePath,
                'display_name' => basename($this->relativePath),
                'origin' => 'ast',
                'confidence' => 'certain',
                'evidence' => ['path' => $this->relativePath, 'start_line' => 1, 'end_line' => 1],
                // A PHP module node exists only because the file has a body
                // that runs, which by definition is entered from outside the
                // graph — a shell, a web server, a CI step.
                'attributes' => (object) ['executable' => true],
            ];
        }

        return $id;
    }

    /** The local id of a declaration: `php:<kind>:<name>`, without a leading backslash. */
    public static function reference(string $kind, string $canonicalName): string
    {
        return 'php:' . $kind . ':' . ltrim($canonicalName, '\\');
    }

    /**
     * The file and line span a fact points back to, which is what makes it checkable.
     *
     * @return array{path: string, start_line: int, end_line: int}
     */
    private function evidence(Node $node): array
    {
        return FrameworkFactStore::evidenceIn($this->relativePath, $node);
    }
}
