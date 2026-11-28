import { describe, expect, it } from "vitest";

import { doubleAt, fixture, scan } from "./support/test-case-facts.mjs";

// A scalar literal cast to `any`, or through `unknown` to another type,
// pinned for a member that returns a project object type (GS-15 (9)): the
// cast hides it from the checker, but the member still hands back a string
// where its callers read an object.

const pinned = (nodes, path, line) =>
    doubleAt(nodes, path, line).attributes.members[0].returns[0];

describe("a scalar literal cast away and pinned for an object return", () => {
    // Nemesis `fixtures/dogfood-repo`, as it is.
    it("refuses the cast string of the Nemesis dogfood repo", () => {
        const { nodes } = scan(
            fixture("nemesis-experiments/dogfood-repo"),
            (path) => path.endsWith(".ts"),
        );

        expect(pinned(nodes, "test/catalog.test.ts", 20)).toMatchObject({
            api: "mockReturnValue",
            assignable: false,
            typed: true,
        });
    });

    it("refuses it on declared object returns only", () => {
        const { nodes } = scan({
            "src/catalog.ts": [
                "export interface Item { sku: string; title: string }",
                "export class Box { constructor(public sku: string) {} }",
                "export interface Generic<T> { value: T }",
                "export class Catalog {",
                "  find(): Item { return { sku: 'a', title: 'b' }; }",
                "  box(): Box { return new Box('a'); }",
                "  async load(): Promise<Item> { return { sku: 'a', title: 'b' }; }",
                "  either(): Item | string { return 'a'; }",
                "  maybe(): Item | undefined { return undefined; }",
                "  raw(): any { return 1; }",
                "  opaque(): unknown { return 1; }",
                "  pick<T>(): T { throw new Error(); }",
                "  wrap(): Generic<string> { return { value: 'a' }; }",
                "  when(): Date { return new Date(); }",
                "  label(): string { return 'a'; }",
                "  inferred() { return { sku: 'a', title: 'b' }; }",
                "}",
                "",
            ].join("\n"),
            "tests/catalog.test.ts": [
                "import { vi } from 'vitest';",
                "import { Catalog, type Item } from '../src/catalog';",
                "const catalog = new Catalog();",
                "vi.spyOn(catalog, 'find').mockReturnValue('A-1' as any);",
                "vi.spyOn(catalog, 'find').mockReturnValueOnce(7 as unknown as Item);",
                "vi.spyOn(catalog, 'box').mockReturnValue((true as any));",
                "vi.spyOn(catalog, 'load').mockResolvedValue(`A-1` as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue(null as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue(undefined as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue({ sku: 'a', title: 'b' } as any);",
                "vi.spyOn(catalog, 'find').mockReturnValue([] as any);",
                "vi.spyOn(catalog, 'either').mockReturnValue(1 as any);",
                "vi.spyOn(catalog, 'maybe').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'raw').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'opaque').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'pick').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'wrap').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'when').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'label').mockReturnValue(1 as any);",
                "vi.spyOn(catalog, 'inferred').mockReturnValue('a' as any);",
                "vi.spyOn(catalog, 'find').mockImplementation(() => 'a' as any);",
                "",
            ].join("\n"),
        });
        const at = (line) => pinned(nodes, "tests/catalog.test.ts", line);

        // The true twins: a string, a number, a boolean and a template literal.
        for (const line of [4, 5, 6, 7])
            expect(at(line)).toMatchObject({ assignable: false, typed: true });
        // `null` and `undefined` stand for "nothing found", an object or an
        // array cast away is judged as before, never on declared types.
        for (const line of [8, 9, 10, 11]) expect(at(line).typed).toBe(false);
        expect(at(10).assignable).toBe(true);
        // A union with a primitive, any, unknown, a type parameter, a generic
        // instance, a type from outside the project, a primitive return, an
        // inferred return and an implementation are not this check's to judge.
        for (const line of [12, 13, 14, 15, 16, 17, 18, 19, 20, 21])
            expect(
                at(line).typed === true && at(line).assignable === false,
            ).toBe(false);
    });

    it("leaves a weak type alone, every property optional", () => {
        const { nodes } = scan({
            "src/catalog.ts": [
                "export interface Weak { a?: string; b?: number }",
                "export class Loose { a?: string }",
                "export interface Mixed { a?: string; sku: string }",
                "export class Catalog {",
                "  find(): Weak { return {}; }",
                "  loose(): Loose { return new Loose(); }",
                "  mixed(): Mixed { return { sku: 'a' }; }",
                "}",
                "",
            ].join("\n"),
            "tests/catalog.test.ts": [
                "import { vi } from 'vitest';",
                "import { Catalog } from '../src/catalog';",
                "const catalog = new Catalog();",
                "vi.spyOn(catalog, 'find').mockReturnValue('x' as any);",
                "vi.spyOn(catalog, 'loose').mockReturnValue(1 as any);",
                "vi.spyOn(catalog, 'mixed').mockReturnValue('x' as any);",
                "",
            ].join("\n"),
        });
        const at = (line) => pinned(nodes, "tests/catalog.test.ts", line);

        // A weak type a healthy test may meet with anything: never judged.
        for (const line of [4, 5])
            expect(
                at(line).typed === true && at(line).assignable === false,
            ).toBe(false);
        // One required property is enough to judge it.
        expect(at(6)).toMatchObject({ assignable: false, typed: true });
    });
});
