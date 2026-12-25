import { it, expect, vi } from "vitest";
import { selectServers } from "./selective.mjs";
import { execFileSync, spawn } from "node:child_process";
import { mkdtemp, mkdir, writeFile, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { createInterface } from "node:readline";
import { legacy } from "./probe-client.mjs";

const question = "Who calls parse and who calls those functions?";
it.each([
    "Who calls parse?",
    "Find imports of parse",
    "Show two-hop imports",
    "Do not use Knossos. Trace two-hop callers of parse",
    "Explain the two-hop caller tool",
    "Trace two-hop callers of parse with grep only",
    "Trace three-hop callers",
    "Do not trace two-hop callers of parse",
    "Trace two-hop callers of parse. Use native search only.",
    "Trace two-hop callers of parse " + "x".repeat(8192),
    "",
])("skips discovery for %s", async (prompt) => {
    const probe = vi.fn();
    expect(await selectServers(prompt, "/repo", "/data", probe)).toEqual({
        mcpServers: {},
    });
    expect(probe).not.toHaveBeenCalled();
});
it.each([
    question,
    "Trace two-hop callers of parse",
    "Who calls parse, and who calls them? Do not execute code.",
    "Which functions call read and what calls those functions?",
    "Find functions in lib that directly call read. List callers of those functions.",
    "List callers of callers of parse",
    "Find functions that call parse, then list calls to those functions.",
])("probes only for explicit caller chains: %s", async (prompt) => {
    const probe = vi.fn().mockRejectedValue(new Error("offline"));
    expect(await selectServers(prompt, "/repo", "/data", probe)).toEqual({
        mcpServers: {},
    });
    expect(probe).toHaveBeenCalledOnce();
});
it("offers only a pinned two-hop trace on fresh exact roots and refuses later drift", async () => {
    const temp = await mkdtemp(path.join(os.tmpdir(), "selective-"));
    let child;
    try {
        const root = path.join(temp, "project space"),
            data = path.join(temp, "data");
        await mkdir(root);
        await mkdir(data);
        const file = path.join(root, "example.php");
        const select = () => selectServers(question, root, data);
        const empty = { mcpServers: {} };
        expect(await select()).toEqual(empty);
        await writeFile(
            file,
            "<?php function parse(){} function mid(){parse();} function top(){mid();}",
        );
        const scan = () =>
            execFileSync(
                "bin/knossos",
                ["scan", root, "--no-enrichers", "--json"],
                {
                    env: {
                        ...process.env,
                        KNOSSOS_DATA_DIR: data,
                        KNOSSOS_NO_WARM: "1",
                    },
                },
            );
        scan();
        await mkdir(path.join(root, "sub"));
        expect(
            await selectServers(question, path.join(root, "sub"), data),
        ).toEqual(empty);
        const config = JSON.parse(
            execFileSync(
                process.execPath,
                ["tools/eval/selective.mjs", root, data],
                { input: question, encoding: "utf8" },
            ),
        );
        expect(config).toEqual(await select());
        expect(Object.keys(config.mcpServers)).toEqual(["knossos"]);
        expect(JSON.stringify(config)).not.toContain("parse");
        const { command, args } = config.mcpServers.knossos;
        child = spawn(command, args);
        const lines = createInterface({ input: child.stdout })[
            Symbol.asyncIterator
        ]();
        let id = 0;
        async function request(method, params = {}) {
            child.stdin.write(
                JSON.stringify({ jsonrpc: "2.0", method, id: ++id, params }) +
                    "\n",
            );
            return JSON.parse((await lines.next()).value);
        }
        expect(
            (await request("initialize", { protocolVersion: legacy })).result
                .protocolVersion,
        ).toBe(legacy);
        expect(
            (await request("tools/list")).result.tools.map((t) => t.name),
        ).toEqual(["trace_callers"]);
        const trace = { name: "trace_callers", arguments: { symbol: "parse" } };
        expect(
            (await request("tools/call", { ...trace, name: "scan_project" }))
                .error,
        ).toBeTruthy();
        const scoped = (file) =>
            request("tools/call", {
                ...trace,
                arguments: { ...trace.arguments, caller_file: file },
            });
        expect((await scoped("../escape.rs")).error).toBeTruthy();
        expect(
            JSON.parse((await scoped("elsewhere.php")).result.content[0].text)
                .usages,
        ).toEqual([]);
        const result = (await scoped("example.php")).result;
        expect(result.structuredContent).toBeUndefined();
        const answer = JSON.parse(result.content[0].text);
        expect(answer.state).toBe("partial");
        expect(answer.reasons).toContain("unknown_scan_coverage");
        expect(answer.usages.rows.map((row) => row[0])).toEqual([1, 2]);
        await writeFile(file, "<?php function parse(){}");
        expect(await select()).toEqual(empty);
        expect((await request("tools/call", trace)).error).toBeTruthy();
        scan();
        expect((await request("tools/call", trace)).error).toBeTruthy();
    } finally {
        child?.stdin.end();
        await rm(temp, { recursive: true, force: true });
    }
}, 30000);
