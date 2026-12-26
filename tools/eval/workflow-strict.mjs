import assert from "node:assert/strict";
import { isDeepStrictEqual } from "node:util";
import { readFile } from "node:fs/promises";
import { legacy, current } from "./probe-client.mjs";
import { ORIGINAL } from "./workflow-ledger.mjs";

const { candidate } = JSON.parse(
    await readFile(new URL("../../benchmarks/workflows.json", import.meta.url)),
);
export function candidateTargets(id) {
    const targets = candidate[id] ?? [];
    const size = { self: 5, trace: 6 }[id] ?? 0;
    assert.equal(targets.length, size);
    assert.equal(new Set(targets).size, size);
    return targets;
}

// Derive required rows independently of the observed scan and transport loops.
export function strictSchedule(commit, rows) {
    assert.notEqual(commit, ORIGINAL, "Cannot waive original defects");
    const keys = [];
    for (const fixture of ["self", "trace", "fan-in", "bulk-history"]) {
        for (const condition of ["cold", "warm"]) {
            for (const transport of ["cli", legacy, current]) {
                const cases = [
                    "default",
                    "limit-five",
                    "deadline",
                    "unresolved",
                ];
                if (transport === "cli" && condition === "cold")
                    cases.unshift("scan");
                if (transport !== "cli")
                    for (const name of candidateTargets(fixture))
                        for (const suffix of [
                            "resolve",
                            "impact",
                            "suggested",
                            "swapped",
                        ])
                            cases.push(name + ":" + suffix);
                for (const caseId of cases)
                    keys.push([fixture, condition, transport, caseId]);
            }
        }
    }
    assert.deepEqual(
        rows.map(({ fixture, condition, transport, caseId }) => [
            fixture,
            condition,
            transport,
            caseId,
        ]),
        keys,
        "Missing, duplicate or unexpected workflow row",
    );
}

// Never dispatch an action outside the exact read scope issued to the planner.
export function authorizeFlow(action, project_id, to) {
    assert.equal(action.kind, "query");
    assert.equal(action.tool, "explain_flow");
    const { from } = action.args;
    assert.match(from, /^symbol_(?:[a-f0-9]{24}|[a-f0-9]{64})$/);
    assert.notEqual(from, to);
    assert.deepEqual(action.args, { project_id, from, to });
}

// All direct edges in the pinned shop that a flow can use. The top
// dependant can change when a fresh temporary root changes symbol IDs.
const shopEdges = [
    [
        "App\\Assembly::build",
        "constructs",
        "App\\Price",
        "src/Assembly.php",
        21,
    ],
    ["App\\Assembly::build", "constructs", "App\\Cart", "src/Assembly.php", 22],
    [
        "App\\Assembly::build",
        "constructs",
        "App\\Quote",
        "src/Assembly.php",
        22,
    ],
    [
        "Tests\\PriceTest::testBehavior",
        "constructs",
        "App\\Price",
        "tests/PriceTest.php",
        12,
    ],
    [
        "Tests\\PriceTest::testBehavior",
        "calls",
        "App\\Price::cost",
        "tests/PriceTest.php",
        12,
    ],
    ...[
        ["Cart", "total"],
        ["Quote", "subtotal"],
    ].flatMap(([type, method]) => {
        const target = "App\\" + type;
        const member = target + "::" + method;
        const test = "Tests\\" + type + "Test::testBehavior";
        const path = "tests/" + type + "Test.php";
        return [
            [test, "constructs", target, path, 13],
            [test, "constructs", "App\\Price", path, 13],
            [test, "calls", member, path, 13],
            [member, "calls", "App\\Price::cost", "src/" + type + ".php", 9],
            ["App\\Shop::checkout", "calls", member, "src/Shop.php", 13],
        ];
    }),
];
function shopHop({ nodes, kind, evidence }) {
    return shopEdges.some(
        ([source, relationship, target, path, line]) =>
            nodes[0] === source &&
            nodes[1] === target &&
            kind === relationship &&
            evidence.path === path &&
            evidence.start_line === line &&
            evidence.end_line === line,
    );
}

const shopTests = [
    "tests/CartTest.php",
    "tests/PriceMockTest.php",
    "tests/PriceTest.php",
    "tests/QuoteTest.php",
];
const shopWiring = ["tests/WiringTest.php"];

function fixedImpact(fixture, o) {
    const shop = fixture === "trace";
    const tests = shop ? shopTests : [];
    const wiring = shop ? shopWiring : [];
    // Recall scores only the three behavior tests. A complete answer also
    // includes the mock and accounts separately for application wiring.
    return (
        (!shop || o.topFive?.recall === 1) &&
        Array.isArray(o.tests) &&
        isDeepStrictEqual(o.tests.toSorted(), tests) &&
        isDeepStrictEqual(o.wiring, wiring) &&
        o.presentation?.test_files?.found === tests.length &&
        o.presentation?.test_files_via_wiring?.found === wiring.length &&
        o.summary ===
            (shop
                ? "4 test files statically exercise the change. 1 more reach it only through a composition root that builds the application (test_files_via_wiring)."
                : "0 test files statically exercise the change.")
    );
}

export function strictEvidence(fixture, row, rows) {
    const { caseId, args, observations: o } = row;
    if (!o || !(row.bytes > 0) || (!row.beforeDispatch && !row.snapshot))
        return false;
    if (caseId === "scan") return o.degraded?.length === 0;
    if (o.answer?.state !== "complete" && /\b0 test files?\b/i.test(o.summary))
        return false;
    if (
        ["trace", "fan-in", "bulk-history"].includes(fixture) &&
        (["default", "limit-five"].includes(caseId) ||
            (caseId === "deadline" && o.answer?.state === "complete"))
    )
        return fixedImpact(fixture, o);
    if (!caseId.endsWith(":suggested")) return true;
    const name = caseId.slice(0, -":suggested".length);
    const impact = rows.find((r) => r.caseId === name + ":impact");
    const action = impact?.observations.action;
    if (
        !action ||
        action.tool !== row.operation ||
        !isDeepStrictEqual(action.args, args) ||
        args.to !== impact.args.symbol ||
        args.refresh_if_stale !== undefined
    )
        return false;
    const resolved = rows.find((r) => r.caseId === name + ":resolve")
        ?.observations.components;
    const ids = new Map(resolved);
    if (ids.get(name) !== args.to || !o.hops?.length) return false;
    return o.hops.every((hop) => {
        const { nodes, source_id, target_id, evidence } = hop;
        return (
            nodes.length === 2 &&
            nodes[0] === impact.observations.caller &&
            source_id === args.from &&
            (nodes[1] === name || nodes[1].startsWith(name + "::")) &&
            !!target_id &&
            ids.get(nodes[1]) === target_id &&
            evidence?.path &&
            evidence.start_line > 0 &&
            evidence.end_line >= evidence.start_line &&
            (fixture !== "trace" || shopHop(hop))
        );
    });
}

function continuation(action, project_id, section, normalized) {
    const { cursor } = action.args;
    if (normalized) assert.equal(cursor, "<cursor>");
    else assert.match(cursor, /^[0-9a-f]{64}$/);
    assert.deepEqual(action, {
        kind: "query",
        tool: "continue_result",
        section,
        args: { project_id, cursor },
    });
    return action.args;
}

// Check every profile before any handle reaches a CLI or server.
export function continuationArgs(impact, project_id) {
    assert.equal(impact.project_id, project_id);
    const matches = impact.actions.filter((a) => a.section === "test_files");
    assert.equal(matches.length, 1);
    return continuation(matches[0], project_id, "test_files", false);
}

export function strictParity({ profiles, answers }) {
    assert.deepEqual(
        profiles.map((p) => [p.transport, p.revision]),
        [
            ["stdio", legacy],
            ["http", legacy],
            ["stdio", current],
            ["http", current],
        ],
    );
    const {
        selection,
        unresolved,
        denied,
        before,
        impact,
        page,
        expired,
        stale,
        after,
        mixed,
        malformed,
        worker,
    } = answers;
    const { project_id, snapshot_id } = before;
    assert.ok(project_id && snapshot_id);
    assert.equal(selection.data.selection, "exact");
    assert.deepEqual(
        selection.data.projects.map((p) => p.id),
        [project_id],
    );
    assert.equal(denied.error.code, "KNOSSOS_UNSAFE_PATH");
    assert.equal(malformed.error.code, "KNOSSOS_INVALID_ARGUMENT");
    assert.deepEqual(
        before.data.doubles.map((d) => [d.file, d.members, d.valid]),
        [["tests/PriceMockTest.php", ["cost"], true]],
    );
    assert.equal(impact.evidence[0].path, "tests/CartTest.php");
    assert.deepEqual(
        page.data.rows.map((r) => r.path),
        shopTests.slice(1),
    );
    assert.deepEqual(expired.answer, {
        state: "inconclusive",
        reasons: ["continuation_unavailable"],
    });
    assert.match(expired.summary, /^Restart the original query\./);
    assert.deepEqual(expired.actions, [
        { kind: "guidance", args: {}, why: expired.summary },
    ]);
    for (const response of [
        unresolved,
        mixed,
        impact,
        page,
        stale,
        before,
        after,
        expired,
    ])
        assert.equal(response.project_id, project_id);
    for (const response of [selection, page, before, after])
        assert.deepEqual(response.actions, []);
    const more = ["test_declarations", "evidence"];
    const sections = ["test_files", "test_files_via_wiring", ...more];
    assert.equal(impact.actions.length, sections.length);
    sections.forEach((section, i) =>
        continuation(impact.actions[i], project_id, section, true),
    );
    for (const response of [unresolved, mixed]) {
        const partial = response === mixed;
        assert.deepEqual(response.answer, {
            state: partial ? "partial" : "inconclusive",
            reasons: ["unresolved_files"],
        });
        assert.deepEqual(response.data.unresolved_files, [
            "src/NoSuchFile.php",
        ]);
        assert.doesNotMatch(response.summary, /\b0 test files?\b/i);
        const files = partial
            ? ["src/Price.php", "src/NoSuchFile.php"]
            : ["src/NoSuchFile.php"];
        assert.equal(response.actions.length, partial ? 4 : 1);
        for (const [i, kind] of (partial
            ? ["input", "refresh"]
            : ["input"]
        ).entries()) {
            const action = response.actions[i];
            assert.equal(action.kind, kind);
            assert.equal(action.tool, undefined);
            assert.deepEqual(action.args, {
                project_id,
                files,
                refresh_if_stale: false,
            });
        }
    }
    more.forEach((section, i) =>
        continuation(mixed.actions[i + 2], project_id, section, true),
    );
    assert.equal(
        unresolved.summary,
        "None of the supplied paths resolved to components.",
    );
    assert.equal(mixed.snapshot_id, snapshot_id);
    assert.match(
        mixed.summary,
        /^Snapshot only \(stale\)\. At least 4 test files statically exercise the change\. Some supplied paths did not resolve to components\./,
    );
    assert.deepEqual(
        mixed.data.test_files.map((t) => t.path),
        shopTests,
    );
    assert.deepEqual(
        mixed.data.test_files_via_wiring.map((t) => t.path),
        shopWiring,
    );
    assert.equal(after.summary, "1 test-fidelity finding.");
    assert.equal(stale.freshness.state, "stale");
    assert.equal(stale.snapshot_id, snapshot_id);
    assert.equal(stale.actions.length, 1);
    assert.equal(stale.actions[0].kind, "refresh");
    assert.equal(stale.actions[0].tool, undefined);
    assert.deepEqual(stale.actions[0].args, {
        project_id,
        symbol: "App\\Price",
        refresh_if_stale: false,
    });
    assert.ok(after.snapshot_id && after.snapshot_id !== snapshot_id);
    assert.deepEqual(after.data.sections.scan, {
        state: "complete",
        reasons: [],
    });
    assert.deepEqual(
        after.data.items.map((i) => [i.category, i.confidence, i.file, i.line]),
        [["GHOST_MEMBER", "definite", "tests/PriceMockTest.php", 13]],
    );
    assert.deepEqual(worker.data.degraded_languages, ["knossos.php"]);
    assert.match(worker.summary, /PARTIAL GRAPH: knossos\.php failed/);
}
