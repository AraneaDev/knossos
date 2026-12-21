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
    assert.match(from, /^symbol_[a-f0-9]{64}$/);
    assert.notEqual(from, to);
    assert.deepEqual(action.args, { project_id, from, to });
}

export function strictEvidence(fixture, row, rows) {
    const { caseId, args, observations: o } = row;
    if (!o || !(row.bytes > 0) || (!row.beforeDispatch && !row.snapshot))
        return false;
    if (caseId === "scan") return o.degraded?.length === 0;
    if (o.answer?.state !== "complete" && /\b0 test files?\b/i.test(o.summary))
        return false;
    if (fixture === "trace" && ["default", "limit-five"].includes(caseId))
        return (
            o.topFive?.recall === 1 &&
            isDeepStrictEqual(o.wiring, ["tests/WiringTest.php"])
        );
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
    return o.hops?.some(
        ({ nodes, source_id, target_id, evidence, kind }) =>
            nodes.length === 2 &&
            source_id === args.from &&
            ((nodes[1] === name && target_id === args.to) ||
                nodes[1].startsWith(name + "::")) &&
            evidence?.path &&
            evidence.start_line > 0 &&
            evidence.end_line >= evidence.start_line &&
            (fixture !== "trace" || !name.includes("::") || kind === "calls"),
    );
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
        [
            "tests/PriceMockTest.php",
            "tests/PriceTest.php",
            "tests/QuoteTest.php",
        ],
    );
    assert.deepEqual(expired.answer, {
        state: "inconclusive",
        reasons: ["continuation_unavailable"],
    });
    assert.match(expired.actions[0].why, /Restart/);
    for (const response of [unresolved, mixed]) {
        assert.deepEqual(response.answer, {
            state: response === mixed ? "partial" : "inconclusive",
            reasons: ["unresolved_files"],
        });
        assert.deepEqual(response.data.unresolved_files, [
            "src/NoSuchFile.php",
        ]);
        assert.doesNotMatch(response.summary, /\b0 test files?\b/i);
        assert.equal(response.actions[0].kind, "input");
        assert.equal(response.actions[0].args.refresh_if_stale, false);
    }
    for (const response of [
        unresolved,
        mixed,
        impact,
        page,
        stale,
        before,
        after,
    ]) {
        assert.equal(response.project_id, project_id);
        for (const action of response.actions) {
            assert.equal(action.args.project_id, project_id);
            if (action.kind === "query")
                assert.equal(action.tool, "continue_result");
            else {
                assert.ok(["input", "refresh"].includes(action.kind));
                assert.equal(action.tool, undefined);
                assert.equal(action.args.refresh_if_stale, false);
            }
        }
    }
    assert.equal(mixed.snapshot_id, snapshot_id);
    assert.equal(mixed.data.test_files.length, 4);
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
