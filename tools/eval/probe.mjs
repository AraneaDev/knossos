import {
    topFiveRecall,
    testLabels,
    prepareWorkflow,
    applyWorkflowEdit,
} from "./workflows.mjs";
import assert from "node:assert/strict";
import { execFileSync } from "node:child_process";
import { cli, legacy, current, connect } from "./probe-client.mjs";
import { performance } from "node:perf_hooks";

import { cp, mkdir, mkdtemp, realpath, rm } from "node:fs/promises";
import os from "node:os";
import path from "node:path";

import {
    candidateTargets,
    authorizeFlow,
    continuationArgs,
} from "./workflow-strict.mjs";

export const selfTargets = [
    "Knossos\\Scan\\LanguageScanRunner",
    "Knossos\\Result\\ResultEnvelope",
    "Knossos\\Mcp\\McpDispatcher",
    "Knossos\\Query\\ChangeImpactQueryService::testImpact",
    "Knossos\\Mcp\\NextStepPlanner::plan",
];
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
    if (schema_version === 2 && data.components)
        result.components = data.components.map(({ id, canonical_name }) => [
            canonical_name,
            id,
        ]);
    if (schema_version === 2 && data.dependants)
        result.caller = data.dependants.find(
            (d) => d.node?.id === result.action?.args.from,
        )?.node.canonical_name;
    if (data.degraded_languages) result.degraded = data.degraded_languages;
    if (data.paths) {
        result.paths = data.paths.length;
        if (schema_version === 2)
            result.hops = data.paths.flatMap(({ nodes, hops }) =>
                hops.length === 1 ? [{ nodes, ...hops[0] }] : [],
            );
    }
    return result;
}

async function replay(call, project_id, name, version, self, strict) {
    const profile =
        (self || strict) && version === 2 ? { response_profile: "full" } : {};
    const found = await call(name + ":resolve", "find_component", {
        project_id,
        name,
        [version === 2 ? "response_profile" : "verbosity"]: "full",
        ...(strict ? { limit: 100 } : {}),
    });
    const component = found.data.components.find(
        (c) => c.canonical_name === name,
    );
    if (!component?.id) throw new Error("Unresolved target " + name);
    const impact = await call(name + ":impact", "impact_analysis", {
        project_id,
        symbol: component.id,
        by_file: false,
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
    if (strict) authorizeFlow(action, project_id, component.id);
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
            for (const name of ctx.strict
                ? candidateTargets(ctx.fixtureId)
                : ctx.self
                  ? selfTargets
                  : ["App\\Price::cost"])
                await replay(
                    call,
                    project_id,
                    name,
                    rows.at(-1).observations.schema_version,
                    ctx.self,
                    ctx.strict,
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
    } else
        await connect(ctx, "stdio", async ({ request }) =>
            queries(async (id, name, args) => {
                const { bytes, result } = await request(id, "tools/call", {
                    name,
                    arguments: args,
                });
                return { bytes, envelope: result.structuredContent };
            }),
        );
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
            strict: limits.strict,
        });
    } finally {
        if (!limits.dataDir)
            await rm(dataDir, { recursive: true, force: true });
    }
}

// Compare the entire analytical envelope apart from elapsed time, framing
// costs and opaque handles. Each real handle is replayed before and after TTL.
function normalize(envelope) {
    return JSON.parse(
        JSON.stringify(envelope, (key, value) => {
            if (["age_seconds", "result_bytes"].includes(key)) return;
            if (key === "cursor") {
                assert.match(value, /^[0-9a-f]{64}$/);
                return "<cursor>";
            }
            return value;
        }),
    );
}

async function startProfile(ctx, transport, client) {
    const { request } = client;
    let id = 1;
    const rpc = async (method, params, denied) =>
        (await request(id++, method, params, denied)).result;
    const discovery = client.discovery ?? (await rpc("server/discover"));
    if (!client.discovery)
        assert.ok(discovery.protocolVersions.includes(ctx.transport));
    assert.ok(discovery.capabilities.resources);
    assert.match(discovery.instructions, /verify_test_doubles/);
    assert.match(discovery.instructions, /audit_tests/);
    const uri = `knossos://${ctx.project_id}/brief`;
    const list = await rpc("resources/list");
    assert.ok(list.resources.some((resource) => resource.uri === uri));
    const { contents } = await rpc("resources/read", { uri });
    assert.ok(contents[0].text.includes(ctx.project_id));
    return {
        metadata: {
            transport,
            revision: ctx.transport,
            session: transport === "http" && !!client.discovery,
            cacheScope: list.cacheScope,
            resultType: list.resultType,
        },
        instructions: discovery.instructions,
        brief: contents,
        async query(name, args, denied = false) {
            return (await rpc("tools/call", { name, arguments: args }, denied))
                .structuredContent;
        },
    };
}

async function compareProfiles(ctx, fixture, clients) {
    const answers = {};
    const { project, project_id } = ctx;
    const scope = { project_id, refresh_if_stale: false };
    for (const client of clients) {
        assert.equal(client.instructions, clients[0].instructions);
        assert.deepEqual(client.brief, clients[0].brief);
    }
    const local = async (command, ...args) =>
        (await cli(ctx, [command, project, ...args])).envelope;
    async function compare(key, operation, args, fallbackQuery) {
        const responses = [];
        for (const client of clients)
            responses.push(
                await client.query(
                    operation,
                    args,
                    ["denied", "malformed"].includes(key),
                ),
            );
        if (fallbackQuery) {
            const fallback = await fallbackQuery();
            // CLI queries never auto-refresh. Express that implicit scope in MCP terms.
            for (const action of fallback.actions)
                if (["input", "refresh"].includes(action.kind))
                    action.args.refresh_if_stale ??= false;
            responses.push(fallback);
        }
        answers[key] = normalize(responses[0]);
        for (const response of responses.slice(1))
            assert.deepEqual(normalize(response), answers[key]);
        return responses;
    }
    await compare(
        "selection",
        "list_projects",
        { path: project },
        async () =>
            (await cli(ctx, ["list-projects", "--path=" + project])).envelope,
    );
    assert.ok((await local("session-brief")).brief.includes(project_id));
    await compare(
        "unresolved",
        "test_impact",
        { ...scope, files: ["src/NoSuchFile.php"] },
        () => local("test-impact", "src/NoSuchFile.php"),
    );
    await compare("denied", "list_projects", { path: ctx.dataDir });
    assert.equal(answers.denied.error.code, "KNOSSOS_UNSAFE_PATH");
    const verify = (key) =>
        compare(
            key,
            "verify_test_doubles",
            { ...scope, symbol: "App\\Price" },
            () => local("verify-test-doubles", "App\\Price"),
        );
    await verify("before");
    const impacts = await compare(
        "impact",
        "test_impact",
        { ...scope, files: ["src/Price.php"], limit: 1 },
        () => local("test-impact", "src/Price.php", "--limit=1"),
    );
    const handles = impacts.map((impact) =>
        continuationArgs(impact, project_id),
    );
    async function pages(key) {
        for (const [index, args] of handles.entries()) {
            const reply = clients[index]
                ? await clients[index].query("continue_result", args)
                : (
                      await cli(
                          ctx,
                          ["continue-result", project, args.cursor],
                          key === "expired" ? 2 : 0,
                      )
                  ).envelope;
            answers[key] ??= normalize(reply);
            assert.deepEqual(normalize(reply), answers[key]);
        }
    }
    await pages("page");
    execFileSync(
        "php",
        [
            "-r",
            '$db=new PDO("sqlite:".$argv[1]); if(!$db->exec("UPDATE lists SET created=0"))exit(1);',
            path.join(ctx.dataDir, "knossos.sqlite.pages.sqlite"),
        ],
        {
            timeout: ctx.timeoutMs,
            env: { HOME: ctx.dataDir, PATH: process.env.PATH },
        },
    );
    await pages("expired");
    await applyWorkflowEdit(fixture);
    if (ctx.strict) {
        await compare("malformed", "test_impact", {
            project_id,
            files: [42],
            refresh_if_stale: true,
        });
        await compare(
            "mixed",
            "test_impact",
            { ...scope, files: ["src/Price.php", "src/NoSuchFile.php"] },
            () => local("test-impact", "src/Price.php", "src/NoSuchFile.php"),
        );
        // A separate installation with no scanners must declare the lost language.
        const installation = path.join(ctx.dataDir, "no-workers");
        for (const dir of ["bin", "src", "vendor", "migrations", "schemas"])
            await cp(
                path.join(ctx.checkout, dir),
                path.join(installation, dir),
                { recursive: true },
            );
        answers.worker = (
            await cli(
                { ...ctx, checkout: installation, dataDir: installation },
                ["scan", project],
            )
        ).envelope;
    }
    await verify("stale");
    await local("scan");
    await compare("after", "audit_tests", scope, () => local("audit-tests"));
    return { answers, profiles: clients.map((client) => client.metadata) };
}

// Keep the four clients on one private graph through a real signature edit.
export async function parityProbe({
    checkout,
    strict = false,
    timeoutMs = 10000,
}) {
    const dataDir = await mkdtemp(path.join(os.tmpdir(), "knossos-parity-"));
    try {
        const fixture = await prepareWorkflow("rename", dataDir, 1);
        const ctx = {
            checkout: path.resolve(checkout),
            dataDir,
            project: fixture.project,
            strict,
            timeoutMs,
        };
        ctx.project_id = (
            await cli(ctx, ["scan", ctx.project])
        ).envelope.project_id;
        const profiles = [legacy, current].flatMap((revision) =>
            ["stdio", "http"].map((transport) => [revision, transport]),
        );
        async function open(clients) {
            if (clients.length === profiles.length)
                return compareProfiles(ctx, fixture, clients);
            const [revision, transport] = profiles[clients.length];
            const connection = { ...ctx, transport: revision };
            return connect(connection, transport, async (client) =>
                open([
                    ...clients,
                    await startProfile(connection, transport, client),
                ]),
            );
        }
        return await open([]);
    } finally {
        await rm(dataDir, { recursive: true, force: true });
    }
}

/** Negotiate the common stdio protocol, keeping read-only probes on the published snapshot. */
export async function corpusSession(ctx, run) {
    return connect(
        { ...ctx, transport: legacy },
        "stdio",
        async ({ request }) => {
            let id = 1;
            const { result } = await request(id++, "tools/list");
            const tools = new Map(
                result.tools.map((t) => [t.name, t.inputSchema.properties]),
            );
            return run(tools, async (name, args) => {
                const { bytes, result } = await request(id++, "tools/call", {
                    name,
                    arguments: args,
                });
                return { bytes, envelope: result.structuredContent };
            });
        },
    );
}
