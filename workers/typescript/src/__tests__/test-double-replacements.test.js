import { afterEach, describe, expect, it } from "vitest";
import fs from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join } from "node:path";

import { TypeScriptScanner } from "../scanner.js";
import { SCAN_LIMITS } from "./support/scan-limits.mjs";

// A spy whose implementation only throws is a tripwire: it proves the member
// it replaces is never called, so the core does not read it as a stub.

const created = [];

afterEach(() => {
    while (created.length > 0) {
        fs.rmSync(created.pop(), { recursive: true, force: true });
    }
});

function scan(files) {
    const root = fs.realpathSync(
        fs.mkdtempSync(join(tmpdir(), "knossos-ts-replacements-")),
    );
    created.push(root);
    for (const [path, contents] of Object.entries(files)) {
        fs.mkdirSync(dirname(join(root, path)), { recursive: true });
        fs.writeFileSync(join(root, path), contents);
    }
    const nodes = [];
    new TypeScriptScanner().scan(
        {
            limits: SCAN_LIMITS,
            root,
            files: Object.keys(files).filter((path) => path.endsWith(".ts")),
        },
        (c) => nodes.push(...c.nodes),
    );
    return { nodes };
}

function doubleAt(nodes, path, line) {
    const found = nodes.filter(
        (node) =>
            node.kind === "test_double" &&
            node.evidence.path === path &&
            node.evidence.start_line === line,
    );
    expect(found).toHaveLength(1);
    return found[0];
}

describe("a spy's replacement", () => {
    it("marks an implementation that only throws as a tripwire", () => {
        const { nodes } = scan({
            "src/vault.ts":
                "export class Vault {\n" +
                "  private secret(): number { return 1; }\n" +
                "  open(): number { return this.secret(); }\n" +
                "}\n",
            "tests/vault.test.ts":
                "import { vi } from 'vitest';\n" +
                "import { Vault } from '../src/vault';\n" +
                "const vault = new Vault();\n" +
                "vi.spyOn(vault as any, 'secret').mockImplementation(() => { throw new Error('never read'); });\n" +
                "vi.spyOn(vault as any, 'secret').mockImplementation(function () { throw new Error('never read'); });\n" +
                "vi.spyOn(vault as any, 'secret').mockImplementation(() => 2);\n" +
                "vi.spyOn(vault as any, 'secret').mockReturnValue(2);\n",
        });
        const replacement = (line) =>
            doubleAt(nodes, "tests/vault.test.ts", line).attributes.members[0]
                .replacement;

        expect([4, 5, 6, 7].map(replacement)).toEqual([
            "raises",
            "raises",
            undefined,
            undefined,
        ]);
    });
});
