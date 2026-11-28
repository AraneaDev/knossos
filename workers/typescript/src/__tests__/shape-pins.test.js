import { describe, expect, it } from "vitest";

import { doubleAt, fixture, scan } from "./support/test-case-facts.mjs";

// A pin whose shape the member's declared return cannot hold: a promise
// from a member that returns none (GS-15 (5)), the object itself from one
// that does not return it (GS-15 (6)). Each is judged only where the type
// surely refuses it.

const pinned = (nodes, path, line) =>
    doubleAt(nodes, path, line).attributes.members[0].returns[0];

describe("a promise pinned on a member that returns none", () => {
    // Nemesis `experiments/typescript/awaited`, as it is.
    it("refuses a resolved and a rejected promise from a sync member", () => {
        const { nodes } = scan(fixture("nemesis-experiments/awaited"));
        const path = "tests/Feed.test.ts";

        expect(pinned(nodes, path, 7)).toMatchObject({
            api: "mockResolvedValue",
            assignable: false,
            typed: true,
            promise_on_sync: true,
        });
        expect(pinned(nodes, path, 11)).toMatchObject({
            api: "mockRejectedValue",
            assignable: false,
            typed: true,
            promise_on_sync: true,
        });
        expect(pinned(nodes, path, 13)).toMatchObject({
            api: "mockReturnThis",
            assignable: false,
            typed: true,
        });
        expect(pinned(nodes, path, 13).promise_on_sync).toBeUndefined();
    });

    it("holds no promise to a type that may hold one, or says nothing", () => {
        const { nodes } = scan({
            "src/job.ts": [
                "export interface Thenable { then(done: (value: string) => void): void; }",
                "export class Job {",
                "  async load(): Promise<string> { return 'x'; }",
                "  run(): Thenable { return { then: (done) => done('x') }; }",
                "  either(): string | Promise<string> { return 'x'; }",
                "  raw(): any { return 1; }",
                "  opaque(): unknown { return 1; }",
                "  pick<T>(): T { throw new Error(); }",
                "  thing(): object { return {}; }",
                "  empty(): {} { return {}; }",
                "  weak(): { a?: string } { return {}; }",
                "  count(): number | undefined { return 1; }",
                "  items(): string[] { return []; }",
                "  reset(): void {}",
                "  inferred() { return 'x'; }",
                "}",
                "",
            ].join("\n"),
            "tests/job.test.ts": [
                "import { vi } from 'vitest';",
                "import { Job } from '../src/job';",
                "const job = new Job();",
                "vi.spyOn(job, 'load').mockResolvedValue('y');",
                "vi.spyOn(job, 'load').mockRejectedValue(new Error('y'));",
                "vi.spyOn(job, 'run').mockResolvedValue('y');",
                "vi.spyOn(job, 'either').mockResolvedValue('y');",
                "vi.spyOn(job, 'raw').mockResolvedValue('y');",
                "vi.spyOn(job, 'opaque').mockRejectedValue('y');",
                "vi.spyOn(job, 'pick').mockResolvedValue('y');",
                "vi.spyOn(job, 'thing').mockResolvedValue('y');",
                "vi.spyOn(job, 'empty').mockResolvedValue('y');",
                "vi.spyOn(job, 'weak').mockResolvedValue('y');",
                "vi.spyOn(job, 'count').mockResolvedValue(1);",
                "vi.spyOn(job, 'items').mockResolvedValueOnce([]);",
                "vi.spyOn(job, 'reset').mockResolvedValue(undefined);",
                "vi.spyOn(job, 'inferred').mockRejectedValue('y');",
                "",
            ].join("\n"),
        });
        const at = (line) => pinned(nodes, "tests/job.test.ts", line);

        // A promise member: the value it resolves to is judged as before.
        expect(at(4)).toMatchObject({ assignable: true });
        expect(at(4).promise_on_sync).toBeUndefined();
        expect(at(5).assignable).toBe("unknown");
        // A custom thenable, a union with a promise, any, unknown, a type
        // parameter, object, {} and a weak type are never held to the shape.
        for (const line of [6, 7, 8, 9, 10, 11, 12, 13])
            expect(at(line).promise_on_sync).toBeUndefined();
        for (const line of [8, 9, 10])
            expect(at(line).assignable).not.toBe(false);
        // The true twins: a number or undefined, and an array, hold no promise.
        expect(at(14)).toMatchObject({ assignable: false, typed: true });
        expect(at(15)).toMatchObject({ assignable: false, typed: true });
        // A void member ignores it, an inferred return is undeclared: a warning.
        expect(at(16)).toMatchObject({ assignable: false, typed: false });
        expect(at(17)).toMatchObject({ assignable: false, typed: false });
    });
});

describe("the object itself pinned on a member", () => {
    it("holds it to a member that returns it, and to no open type", () => {
        const { nodes } = scan({
            "src/query.ts": [
                "export interface Fluent { where(): Fluent; }",
                "export class Query implements Fluent {",
                "  where(): this { return this; }",
                "  order(): Query { return this; }",
                "  as(): Fluent { return this; }",
                "  raw(): any { return this; }",
                "  pick<T>(): T { throw new Error(); }",
                "  count(): number { return 0; }",
                "  close(): void {}",
                "  later(): PromiseLike<Query> { return Promise.resolve(this); }",
                "}",
                "",
            ].join("\n"),
            "tests/query.test.ts": [
                "import { vi } from 'vitest';",
                "import { Query } from '../src/query';",
                "const query = new Query();",
                "vi.spyOn(query, 'where').mockReturnThis();",
                "vi.spyOn(query, 'order').mockReturnThis();",
                "vi.spyOn(query, 'as').mockReturnThis();",
                "vi.spyOn(query, 'raw').mockReturnThis();",
                "vi.spyOn(query, 'pick').mockReturnThis();",
                "vi.spyOn(query, 'count').mockReturnThis();",
                "vi.spyOn(query, 'close').mockReturnThis();",
                "vi.spyOn(query, 'later').mockReturnThis();",
                "",
            ].join("\n"),
        });
        const at = (line) => pinned(nodes, "tests/query.test.ts", line);

        for (const line of [4, 5, 6, 7, 8])
            expect(at(line).assignable).not.toBe(false);
        expect(at(9)).toMatchObject({
            api: "mockReturnThis",
            assignable: false,
            typed: true,
        });
        expect(at(10)).toMatchObject({ assignable: false, typed: false });
        // A thenable return is never judged.
        expect(at(11).assignable).toBe("unknown");
    });
});
