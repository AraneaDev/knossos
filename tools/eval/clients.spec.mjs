import { mkdtemp, readFile, rm, stat } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { afterEach, expect, it, vi } from "vitest";
import { prepareWorkflow } from "./workflows.mjs";
import { runTrial, REPOSITORY_TOOLS, GRAPH_TOOLS } from "./clients.mjs";
import { restrict } from "./trial-graph.mjs";

let root;
afterEach(async () => {
    if (root) await rm(root, { recursive: true, force: true });
});

async function setup(task = "trace") {
    root = await mkdtemp(path.join(os.tmpdir(), "clients-"));
    const fixture = await prepareWorkflow(task, root, 1);
    const init = {
        type: "system",
        subtype: "init",
        model: "model",
        permissionMode: "dontAsk",
        tools: [...REPOSITORY_TOOLS],
        plugins: [],
        mcp_servers: [],
        claude_code_version: "2.1.1",
    };
    const result = {
        type: "result",
        subtype: "success",
        usage: { input_tokens: 2, output_tokens: 1 },
        total_cost_usd: 0.1,
        result: "answer",
    };
    const session = vi.fn(async () => ({
        lines: [init, result].map((e) => JSON.stringify(e)),
        exitCode: 0,
        wallMs: 4,
    }));
    const args = {
        task,
        fixture,
        client: "claude",
        condition: "none",
        repeat: 1,
        checkout: root,
        budget: {
            model: "model",
            effort: "medium",
            budgetUsd: 1,
            timeoutMs: 10000,
        },
    };
    const deps = {
        session,
        version: async () => "2.1.1",
        graph: async () => ({ build: "abc", version: async () => "1.2.3" }),
    };
    return { args, deps, session, init, result };
}

it.each(["registration", "write", "usage", "unavailable"])(
    "refuses contaminated runs (%s)",
    async (issue) => {
        const { args, deps, session, init, result } = await setup();
        if (issue === "registration")
            init.mcp_servers.push({ name: "knossos", status: "connected" });
        if (issue === "write") init.tools.push("Write");
        if (issue === "usage") delete result.usage;
        if (issue === "unavailable") deps.version = async () => null;
        const row = await runTrial(args, deps);
        expect(row.metrics).toBeNull();
        expect(row.status).toBe(
            { usage: "missing-usage", unavailable: "unavailable" }[issue] ??
                "contaminated",
        );
        if (issue === "registration") expect(row.reason).toMatch(/server/);
        if (issue === "write") expect(row.reason).toMatch(/tool/);
        if (issue === "unavailable") expect(session).not.toHaveBeenCalled();
    },
);

it("detaches scoring, pins reads and edits only between the two rename prompts", async () => {
    const { args, deps, session } = await setup("rename");
    const run = session.getMockImplementation();
    const seen = [];
    session.mockImplementation(async (options) => {
        await expect(stat(args.fixture.scoringPath)).rejects.toMatchObject({
            code: "ENOENT",
        });
        expect(options.cwd).toBe(args.fixture.project);
        expect(options.argv).toContain("--strict-mcp-config");
        expect(options.argv).toContain("Read(./**)");
        expect(options.argv).not.toContain("Read");
        expect(options.argv).toContain(REPOSITORY_TOOLS.join(","));
        expect(options.env).not.toHaveProperty("CODEX_HOME");
        seen.push(
            await readFile(path.join(options.cwd, "src/Price.php"), "utf8"),
        );
        return run();
    });
    const row = await runTrial(args, deps);
    expect(row).toMatchObject({
        status: "ok",
        metrics: { costUsd: 0.2, inputTokens: 4 },
        answers: ["answer", "answer"],
    });
    expect(seen[0]).toContain("function cost");
    expect(seen[1]).toContain("function amount");
});

it("requires the connected build and full query set", async () => {
    const { args, deps, init } = await setup();
    args.condition = "candidate";
    init.mcp_servers.push({ name: "knossos", status: "connected" });
    init.tools.push(...GRAPH_TOOLS.map((t) => "mcp__knossos__" + t));
    expect(await runTrial(args, deps)).toMatchObject({
        status: "ok",
        build: "abc",
        graphVersion: "1.2.3",
    });
});

it("hands Codex off before any local invocation", async () => {
    const { args, deps, session } = await setup();
    expect(await runTrial({ ...args, client: "codex" }, deps)).toMatchObject({
        status: "unavailable",
        handoff: expect.stringMatching(/fresh/i),
    });
    expect(session).not.toHaveBeenCalled();
});

it("prevents refreshes, writes and cross-project calls even when omitted from discovery", () => {
    const call = (name, project_id) =>
        restrict(
            {
                method: "tools/call",
                params: {
                    name,
                    arguments: { project_id, refresh_if_stale: true },
                },
            },
            "fixture",
        );
    expect(call("scan_project", "fixture")).toBeNull();
    expect(call("test_impact", "other")).toBeNull();
    expect(
        call("test_impact", "fixture").params.arguments.refresh_if_stale,
    ).toBe(false);
});

it("refuses Codex when host isolation cannot be attested", async () => {
    const { args, deps, session } = await setup();
    deps.desktop = {
        capabilities: async () => ({
            version: "2.1.1",
            hostAllowed: false,
            freshSession: true,
            isolatedProfile: true,
            strictTools: true,
            readOnly: true,
        }),
        openFresh: session,
    };
    expect(await runTrial({ ...args, client: "codex" }, deps)).toMatchObject({
        status: "unavailable",
    });
    expect(session).not.toHaveBeenCalled();
});

it("rejects a repository tool reaching a sibling file", async () => {
    const { args, deps, session } = await setup();
    const run = session.getMockImplementation();
    session.mockImplementation(async () => {
        const output = await run();
        output.lines.splice(
            1,
            0,
            JSON.stringify({
                type: "assistant",
                message: {
                    content: [
                        {
                            type: "tool_use",
                            name: "Read",
                            input: { file_path: "../config" },
                        },
                    ],
                },
            }),
        );
        return output;
    });
    expect(await runTrial(args, deps)).toMatchObject({
        status: "contaminated",
    });
});

it("does not score a final result over the trial ceiling", async () => {
    const { args, deps, result } = await setup();
    result.total_cost_usd = 1.1;
    expect(await runTrial(args, deps)).toMatchObject({
        status: "budget",
        metrics: null,
    });
});

it("rejects an enabled server without a verified version", async () => {
    const { args, deps, init } = await setup();
    args.condition = "original";
    init.mcp_servers.push({ name: "knossos", status: "connected" });
    init.tools.push(...GRAPH_TOOLS.map((t) => "mcp__knossos__" + t));
    deps.graph = async () => ({ build: "abc", version: async () => null });
    expect(await runTrial(args, deps)).toMatchObject({
        status: "unavailable",
        metrics: null,
    });
});

it("refuses bypass permissions even with an ordinary tool inventory", async () => {
    const { args, deps, init } = await setup();
    init.permissionMode = "bypassPermissions";
    expect(await runTrial(args, deps)).toMatchObject({
        status: "contaminated",
    });
});

it("finishes a clean rescan of the rename before the second enabled prompt", async () => {
    const { args, deps, session, init } = await setup("rename");
    args.condition = "original";
    init.mcp_servers.push({ name: "knossos", status: "connected" });
    init.tools.push(...GRAPH_TOOLS.map((t) => "mcp__knossos__" + t));
    const events = [];
    const prepare = deps.graph;
    deps.graph = async ({ project, env }) => {
        expect(env).not.toHaveProperty("ANTHROPIC_API_KEY");
        const source = await readFile(
            path.join(project, "src/Price.php"),
            "utf8",
        );
        events.push(source.match(/function (\w+)\(/)[1]);
        return prepare();
    };
    const run = session.getMockImplementation();
    session.mockImplementation(async ({ env }) => {
        env.ANTHROPIC_API_KEY = "fake-session-only";
        events.push("prompt");
        return run();
    });
    expect(await runTrial(args, deps)).toMatchObject({ status: "ok" });
    expect(events).toEqual(["cost", "prompt", "amount", "prompt"]);
    expect(GRAPH_TOOLS).toEqual(
        expect.arrayContaining(["audit_tests", "verify_test_doubles"]),
    );
});

it("separates cache reads and creation across both rename turns", async () => {
    const { args, deps, result } = await setup("rename");
    Object.assign(result.usage, {
        cache_read_input_tokens: 10,
        cache_creation_input_tokens: 3,
    });
    expect((await runTrial(args, deps)).metrics).toMatchObject({
        inputTokens: 30,
        cacheReadTokens: 20,
        cacheCreationTokens: 6,
        outputTokens: 2,
    });
});

it("rejects degraded or empty PHP benchmark graphs before a model call", async () => {
    const { assertWorkflowScan } = await import("./clients.mjs");
    const scan = {
        project_id: "p",
        snapshot_id: "s",
        data: { files: 10, nodes: 44, edges: 77, degraded_languages: [] },
    };
    expect(() => assertWorkflowScan(scan)).not.toThrow();
    for (const fields of [
        { nodes: 0 },
        { edges: 0 },
        { files: 0 },
        { degraded_languages: ["knossos.php"] },
        { nodes: undefined },
    ]) {
        expect(() =>
            assertWorkflowScan({ ...scan, data: { ...scan.data, ...fields } }),
        ).toThrow();
    }
});

it.each(["ok", "api", "zero", "drift", "absent", "empty"])(
    "checks Codex subscription evidence (%s)",
    async (issue) => {
        const { args, deps, session, init, result } = await setup();
        const codexProfile = "c".repeat(64);
        const caps = {
            version: "2.1.1",
            hostAllowed: true,
            freshSession: true,
            isolatedProfile: true,
            strictTools: true,
            readOnly: true,
            subscriptionProfile: codexProfile,
        };
        deps.codexHost = { capabilities: async () => caps, openFresh: session };
        init.subscriptionProfile = codexProfile;
        init.apiKeySource = "none";
        result.total_cost_usd = null;
        const run = () =>
            runTrial({ ...args, client: "codex", codexProfile }, deps);
        if (issue === "api") init.apiKeySource = "env";
        if (issue === "zero") result.total_cost_usd = 0;
        if (issue === "absent") delete result.total_cost_usd;
        if (issue === "empty") result.usage.input_tokens = 0;
        if (issue === "drift") caps.subscriptionProfile = "f".repeat(64);
        const actual = await run();
        if (issue !== "ok") {
            expect(actual.status).toBe(
                issue === "drift" ? "unavailable" : "missing-usage",
            );
            if (issue === "drift") expect(session).not.toHaveBeenCalled();
            return;
        }
        expect(actual).toMatchObject({
            status: "ok",
            codexProfile,
            metrics: {
                costUsd: null,
                inputTokens: 2,
                outputTokens: 1,
                wallMs: 4,
            },
        });
    },
);
