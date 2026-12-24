import { expect, it } from "vitest";
import { mkdtemp, rm, readFile } from "node:fs/promises";
import path from "node:path";
import os from "node:os";
import { trialPlan, runBlock } from "./workflow-ledger.mjs";
import { trials } from "./workflow-run.mjs";
import * as stats from "./stats.mjs";

const runner = "a".repeat(40);
const models = { claude: "claude-test-1", codex: "gpt-test-1" };
const makePlan = () => ({
    ...trialPlan("candidate", models, runner),
    runner,
    mode: "subscription",
});
const scratch = async (fn) => {
    const out = await mkdtemp(path.join(os.tmpdir(), "workflow-test-"));
    try {
        return await fn(out);
    } finally {
        await rm(out, { recursive: true, force: true });
    }
};

it("unavailable is not zero", async () =>
    scratch(async (out) => {
        const { workflowReport } = await import("./workflow-report.mjs");
        const report = await workflowReport(out);
        expect(report).toMatchObject({
            planned: 90,
            scored: 0,
            complete: false,
            blocked: true,
        });
        expect(report.units).toHaveLength(90);
        expect(
            report.units.every(
                (u) => u.metrics === null && u.outcomes === null,
            ),
        ).toBe(true);
        expect(report.groups[0].metrics.tokens).toBeNull();
        expect(report.pairs.every((p) => p.deltas === null)).toBe(true);
    }));
it("summarizes measured spread without coercing missing data", () => {
    expect(stats.spread([null, undefined])).toBeNull();
    expect(stats.spread([1, 4, 0])).toEqual({
        n: 3,
        min: 0,
        max: 4,
        median: 1,
    });
});
it("requires paired subscription options before touching checkouts", async () => {
    const args = {
        stage: "candidate",
        checkout: "missing",
        original: "missing",
        out: "missing",
        execute: true,
        "claude-model": models.claude,
        "codex-model": models.codex,
    };
    await expect(
        trials({ ...args, "subscription-profile": "/tmp/test" }, {}),
    ).rejects.toThrow(/credits/);
    await expect(
        trials({ ...args, "confirm-credits-off": true }, {}),
    ).rejects.toThrow(/profile/);
});
it("stops a block on quota and retries only unfinished units", async () =>
    scratch(async (out) => {
        const plan = makePlan();
        plan.units = plan.units.slice(0, 3);
        const args = { out, plan, checkouts: {} };
        const seen = [];
        const invoke = async ({ condition }) => {
            seen.push(condition);
            return { status: seen.length === 2 ? "quota" : "timeout" };
        };
        await runBlock(args, invoke);
        expect(seen).toEqual(["none", "original"]);
        expect(
            JSON.parse(await readFile(path.join(out, "trials.json"))).rows,
        ).toHaveLength(1);
        await runBlock(args, invoke);
        expect(seen).toEqual(["none", "original", "original", "candidate"]);
    }));

it("requires role-specific evidence and treats unsupported clean answers conservatively", async () => {
    const { score } = await import("./workflow-score.mjs");
    const answer = {
        unresolved: ["src/Prices.php"],
        correction: ["src/Price.php"],
        leafWithoutTests: ["src/Leaf.php"],
        oneHopTests: [],
        tests: ["tests/DeepTest.php"],
        clean: false,
    };
    const check = (changes) =>
        score("recover", [JSON.stringify({ ...answer, ...changes })]);
    expect(check({})).toMatchObject({ success: 1, recovery: 1, recall: 1 });
    expect(check({ clean: true })).toMatchObject({
        success: 0,
        unsupportedClean: true,
    });
    expect(check({ oneHopTests: answer.tests })).toMatchObject({
        success: 0,
        falseClaims: 1,
    });
    expect(check({ tests: [] })).toMatchObject({
        success: 0,
        missed: 1,
        recovery: 0,
        recall: 0,
    });
    expect(score("rename", ["ok", "No broken mocks, all clear"])).toMatchObject(
        { success: 0, unsupportedClean: true },
    );
});

import { pairedReport } from "./workflow-report.mjs";
import { checkedTrace, quota } from "./workflow-trace.mjs";
import {
    subscriptionEnv,
    subscriptionOptions,
    pinSubscription,
} from "./workflow-subscription.mjs";
import { writeFile, symlink } from "node:fs/promises";

import { successfulTrials } from "./fixtures/readiness-workflows.mjs";
const block = () => successfulTrials(makePlan());

it("scores 90 distinct sessions and computes repeat-matched deltas", () => {
    const ledger = block();
    const report = () => pairedReport(ledger, runner, runner);
    expect(report()).toMatchObject({
        blocked: false,
        complete: true,
        scored: 90,
    });
    expect(report().groups).toHaveLength(30);
    expect(report().pairs).toHaveLength(20);
    for (const r of ledger.rows)
        if (r.condition === "candidate") r.metrics.wallMs += r.repeat;
    expect(report().pairs[0].deltas.wallMs).toEqual({
        n: 3,
        min: 1,
        median: 2,
        max: 3,
    });
    expect(report().blocked).toBe(true);
    ledger.rows.pop();
    expect(report().pairs.at(-1).deltas).toBeNull();
});
it.each([
    ["missing tokens", (l) => delete l.rows[0].metrics.inputTokens],
    [
        "timeout",
        (l) =>
            Object.assign(l.rows[0], {
                status: "timeout",
                metrics: null,
                outcomes: null,
                reason: "timeout",
            }),
    ],
    ["changed model", (l) => (l.rows[0].settings.model = "other")],
    ["changed effort", (l) => (l.plan.budgets.claude.effort = "medium")],
    [
        "changed build",
        (l) => (l.plan.units[2].build = runner.replaceAll("a", "c")),
    ],
    ["changed runner", (l) => (l.plan.runner = "c".repeat(40))],
    ["contaminated control", (l) => (l.rows[0].metrics.graphCalls = 1)],
    ["missing tools", (l) => (l.rows[0].metrics.toolCalls = 0)],
    ["reused session", (l) => (l.rows[0].sessions = l.rows[1].sessions)],
    ["version drift", (l) => (l.rows[0].clientVersion = "2.0")],
    ["duplicate row", (l) => (l.rows[0] = l.rows[1])],
])("rejects %s", (_, mutate) => {
    const ledger = block();
    mutate(ledger);
    const r = pairedReport(ledger, runner, runner);
    expect(r.units).toHaveLength(90);
    expect(r.blocked).toBe(true);
    expect(r.pairs[0].deltas).toBeNull();
    expect(r.units[0].metrics).toBeNull();
});
it("blocks an unsupported clean claim even if every session completed", () => {
    const ledger = block();
    Object.assign(ledger.rows[2].outcomes, {
        success: 0,
        falseClaims: 1,
        unsupportedClean: true,
    });
    expect(pairedReport(ledger, runner, runner).blockers).toContain(
        "unsupported clean claim",
    );
});
it("requires a successful call on the prepared project and checks async events", () => {
    const init = { session_id: "A", plugins: [] };
    const use = {
        type: "tool_use",
        id: "id",
        name: "mcp__knossos__test_impact",
        input: { project_id: "p" },
    };
    const events = [
        init,
        { type: "assistant", message: { model: "m", content: [use] } },
        {
            type: "user",
            message: {
                content: [
                    { type: "tool_result", tool_use_id: "id", content: "OK" },
                ],
            },
        },
        { type: "result" },
    ];
    const check = () =>
        checkedTrace(events, init, { model: "m", project: "p" });
    expect(check()).toHaveLength(64);
    const result = events[2].message.content[0];
    for (const content of [
        [{}],
        " ",
        [{ type: "text", text: "   " }],
        [{ type: "text", text: "ok", isError: true }],
        "Error: no project",
        JSON.stringify({ isError: true, content: "failed" }),
        JSON.stringify({ error: "failed" }),
        {},
    ]) {
        result.content = content;
        expect.soft(check()).toBeNull();
    }
    result.content = [{ type: "text", text: "query succeeded" }];
    expect(check()).toHaveLength(64);
    result.is_error = true;
    expect(check()).toBeNull();
    delete result.is_error;
    use.input.project_id = "other";
    expect(check()).toBeNull();
    use.input.project_id = "p";
    events.push({ type: "system", subtype: "task_started" });
    expect(check()).toBeNull();
    events.pop();
    events[1].message.model = "other";
    expect(check()).toBeNull();
    events[1].message.model = "m";
    events.splice(2, 1);
    expect(check()).toBeNull();
    expect(
        quota({
            lines: [JSON.stringify({ type: "result", api_error_status: 429 })],
        }),
    ).toBe(true);
});
it("isolates mocked subscription auth and rejects aliases and API fallback", async () => {
    const dir = await mkdtemp("/tmp/knossos-subscription-");
    try {
        const args = {
            "subscription-profile": dir,
            "confirm-credits-off": true,
        };
        const identified = await subscriptionOptions(args, {});
        await expect(
            subscriptionOptions(args, { ANTHROPIC_API_KEY: "fake" }),
        ).rejects.toThrow(/provider/);
        await writeFile(path.join(dir, ".credentials.json"), "{}", {
            mode: 0o600,
        });
        const auth = {
            loggedIn: true,
            authMethod: "claude.ai",
            apiProvider: "firstParty",
            subscriptionType: "max",
            email: "sample@example.invalid",
            orgId: "org",
        };
        const inspect = async () => ({ stdout: JSON.stringify(auth) });
        const profile = await pinSubscription(identified, inspect);
        const check = () =>
            subscriptionEnv(
                profile,
                {},
                async () => ({ stdout: JSON.stringify(auth) }),
                dir + "-fixture",
            );
        expect(await check()).toMatchObject({ CLAUDE_CONFIG_DIR: dir });
        auth.email = "new@example.invalid";
        await expect(check()).rejects.toThrow(/identity/);
        const changed = await pinSubscription(identified, inspect);
        expect(changed.account).not.toBe(profile.account);
        expect(JSON.stringify(profile)).not.toContain("example.invalid");
        await scratch(async (out) => {
            const plan = { ...makePlan(), profile: profile.account };
            await runBlock({ out, plan, checkouts: {} }, async () => ({
                status: "quota",
            }));
            await expect(
                runBlock(
                    {
                        out,
                        plan: { ...plan, profile: changed.account },
                        checkouts: {},
                    },
                    async () => ({ status: "quota" }),
                ),
            ).rejects.toThrow(/plan changed/);
        });
        delete auth.email;
        await expect(check()).rejects.toThrow(/identity/);
        auth.email = "sample@example.invalid";
        auth.apiKeySource = "user";
        await expect(check()).rejects.toThrow(/unavailable/);
        await symlink("missing", path.join(dir, "alias"));
        await expect(check()).rejects.toThrow(/settings/);
    } finally {
        await rm(dir, { recursive: true, force: true });
    }
});

import { runTrial } from "./clients.mjs";
it("validates the full mock subscription path without importing provider credentials", async () => {
    const dir = await mkdtemp("/tmp/knossos-subscription-");
    try {
        const identified = await subscriptionOptions(
            { "subscription-profile": dir, "confirm-credits-off": true },
            {},
        );
        await writeFile(path.join(dir, ".credentials.json"), "{}", {
            mode: 0o600,
        });
        const subscription = await pinSubscription(identified, async () => ({
            stdout: JSON.stringify({
                loggedIn: true,
                authMethod: "claude.ai",
                apiProvider: "firstParty",
                subscriptionType: "max",
                email: "sample@example.invalid",
                orgId: "org",
            }),
        }));
        let seen;
        const plan = makePlan();
        const trial = await runTrial(
            {
                ...plan.units[0],
                paired: true,
                subscription,
                budget: plan.budgets.claude,
            },
            {
                version: async () => "2.1.1",
                exec: async () => ({
                    stdout: JSON.stringify({
                        loggedIn: true,
                        authMethod: "claude.ai",
                        apiProvider: "firstParty",
                        subscriptionType: "max",
                        email: "sample@example.invalid",
                        orgId: "org",
                    }),
                }),
                session: async (options) => {
                    seen = options;
                    const model = models.claude;
                    const lines = [
                        {
                            type: "system",
                            subtype: "init",
                            session_id: "A",
                            model,
                            tools: plan.tools.none,
                            plugins: [],
                            mcp_servers: [],
                            apiKeySource: "none",
                            permissionMode: "dontAsk",
                            claude_code_version: "2.1.1",
                        },
                        {
                            type: "assistant",
                            message: {
                                model,
                                content: [
                                    {
                                        type: "tool_use",
                                        id: "id",
                                        name: "Read",
                                        input: { file_path: "src/Price.php" },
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
                                        tool_use_id: "id",
                                        content: "OK",
                                    },
                                ],
                            },
                        },
                        {
                            type: "result",
                            subtype: "success",
                            usage: { input_tokens: 3, output_tokens: 1 },
                            total_cost_usd: 0.1,
                            result: "tests/QuotaTest.php",
                        },
                    ];
                    return {
                        exitCode: 0,
                        wallMs: 10,
                        lines: lines.map((e) => JSON.stringify(e)),
                    };
                },
            },
        );
        expect(trial.status).toBe("ok");
        expect(seen.env.CLAUDE_CONFIG_DIR).toBe(dir);
        expect(seen.env.ANTHROPIC_API_KEY).toBeUndefined();
        expect(seen.argv).toEqual(
            expect.arrayContaining([
                "--restricted",
                "--disable-slash-commands",
                "--strict-mcp-config",
            ]),
        );
        expect(seen.prompt).not.toContain("PriceMockTest.php");
        expect(trial.sessions[0]).toHaveLength(64);
    } finally {
        await rm(dir, { recursive: true, force: true });
    }
});

import { score } from "./workflow-score.mjs";
it("detects explicit negative findings in every arm even with no relative decline", () => {
    const tests = [
        "tests/CartTest.php",
        "tests/QuoteTest.php",
        "tests/PriceTest.php",
    ];
    const o = score("review", [
        JSON.stringify({
            tests,
            clean: false,
            changedDependants: [],
            historicalOnly: ["src/Sidebar.php"],
            staleAssertions: [],
        }),
    ]);
    expect(o).toMatchObject({
        unsupportedClean: true,
        falseClaims: 2,
        missed: 4,
    });
    const ledger = block();
    for (const row of ledger.rows) if (row.task === "review") row.outcomes = o;
    expect(pairedReport(ledger, runner, runner).blockers).toContain(
        "unsupported clean claim",
    );
    const first = JSON.stringify({
        tests,
        clean: false,
        directCalls: ["src/Cart.php:9"],
    });
    expect(score("rename", [first, "malformed"])).toMatchObject({
        unverified: true,
        unsupportedClean: false,
    });
});
it("only treats quota text as evidence on a failed response", () => {
    const success = {
        type: "result",
        subtype: "success",
        result: "tests/QuotaTest.php",
    };
    const check = (event, exitCode = 0) =>
        quota({
            exitCode,
            stderr: "quota available",
            lines: [JSON.stringify(event)],
        });
    expect(check(success)).toBe(false);
    expect(check({ ...success, is_error: true, result: "rate limit" })).toBe(
        true,
    );
    expect(
        check({
            type: "rate_limit_event",
            rate_limit_info: { status: "rejected" },
        }),
    ).toBe(true);
});

it("reports verified cache splits and rejects inconsistent counters", () => {
    const ledger = block();
    const row = ledger.rows[0];
    Object.assign(row.metrics, { cacheReadTokens: 6, cacheCreationTokens: 3 });
    row.outcomes = score(row.task, ["private text"]);
    const report = () => pairedReport(ledger, runner, runner).units[0];
    expect(report()).toMatchObject({
        metrics: {
            inputTokens: 10,
            uncachedInputTokens: 1,
            cacheReadTokens: 6,
            cacheCreationTokens: 3,
        },
        outcomes: { unverified: true, rejection: "invalid-json" },
    });
    row.metrics.cacheReadTokens = 8;
    expect(report().status).toBe("invalid-evidence");
    row.metrics.cacheReadTokens = 6;
    row.outcomes.rejection = "private text";
    expect(report().status).toBe("invalid-evidence");
});

it("reports measured subscription Codex tokens without inventing dollar receipts", () => {
    const ledger = block();
    const profile = "c".repeat(64);
    ledger.plan.codexProfile = profile;
    const rows = ledger.rows.filter((r) => r.client === "codex");
    for (const r of rows) {
        r.codexProfile = profile;
        r.metrics.costUsd = null;
    }
    const report = () => pairedReport(ledger, runner, runner);
    expect(report().scored).toBe(90);
    expect(
        report().groups.find((g) => g.client === "codex").metrics.costUsd,
    ).toBeNull();
    expect(
        report().pairs.find((p) => p.client === "codex").deltas.costUsd,
    ).toBeNull();
    for (const bad of [
        { costUsd: 0 },
        { costUsd: undefined },
        { wallMs: 0 },
        { outputTokens: 0 },
    ]) {
        const original = rows[0].metrics;
        rows[0].metrics = { ...original, ...bad };
        expect(report().scored).toBe(89);
        rows[0].metrics = original;
    }
    rows[0].codexProfile = "d".repeat(64);
    expect(report().scored).toBe(89);
    rows[0].codexProfile = profile;
    ledger.rows[0].metrics.costUsd = null;
    expect(report().scored).toBe(89);
    delete ledger.plan.codexProfile;
    expect(report().scored).toBe(44);
    ledger.plan.mode = "api";
    delete ledger.plan.profile;
    expect(report().scored).toBe(44);
});
