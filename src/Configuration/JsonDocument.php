<?php

declare(strict_types=1);

namespace Knossos\Configuration;

/**
 * JSON text in which one value can be set, added or taken out while every
 * other character stays as it was: the order of the keys, the indentation and
 * the line breaks a person chose.
 *
 * The text must be valid JSON whose root is an object; whoever makes one has
 * decoded it first. A new value takes the file's own indentation, a list of
 * plain values stays on one line while it fits {@see self::WIDTH} columns, and
 * an object goes on one line only beside a neighbour that does.
 *
 * @phpstan-type Node array{kind: 'object'|'array'|'scalar', start: int, end: int, members: list<array{key: string|int, start: int, node: mixed}>}
 */
final readonly class JsonDocument
{
    /** The columns a list on one line may take. */
    private const WIDTH = 80;

    public function __construct(public string $text) {}

    /**
     * This text with `$value` at `$path`: in place of what stands there, or
     * added at the end of the innermost object or list that exists.
     *
     * @param non-empty-list<string|int> $path
     */
    public function with(array $path, mixed $value): self
    {
        $node = $this->root();
        foreach ($path as $depth => $key) {
            $member = self::member($node, $key);
            if ($member === null) {
                return $this->added($node, $key, self::nested(array_slice($path, $depth + 1), $value));
            }
            $node = $member['node'];
        }

        // What stood on one line stays on one.
        $shown = is_array($value) && $node['members'] !== [] && ($node['kind'] === 'object' || $this->isFlat()) && $this->isOnOneLine($node)
            ? self::inline($value)
            : $this->render($value, $this->indentAt($node['start']), $this->columnAt($node['start']));

        return $this->splice($node['start'], $node['end'], $shown);
    }

    /**
     * This text without what stands at `$path`; an object that held nothing
     * else goes with it, a list stays, empty. Unchanged when nothing is there.
     *
     * @param non-empty-list<string|int> $path
     */
    public function without(array $path): self
    {
        $parents = [];
        $node = $this->root();
        foreach ($path as $key) {
            $member = self::member($node, $key);
            if ($member === null) {
                return $this;
            }
            $parents[] = [$node, $member];
            $node = $member['node'];
        }
        while (count($parents) > 1 && $parents[count($parents) - 1][0]['kind'] === 'object' && count($parents[count($parents) - 1][0]['members']) === 1) {
            array_pop($parents);
        }
        [$holder, $gone] = $parents[count($parents) - 1];
        $members = $holder['members'];
        $at = (int) array_search($gone, $members, true);
        if (count($members) === 1) {
            return $this->splice($holder['start'] + 1, $holder['end'] - 1, '');
        }

        return isset($members[$at + 1])
            ? $this->splice($gone['start'], $members[$at + 1]['start'], '')
            : $this->splice($members[$at - 1]['node']['end'], $gone['node']['end'], '');
    }

    /**
     * `$value` added as the last member of the object or list at `$node`.
     *
     * @param Node $node
     */
    private function added(array $node, string|int $key, mixed $value): self
    {
        $members = $node['members'];
        if ($members === []) {
            // `[]` where an object belongs is an empty one, as a decoder that knows no difference reads it.
            $whole = is_int($key) ? [$value] : [$key => $value];

            return $this->splice($node['start'], $node['end'], $this->isFlat() ? self::inline($whole) : $this->render($whole, $this->indentAt($node['start']), $this->columnAt($node['start'])));
        }
        $last = $members[count($members) - 1]['node'];
        $name = $node['kind'] === 'array' ? '' : self::scalar($key) . ': ';
        $onOneLine = !str_contains(substr($this->text, $node['start'], $members[0]['start'] - $node['start']), "\n");
        if ($onOneLine) {
            $line = $this->splice($last['end'], $last['end'], ', ' . $name . self::inline($value));
            $end = $node['end'] + strlen($line->text) - strlen($this->text);
            if ($node['kind'] === 'object' || $this->isFlat() || $line->columnAt($end) < self::WIDTH) {
                return $line;
            }
            $values = json_decode(substr($line->text, $node['start'], $end - $node['start']), true, flags: JSON_THROW_ON_ERROR);

            return $this->splice($node['start'], $node['end'], $this->render($values, $this->indentAt($node['start']), $this->columnAt($node['start'])));
        }
        $indent = $this->indentAt($members[0]['start']);
        // An object beside one written on a single line is written so too.
        $beside = $last['kind'] === 'object' && $this->isOnOneLine($last) ? self::inline($value) : null;
        $shown = $beside !== null && strlen($indent . $beside) < self::WIDTH ? $beside : $this->render($value, $indent, strlen($indent . $name));

        return $this->splice($last['end'], $last['end'], ',' . $this->lineBreak() . $indent . $name . $shown);
    }

    /** `$value` as JSON that starts at `$column` of a line indented by `$indent`. */
    private function render(mixed $value, string $indent, int $column): string
    {
        if (!is_array($value) || $value === []) {
            return self::scalar($value);
        }
        $list = array_is_list($value);
        if ($list && array_filter($value, is_array(...)) === []) {
            $line = self::inline($value);
            if ($column + strlen($line) < self::WIDTH) {
                return $line;
            }
        }
        $inner = $indent . $this->unit();
        $lines = [];
        foreach ($value as $key => $member) {
            $name = $list ? '' : self::scalar((string) $key) . ': ';
            $lines[] = $inner . $name . $this->render($member, $inner, strlen($inner . $name));
        }
        $break = $this->lineBreak();

        return ($list ? '[' : '{') . $break . implode(',' . $break, $lines) . $break . $indent . ($list ? ']' : '}');
    }

    /** `$value` as JSON on one line, spaced as a person writes it. */
    private static function inline(mixed $value): string
    {
        if (!is_array($value) || $value === []) {
            return self::scalar($value);
        }
        if (array_is_list($value)) {
            return '[' . implode(', ', array_map(self::inline(...), $value)) . ']';
        }
        $members = [];
        foreach ($value as $key => $member) {
            $members[] = self::scalar((string) $key) . ': ' . self::inline($member);
        }

        return '{ ' . implode(', ', $members) . ' }';
    }

    /** A plain value, or an empty list, as JSON. */
    private static function scalar(mixed $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    /**
     * `$value` inside an object for each key of `$path`.
     *
     * @param list<string|int> $path
     */
    private static function nested(array $path, mixed $value): mixed
    {
        foreach (array_reverse($path) as $key) {
            $value = is_int($key) ? [$value] : [$key => $value];
        }

        return $value;
    }

    /**
     * The member of `$node` under `$key`: the last one, as a decoder reads a key written twice.
     *
     * @param Node $node
     * @return array{key: string|int, start: int, node: Node}|null
     */
    private static function member(array $node, string|int $key): ?array
    {
        foreach (array_reverse($node['members']) as $member) {
            if ($member['key'] === $key) {
                return $member;
            }
        }

        return null;
    }

    /** This text with the part from `$start` to `$end` replaced. */
    private function splice(int $start, int $end, string $with): self
    {
        return new self(substr($this->text, 0, $start) . $with . substr($this->text, $end));
    }

    /** The spaces or tabs the line `$at` stands on begins with. */
    private function indentAt(int $at): string
    {
        $line = $at - $this->columnAt($at);

        return substr($this->text, $line, strspn($this->text, " \t", $line));
    }

    /** How far into its line `$at` stands. */
    private function columnAt(int $at): int
    {
        $break = strrpos(substr($this->text, 0, $at), "\n");

        return $break === false ? $at : $at - $break - 1;
    }

    /** One step of the file's indentation: that of its first key, four spaces when it says none. */
    private function unit(): string
    {
        $first = $this->root()['members'][0] ?? null;
        $indent = $first === null || !str_contains(substr($this->text, 0, $first['start']), "\n") ? '' : $this->indentAt($first['start']);

        return $indent === '' ? '    ' : $indent;
    }

    /**
     * Whether the value at `$node` stands on a single line.
     *
     * @param Node $node
     */
    private function isOnOneLine(array $node): bool
    {
        return !str_contains(substr($this->text, $node['start'], $node['end'] - $node['start']), "\n");
    }

    /** Whether the whole file is one line, as a program writes it; an empty one says nothing of how it is written. */
    private function isFlat(): bool
    {
        return !str_contains(trim($this->text), "\n") && $this->root()['members'] !== [];
    }

    /** The line break the file uses. */
    private function lineBreak(): string
    {
        return str_contains($this->text, "\r\n") ? "\r\n" : "\n";
    }

    /**
     * The file's own object.
     *
     * @return Node
     */
    private function root(): array
    {
        // A byte order mark before it is kept, and is no part of it.
        return $this->node($this->skip(str_starts_with($this->text, "\xEF\xBB\xBF") ? 3 : 0));
    }

    /**
     * The value that starts at `$at`, with where each of its members stands.
     *
     * @return Node
     */
    private function node(int $at): array
    {
        $open = $this->text[$at];
        if ($open !== '{' && $open !== '[') {
            return ['kind' => 'scalar', 'start' => $at, 'end' => $open === '"' ? $this->stringEnd($at) : $at + strcspn($this->text, ",]} \t\r\n", $at), 'members' => []];
        }
        $members = [];
        $next = $this->skip($at + 1);
        while (!in_array($this->text[$next], ['}', ']'], true)) {
            $start = $next;
            $key = count($members);
            if ($open === '{') {
                $end = $this->stringEnd($next);
                $key = (string) json_decode(substr($this->text, $next, $end - $next), flags: JSON_THROW_ON_ERROR);
                $next = $this->skip($this->skip($end) + 1);
            }
            $node = $this->node($next);
            $members[] = ['key' => $key, 'start' => $start, 'node' => $node];
            $next = $this->skip($node['end']);
            if ($this->text[$next] === ',') {
                $next = $this->skip($next + 1);
            }
        }

        return ['kind' => $open === '{' ? 'object' : 'array', 'start' => $at, 'end' => $next + 1, 'members' => $members];
    }

    /** Past the closing quote of the string that opens at `$at`. */
    private function stringEnd(int $at): int
    {
        for ($i = $at + 1; $this->text[$i] !== '"'; $i++) {
            if ($this->text[$i] === '\\') {
                $i++;
            }
        }

        return $i + 1;
    }

    /** The first character from `$at` on that is no white space. */
    private function skip(int $at): int
    {
        return $at + strspn($this->text, " \t\r\n", $at);
    }
}
