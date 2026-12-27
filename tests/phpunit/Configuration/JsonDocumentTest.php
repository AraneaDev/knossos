<?php

declare(strict_types=1);

namespace Knossos\Tests\Phpunit\Configuration;

use Knossos\Configuration\JsonDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/** One value changes and every other character stays as it was. */
#[Group('configuration')]
final class JsonDocumentTest extends TestCase
{
    /** @return iterable<string, array{string, non-empty-list<string|int>, mixed, string}> */
    public static function values(): iterable
    {
        yield 'a value in place' => ["{\n  \"a\" :  1,\n  \"b\": 2\n}\n", ['a'], 30, "{\n  \"a\" :  30,\n  \"b\": 2\n}\n"];
        yield 'a new key at the end' => ["{\n  \"a\": 1\n}\n", ['b'], true, "{\n  \"a\": 1,\n  \"b\": true\n}\n"];
        yield 'a new object around a new key' => ["{\n\t\"a\": 1\n}", ['l', 'm'], 2, "{\n\t\"a\": 1,\n\t\"l\": {\n\t\t\"m\": 2\n\t}\n}"];
        yield 'an entry in a list on one line' => ["{\n  \"i\": [\"x\", \"y\"]\n}", ['i', 2], 'a/b"é', "{\n  \"i\": [\"x\", \"y\", \"a/b\\\"é\"]\n}"];
        yield 'an entry that no longer fits the line' => [
            "{\n  \"i\": [\"" . str_repeat('x', 40) . '", "' . str_repeat('y', 20) . "\"]\n}", ['i', 2], 'zzzzzzzzzz',
            "{\n  \"i\": [\n    \"" . str_repeat('x', 40) . "\",\n    \"" . str_repeat('y', 20) . "\",\n    \"zzzzzzzzzz\"\n  ]\n}",
        ];
        yield 'an entry in a list over several lines' => ["{\n  \"i\": [\n    \"x\"\n  ]\n}", ['i', 1], 'y', "{\n  \"i\": [\n    \"x\",\n    \"y\"\n  ]\n}"];
        yield 'an object beside one on a single line' => ["{\n  \"b\": [\n    { \"n\": \"x\" }\n  ]\n}", ['b', 1], ['n' => 'y', 'p' => ['q']], "{\n  \"b\": [\n    { \"n\": \"x\" },\n    { \"n\": \"y\", \"p\": [\"q\"] }\n  ]\n}"];
        yield 'an object beside one over several lines' => ["{\n  \"b\": [\n    {\n      \"n\": \"x\"\n    }\n  ]\n}", ['b', 1], ['n' => 'y'], "{\n  \"b\": [\n    {\n      \"n\": \"x\"\n    },\n    {\n      \"n\": \"y\"\n    }\n  ]\n}"];
        yield 'the first entry of a list that was not there' => ["{\n    \"version\": 1\n}\n", ['i', 0], 'x', "{\n    \"version\": 1,\n    \"i\": [\"x\"]\n}\n"];
        yield 'the first entry of an empty list' => ["{\n  \"i\": []\n}", ['i', 0], 'x', "{\n  \"i\": [\"x\"]\n}"];
        yield 'Windows line breaks' => ["{\r\n  \"a\": 1\r\n}\r\n", ['b'], 2, "{\r\n  \"a\": 1,\r\n  \"b\": 2\r\n}\r\n"];
        yield 'a file on one line' => ['{"a":[1,{"b":"]}"}]}', ['c'], 2, '{"a":[1,{"b":"]}"}], "c": 2}'];
        yield 'a key written twice, the last of which counts' => ['{"a": 1, "a": 2}', ['a'], 3, '{"a": 1, "a": 3}'];
        yield 'an entry on one line' => ["{\n  \"b\": [\n    { \"n\": \"a\", \"p\": \"s\" }\n  ]\n}", ['b', 0], ['n' => 'c', 'p' => 's'], "{\n  \"b\": [\n    { \"n\": \"c\", \"p\": \"s\" }\n  ]\n}"];
        yield 'an entry in a file on one line' => ['{"b":[{"n":"a"}]}', ['b', 0], ['n' => 'c'], '{"b":[{ "n": "c" }]}'];
        yield 'an empty list where an object belongs' => ["{\n  \"l\": []\n}", ['l', 'm'], 5, "{\n  \"l\": {\n    \"m\": 5\n  }\n}"];
        yield 'a file with a byte order mark' => ["\xEF\xBB\xBF{\n  \"a\": 1\n}", ['b'], 2, "\xEF\xBB\xBF{\n  \"a\": 1,\n  \"b\": 2\n}"];
        yield 'an empty file' => ['{}', ['a'], 1, "{\n    \"a\": 1\n}"];
    }

    /** @param non-empty-list<string|int> $path */
    #[DataProvider('values')]
    public function testAValueIsSet(string $text, array $path, mixed $value, string $expected): void
    {
        self::assertSame($expected, (new JsonDocument($text))->with($path, $value)->text);
    }

    /** @return iterable<string, array{string, non-empty-list<string|int>, string}> */
    public static function removals(): iterable
    {
        yield 'the first key' => ["{\n  \"a\": 1,\n  \"b\": 2\n}", ['a'], "{\n  \"b\": 2\n}"];
        yield 'the last key' => ["{\n  \"a\": 1,\n  \"b\": 2\n}", ['b'], "{\n  \"a\": 1\n}"];
        yield 'an object left with nothing goes too' => ["{\n  \"a\": 1,\n  \"l\": {\n    \"m\": 2\n  }\n}", ['l', 'm'], "{\n  \"a\": 1\n}"];
        yield 'an object that holds more stays' => ["{\n  \"l\": { \"m\": 2, \"n\": 3 }\n}", ['l', 'm'], "{\n  \"l\": { \"n\": 3 }\n}"];
        yield 'an entry between two' => ['{"i": ["x", "y", "z"]}', ['i', 1], '{"i": ["x", "z"]}'];
        yield 'the only entry leaves an empty list' => ["{\n  \"i\": [\n    \"x\"\n  ]\n}", ['i', 0], "{\n  \"i\": []\n}"];
        yield 'nothing there' => ['{"a": 1}', ['l', 'm'], '{"a": 1}'];
    }

    /** @param non-empty-list<string|int> $path */
    #[DataProvider('removals')]
    public function testAValueIsTakenOut(string $text, array $path, string $expected): void
    {
        self::assertSame($expected, (new JsonDocument($text))->without($path)->text);
    }
}
