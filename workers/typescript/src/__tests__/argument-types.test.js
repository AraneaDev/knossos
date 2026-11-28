import { describe, expect, it } from "vitest";

import { doubleAt, fixture, scan } from "./support/test-case-facts.mjs";

// A call matcher's literal argument the member's declared parameter type
// refuses, as `refused_arguments` on the matcher (GS-15 (7)). Only a literal
// held to a primitive parameter type the project declares is judged.

const STRICT = JSON.stringify({
    compilerOptions: { strict: true, target: "ES2022", module: "ESNext" },
});

const LEDGER = [
    "export enum Kind { A = 1, B = 2 }",
    "export class Ledger {",
    "  post(amount: number, currency: string): boolean { return amount > 0 && currency.length === 3; }",
    "  big(total: bigint): void {}",
    "  flag(on: boolean): void {}",
    "  find(id: number, label?: string): void {}",
    "  log(first: string, ...rest: number[]): void {}",
    "  raw(value: any, other: unknown): void {}",
    "  pick<T>(value: T): void {}",
    "  code(currency: 'usd' | 'gbp'): void {}",
    "  either(id: string | number): void {}",
    "  maybe(id: number | null): void {}",
    "  when(at: Date): void {}",
    "  kind(kind: Kind): void {}",
    "  loose(amount, currency): void {}",
    "  over(a: string): void;",
    "  over(a: number): void;",
    "  over(a: string | number): void {}",
    "}",
    "",
].join("\n");

function project(...body) {
    return {
        "tsconfig.json": STRICT,
        "src/ledger.ts": LEDGER,
        "tests/ledger.test.ts": [
            "import { expect, it, vi } from 'vitest';",
            "import { Kind, Ledger } from '../src/ledger';",
            "it('calls', () => {",
            "  const ledger = new Ledger();",
            ...body,
            "});",
            "",
        ].join("\n"),
    };
}

const PATH = "tests/ledger.test.ts";

/** The matchers recorded on the spy of line `line`. */
const matchers = (nodes, line) =>
    doubleAt(nodes, PATH, line).attributes.members[0].called_with;

describe("a literal a call matcher lists for a parameter that refuses it", () => {
    // Nemesis `experiments/typescript/arg-types`, as it is.
    it("refuses the swapped arguments of the Nemesis experiment", () => {
        const { nodes } = scan(fixture("nemesis-experiments/arg-types"));
        const [matcher] = doubleAt(nodes, "tests/Ledger.test.ts", 6).attributes
            .members[0].called_with;

        expect(matcher).toMatchObject({
            api: "toHaveBeenCalledWith",
            count: 2,
            refused_arguments: [
                {
                    position: 1,
                    parameter: "amount",
                    argument: "'eur'",
                    declared: "number",
                },
                {
                    position: 2,
                    parameter: "currency",
                    argument: "10",
                    declared: "string",
                },
            ],
        });
    });

    it("reads every literal kind, after the call number, and on a typed fake", () => {
        const { nodes } = scan(
            project(
                "  const post = vi.spyOn(ledger, 'post');",
                "  expect(post).toHaveBeenNthCalledWith(1, `eur`, true);",
                "  expect(post).toHaveBeenLastCalledWith(-1, 10n);",
                "  expect(post).toHaveBeenCalledWith(null, undefined);",
                "  const big = vi.spyOn(ledger, 'big');",
                "  expect(big).toHaveBeenCalledWith(10);",
                "  const fake = { post: vi.fn() } as unknown as Ledger;",
                "  expect(fake.post).toHaveBeenCalledWith('eur', 10);",
                "  const either = vi.spyOn(ledger, 'either');",
                "  expect(either).toHaveBeenCalledWith(true);",
            ),
        );
        const refused = (line, index) =>
            matchers(nodes, line)[index].refused_arguments;

        expect(refused(5, 0)).toEqual([
            {
                position: 1,
                parameter: "amount",
                argument: "`eur`",
                declared: "number",
            },
            {
                position: 2,
                parameter: "currency",
                argument: "true",
                declared: "string",
            },
        ]);
        expect(refused(5, 1)).toEqual([
            {
                position: 2,
                parameter: "currency",
                argument: "10n",
                declared: "string",
            },
        ]);
        // `null` and `undefined` are never judged: production may hand on
        // one typed `any`, and the assertion then passes.
        expect(refused(5, 2)).toBeUndefined();
        expect(refused(9, 0)).toEqual([
            {
                position: 1,
                parameter: "total",
                argument: "10",
                declared: "bigint",
            },
        ]);
        expect(
            doubleAt(nodes, PATH, 11, "object-literal").attributes.members[0]
                .called_with[0].refused_arguments,
        ).toHaveLength(2);
        // A union with no part of the literal's kind refuses it too.
        expect(refused(13, 0)).toEqual([
            {
                position: 1,
                parameter: "id",
                argument: "true",
                declared: "string | number",
            },
        ]);
    });
});

describe("a call matcher argument that is not judged", () => {
    it("judges nothing but a plain literal against a closed primitive parameter", () => {
        const { nodes } = scan({
            ...project(
                "  const post = vi.spyOn(ledger, 'post');",
                "  const amount = 'eur';",
                "  expect(post).toHaveBeenCalledWith(expect.any(String), expect.anything());",
                "  expect(post).toHaveBeenCalledWith(expect.stringMatching(/e/), expect.objectContaining({}));",
                "  expect(post).toHaveBeenCalledWith(amount, 'eur' as any);",
                "  expect(post).toHaveBeenCalledWith(...[10, 'eur']);",
                "  expect(post).not.toHaveBeenCalledWith('eur', 10);",
                "  expect(post).toHaveBeenCalledWith(10, 'eur', 'extra');",
                "  expect(post).toHaveBeenCalledWith(10, 'eur');",
                "  const findSpy = vi.spyOn(ledger, 'find');",
                "  expect(findSpy).toHaveBeenCalledWith(1, undefined);",
                "  const logSpy = vi.spyOn(ledger, 'log');",
                "  expect(logSpy).toHaveBeenCalledWith('a', 'b', 'c');",
                "  const rawSpy = vi.spyOn(ledger, 'raw');",
                "  expect(rawSpy).toHaveBeenCalledWith('a', 'b');",
                "  const pickSpy = vi.spyOn(ledger, 'pick');",
                "  expect(pickSpy).toHaveBeenCalledWith('a');",
                "  const codeSpy = vi.spyOn(ledger, 'code');",
                "  expect(codeSpy).toHaveBeenCalledWith('eur');",
                "  const maybeSpy = vi.spyOn(ledger, 'maybe');",
                "  expect(maybeSpy).toHaveBeenCalledWith(null);",
                "  const whenSpy = vi.spyOn(ledger, 'when');",
                "  expect(whenSpy).toHaveBeenCalledWith('2026');",
                "  const kindSpy = vi.spyOn(ledger, 'kind');",
                "  expect(kindSpy).toHaveBeenCalledWith(7);",
                "  const looseSpy = vi.spyOn(ledger, 'loose');",
                "  expect(looseSpy).toHaveBeenCalledWith('eur', 10);",
                "  const overSpy = vi.spyOn(ledger, 'over');",
                "  expect(overSpy).toHaveBeenCalledWith(true);",
                "  const flagSpy = vi.spyOn(ledger, 'flag');",
                "  expect(flagSpy).toHaveBeenCalledWith(false);",
            ),
        });
        const recorded = nodes
            .filter(
                (node) =>
                    node.kind === "test_double" && node.evidence.path === PATH,
            )
            .flatMap((node) => node.attributes.members ?? [])
            .flatMap((member) => member.called_with ?? []);

        expect(recorded.length).toBeGreaterThanOrEqual(18);
        for (const matcher of recorded)
            expect(matcher.refused_arguments).toBeUndefined();
    });

    it("holds no literal to a parameter declared outside the project", () => {
        const { nodes } = scan(
            {
                "tsconfig.json": STRICT,
                "node_modules/base-lib/package.json": JSON.stringify({
                    name: "base-lib",
                    types: "index.d.ts",
                }),
                "node_modules/base-lib/index.d.ts":
                    "export declare class Base { send(amount: number): void; }\n",
                "src/client.ts":
                    "import { Base } from 'base-lib';\nexport class Client extends Base {}\n",
                "tests/client.test.ts": [
                    "import { expect, it, vi } from 'vitest';",
                    "import { Client } from '../src/client';",
                    "it('sends', () => {",
                    "  const send = vi.spyOn(new Client(), 'send');",
                    "  expect(send).toHaveBeenCalledWith('eur');",
                    "});",
                    "",
                ].join("\n"),
            },
            (path) => path.endsWith(".ts") && !path.includes("node_modules"),
        );
        const [matcher] = doubleAt(nodes, "tests/client.test.ts", 4).attributes
            .members[0].called_with;

        expect(matcher.count).toBe(1);
        expect(matcher.refused_arguments).toBeUndefined();
    });
});

describe("a parameter type the project does not declare", () => {
    it("holds no literal to a parameter type a dependency declares", () => {
        const { nodes } = scan(
            {
                "tsconfig.json": STRICT,
                "node_modules/locale-lib/package.json": JSON.stringify({
                    name: "locale-lib",
                    types: "index.d.ts",
                }),
                "node_modules/locale-lib/index.d.ts":
                    "export type Locale = string;\n",
                "src/mailer.ts": [
                    "import type { Locale } from 'locale-lib';",
                    "export type Code = string;",
                    "export class Mailer {",
                    "  send(locale: Locale): void {}",
                    "  mark(code: Code): void {}",
                    "  each(locale: Locale | number): void {}",
                    "  shout(text: Capitalize<string>): void {}",
                    "  scale(this: Mailer, n: number): void {}",
                    "  open(id: string & { __brand: 'Id' }): void {}",
                    "  page(n: `${number}`): void {}",
                    "}",
                    "",
                ].join("\n"),
                "tests/mailer.test.ts": [
                    "import { expect, it, vi } from 'vitest';",
                    "import { Mailer } from '../src/mailer';",
                    "it('sends', () => {",
                    "  const mailer = new Mailer();",
                    "  const send = vi.spyOn(mailer, 'send');",
                    "  expect(send).toHaveBeenCalledWith(10);",
                    "  const each = vi.spyOn(mailer, 'each');",
                    "  expect(each).toHaveBeenCalledWith(true);",
                    "  const shout = vi.spyOn(mailer, 'shout');",
                    "  expect(shout).toHaveBeenCalledWith(10);",
                    "  const scale = vi.spyOn(mailer, 'scale');",
                    "  expect(scale).toHaveBeenCalledWith(2);",
                    "  const open = vi.spyOn(mailer, 'open');",
                    "  expect(open).toHaveBeenCalledWith('id-1');",
                    "  const page = vi.spyOn(mailer, 'page');",
                    "  expect(page).toHaveBeenCalledWith('12');",
                    "  const mark = vi.spyOn(mailer, 'mark');",
                    "  expect(mark).toHaveBeenCalledWith(10);",
                    "});",
                    "",
                ].join("\n"),
            },
            (path) => path.endsWith(".ts") && !path.includes("node_modules"),
        );
        const refused = (line) =>
            doubleAt(nodes, "tests/mailer.test.ts", line).attributes.members[0]
                .called_with[0].refused_arguments;

        // A dependency's alias, alone or in a union, and a lib alias; a
        // `this` parameter, a branded type and `${number}` for its string.
        for (const line of [5, 7, 9, 11, 13, 15])
            expect(refused(line)).toBeUndefined();
        // The control: the project's own alias of `string` is judged.
        expect(refused(17)).toEqual([
            {
                position: 1,
                parameter: "code",
                argument: "10",
                declared: "string",
            },
        ]);
    });
});
