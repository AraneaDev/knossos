import { topFiveRecall, testLabels } from "./workflows.mjs";
import { Buffer } from "node:buffer";
import { performance } from "node:perf_hooks";
import { spawn } from "node:child_process";
import { mkdir, mkdtemp, realpath, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { createInterface } from "node:readline";
import { setTimeout as delay } from "node:timers/promises";

export const selfTargets = [
    "Knossos\\Scan\\LanguageScanRunner",
    "Knossos\\Result\\ResultEnvelope",
    "Knossos\\Mcp\\McpDispatcher",
    "Knossos\\Query\\ChangeImpactQueryService::testImpact",
    "Knossos\\Mcp\\NextStepPlanner::plan",
];
const legacy = "2025-11-25";
const current = "2026-07-28";

async function bounded(operation, ms, work) {
    let timer;
    try {
        return await Promise.race([
            work(),
            new Promise((_, reject) => {
                timer = setTimeout(
                    () =>
                        reject(
                            new Error(`${operation} timed out after ${ms} ms`),
                        ),
                    ms,
                );
            }),
        ]);
    } finally {
        clearTimeout(timer);
    }
}

// The shell wrapper has a PHP child, and a scan may have its own workers.
// Give each launch a separate process group so a deadline covers them all.
async function withProcess(ctx, command, args, work) {
    const child = spawn(path.join(ctx.checkout, command), args, {
        cwd: ctx.checkout,
        detached: true,
        env: {
            PATH: process.env.PATH,
            HOME: ctx.dataDir,
            KNOSSOS_DATA_DIR: ctx.dataDir,
            KNOSSOS_NO_WARM: "1",
            GIT_CONFIG_NOSYSTEM: "1",
            GIT_CONFIG_GLOBAL: "/dev/null",
        },
    });
    child.stderr.resume();
    child.stdin.on("error", () => {}); // Early exit is reported by close or EOF.
    const closed = new Promise((resolve) => {
        child.once("error", resolve);
        child.once("close", resolve);
    });
    try {
        return await work(child, closed);
    } finally {
        await stop(child, closed);
    }
}

async function stop(child, closed) {
    child.stdin.end();
    if (
        child.pid &&
        (await Promise.race([closed, delay(250, "hung")])) === "hung"
    ) {
        try {
            process.kill(-child.pid, "SIGKILL");
        } catch (error) {
            if (error.code !== "ESRCH") throw error;
        }
        await closed;
    }
}

async function cli(ctx, argv) {
    return withProcess(
        ctx,
        "bin/knossos",
        [...argv, "--json"],
        async (child, closed) => {
            child.stdin.end();
            let output = "";
            child.stdout
                .setEncoding("utf8")
                .on("data", (chunk) => (output += chunk));
            const code = await bounded(argv[0], ctx.timeoutMs, () => closed);
            if (code !== 0) throw new Error(`${argv[0]} exited with ${code}`);
            return {
                bytes: Buffer.byteLength(output),
                envelope: JSON.parse(output),
            };
        },
    );
}

async function stdio(ctx, run) {
    return withProcess(
        ctx,
        "tools/mcp-serve",
        [`--allow-root=${ctx.project}`],
        async (child) => {
            const lines = createInterface({ input: child.stdout })[
                Symbol.asyncIterator
            ]();
            function send(message) {
                child.stdin.write(
                    JSON.stringify({ jsonrpc: "2.0", ...message }) + "\n",
                );
            }
            async function request(id, method, params) {
                if (ctx.transport === current)
                    params._meta = {
                        "io.modelcontextprotocol/protocolVersion": current,
                    };
                send({ id, method, params });
                for (;;) {
                    const { done, value } = await lines.next();
                    if (done)
                        throw new Error(`Unexpected EOF for request ${id}`);
                    const message = JSON.parse(value);
                    if (
                        message.id === undefined &&
                        message.method?.startsWith("notifications/")
                    )
                        continue;
                    if (message.jsonrpc !== "2.0" || message.id !== id)
                        throw new Error(`Unexpected response to request ${id}`);
                    if (message.error || message.result?.isError)
                        throw new Error(
                            `${params.name ?? method} failed: ${message.error?.code ?? message.result.structuredContent?.error?.code}`,
                        );
                    return {
                        bytes: Buffer.byteLength(value) + 1,
                        result: message.result,
                    };
                }
            }
            if (ctx.transport === legacy) {
                const { result } = await bounded(
                    "initialize",
                    ctx.timeoutMs,
                    () =>
                        request(0, "initialize", {
                            protocolVersion: legacy,
                            capabilities: {},
                            clientInfo: {
                                name: "workflow-probe",
                                version: "1",
                            },
                        }),
                );
                if (result.protocolVersion !== legacy)
                    throw new Error("Protocol version mismatch");
                send({ method: "notifications/initialized" });
            }
            return run(async (id, name, args) => {
                const { bytes, result } = await bounded(
                    name,
                    ctx.timeoutMs,
                    () => request(id, "tools/call", { name, arguments: args }),
                );
                return { bytes, envelope: result.structuredContent };
            });
        },
    );
}

function observations(envelope) {
    const { summary, warnings, data, schema_version = 1 } = envelope;
    if (![1, 2].includes(schema_version))
        throw Error("Unsupported analytical schema");
    const result = { summary, warnings, schema_version };
    if (schema_version === 2) {
        result.answer = envelope.answer;
        result.presentation = envelope.presentation;
        result.bounds = { ...data.bounds, ...envelope.bounds };
        if (envelope.actions?.length) result.action = envelope.actions[0];
    } else {
        result.truncated = envelope.truncated;
        if (data.bounds) result.bounds = data.bounds;
        if (envelope.next_steps?.length) result.action = envelope.next_steps[0];
    }
    if (data.test_files) {
        result.tests = data.test_files.map((t) => t.path);
        result.wiring = data.test_files_via_wiring.map((t) => t.path);
        result.unresolved = data.unresolved_files;
    }
    if (data.paths) result.paths = data.paths.length;
    return result;
}

async function replay(call, project_id, name, version, self) {
    const profile = self && version === 2 ? { response_profile: "full" } : {};
    const found = await call(name + ":resolve", "find_component", {
        project_id,
        name,
        [version === 2 ? "response_profile" : "verbosity"]: "full",
    });
    const component = found.data.components.find(
        (c) => c.canonical_name === name,
    );
    if (!component?.id) throw new Error("Unresolved target " + name);
    const impact = await call(name + ":impact", "impact_analysis", {
        project_id,
        symbol: component.id,
        ...profile,
    });
    const action = observations(impact).action;
    if (
        (impact.schema_version === 2 && action?.kind !== "query") ||
        action?.tool !== "explain_flow" ||
        !action.args?.from ||
        !action.args.to
    )
        throw new Error("Missing flow suggestion for " + name);
    await call(name + ":suggested", action.tool, action.args);
    const { from, to } = action.args;
    await call(name + ":swapped", action.tool, {
        ...action.args,
        from: to,
        to: from,
    });
}

// An admission timeout cannot attest to a scan. Keep the last verified
// snapshot for the next call without attributing this row to it.
export function beforeDispatch(caseId, envelope) {
    return (
        caseId === "deadline" &&
        envelope?.schema_version === 2 &&
        envelope.snapshot_id === "" &&
        envelope.answer?.state === "inconclusive" &&
        envelope.answer.reasons?.length === 1 &&
        envelope.answer.reasons[0] === "time_limit" &&
        envelope.freshness?.state === "unverified" &&
        envelope.bounds?.timeout_ms === 1 &&
        envelope.data != null &&
        Object.keys(envelope.data).length === 0 &&
        Array.isArray(envelope.evidence) &&
        envelope.evidence.length === 0
    );
}

async function execute(ctx) {
    const rows = [];
    let snapshot;
    async function record(caseId, operation, args, work) {
        const id = rows.length + 1;
        const start = performance.now();
        const { bytes, envelope } = await work(id);
        const skipped = beforeDispatch(caseId, envelope);
        if (
            !skipped &&
            (!envelope?.data ||
                !envelope.snapshot_id ||
                (snapshot && envelope.snapshot_id !== snapshot))
        )
            throw new Error("Invalid snapshot for " + caseId);
        if (!skipped) snapshot = envelope.snapshot_id;
        const observed = observations(envelope);
        if (observed.tests) {
            observed.topFive = topFiveRecall(
                observed.tests,
                testLabels(ctx.fixtureId, args.files[0]),
            );
        }
        rows.push({
            id,
            caseId,
            operation,
            args,
            status: "ok",
            elapsedMs: performance.now() - start,
            bytes,
            snapshot: skipped ? null : snapshot,
            ...(skipped ? { beforeDispatch: true } : {}),
            observations: observed,
        });
        return envelope;
    }
    let project_id;
    if (ctx.warm) {
        const { envelope } = await cli(ctx, [
            "list-projects",
            "--include-roots",
        ]);
        const project = envelope.data.projects.find(
            (p) => p.root === ctx.project,
        );
        if (!project?.active_snapshot_id)
            throw new Error("Missing warm project");
        project_id = project.id;
        snapshot = project.active_snapshot_id;
    } else {
        const scan = await record(
            "scan",
            "scan_project",
            { path: ctx.project },
            () => cli(ctx, ["scan", ctx.project]),
        );
        project_id = scan.project_id;
    }
    async function queries(rpc) {
        const call = (caseId, operation, args) =>
            record(caseId, operation, args, (id) => rpc(id, operation, args));
        const file = ctx.self
            ? "src/Scan/LanguageScanRunner.php"
            : ctx.fixtureId === "bulk-history"
              ? "src/Entry001.php"
              : "src/Price.php";
        for (const [caseId, options] of [
            ["default", {}],
            ["limit-five", { limit: 5 }],
            ["deadline", { timeout_ms: 1 }],
            ["unresolved", { files: ["src/Scan/NoSuchFile.php"] }],
        ]) {
            await call(caseId, "test_impact", {
                project_id,
                files: [file],
                ...options,
            });
        }
        if (
            ctx.transport !== "cli" &&
            !["bulk-history", "fan-in"].includes(ctx.fixtureId)
        ) {
            for (const name of ctx.self ? selfTargets : ["App\\Price::cost"])
                await replay(
                    call,
                    project_id,
                    name,
                    rows.at(-1).observations.schema_version,
                    ctx.self,
                );
        }
    }
    if (ctx.transport === "cli") {
        await queries((id, operation, args) =>
            cli(ctx, [
                "test-impact",
                ctx.project,
                ...args.files,
                ...(args.limit ? ["--limit=" + args.limit] : []),
                ...(args.timeout_ms ? ["--timeout-ms=" + args.timeout_ms] : []),
            ]),
        );
    } else await stdio(ctx, queries);
    return rows;
}

// Supply a private dataDir to retain a database across profiles. A warm
// probe only reads its active scan and verifies every response against it.
export async function probe({ checkout, fixture, transport, limits = {} }) {
    if (!["cli", legacy, current].includes(transport))
        throw new Error("Unsupported transport");
    const dataDir = limits.dataDir
        ? path.resolve(limits.dataDir)
        : await mkdtemp(path.join(os.tmpdir(), "knossos-probe-"));
    try {
        await mkdir(dataDir, { recursive: true });
        return await execute({
            checkout: path.resolve(checkout),
            project: await realpath(fixture.project),
            self: fixture.id === "self",
            fixtureId: fixture.id,
            dataDir,
            transport,
            timeoutMs: limits.timeoutMs ?? 120000,
            warm: limits.warm,
        });
    } finally {
        if (!limits.dataDir)
            await rm(dataDir, { recursive: true, force: true });
    }
}
