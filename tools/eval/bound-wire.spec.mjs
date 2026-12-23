import { once } from "node:events";
import { mkdtemp, readFile, rm, symlink } from "node:fs/promises";
import { execFileSync, spawn } from "node:child_process";
import os from "node:os";
import path from "node:path";
import { createInterface } from "node:readline";
import assert from "node:assert/strict";
import { afterAll, beforeAll, it } from "vitest";
import { WORKFLOW_IDS } from "./workflows.mjs";
import { runTrial, REPOSITORY_TOOLS } from "./clients.mjs";
import { legacy } from "./probe-client.mjs";

// The quality image excludes .git. Give the synthetic trial its own build
// revision while exercising the installed scanner and server unchanged.
let checkout, revision;
beforeAll(async () => {
    checkout = await mkdtemp(path.join(os.tmpdir(), "knossos-wire-"));
    const git = (...args) =>
        execFileSync("git", args, {
            cwd: checkout,
            encoding: "utf8",
            env: {
                PATH: process.env.PATH,
                GIT_CONFIG_GLOBAL: os.devNull,
                GIT_CONFIG_NOSYSTEM: "1",
            },
        }).trim();
    for (const entry of ["bin", "tools", "version.txt"])
        await symlink(path.resolve(entry), path.join(checkout, entry));
    git("init", "--quiet");
    git("add", "bin", "tools", "version.txt");
    git(
        "-c",
        "user.name=Fixture",
        "-c",
        "user.email=fixture@example.invalid",
        "commit",
        "--quiet",
        "-m",
        "Synthetic wire fixture",
    );
    revision = git("rev-parse", "HEAD");
});
afterAll(async () => {
    if (checkout) await rm(checkout, { recursive: true, force: true });
});

// A synthetic read-only session exercises the same scan, configuration,
// transcript verifier and gateway as the opt-in experiment.
it.each([...WORKFLOW_IDS, "dedicated"])(
    "delivers bound evidence across stdio for %s",
    async (variant) => {
        const dedicated = variant === "dedicated";
        const task = dedicated ? "trace" : variant;
        let n = 0;
        const result = await runTrial(
            {
                task,
                client: "claude",
                condition: "candidate",
                paired: true,
                repeat: 24301,
                checkout,
                budget: {
                    model: "synthetic",
                    effort: "high",
                    timeoutMs: 30000,
                    budgetUsd: 1,
                },
            },
            {
                bound: true,
                traceOnly: dedicated,
                optionalBound: task === "trace",
                version: async () => "1.2.3",
                session: async ({ argv }) => {
                    const config = JSON.parse(
                        await readFile(
                            argv[argv.indexOf("--mcp-config") + 1],
                            "utf8",
                        ),
                    ).mcpServers.knossos;
                    assert.equal(config.args.length, dedicated ? 9 : 8);
                    assert.equal(config.args[7], "0");
                    const p = spawn(config.command, config.args, {
                        timeout: 10000,
                    });
                    const closed = once(p, "close");
                    const lines = createInterface({ input: p.stdout })[
                        Symbol.asyncIterator
                    ]();
                    let id = 0;
                    async function rpc(method, params) {
                        p.stdin.write(
                            JSON.stringify({
                                jsonrpc: "2.0",
                                id: ++id,
                                method,
                                params,
                            }) + "\n",
                        );
                        const reply = JSON.parse((await lines.next()).value);
                        return reply.result;
                    }
                    await rpc("initialize", {
                        protocolVersion: legacy,
                        capabilities: {},
                        clientInfo: { name: "audit", version: "1" },
                    });
                    p.stdin.write(
                        JSON.stringify({
                            jsonrpc: "2.0",
                            method: "notifications/initialized",
                        }) + "\n",
                    );
                    const tools = (await rpc("tools/list", {})).tools;
                    assert.equal(tools.length, 1);
                    const name = dedicated ? "trace_callers" : "inspect_change";
                    assert.equal(tools[0].name, name);
                    if (dedicated) {
                        assert.deepEqual(tools[0].inputSchema.required, [
                            "symbol",
                        ]);
                        for (const [operation, input] of [
                            ["inspect_change", { symbol: "C" }],
                            [name, { files: ["a.php"] }],
                            [name, { symbol: "C", caller_depth: 1 }],
                        ])
                            assert.equal(
                                await rpc("tools/call", {
                                    name: operation,
                                    arguments: input,
                                }),
                                undefined,
                            );
                    }
                    const input =
                        task === "recover"
                            ? { files: ["src/Price.php"] }
                            : { symbol: n ? "App\\Price" : "App\\Price::cost" };
                    assert.equal(
                        await rpc("tools/call", {
                            name,
                            arguments: { ...input, project_id: "other" },
                        }),
                        undefined,
                    );
                    assert.equal(
                        await rpc("tools/call", {
                            name: "list_projects",
                            arguments: {},
                        }),
                        undefined,
                    );
                    if (task === "trace" && !dedicated) {
                        const trace = await rpc("tools/call", {
                            name,
                            arguments: { ...input, caller_depth: 2 },
                        });
                        assert.equal(
                            trace.structuredContent.snapshot_id,
                            config.args[6],
                        );
                        const calls = trace.structuredContent.callers;
                        assert.ok(
                            !calls.reasons.includes("unknown_scan_coverage"),
                        );
                        assert.ok((calls.usages.rows ?? calls.usages).length);
                    }
                    if (task === "recover") {
                        for (const [file, depth, state] of [
                            ["src/Prices.php", 1, "inconclusive"],
                            ["src/Price.php", 1, "partial"],
                            ["src/Leaf.php", 12, "complete"],
                        ]) {
                            const check = await rpc("tools/call", {
                                name,
                                arguments: { files: [file], max_depth: depth },
                            });
                            assert.equal(
                                check.structuredContent.tests.state,
                                state,
                            );
                            assert.equal(
                                check.structuredContent.tests.test_files.length,
                                0,
                            );
                        }
                    }
                    const r = await rpc("tools/call", {
                        name,
                        arguments: input,
                    });
                    p.stdin.end();
                    assert.equal((await closed)[0], 0);
                    const b = r.structuredContent;
                    assert.deepEqual(b, JSON.parse(r.content[0].text));
                    const count =
                        b.callers?.usages?.rows?.length ??
                        b.callers?.usages?.length;
                    assert.equal(b.project_id, config.args[3]);
                    assert.equal(b.snapshot_id, config.args[6]);
                    if (task === "recover")
                        assert.equal(
                            b.tests.test_files[0].path,
                            "tests/DeepTest.php",
                        );
                    else if (dedicated) {
                        assert.ok(count >= 3);
                        assert.equal(b.tests, undefined);
                        assert.equal(b.mocks, undefined);
                    } else if (!n) {
                        assert.equal(count, 3);
                        assert.equal(b.tests.test_files.rows.length, 4);
                        assert.equal(b.tests.test_files_via_wiring.length, 1);
                    }
                    if (task === "rename" && n)
                        assert.equal(b.mocks.doubles[0].findings[0].line, 13);
                    const init = {
                        type: "system",
                        subtype: "init",
                        model: "synthetic",
                        permissionMode: "dontAsk",
                        tools: [...REPOSITORY_TOOLS, "mcp__knossos__" + name],
                        plugins: [],
                        mcp_servers: [{ name: "knossos", status: "connected" }],
                        claude_code_version: "1.2.3",
                        session_id: "fake" + ++n,
                    };
                    return {
                        lines: [
                            init,
                            {
                                type: "assistant",
                                message: {
                                    model: "synthetic",
                                    content: [
                                        {
                                            type: "tool_use",
                                            id: "1",
                                            name: "mcp__knossos__" + name,
                                            input,
                                        },
                                    ],
                                },
                            },
                            {
                                type: "user",
                                message: {
                                    content: [
                                        {
                                            type: "tool_result",
                                            tool_use_id: "1",
                                            content: r.content,
                                        },
                                    ],
                                },
                            },
                            {
                                type: "result",
                                subtype: "success",
                                usage: { input_tokens: 2, output_tokens: 1 },
                                total_cost_usd: 0,
                                result: "synthetic",
                            },
                        ].map((e) => JSON.stringify(e)),
                        exitCode: 0,
                        wallMs: 2,
                    };
                },
            },
        );
        assert.equal(result.status, "ok", task + " " + result.reason);
        assert.equal(result.build, revision);
        if (task === "trace")
            assert.deepEqual(result.records[0].adoption, {
                available: true,
                used: true,
                nativeCalls: 0,
                graphCalls: 1,
            });
        assert.equal(n, task === "rename" ? 2 : 1);
    },
    30000,
);
