/** Offline records only. Never invoke clients, collect credentials or write outside the fixture. */
import { createHash } from "node:crypto";
import { readFileSync, mkdirSync, writeFileSync } from "node:fs";
import path from "node:path";
import { ORIGINAL, trialPlan } from "../workflow-ledger.mjs";
import { pairedReport } from "../workflow-report.mjs";

const hash = (bytes) => createHash("sha256").update(bytes).digest("hex");

export function successfulTrials(base) {
    const plan = { ...base, profile: "0".repeat(64) };
    const rows = plan.units.map((unit, i) => {
        const n = unit.task === "rename" ? 2 : 1;
        return {
            ...unit,
            status: "ok",
            settings: { ...plan.budgets[unit.client] },
            clientVersion: "1.2",
            graphVersion: unit.build ? "1.0" : null,
            sessions: Array.from({ length: n }, (_, j) =>
                String(i * 2 + j).padStart(64, "0"),
            ),
            metrics: {
                costUsd: 0.1,
                inputTokens: 10,
                outputTokens: 20,
                wallMs: 50,
                toolCalls: n,
                graphCalls: unit.build ? n : 0,
            },
            outcomes: {
                success: 1,
                missed: 0,
                falseClaims: 0,
                recovery: unit.task === "recover" ? 1 : null,
                recall: unit.task === "trace" ? null : 1,
                unsupportedClean: false,
                unverified: false,
            },
        };
    });
    return { plan, rows };
}
function strictRows(plan) {
    const rows = [];
    for (const fixture of ["self", "trace", "fan-in", "bulk-history"])
        for (const condition of ["cold", "warm"])
            for (const transport of plan.transports) {
                const add = (
                    caseId,
                    obs,
                    args = {},
                    operation = "test_impact",
                ) =>
                    rows.push({
                        fixture,
                        condition,
                        transport,
                        caseId,
                        status: "ok",
                        snapshot: fixture,
                        bytes: 100,
                        verdict: "pass",
                        args,
                        operation,
                        observations: {
                            schema_version: 2,
                            answer: { state: "complete", reasons: [] },
                            ...obs,
                        },
                    });
                if (transport === "cli" && condition === "cold")
                    add("scan", { degraded: [] }, {}, "scan_project");
                addSelections(add, fixture);
                if (transport !== "cli") addFlows(add, fixture, plan);
            }
    return rows;
}

function addSelections(add, fixture) {
    const lists = (tests = [], wiring = []) => {
        const count = ({ length }) => ({
            found: length,
            shown: length,
            more: false,
        });
        return {
            tests,
            wiring,
            unresolved: [],
            presentation: {
                test_files: count(tests),
                test_files_via_wiring: count(wiring),
            },
        };
    };
    const selection = {
        self: {
            ...lists(["sample.php"]),
            summary: "Depth limit",
            answer: {
                state: "partial",
                reasons: ["depth_horizon"],
            },
        },
        trace: {
            ...lists(
                ["Cart", "PriceMock", "Price", "Quote"].map(
                    (name) => "tests/" + name + "Test.php",
                ),
                ["tests/WiringTest.php"],
            ),
            topFive: { recall: 1 },
            summary:
                "4 test files statically exercise the change. 1 more reach it only through a composition root that builds the application (test_files_via_wiring).",
        },
    }[fixture] ?? {
        ...lists(),
        summary: "0 test files statically exercise the change.",
    };
    for (const id of ["default", "limit-five"]) add(id, selection);
    add("deadline", {
        ...lists(),
        summary: "Time limit reached",
        answer: { state: "inconclusive", reasons: ["time_limit"] },
    });
    add("unresolved", {
        ...lists(),
        unresolved: ["src/Scan/NoSuchFile.php"],
        summary: "None of the supplied paths resolved.",
        answer: {
            state: "inconclusive",
            reasons: ["unresolved_files"],
        },
    });
}

function addFlows(add, fixture, plan) {
    for (const name of plan.candidate[fixture] ?? []) {
        const [type, member] = name.slice(4).split("::");
        const caller =
            fixture === "trace"
                ? "Tests\\" + type + "Test::testBehavior"
                : "Caller";
        const args = { from: "source", to: "target" };
        const action = { tool: "explain_flow", args };
        const evidence = {
            path: "tests/" + type + "Test.php",
            start_line: type === "Price" ? 12 : 13,
        };
        evidence.end_line = evidence.start_line;
        const hop = {
            nodes: [caller, name],
            source_id: args.from,
            target_id: args.to,
            evidence,
            kind: member ? "calls" : "constructs",
        };
        add(
            name + ":resolve",
            { components: [[name, args.to]] },
            {},
            "resolve_component",
        );
        add(
            name + ":impact",
            { caller, action },
            { symbol: args.to },
            "impact",
        );
        add(name + ":suggested", { paths: 1, hops: [hop] }, args, action.tool);
        add(
            name + ":swapped",
            { paths: 0 },
            { from: args.to, to: args.from },
            action.tool,
        );
    }
}

function manifest(runner, target) {
    const revision = (commit) => ({
        commit,
        dirty: false,
        trackedDirty: false,
    });
    return {
        runner: revision(runner),
        target: revision(target),
        complete: true,
        exitCode: 0,
    };
}

export function addWorkflows(repo, checks, revisions, seeded) {
    const { candidate } = checks;
    const save = (file, value, digests = checks.digests, prefix = "") => {
        const bytes = typeof value === "string" ? value : JSON.stringify(value);
        const output = path.join(repo.dir, prefix, file);
        mkdirSync(path.dirname(output), { recursive: true });
        writeFileSync(output, bytes);
        digests[file] = hash(bytes);
    };
    checks.pathsReviewed = true;
    checks.gates = {};
    for (const [name, command] of Object.entries({
        phpunit: "vendor/bin/phpunit",
        typecheck: "npm run typecheck:mod",
        vitest: "npm run test:mod",
        format: "npm run format:check",
        quality: "tools/quality-container full",
        migration: "test migration",
        cache: "test cache",
    })) {
        save("logs/" + name + ".log", "synthetic pass");
        checks.gates[name] = { command, exit: 0 };
    }
    save("original/manifest.json", manifest(revisions[0], ORIGINAL));
    const phases = revisions.map((commit, phase) => {
        const id = commit.slice(0, 8);
        const dir =
            "agent-first/runs/" + (phase ? "candidate-" : "") + id + "/";
        const digests = {};
        const archive = (file, value) => save(file, value, digests, "archive");
        archive(
            dir + "manifest.json",
            manifest(commit, phase ? commit : ORIGINAL),
        );
        const workflows = phase
            ? { pass: 196 }
            : { pass: 137, "known-failure": 59 };
        archive(
            dir + "rows.jsonl",
            Object.entries(workflows)
                .flatMap(([verdict, n]) =>
                    Array(n).fill(JSON.stringify({ verdict })),
                )
                .join("\n"),
        );
        archive(dir + "benchmark.json", seeded);
        archive("sdd/phase-" + phase + "/progress.md", "synthetic");
        if (phase) archive("agent-first/" + id + ".junit.xml", "<testcase/>");
        return {
            phase,
            commit,
            rollback: revisions[phase - 1] ?? ORIGINAL,
            digests,
            workflows,
            php: { testcase: 1, error: 0, failure: 0 },
        };
    });
    save("phases.json", phases);
    const config = readFileSync(
        new URL("../../../benchmarks/workflows.json", import.meta.url),
    );
    const rows = strictRows(JSON.parse(config));
    const parity = [
        "selection",
        "unresolved",
        "denied",
        "before",
        "impact",
        "page",
        "expired",
        "malformed",
        "mixed",
        "worker",
        "stale",
        "after",
    ];
    const meta = { parity, planSha256: hash(config), exitCode: 0 };
    save("candidate/manifest.json", {
        ...manifest(candidate, candidate),
        ...meta,
        strict: true,
    });
    save("candidate/strict.json", {
        ...meta,
        commit: candidate,
        rows: rows.map(
            ({ fixture, condition, transport, caseId, verdict }) => ({
                fixture,
                condition,
                transport,
                caseId,
                verdict,
            }),
        ),
    });
    save(
        "candidate/rows.jsonl",
        rows.map((row) => JSON.stringify(row)).join("\n"),
    );
    const models = { claude: "claude-test-1", codex: "gpt-test-1" };
    const ledger = successfulTrials({
        ...trialPlan("candidate", models, candidate),
        runner: candidate,
        mode: "subscription",
    });
    checks.clients = Object.fromEntries(
        Object.keys(models).map((name) => [
            name,
            { live: true, version: "1.2" },
        ]),
    );
    save("paired/trials.json", ledger);
    save("workflow-report.json", {
        ...pairedReport(ledger, candidate, candidate),
        references: { original: true, baseline: null, candidate: true },
    });
}
