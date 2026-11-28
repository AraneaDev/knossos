import { describe, expect, it } from "vitest";

import { assertionAt, doubleAt, scan } from "./support/test-case-facts.mjs";

// A pin on a member that returns a promise: what it may resolve to, and
// whether the assertion that reads it back reads the promise or its value.

describe("a value pinned on a member that resolves a type parameter", () => {
    // Momus `experiments/fixtures/ts/tests/ledger.test.ts:10`, its healthy
    // case: the caller picks `T`, so no value is held to it.
    it("holds no value to Promise<T>, constrained or not", () => {
        const { nodes } = scan({
            "src/db.ts": [
                "export class Db {",
                "  async query<T>(sql: string): Promise<T> { throw new Error(sql); }",
                "  async first<T extends object>(sql: string): Promise<T> { throw new Error(sql); }",
                "  async count(): Promise<number> { return 0; }",
                "}",
                "",
            ].join("\n"),
            "tests/db.test.ts": [
                "import { vi } from 'vitest';",
                "import { Db } from '../src/db';",
                "const db = new Db();",
                "vi.spyOn(db, 'query').mockResolvedValue([1, 2]);",
                "vi.spyOn(db, 'first').mockResolvedValue({ id: 1 });",
                "vi.spyOn(db, 'query').mockReturnValue(Promise.resolve([1, 2]));",
                "vi.spyOn(db, 'count').mockResolvedValue('x');",
                "",
            ].join("\n"),
        });
        const pinned = (line) =>
            doubleAt(nodes, "tests/db.test.ts", line).attributes.members[0]
                .returns[0];

        expect(pinned(4).assignable).toBe("unknown");
        expect(pinned(5).assignable).toBe("unknown");
        expect(pinned(6).assignable).toBe("unknown");
        // The true twin: a string for a promise of a number.
        expect(pinned(7)).toMatchObject({ assignable: false, typed: true });
    });
});

const SVC = {
    "src/svc.ts": [
        "export class Svc {",
        "  async load(): Promise<string> { return 'real'; }",
        "  async fail(): Promise<string> { throw new Error('real'); }",
        "  async make(): Promise<string> { return 'real'; }",
        "}",
        "",
    ].join("\n"),
};

describe("a promise pin read back by an assertion", () => {
    it("pins no value the un-awaited read could equal", () => {
        const { nodes } = scan({
            ...SVC,
            "tests/svc.test.ts": [
                "import { expect, it, vi } from 'vitest';",
                "import { Svc } from '../src/svc';",
                "it('reads the promise', () => {",
                "  const svc = new Svc();",
                "  vi.spyOn(svc, 'load').mockResolvedValue('x');",
                "  expect(svc.load()).toBe('x');",
                "  const got = svc.load();",
                "  expect(got).toBe('x');",
                "  vi.spyOn(svc, 'fail').mockRejectedValue('x');",
                "  expect(svc.fail()).toBe('x');",
                "  vi.spyOn(svc, 'make').mockImplementation(async () => 'x');",
                "  expect(svc.make()).toBe('x');",
                "});",
                "",
            ].join("\n"),
        });
        const path = "tests/svc.test.ts";
        const value = (line) => assertionAt(nodes, path, line).operands[0];

        for (const line of [6, 8, 10, 12]) {
            expect(value(line).source).toBe("mock-config");
            expect(value(line).value).toBeUndefined();
        }
    });

    it("pins the value an awaited or settled read sees", () => {
        const { nodes } = scan({
            ...SVC,
            "tests/svc.test.ts": [
                "import { expect, it, vi } from 'vitest';",
                "import { Svc } from '../src/svc';",
                "it('reads the value', async () => {",
                "  const svc = new Svc();",
                "  vi.spyOn(svc, 'load').mockResolvedValue('x');",
                "  expect(await svc.load()).toBe('x');",
                "  await expect(svc.load()).resolves.toBe('x');",
                "  const got = await svc.load();",
                "  expect(got).toBe('x');",
                "  vi.spyOn(svc, 'fail').mockRejectedValue('y');",
                "  await expect(svc.fail()).rejects.toBe('y');",
                "  await expect(svc.fail()).resolves.toBe('y');",
                "  vi.spyOn(svc, 'make').mockImplementation(async () => 'z');",
                "  expect(await svc.make()).toBe('z');",
                "});",
                "",
            ].join("\n"),
        });
        const path = "tests/svc.test.ts";
        const value = (line) => assertionAt(nodes, path, line).operands[0];

        expect(value(6).value).toBe("'x'");
        expect(value(7).value).toBe("'x'");
        expect(value(9).value).toBe("'x'");
        expect(value(11).value).toBe("'y'");
        // A rejected promise never resolves: `.resolves` fails every run.
        expect(value(12).value).toBeUndefined();
        expect(value(14).value).toBe("'z'");
    });

    it("keeps a plain value pin's echo, awaited or not", () => {
        const { nodes } = scan({
            "src/svc.ts":
                "export class Svc { total(): number { return 1; } }\n",
            "tests/svc.test.ts": [
                "import { expect, it, vi } from 'vitest';",
                "import { Svc } from '../src/svc';",
                "it('echoes', async () => {",
                "  const svc = new Svc();",
                "  vi.spyOn(svc, 'total').mockReturnValue(5);",
                "  expect(svc.total()).toBe(5);",
                "  expect(await svc.total()).toBe(5);",
                "  await expect(svc.total()).resolves.toBe(5);",
                "});",
                "",
            ].join("\n"),
        });
        const path = "tests/svc.test.ts";
        const value = (line) => assertionAt(nodes, path, line).operands[0];

        expect(value(6).value).toBe("5");
        expect(value(7).value).toBe("5");
        // `.resolves` of a value that is no promise fails every run.
        expect(value(8).value).toBeUndefined();
    });
});
