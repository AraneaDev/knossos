/** Score validated answer keys against private replay transcripts. */
import assert from "node:assert/strict";
import { createHash, randomUUID } from "node:crypto";
import { readFile, realpath, rename, writeFile } from "node:fs/promises";
import path from "node:path";
import { isDeepStrictEqual, parseArgs } from "node:util";
import {
    loadPrivateCorpus,
    loadPrivateKeys,
    localGit,
    outsideGit,
} from "./corpus.mjs";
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

const digest = (bytes) => createHash("sha256").update(bytes).digest("hex");
const nonempty = (text) => typeof text === "string" && text.trim().length > 0;
const json = (value) => JSON.stringify(value, null, 2) + "\n";

/** Read and fingerprint the same bytes. Preserve local paths for later replay. */
async function input(dir, name, pins, key) {
    const file = await realpath(path.resolve(dir, name));
    await outsideGit(path.dirname(file));
    const bytes = await readFile(file);
    pins[key] = { file, sha256: digest(bytes) };
    return JSON.parse(bytes);
}

/** Replace an old report without following links or inheriting permissive modes. */
async function publish(dir, name, bytes) {
    const tmp = path.join(dir, randomUUID());
    await writeFile(tmp, bytes, { flag: "wx", mode: 0o600 });
    await rename(tmp, path.join(dir, name + ".json"));
}

/** Keep elapsed times and wire sizes separate from the semantics of each answer. */
function cost({ elapsedMs, bytes }) {
    assert.ok(
        Number.isFinite(elapsedMs) && elapsedMs >= 0,
        "missing elapsed time",
    );
    assert.ok(Number.isSafeInteger(bytes) && bytes >= 0, "invalid bytes");
    return { elapsedMs, bytes };
}

/** Bind all three replay stages to independently verified trees and index identities. */
async function costs({ rows, scans }, targets) {
    assert.equal(scans.length, targets.length * 3, "missing scans");
    for (const { id, commit, parent, path } of targets) {
        const stages = scans.filter((s) => s.target === id);
        const cold = rows.find((r) => r.target === id && r.mode === "cold");
        const advanced = rows.find(
            (r) => r.target === id && r.mode === "incremental",
        );
        assert.ok(
            cold && advanced && stages.length === 3,
            "missing target or scans",
        );
        const tip = (
            await localGit(path, "rev-parse", commit + "^{tree}")
        ).trim();
        const base = (
            await localGit(path, "rev-parse", parent + "^{tree}")
        ).trim();
        stages.forEach((s, i) => {
            const row = i === 0 ? cold : advanced;
            assert.ok(
                s.mode === (i === 2 ? "incremental" : "full") &&
                    s.commit === (i === 1 ? parent : commit) &&
                    s.tree === (i === 1 ? base : tip) &&
                    s.index === row.index &&
                    s.project_id === row.project_id &&
                    s.snapshot &&
                    (i === 1
                        ? s.snapshot !== row.snapshot
                        : s.snapshot === row.snapshot),
                "scan pin changed",
            );
        });
    }
    return {
        scans: scans.map((s) => ({
            target: s.target,
            mode: s.mode,
            commit: s.commit,
            tree: s.tree,
            ...cost(s),
            history: s.history.map(cost),
        })),
        rows: rows.map((r) => ({
            caseId: r.caseId,
            mode: r.mode,
            transport: r.transport,
            semanticHash: r.semanticHash,
            ...cost(r),
            calls: r.calls.map((c) => ({
                tool: c.tool,
                ...(r.status === "error" && c.bytes === undefined
                    ? { elapsedMs: c.elapsedMs, bytes: null }
                    : cost(c)),
            })),
        })),
    };
}

const byId = (rows) => new Map(rows.map((r) => [coordinates(r), r]));

/** Legacy interface metadata may differ only after checking ordered observations. */
function legacyParity(comparison, records, scores) {
    const id = coordinates(comparison);
    const baseline = coordinates({
        ...comparison,
        transport: comparison.baselineTransport,
    });
    return (
        comparison.transport !== comparison.baselineTransport &&
        scores.get(id).status === "ok" &&
        scores.get(baseline).status === "ok" &&
        scores.get(id).state === scores.get(baseline).state &&
        ["facts", "tests", "wiring", "unresolved"].every((field) =>
            isDeepStrictEqual(
                records.get(id)[field],
                records.get(baseline)[field],
            ),
        )
    );
}

/** Only an explicit static scope can qualify a known runtime unknown. */
function staticUnknown(row, key, envelope) {
    return (
        row.tool === "list_usages" &&
        key.unknown &&
        !key.expected.length &&
        /^Found 0 usage sites of .+, 0 outside tests\. Static references only\. Indirect calls through strings, reflection or dynamic dispatch are not resolved\.$/.test(
            envelope.summary,
        )
    );
}

/** Keep every loss and suspicious claim in the score even when its scope is reviewed. */
function classify(score, original, candidate, cases) {
    const blockers = [],
        reviewable = [];
    const before = byId(original.rows),
        after = byId(candidate.rows);
    const keys = new Map(cases.map((c) => [c.id, c]));
    for (const side of ["original", "candidate"]) {
        const scores = byId(score[side].rows);
        const legacy = side === "original";
        const unavailable = (r) =>
            legacy && r.status === "unsupported" && r.tool === "file_history";
        for (const row of scores.values()) {
            const id = coordinates(row);
            if (unavailable(row)) continue;
            if (row.status !== "ok") {
                blockers.push(side + "/status/" + id);
                continue;
            }
            if (legacy) continue;
            if (!["complete", "partial", "inconclusive"].includes(row.state))
                blockers.push("state/" + id);
            if (row.missed.length || row.falsePositives.length)
                blockers.push("evidence/" + id);
            if (row.unsupportedClaims.length) {
                const answer = after
                    .get(id)
                    .calls.find((c) => c.tool === row.tool).envelope;
                const list = staticUnknown(row, keys.get(row.caseId), answer)
                    ? reviewable
                    : blockers;
                list.push("claim/" + id);
            }
        }
        for (const change of score[side].comparisons) {
            if (change.matching) continue;
            const id = coordinates(change);
            const ref = coordinates({
                ...change,
                mode: change.baselineMode,
                transport: change.baselineTransport,
            });
            if (unavailable(scores.get(id)) && unavailable(scores.get(ref)))
                continue;
            const list =
                legacy && legacyParity(change, before, scores)
                    ? reviewable
                    : blockers;
            list.push(
                side +
                    "/parity/" +
                    id +
                    "/" +
                    change.baselineMode +
                    "/" +
                    change.baselineTransport,
            );
        }
    }
    for (const loss of score.regressions) {
        const id = coordinates(loss);
        const row = after.get(id);
        const answer = row.calls.find((c) => c.tool === row.tool)?.envelope
            .answer;
        const horizon =
            loss.tool === "impact_analysis" &&
            keys.get(loss.caseId).query.args.max_depth === 2 &&
            isDeepStrictEqual(loss.reasons, ["unresolved"]) &&
            answer?.state === "partial" &&
            isDeepStrictEqual(answer.reasons, ["depth_horizon"]) &&
            isDeepStrictEqual(
                row.facts.toSorted(),
                before.get(id).facts.toSorted(),
            );
        (horizon ? reviewable : blockers).push("regression/" + id);
    }
    return { blockers, reviewable };
}

/** Require one investigated disposition per finding on this exact comparison. */
function reviewed(reviews, report, reviewable) {
    const open = new Set(reviewable);
    return (
        Array.isArray(reviews) &&
        reviews.every(
            (r) =>
                r?.report === report &&
                r.disposition === "accepted" &&
                nonempty(r.investigation) &&
                nonempty(r.reason) &&
                open.delete(r.finding),
        ) &&
        !open.size
    );
}

/** Revalidate offline evidence and publish a private phase 9 workload. */
export async function freezeCorpus(run) {
    const dir = await outsideGit(run);
    await publish(dir, "workload", json({ validated: false }));
    const { workload, comparison } = await inspectCorpus(dir);
    await publish(dir, "comparison", comparison);
    await publish(dir, "workload", json(workload));
    return workload.validated;
}

/** Rebuild both reports from the private inputs without publishing or modifying files. */
export async function inspectCorpus(run) {
    const dir = await outsideGit(run);
    const inputs = {};
    const config = await input(dir, "run.json", inputs, "run");
    const { environment, commands, limitations } = config;
    assert.ok(
        environment &&
            typeof environment === "object" &&
            !Array.isArray(environment) &&
            Object.keys(environment).length,
        "missing environment",
    );
    assert.ok(
        Array.isArray(commands) && commands.length && commands.every(nonempty),
        "missing commands",
    );
    assert.ok(
        Array.isArray(limitations) && limitations.every(nonempty),
        "invalid limitations",
    );
    await input(dir, config.manifest, inputs, "manifest");
    const file = inputs.manifest.file;
    const manifest = await loadPrivateCorpus(file);
    assert.equal(
        digest(await readFile(file)),
        inputs.manifest.sha256,
        "manifest changed",
    );
    const { targets, gaps, keys } = manifest;
    const keyFile = await realpath(path.resolve(path.dirname(file), keys.path));
    await outsideGit(path.dirname(keyFile));
    inputs.keys = { file: keyFile, sha256: keys.sha256 };
    const { cases } = await loadPrivateKeys(file, manifest);
    const original = await input(dir, config.original, inputs, "original");
    const candidate = await input(dir, config.candidate, inputs, "candidate");
    assert.notEqual(original.analyzer, candidate.analyzer, "same analyzer");
    const score = scoreCorpus({
        cases,
        keysSha256: keys.sha256,
        original,
        candidate,
    });
    const costsByBuild = {
        original: await costs(original, targets),
        candidate: await costs(candidate, targets),
    };
    const { blockers, reviewable } = classify(
        score,
        original,
        candidate,
        cases,
    );
    const comparison = json({ ...score, inputs, blockers, reviewable });
    const report = digest(comparison);
    const reviews = await input(dir, "reviews.json", {}, "reviews").catch(
        (error) => {
            if (error.code === "ENOENT") return [];
            throw error;
        },
    );
    const validated = !blockers.length && reviewed(reviews, report, reviewable);
    const workload = {
        validated,
        preOptimization: validated ? candidate.analyzer : null,
        original: original.analyzer,
        inputs,
        report,
        reviews,
        blockers,
        reviewable,
        environment,
        commands,
        limitations,
        gaps,
        targets,
        cases,
        costs: costsByBuild,
    };
    return { workload, comparison, candidate };
}

if (import.meta.main) {
    const { values } = parseArgs({ options: { run: { type: "string" } } });
    if (!(await freezeCorpus(values.run))) process.exitCode = 1;
}
