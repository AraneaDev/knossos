import { subscriptionEnv } from "./workflow-subscription.mjs";
import { checkedTrace, quota } from "./workflow-trace.mjs";
import { contract } from "./workflow-score.mjs";
import { execFile } from "node:child_process";
import os from "node:os";
import { mkdtemp, readFile, rm, writeFile } from "node:fs/promises";
import path from "node:path";
import { fileURLToPath } from "node:url";
import { promisify } from "node:util";
import { armArgv, contamination } from "./arms.mjs";
import { evalEnv, evalPaths, seedConfig } from "./env.mjs";
import { runSession } from "./session.mjs";
import { parseTranscript, finalText } from "./transcript.mjs";
import { GRAPH_TOOLS } from "./trial-graph.mjs";
import {
    prepareWorkflow,
    applyWorkflowEdit,
    verifyWorkflowState,
} from "./workflows.mjs";

export { GRAPH_TOOLS };
export const REPOSITORY_TOOLS = ["Read", "Glob", "Grep"];
const exec = promisify(execFile);
const gateway = fileURLToPath(new URL("./trial-graph.mjs", import.meta.url));
const handoff =
    "Open a fresh Codex session on a verified host with an isolated profile, read-only fixture access and only the specified MCP configuration. Verify client version, tool inventory and usage before accepting results.";
const unavailable = (reason) => ({
    status: "unavailable",
    reason,
    metrics: null,
});

// Every generated PHP workflow contains declarations and relationships.
// A scan may exit successfully with a partial graph after worker failure.
export function assertWorkflowScan(scan) {
    const data = scan?.data;
    if (
        !scan?.snapshot_id ||
        !scan.project_id ||
        !data ||
        ![data.files, data.nodes, data.edges].every(
            (n) => Number.isSafeInteger(n) && n > 0,
        ) ||
        !Array.isArray(data.degraded_languages) ||
        data.degraded_languages.length
    )
        throw new Error("Missing or degraded workflow graph");
}

async function prepareGraph({
    checkout,
    project,
    paths,
    env,
    timeoutMs,
    bound,
    traceOnly,
}) {
    const options = { cwd: checkout, env, timeout: timeoutMs };
    const build = (
        await exec("git", ["rev-parse", "HEAD"], options)
    ).stdout.trim();
    const version = (
        await readFile(path.join(checkout, "version.txt"), "utf8")
    ).trim();
    const scan = JSON.parse(
        (
            await exec(
                path.join(checkout, "bin/knossos"),
                ["scan", project, "--json"],
                options,
            )
        ).stdout,
    );
    assertWorkflowScan(scan);
    const receipt = path.join(paths.data, "server-version");
    const knossos = {
        command: process.execPath,
        args: [
            bound
                ? fileURLToPath(new URL("./bound.mjs", import.meta.url))
                : gateway,
            checkout,
            project,
            scan.project_id,
            paths.data,
            receipt,
            ...(bound
                ? [
                      scan.snapshot_id,
                      String(scan.data.left_out_files ?? "unknown"),
                      ...(traceOnly ? ["trace_callers"] : []),
                  ]
                : []),
        ],
    };
    await writeFile(
        paths.mcpConfig,
        JSON.stringify({ mcpServers: { knossos } }),
    );
    return {
        build,
        project: scan.project_id,
        boundSnapshot: bound ? scan.snapshot_id : undefined,
        version: async () => {
            const observed = await readFile(receipt, "utf8").catch(() => null);
            await rm(receipt, { force: true });
            return observed === version ? observed : null;
        },
    };
}

async function claudeVersion(options) {
    const { stdout } = await exec("claude", ["--version"], options);
    return stdout.match(/^([\d.]+) \(Claude Code\)/)?.[1];
}

// Keep the harness's noninteractive restrictions, but never expose a shell or
// Skill to a trial. Supply the review history through the harness instead.
function flags(arm, budget, paths, tools) {
    const argv = armArgv(arm, { ...budget, mcpConfigPath: paths.mcpConfig });
    argv[argv.indexOf("--tools") + 1] = REPOSITORY_TOOLS.join(",");
    // Glob and Grep use the client's read policy. A blanket Read grant
    // could expose files beyond the working directory.
    argv.splice(
        argv.indexOf("--allowedTools") + 1,
        Infinity,
        "Read(./**)",
        ...tools.filter((t) => t.startsWith("mcp__knossos__")),
    );
    return [...argv, "--effort", budget.effort, "--setting-sources", ""];
}

function outsideFixture(call, cwd) {
    if (!REPOSITORY_TOOLS.includes(call.name)) return false;
    const input = call.input;
    const target = call.name === "Read" ? input.file_path : (input.path ?? ".");
    const inside = (file) => {
        if (typeof file !== "string" || file.startsWith("~")) return false;
        const relative = path.relative(cwd, path.resolve(cwd, file));
        return relative !== ".." && !relative.startsWith("../");
    };
    return !inside(target) || (call.name === "Glob" && !inside(input.pattern));
}

function assess(output, context) {
    const { tools, arm, clientVersion, model, cwd, paired } = context;
    if (quota(output)) return { status: "quota" };
    const { lines, timedOut, exitCode } = output;
    if (timedOut) return { status: "timeout", reason: "session deadline" };
    const record = parseTranscript(lines);
    if (record.unparsed || !record.init)
        return { status: "failed", reason: "invalid transcript" };
    const events = lines
        .filter((line) => line.trim())
        .map((line) => JSON.parse(line));
    const starts = events.filter(
        (e) => e.type === "system" && e.subtype === "init",
    );
    const results = events.filter((e) => e.type === "result");
    const init = starts[0];
    const problems = contamination(record, arm);
    if (init.permissionMode !== "dontAsk")
        problems.push("unexpected permission mode");
    if (
        starts.length !== 1 ||
        init.claude_code_version !== clientVersion ||
        record.init.model !== model
    )
        problems.push("unexpected client version or model");
    if (!Array.isArray(init.mcp_servers) || !Array.isArray(init.plugins))
        problems.push("missing registration inventory");
    if (
        tools.some((t) => !record.init.tools.includes(t)) ||
        record.init.tools.some((t) => !tools.includes(t)) ||
        record.toolCalls.some(
            (c) => !tools.includes(c.name) || outsideFixture(c, cwd),
        )
    )
        problems.push("unexpected or missing tool");
    if (problems.length)
        return { status: "contaminated", reason: problems.join(", ") };
    const result = results[0];
    if (/budget/.test(result?.subtype + " " + result?.terminal_reason))
        return { status: "budget", reason: "client cost ceiling" };
    if (
        exitCode !== 0 ||
        results.length !== 1 ||
        result.is_error ||
        result.subtype !== "success" ||
        !finalText(record).trim()
    )
        return { status: "failed", reason: "incomplete session" };
    const usage = result.usage;
    if (
        ![
            usage?.input_tokens,
            usage?.output_tokens,
            usage?.cache_read_input_tokens ?? 0,
            usage?.cache_creation_input_tokens ?? 0,
            output.wallMs,
        ].every((n) => Number.isSafeInteger(n) && n >= 0) ||
        (context.codexProfile
            ? result.total_cost_usd !== null ||
              init.apiKeySource !== "none" ||
              init.subscriptionProfile !== context.codexProfile ||
              !usage.output_tokens ||
              !(usage.input_tokens || usage.cache_read_input_tokens) ||
              !output.wallMs
            : !Number.isFinite(result.total_cost_usd) ||
              result.total_cost_usd < 0)
    )
        return { status: "missing-usage", reason: "missing tokens or cost" };
    if (paired) {
        const session = checkedTrace(events, init, context);
        if (!session)
            return { status: "contaminated", reason: "invalid trace" };
        if (
            !usage.output_tokens ||
            !(
                usage.input_tokens ||
                usage.cache_read_input_tokens ||
                usage.cache_creation_input_tokens
            )
        )
            return { status: "missing-usage" };
        return { record, session };
    }
    return { record };
}

// A client bridge must attest these properties before receiving any prompt.
// It supplies fresh sessions normalized to the harness's stream events. The
// standalone CLI has no such bridge and never launches a Codex subprocess.
async function adapter(client, deps, options) {
    if (client === "codex") {
        const bridge = deps.codexHost ?? deps.desktop;
        const caps = await bridge?.capabilities();
        if (
            !caps?.version ||
            (options.codexProfile !== undefined &&
                caps.subscriptionProfile !== options.codexProfile) ||
            caps.hostAllowed !== true ||
            caps.freshSession !== true ||
            caps.isolatedProfile !== true ||
            caps.readOnly !== true ||
            caps.strictTools !== true ||
            typeof bridge.openFresh !== "function"
        )
            return null;
        return {
            version: caps.version,
            invoke: (request) => bridge.openFresh(request),
        };
    }
    const version = await (deps.version ?? claudeVersion)(options);
    if (!version) return null;
    return {
        version,
        invoke: ({ cwd, prompt, budget, tools, arm, paths }) =>
            runClaude(
                { cwd, prompt, budget, tools, arm, paths },
                options.env,
                deps.session ?? runSession,
            ),
    };
}

async function runClaude(
    { cwd, prompt, budget, tools, arm, paths },
    env,
    session,
) {
    const argv = flags(arm, budget, paths, tools);
    if (budget.subscription)
        argv.push("--restricted", "--disable-slash-commands");
    return session({
        claudeBin: "claude",
        argv,
        prompt,
        cwd,
        env,
        transcriptPath: "/dev/null",
        timeoutMs: budget.timeoutMs,
    });
}

// The caller owns a fresh prepareWorkflow fixture and disposes its root.
// Only metadata and metrics may go into the ledger. Scoring stays in memory.
export async function runTrial(options, deps = {}) {
    if (options.fixture) return runPrepared(options, deps);
    const root = await mkdtemp(path.join(os.tmpdir(), "knossos-trial-"));
    try {
        const fixture = await prepareWorkflow(
            options.task,
            root,
            options.repeat,
        );
        return await runPrepared({ ...options, fixture }, deps);
    } finally {
        await rm(root, { recursive: true, force: true });
    }
}

async function runPrepared(
    {
        client,
        condition,
        task,
        fixture,
        checkout,
        budget,
        paired,
        codexProfile,
        subscription,
    },
    deps,
) {
    if (
        !["claude", "codex"].includes(client) ||
        !["none", "original", "candidate"].includes(condition) ||
        !fixture?.scoringPath ||
        task !== fixture.id ||
        (codexProfile !== undefined &&
            (client !== "codex" ||
                typeof codexProfile !== "string" ||
                !/^[a-f0-9]{64}$/.test(codexProfile))) ||
        !budget?.model ||
        !budget.effort ||
        !Number.isFinite(budget.budgetUsd) ||
        budget.budgetUsd <= 0 ||
        !Number.isSafeInteger(budget.timeoutMs) ||
        budget.timeoutMs <= 0
    )
        return unavailable("invalid trial configuration");
    const paths = evalPaths(fixture.agentRoot);
    const cwd = fixture.project;
    const enabled = condition !== "none";
    const bound =
        enabled && deps.bound === true && paired && client === "claude";
    const traceOnly = bound && deps.traceOnly === true;
    const tools = [
        ...REPOSITORY_TOOLS,
        ...(enabled
            ? (bound
                  ? [traceOnly ? "trace_callers" : "inspect_change"]
                  : GRAPH_TOOLS
              ).map((t) => "mcp__knossos__" + t)
            : []),
    ];
    const arm = enabled ? "tools" : "baseline";
    let stage = "fixture";
    try {
        await verifyWorkflowState(fixture);
        const expected = JSON.parse(
            await readFile(fixture.scoringPath, "utf8"),
        );
        await rm(fixture.scoringPath);
        const env = await evalEnv(paths, {
            base: {
                PATH: process.env.PATH,
                GIT_CONFIG_GLOBAL: "/dev/null",
                GIT_CONFIG_NOSYSTEM: "1",
            },
        });
        const subscribed = client === "claude" && !!subscription;
        if (subscribed) stage = "identity";
        const clientEnv = subscribed
            ? await subscriptionEnv(subscription, env, deps.exec ?? exec, cwd)
            : { ...env };
        stage = "client isolation";
        const selected = await adapter(client, deps, {
            codexProfile,
            cwd,
            env: clientEnv,
            timeout: budget.timeoutMs,
        });
        if (!selected)
            return {
                ...unavailable("client isolation or version unavailable"),
                ...(client === "codex" ? { handoff } : {}),
            };
        // Never import a user's credentials or settings from their home.
        await seedConfig(paths, [cwd], { realHome: paths.home });
        if (client === "claude" && !subscribed && !deps.session) {
            const key = process.env.ANTHROPIC_API_KEY;
            if (!key)
                return unavailable(
                    "isolated Claude API credential unavailable",
                );
            clientEnv.ANTHROPIC_API_KEY = key;
        }
        const history =
            task === "review"
                ? (
                      await exec(
                          "git",
                          ["log", "--name-status", "--format=%h %s"],
                          { cwd, env },
                      )
                  ).stdout +
                  (await exec("git", ["diff", "HEAD^", "HEAD"], { cwd, env }))
                      .stdout
                : "";
        const records = [];
        const sessions = [];
        const metadata = {
            clientVersion: selected.version,
            ...(codexProfile ? { codexProfile } : {}),
            build: null,
            graphVersion: null,
        };
        const metrics = {
            inputTokens: 0,
            cacheReadTokens: 0,
            cacheCreationTokens: 0,
            outputTokens: 0,
            wallMs: 0,
            costUsd: codexProfile ? null : 0,
        };
        for (const [index, text] of fixture.prompts.entries()) {
            stage = "fixture";
            if (index) await applyWorkflowEdit(fixture);
            const question = paired ? contract(task, index) : text;
            const prompt = history
                ? question + "\nGit history:\n" + history
                : question;
            const remaining = {
                ...budget,
                subscription: subscribed || !!codexProfile,
                budgetUsd: codexProfile
                    ? budget.budgetUsd
                    : budget.budgetUsd - metrics.costUsd,
                timeoutMs: budget.timeoutMs - metrics.wallMs,
            };
            if (remaining.budgetUsd <= 0 || remaining.timeoutMs <= 0)
                return {
                    status: remaining.budgetUsd <= 0 ? "budget" : "timeout",
                    reason: "trial limit",
                    metrics: null,
                };
            // Each prompt reads a pre-scanned graph. Only the harness
            // may update it after applying the prescribed rename.
            stage = "graph preparation";
            const graph = enabled
                ? await (deps.graph ?? prepareGraph)({
                      checkout: path.resolve(checkout),
                      project: cwd,
                      bound,
                      traceOnly,
                      paths,
                      env,
                      timeoutMs: budget.timeoutMs,
                  })
                : null;
            if (graph) {
                if (index && graph.build !== metadata.build)
                    return unavailable("graph build changed");
                metadata.build = graph.build;
            }
            if (subscribed) {
                stage = "identity";
                await subscriptionEnv(
                    subscription,
                    env,
                    deps.exec ?? exec,
                    cwd,
                );
            }
            stage = "session";
            const output = await selected.invoke({
                cwd,
                prompt,
                budget: remaining,
                tools,
                arm,
                ...(client === "claude"
                    ? { paths }
                    : { mcpConfigPath: enabled ? paths.mcpConfig : null }),
            });
            stage = "fixture";
            await verifyWorkflowState(fixture, { edited: index > 0 });
            stage = "transcript";
            const checked = assess(output, {
                tools,
                arm,
                ...metadata,
                cwd,
                model: budget.model,
                paired,
                subscription: subscribed || !!codexProfile,
                project: graph?.project,
                boundSnapshot: graph?.boundSnapshot,
                optionalBound: bound && deps.optionalBound === true,
                traceOnly,
                effort: budget.effort,
            });
            if (!checked.record)
                return { ...metadata, ...checked, metrics: null };
            if (graph) {
                const version = await graph.version();
                if (
                    !version ||
                    (metadata.graphVersion && metadata.graphVersion !== version)
                )
                    return {
                        ...unavailable("unverified graph version"),
                        ...metadata,
                    };
                metadata.graphVersion = version;
            }
            if (deps.optionalBound === true && paired && client === "claude") {
                const calls = checked.record.toolCalls;
                const graphCalls = calls.filter((c) =>
                    c.name.startsWith("mcp__knossos__"),
                ).length;
                checked.record.adoption = {
                    available: bound,
                    used: graphCalls > 0,
                    graphCalls,
                    nativeCalls: calls.length - graphCalls,
                };
            }
            sessions.push(checked.session);
            records.push(checked.record);
            const r = checked.record.result;
            metrics.inputTokens +=
                r.inputTokens + r.cacheReadTokens + r.cacheCreationTokens;
            metrics.cacheReadTokens += r.cacheReadTokens;
            metrics.cacheCreationTokens += r.cacheCreationTokens;
            metrics.outputTokens += r.outputTokens;
            metrics.wallMs += output.wallMs;
            if (!codexProfile) metrics.costUsd += r.costUsd;
            const overBudget =
                metrics.costUsd !== null && metrics.costUsd > budget.budgetUsd;
            if (overBudget || metrics.wallMs > budget.timeoutMs)
                return {
                    ...metadata,
                    status: overBudget ? "budget" : "timeout",
                    reason: "trial limit exceeded",
                    metrics: null,
                };
        }
        return {
            ...metadata,
            status: "ok",
            metrics,
            records,
            sessions,
            answers: records.map(finalText),
            expected,
        };
    } catch {
        if (stage === "identity")
            throw Error("Subscription identity changed or unavailable");
        if (stage === "fixture" || stage === "transcript")
            return {
                status: "failed",
                reason: stage + " verification failed",
                metrics: null,
            };
        return {
            ...unavailable(stage + " unavailable"),
            ...(client === "codex" ? { handoff } : {}),
        };
    }
}
