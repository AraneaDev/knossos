import { afterEach, describe, expect, it } from "vitest";
import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// `export const validators: Validators = { required: (v) => ... }`: the
// annotation types the binding with an interface, so the checker resolves
// `validators.required(v)` to the interface's property signature. That is no
// node, and the call had no edge, so every member of the literal read as
// unreferenced although production and tests call them.

const created = [];

afterEach(() => {
    while (created.length > 0) {
        fs.rmSync(created.pop(), { recursive: true, force: true });
    }
});

const VALIDATORS = `export type Fn = (v: string) => string
interface Validators {
    required: Fn
    port: Fn
    minLength: (min: number) => Fn
}
export const validators: Validators = {
    required: (v: string): string => (v ? "" : "Required"),
    port: (v: string): string => v,
    minLength(min: number): Fn {
        return (v) => (v.length < min ? "Too short" : "")
    },
}
`;

function callsOf(files, path) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-literal-members-")),
    );
    created.push(root);
    const all = {
        "tsconfig.json":
            '{"compilerOptions":{"module":"ESNext","moduleResolution":"bundler","noEmit":true,"strict":true},"include":["src"]}',
        "src/validation.ts": VALIDATORS,
        ...files,
    };
    for (const [relative, contents] of Object.entries(all)) {
        fs.mkdirSync(dirname(join(root, relative)), { recursive: true });
        fs.writeFileSync(join(root, relative), contents);
    }
    const contributions = [];
    new TypeScriptScanner().scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: Object.keys(all).filter((p) => p !== "tsconfig.json"),
            config_files: ["tsconfig.json"],
        },
        (c) => contributions.push(c),
    );
    return contributions
        .find((c) => c.owner_key === `knossos.typescript:file:${path}`)
        .edges.filter((edge) => edge.kind === "calls")
        .map((edge) => edge.target);
}

describe("a call on an exported object literal typed by an interface", () => {
    it("reaches the literal's member", () => {
        const calls = callsOf(
            {
                "src/form.ts":
                    'import { validators } from "./validation"\nexport const error = validators.port("1")\n',
            },
            "src/form.ts",
        );

        expect(calls).toContain("ts:method:src/validation.ts#validators::port");
    });

    it("reaches a member written as a method", () => {
        const calls = callsOf(
            {
                "src/form.ts":
                    'import { validators } from "./validation"\nexport const check = validators.minLength(3)\n',
            },
            "src/form.ts",
        );

        expect(calls).toContain(
            "ts:method:src/validation.ts#validators::minLength",
        );
    });

    it("reaches the member from a test", () => {
        const calls = callsOf(
            {
                "src/__tests__/validation.spec.ts":
                    'import { validators } from "../validation"\nvalidators.required("")\n',
            },
            "src/__tests__/validation.spec.ts",
        );

        expect(calls).toContain(
            "ts:method:src/validation.ts#validators::required",
        );
    });
});
