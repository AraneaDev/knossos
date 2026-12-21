/** Score validated answer keys against private replay transcripts. */
import assert from "node:assert/strict";
import { semanticHash } from "./corpus-query.mjs";
import { compareReplay } from "./corpus-replay.mjs";

/** Consume one occurrence per match, preserving order in each remainder. */
function matchFacts(expected, facts) {
    const missed = [...expected],
        matched = [],
        extra = [];
    for (const fact of facts) {
        const index = missed.indexOf(fact);
        if (index < 0) extra.push(fact);
        else matched.push(...missed.splice(index, 1));
    }
    return { matched, missed, extra };
}

/** Keep zero denominators distinct from measured zero recall. */
function ranking(hits, total) {
    return total ? { hits, total, recall: hits / total } : null;
}

/** Keep wiring-only suggestions and unresolved source paths out of test ranks. */
function topFive(expected, tests) {
    const targets = expected.filter((f) => f.startsWith("test:"));
    const first = tests.slice(0, 5).map((path) => "test:" + path);
    return ranking(matchFacts(targets, first).matched.length, targets.length);
}

/** Identify definitive absence claims beyond the reviewed evidence. */
function unsupportedClaims(key, row, state) {
    if (state !== "complete") return [];
    if (row.tool === "file_history")
        return row.facts.includes("commits:0") ? ["commits:0"] : [];
    if (row.tool === "test_impact")
        return row.facts.includes("clean") && !key.expected.includes("clean")
            ? ["clean"]
            : [];
    return !row.facts.length &&
        (key.unknown || key.expected.length || key.excluded.includes("clean"))
        ? ["clean"]
        : [];
}

/** Score a single attempt. Failed queries cannot earn credit from cached facts. */
function scoreRow(key, row) {
    const { caseId, target, tool, mode, transport, status } = row;
    const ok = status === "ok";
    if (status === "unsupported")
        assert.equal(row.calls.length, 0, "dispatch for unsupported tool");
    if (!ok)
        assert.equal(
            semanticHash(row),
            row.semanticHash,
            "failure transcript changed",
        );
    const answer = ok ? row.calls.find((c) => c.tool === tool).envelope : null;
    const state =
        answer?.answer?.state ??
        (answer?.truncated === false ? "complete" : null);
    const expected = status === "unsupported" ? [] : key.expected;
    const { matched, missed, extra } = matchFacts(
        expected,
        ok ? row.facts : [],
    );
    const falsePositives = [],
        unjudged = [];
    for (const fact of extra) {
        if (key.exhaustive || key.excluded.includes(fact))
            falsePositives.push(fact);
        else unjudged.push(fact);
    }
    const claims = unsupportedClaims(key, row, state);
    return {
        caseId,
        target,
        tool,
        mode,
        transport,
        status,
        state,
        exhaustive: key.exhaustive,
        unknown: key.unknown,
        matched,
        missed,
        falsePositives,
        unjudged,
        unsupportedClaims: claims,
        unresolved:
            !ok ||
            key.unknown ||
            state !== "complete" ||
            row.unresolved.length > 0,
        recall: expected.length ? matched.length / expected.length : null,
        precision:
            key.exhaustive && ok && row.facts.length
                ? matched.length / row.facts.length
                : null,
        topFive:
            tool === "test_impact"
                ? topFive(expected, ok ? row.tests : [])
                : null,
        wiring: ok ? row.wiring : [],
    };
}

/** Aggregate once per target, tool, scan mode and transport. */
function summarize(rows) {
    const { target, tool, mode, transport } = rows[0];
    const count = (fn) => rows.filter(fn).length;
    const sum = (fn) => rows.reduce((n, r) => n + fn(r), 0);
    const matched = sum((r) => r.matched.length),
        missed = sum((r) => r.missed.length);
    const falsePositives = sum((r) => r.falsePositives.length);
    const expected = matched + missed;
    const unjudged = sum((r) => r.unjudged.length);
    const observed = matched + falsePositives + unjudged;
    return {
        target,
        tool,
        mode,
        transport,
        caseIds: rows.map((r) => r.caseId),
        scheduled: rows.length,
        answered: count((r) => r.status === "ok"),
        unsupported: count((r) => r.status === "unsupported"),
        failed: count((r) => !["ok", "unsupported"].includes(r.status)),
        unresolved: count((r) => r.unresolved),
        unsupportedClaims: sum((r) => r.unsupportedClaims.length),
        expected,
        observed,
        matched,
        missed,
        falsePositives,
        unjudged,
        recall: expected ? matched / expected : null,
        precision:
            rows.every((r) => r.exhaustive) && observed
                ? matched / observed
                : null,
        topFive: ranking(
            sum((r) => r.topFive?.hits ?? 0),
            sum((r) => r.topFive?.total ?? 0),
        ),
    };
}

const coordinates = (r) => [r.caseId, r.mode, r.transport].join("/");
const groupKey = (r) => [r.target, r.tool, r.mode, r.transport].join("/");

/** Recompute parity from verified dispatches, ignoring serialized comparison flags. */
function scoreBuild(cases, keys, run, keysSha256) {
    const { analyzer } = run;
    assert.match(analyzer, /^[a-f0-9]{40}$/);
    assert.equal(run.keysSha256, keysSha256, "stale key hash");
    const comparisons = compareReplay({ ...run, cases });
    const rows = run.rows.map((row) => scoreRow(keys.get(row.caseId), row));
    const groups = Array.from(Map.groupBy(rows, groupKey).values(), summarize);
    return { analyzer, rows, groups, comparisons };
}

/** Compare individual lost facts even if other improvements offset their counts. */
function regressions(original, candidate) {
    const baseline = new Map(original.rows.map((r) => [coordinates(r), r]));
    const drift = new Set();
    candidate.comparisons.forEach((c, i) => {
        if (!c.matching && original.comparisons[i].matching)
            drift.add(coordinates(c));
    });
    const losses = [];
    for (const row of candidate.rows) {
        const { caseId, target, tool, mode, transport } = row;
        const id = coordinates(row);
        const before = baseline.get(id);
        if (before.status !== "ok") continue;
        const reasons = [];
        if (row.status !== "ok") reasons.push("status");
        else if (
            !before.unresolved &&
            row.unresolved &&
            !before.unsupportedClaims.length
        )
            reasons.push("unresolved");
        for (const field of ["missed", "falsePositives", "unsupportedClaims"])
            if (matchFacts(before[field], row[field]).extra.length)
                reasons.push(field);
        if (row.topFive?.hits < before.topFive?.hits) reasons.push("topFive");
        if (drift.has(id)) reasons.push("parity");
        if (reasons.length)
            losses.push({ caseId, target, tool, mode, transport, reasons });
    }
    return losses;
}

/** Compare two runs of a single validated, byte-pinned workload. */
export function scoreCorpus({ cases, keysSha256, original, candidate }) {
    assert.match(keysSha256, /^[a-f0-9]{64}$/);
    const keys = new Map(cases.map((key) => [key.id, key]));
    assert.ok(
        keys.size && keys.size === cases.length,
        "missing or duplicate keys",
    );
    const before = scoreBuild(cases, keys, original, keysSha256);
    const after = scoreBuild(cases, keys, candidate, keysSha256);
    const projects = new Map(
        original.rows.map((row) => [row.target, row.project_id]),
    );
    const indexes = new Set(original.rows.map((row) => row.index));
    for (const row of candidate.rows) {
        assert.equal(
            row.project_id,
            projects.get(row.target),
            "project identity changed across builds",
        );
        assert.ok(!indexes.has(row.index), "reused index across builds");
    }
    return {
        keysSha256,
        original: before,
        candidate: after,
        regressions: regressions(before, after),
    };
}
