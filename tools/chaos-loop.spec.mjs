import { spawnSync } from "node:child_process";
import { mkdirSync, mkdtempSync, rmSync, writeFileSync } from "node:fs";
import os from "node:os";
import path from "node:path";
import { fileURLToPath, URL } from "node:url";

import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";

import { numericFlag, resolveChaosRoot } from "./chaos-loop-flags.mjs";

const script = fileURLToPath(new URL("./chaos-loop.mjs", import.meta.url));

class Exit extends Error {}

beforeEach(() => {
    vi.spyOn(process, "exit").mockImplementation((code) => {
        throw Object.assign(new Exit(`exit ${code}`), { code });
    });
    vi.spyOn(console, "error").mockImplementation(() => {});
    vi.spyOn(console, "warn").mockImplementation(() => {});
});

afterEach(() => {
    vi.restoreAllMocks();
});

describe("numericFlag", () => {
    it("falls back when the flag is absent or last", () => {
        expect(numericFlag(["--x", "1"], "timeoutMs", 5)).toBe(5);
        expect(numericFlag(["--timeoutMs"], "timeoutMs", 5)).toBe(5);
    });

    it("reads the number after the flag", () => {
        expect(numericFlag(["--verbose", "--n", "42"], "n", 1)).toBe(42);
        expect(numericFlag(["--n", "0"], "n", 1)).toBe(0);
    });

    it("does not take a following flag as the value", () => {
        expect(
            numericFlag(
                ["--timeoutMs", "--maxSurvivors", "50"],
                "timeoutMs",
                9,
            ),
        ).toBe(9);
    });

    it("exits 2 naming the flag when the value is not a number", () => {
        expect(() => numericFlag(["--n", "abc"], "n", 1)).toThrow(Exit);
        expect(process.exit).toHaveBeenCalledWith(2);
        expect(console.error).toHaveBeenCalledWith(
            'error: --n expects a number, got "abc"',
        );
        expect(() => numericFlag(["--n", "Infinity"], "n", 1)).toThrow(Exit);
    });

    it("accepts the maximum and exits 2 above it", () => {
        expect(numericFlag(["--n", "10"], "n", 1, 10)).toBe(10);
        expect(() => numericFlag(["--n", "11"], "n", 1, 10)).toThrow(Exit);
        expect(console.error).toHaveBeenCalledWith(
            "error: --n must not exceed 10, got 11",
        );
    });
});

describe("resolveChaosRoot", () => {
    it("prefers the explicit root", async () => {
        await expect(resolveChaosRoot("/a/build/index.js", "/r")).resolves.toBe(
            "/r",
        );
    });

    it("derives the root from a bin under /build/", async () => {
        await expect(
            resolveChaosRoot("/opt/chaos/build/index.js", undefined),
        ).resolves.toBe("/opt/chaos");
        expect(console.warn).not.toHaveBeenCalled();
    });

    it("falls back to the bin's directory with a warning when there is no /build/", async () => {
        await expect(
            resolveChaosRoot("/opt/chaos/dist/index.js", ""),
        ).resolves.toBe("/opt/chaos/dist");
        expect(console.warn).toHaveBeenCalledTimes(1);
        expect(console.warn.mock.calls[0][0]).toContain(
            "has no /build/ segment",
        );
    });

    it("exits 2 with the install hint when neither is set", async () => {
        await expect(resolveChaosRoot(undefined, undefined)).rejects.toThrow(
            Exit,
        );
        expect(process.exit).toHaveBeenCalledWith(2);
        expect(console.error).toHaveBeenCalledWith(
            "error: cannot resolve CHAOS_MCP_ROOT.",
        );
    });
});

describe("tools/chaos-loop.mjs with a stub SDK", () => {
    let root;

    beforeEach(() => {
        root = mkdtempSync(path.join(os.tmpdir(), "chaos-loop-"));
        const client = path.join(
            root,
            "node_modules/@modelcontextprotocol/sdk/dist/esm/client",
        );
        mkdirSync(client, { recursive: true });
        writeFileSync(
            path.join(root, "node_modules/package.json"),
            '{"type":"module"}',
        );
        writeFileSync(
            path.join(client, "index.js"),
            `export class Client {
    async connect() {}
    async callTool(call, _schema, options) {
        if (process.env.STUB_FAIL) throw new Error("boom");
        return { echoed: call, options };
    }
    async close() {}
}
`,
        );
        writeFileSync(
            path.join(client, "stdio.js"),
            "export class StdioClientTransport {}\n",
        );
    });

    afterEach(() => {
        rmSync(root, { recursive: true, force: true });
    });

    const run = (args, env = {}) =>
        spawnSync(process.execPath, [script, ...args], {
            encoding: "utf8",
            env: {
                PATH: process.env.PATH,
                CHAOS_MCP_ROOT: root,
                CHAOS_MCP_BIN: path.join(root, "build/index.js"),
                ...env,
            },
        });

    it("passes the audit flags to the tool and widens the request timeout", () => {
        const result = run([
            "audit",
            "src/a.php",
            "--timeoutMs",
            "1000",
            "--maxSurvivors",
            "3",
        ]);
        expect(result.status).toBe(0);
        const out = JSON.parse(result.stdout);
        expect(out.tool).toBe("audit_code_resilience");
        expect(out.arguments).toEqual({
            filePath: "src/a.php",
            timeoutMs: 1000,
            outputFormat: "json",
            maxSurvivors: 3,
        });
        expect(out.result.options.timeout).toBe(121000);
    });

    it("estimates and verifies by command", () => {
        expect(JSON.parse(run(["estimate", "f.php"]).stdout).tool).toBe(
            "estimate_audit",
        );
        const verify = JSON.parse(
            run(["verify", "f.php", "--runId", "r1"]).stdout,
        );
        expect(verify.arguments).toEqual({ filePath: "f.php", runId: "r1" });
    });

    it("exits 2 on a timeout past the 32-bit timer bound", () => {
        const result = run(["audit", "f.php", "--timeoutMs", "2147483647"]);
        expect(result.status).toBe(2);
        expect(result.stderr).toContain("--timeoutMs must not exceed");
    });

    it("exits 2 on a missing runId, an unknown command and missing arguments", () => {
        expect(run(["verify", "f.php"]).stderr).toContain(
            "verify requires --runId",
        );
        expect(run(["verify", "f.php"]).status).toBe(2);
        expect(run(["bogus", "f.php"]).status).toBe(2);
        expect(run(["audit"]).stderr).toContain("Usage: chaos-loop");
    });

    it("exits 2 when the SDK is not at the root", () => {
        const result = run(["estimate", "f.php"], {
            CHAOS_MCP_ROOT: path.join(root, "elsewhere"),
        });
        expect(result.status).toBe(2);
        expect(result.stderr).toContain("SDK Client not importable");
    });

    it("exits 1 with the error when the tool call fails", () => {
        const result = run(["estimate", "f.php"], { STUB_FAIL: "1" });
        expect(result.status).toBe(1);
        expect(result.stderr).toContain("ERROR: boom");
    });
});
