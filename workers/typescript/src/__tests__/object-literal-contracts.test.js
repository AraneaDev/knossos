import { afterEach, describe, expect, it } from "vitest";
import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// An object literal returned from a function that declares its return type,
// or passed at a parameter that declares its type, is that type's value: its
// `implements` edge says where the type was declared and which of the
// type's members the literal's methods fulfil. A caller typed as the type
// reaches those methods unseen, so the core credits them when the literal
// is built. Anything less certain says nothing.

const created = [];

afterEach(() => {
    while (created.length > 0) {
        fs.rmSync(created.pop(), { recursive: true, force: true });
    }
});

const TSCONFIG =
    '{"compilerOptions":{"strict":true,"lib":["ES2022"]},"include":["src/**/*.ts"]}';

/** The `implements` edges out of object literals, by source, with their attributes. */
function literalContracts(source) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-literal-contract-")),
    );
    created.push(root);
    const files = {
        "tsconfig.json": TSCONFIG,
        "src/types.ts": [
            "export type Client = { input(chunk: string): void; close(): void }",
            "export interface Ending { exit(code: number): void; write(text: string): void }",
            "export type Other = { input(chunk: string): void; zap(): void }",
            "",
        ].join("\n"),
        "src/code.ts": source.join("\n"),
    };
    for (const [path, contents] of Object.entries(files)) {
        fs.mkdirSync(dirname(join(root, path)), { recursive: true });
        fs.writeFileSync(join(root, path), contents);
    }
    const contributions = [];
    new TypeScriptScanner().scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: ["src/code.ts"],
            config_files: ["tsconfig.json"],
        },
        (c) => contributions.push(c),
    );
    return Object.fromEntries(
        contributions
            .flatMap((c) => c.edges)
            .filter(
                (e) => e.kind === "implements" && e.source.includes("{object}"),
            )
            .map((e) => [
                `${e.source.replace(/^ts:object:/, "")} -> ${e.target}`,
                {
                    declared_as: e.attributes?.declared_as ?? null,
                    members: e.attributes?.members ?? null,
                },
            ]),
    );
}

describe("an object literal's declared contract", () => {
    it("is marked on a literal returned from a function that declares the type", () => {
        const contracts = literalContracts([
            "import type { Client } from './types'",
            "export function start(): Client {",
            "  return { input(chunk) { void chunk }, close() {}, extra() {} }",
            "}",
            "export const arrow = (): Client | null => ({ input: (chunk) => { void chunk }, close() {} })",
            "",
        ]);

        expect(contracts).toEqual({
            "src/code.ts#start.{object}@3:10 -> ts:type_alias:src/types.ts#Client":
                { declared_as: "return", members: ["close", "input"] },
            // An arrow property inside a function is no method node of the literal.
            "src/code.ts#arrow.{object}@5:44 -> ts:type_alias:src/types.ts#Client":
                { declared_as: "return", members: ["close"] },
        });
    });

    it("is marked on a literal passed at a parameter that declares the type", () => {
        const contracts = literalContracts([
            "import type { Ending } from './types'",
            "export function ending(o: Ending): number { o.exit(0); return 0 }",
            "export const ended = ending({ exit(code) { void code }, write: (text) => { void text } })",
            "",
        ]);

        expect(contracts).toEqual({
            "src/code.ts#{object}@3:29 -> ts:interface:src/types.ts#Ending": {
                declared_as: "parameter",
                members: ["exit", "write"],
            },
        });
    });

    it("is marked for each project type a declared union names", () => {
        const contracts = literalContracts([
            "import type { Client, Other } from './types'",
            "export function both(): Client | Other {",
            "  return { input(chunk) { void chunk }, close() {}, zap() {} }",
            "}",
            "",
        ]);

        expect(contracts).toEqual({
            "src/code.ts#both.{object}@3:10 -> ts:type_alias:src/types.ts#Client":
                { declared_as: "return", members: ["close", "input"] },
            "src/code.ts#both.{object}@3:10 -> ts:type_alias:src/types.ts#Other":
                { declared_as: "return", members: ["input", "zap"] },
        });
    });

    it("reads the parameter an argument meets past a `this` parameter, and none past a spread", () => {
        const contracts = literalContracts([
            "import type { Ending } from './types'",
            "export function bound(this: unknown, o: Ending): void { void o }",
            "bound.call(null, { exit(code) { void code }, write(text) { void text } })",
            "export function after(n: number, o: Ending): void { void n; void o }",
            "export const both = (o: Ending) => o",
            "export function own(this: void, o: Ending): void { void o }",
            "own({ exit(code) { void code }, write(text) { void text } })",
            "const numbers: [number] = [1]",
            "after(...numbers, { exit(code) { void code }, write(text) { void text } })",
            "",
        ]);

        expect(
            Object.entries(contracts)
                .filter(([, attributes]) => attributes.declared_as !== null)
                .map(([edge]) => edge),
        ).toEqual([
            "src/code.ts#{object}@7:5 -> ts:interface:src/types.ts#Ending",
        ]);
    });

    it("is not marked where no declared project type meets the literal", () => {
        const contracts = literalContracts([
            "import type { Client, Ending } from './types'",
            // No declared return type: nothing says what the literal is.
            "export function untyped() { return { input(chunk: string) { void chunk }, close() {} } }",
            // `any` names no type.
            "export function loose(o: any): void { void o }",
            "loose({ exit(code: number) { void code } })",
            // A type parameter is the literal's own type.
            "export function generic<T>(o: T): T { return o }",
            "generic({ exit(code: number) { void code } })",
            // A type from outside the project.
            "export const box = new Proxy({}, { get() { return 1 } })",
            // A binding's annotation is neither a return nor a parameter.
            "export const held: Client = { input(chunk) { void chunk }, close() {} }",
            // Async: the declared type is the promise, not the literal's.
            "export async function later(): Promise<Client> { return { input(chunk) { void chunk }, close() {} } }",
            // `unknown`, an inline type and a mapped one name no project type.
            "export function opaque(): unknown { return { input(chunk: string) { void chunk } } }",
            "export function inline(): { input(chunk: string): void } { return { input(chunk) { void chunk } } }",
            "export function partial(): Partial<Client> { return { input(chunk) { void chunk } } }",
            // A literal nested in an argument is not the argument.
            "export function take(o: { inner: Ending }): void { void o }",
            "take({ inner: { exit(code) { void code }, write(text) { void text } } })",
            "",
        ]);

        // The literals still implement what their context says; none is marked.
        expect(Object.keys(contracts).sort()).toEqual([
            "src/code.ts#later.{object}@9:57 -> ts:external_class:PromiseLike",
            "src/code.ts#later.{object}@9:57 -> ts:type_alias:src/types.ts#Client",
            "src/code.ts#partial.{object}@12:53 -> ts:external_class:Partial",
            "src/code.ts#{object}@14:15 -> ts:interface:src/types.ts#Ending",
            "src/code.ts#{object}@7:34 -> ts:external_class:ProxyHandler",
        ]);
        for (const attributes of Object.values(contracts)) {
            expect(attributes).toEqual({ declared_as: null, members: null });
        }
    });
});
