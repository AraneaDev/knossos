/** Read-only workload from review keys. Never consult expected labels during a probe. */
import assert from "node:assert/strict";
import { createHash } from "node:crypto";
import path from "node:path";
import { performance } from "node:perf_hooks";
import { canonicalJson } from "./corpus-data.mjs";
import { cli } from "./probe-client.mjs";

const fields = {
    test_impact: ["files", "limit"],
    file_history: ["path", "days", "limit"],
    list_usages: ["edge_kinds", "limit"],
    impact_analysis: ["max_depth", "limit"],
};
const leaf = (value) => value.split(/::|[.\\/#]/).at(-1);

/** Both transports receive only explicitly supported query arguments. */
function check({ tool, args, resolve }) {
    for (const [key, value] of Object.entries(args)) {
        assert.ok(fields[tool].includes(key), "unsupported query argument");
        if (key === "edge_kinds") assert.deepEqual(value, ["calls"]);
        else if (!["files", "path"].includes(key))
            assert.ok(Number.isSafeInteger(value) && value > 0);
    }
    for (const token of [
        ...(args.files ?? []),
        args.path,
        resolve?.name,
        resolve?.path,
    ])
        if (token !== undefined)
            assert.ok(
                !token.startsWith("-") && !token.includes("\0"),
                "unsafe CLI positional",
            );
}

/** Encode validated arguments for the CLI, including legacy builds without profiles. */
export function cliQuery(ctx, tool, args) {
    const command = [tool.replaceAll("_", "-"), ctx.project];
    if (args.files) command.push(...args.files);
    else command.push(args.symbol ?? args.name ?? args.path ?? args.cursor);
    for (const key of [
        "days",
        "max_depth",
        "limit",
        "by_file",
        "response_profile",
    ])
        if (args[key] !== undefined)
            command.push("--" + key.replaceAll("_", "-") + "=" + args[key]);
    for (const kind of args.edge_kinds ?? [])
        command.push("--edge-kind=" + kind);
    return cli(ctx, command);
}

/** Match a component by its own declaration evidence, never by list position. */
export async function resolveSymbol(location, call) {
    const { name, path } = location;
    for (const lookup of [name, path]) {
        const { data, evidence } = await call("find_component", {
            name: lookup,
            limit: 100,
        });
        const ids = declarationIds(location, { data, evidence });
        if (ids.size > 1) return { status: "ambiguous" };
        if (ids.size) return { symbol: [...ids][0] };
    }
    return { status: "unresolved" };
}

/** Return only identities supported by a matching name, declaration span and source path. */
function declarationIds({ name, path, line }, { data, evidence }) {
    const found = data.components.filter(
        (c) =>
            c.id &&
            [c.display_name, c.canonical_name].some(
                (n) => n && leaf(n) === leaf(name),
            ),
    );
    const matches = evidence.filter(
        (e) =>
            e.path === path &&
            e.start_line <= line &&
            (e.end_line ?? e.start_line) >= line &&
            found.some((c) => c.id === e.component_id),
    );
    const exact = matches.filter((e) => e.start_line === line);
    return new Set((exact.length ? exact : matches).map((e) => e.component_id));
}

/** Check a recorded read sequence independently against the scheduled scope and source evidence. */
export function verifyDispatch(row, query) {
    check(query);
    const { calls, transport, snapshot } = row;
    const project_id = row.project_id;
    assert.ok(project_id, "missing dispatch project");
    let offset = 0;
    const read = (tool, input) => {
        const step = calls[offset++];
        assert.equal(step?.tool, tool, "wrong dispatch sequence");
        const { args, envelope } = step;
        assert.ok(
            envelope?.snapshot_id === snapshot &&
                envelope.project_id === project_id &&
                envelope.data &&
                !envelope.error,
            "wrong dispatch snapshot or project",
        );
        const expected = { project_id, ...input };
        if (envelope.schema_version === 2) expected.response_profile = "full";
        else if (transport === "mcp") expected.verbosity = "full";
        if (transport === "mcp" && tool !== "continue_result")
            expected.refresh_if_stale = false;
        assert.deepEqual(args, expected, "wrong dispatch arguments");
        return envelope;
    };
    const input = { ...query.args };
    // The keys name single dependants, so ask for the rows behind the grouped answer.
    if (query.tool === "impact_analysis") input.by_file = false;
    if (query.resolve) {
        for (const name of [query.resolve.name, query.resolve.path]) {
            const lookup = read("find_component", { name, limit: 100 });
            const ids = declarationIds(query.resolve, lookup);
            assert.ok(ids.size < 2, "ambiguous dispatch");
            if (ids.size) {
                input.symbol = [...ids][0];
                break;
            }
        }
        assert.ok(input.symbol, "unresolved dispatch");
    }
    const answer = read(query.tool, input);
    const pending = continuations(answer, project_id);
    let next = pending.next();
    while (!next.done) next = pending.next(read("continue_result", next.value));
    assert.equal(offset, calls.length, "unexpected extra dispatch");
    const observed = { tool: query.tool, ...emptyObservation() };
    observe(observed, answer, next.value);
    for (const [field, value] of Object.entries(observed))
        assert.deepEqual(
            row[field],
            value,
            "wrong dispatch observation " + field,
        );
}

/** Extract ordered continuation actions without following arbitrary suggestions. */
function pages(answer) {
    return (answer.actions ?? []).filter((a) => a.tool === "continue_result");
}

/** Follow only scoped continuation handles. Preserve each unmodified page in the transcript. */
function* continuations(envelope, project_id) {
    const { data, evidence } = globalThis.structuredClone({
        data: envelope.data,
        evidence: envelope.evidence,
    });
    const seen = new Set();
    const queue = pages(envelope);
    while (queue.length) {
        const { kind, args, section } = queue.shift();
        assert.equal(kind, "query");
        assert.match(args.cursor, /^[a-f0-9]{64}$/);
        assert.deepEqual(args, { project_id, cursor: args.cursor });
        assert.ok(
            !seen.has(args.cursor) && seen.size < 100,
            "continuation cycle or budget",
        );
        seen.add(args.cursor);
        const page = yield args;
        assert.equal(page.data.section, section);
        const rows = section === "evidence" ? evidence : data[section];
        assert.ok(Array.isArray(rows) && Array.isArray(page.data.rows));
        assert.equal(
            page.data.offset,
            rows.length,
            "wrong offset for " + section,
        );
        rows.push(...page.data.rows);
        queue.push(...pages(page));
    }
    return data;
}

/** Keep the same empty observation for live reads and transcript verification. */
function emptyObservation() {
    return { facts: [], tests: [], wiring: [], unresolved: [] };
}

/** Preserve occurrence multiplicity, ranking and nullable history measurements. */
function observe(row, envelope, data) {
    switch (row.tool) {
        case "list_usages":
            for (const site of data.usages)
                row.facts.push("site:" + site.path + ":" + site.start_line);
            break;
        case "impact_analysis":
            for (const { node } of data.dependants)
                row.facts.push("dependant:" + leaf(node.display_name));
            break;
        case "test_impact":
            row.tests = data.test_files.map((t) => t.path);
            row.wiring = (data.test_files_via_wiring ?? []).map((t) => t.path);
            row.unresolved = data.unresolved_files ?? [];
            row.facts.push(
                ...row.tests.map((p) => "test:" + p),
                ...row.unresolved.map((p) => "unresolved:" + p),
            );
            if (
                !row.facts.length &&
                !row.wiring.length &&
                (envelope.answer?.state === "complete" ||
                    (!envelope.answer && envelope.truncated === false))
            )
                row.facts.push("clean");
            break;
        case "file_history":
            for (const [key, field] of [
                ["commits", "commit_count"],
                ["authors", "author_count"],
                ["latest", "last_changed_at"],
            ]) {
                const value = data.activity[field];
                if (value != null) row.facts.push(key + ":" + value);
            }
    }
}

/** Preserve identifier references and occurrence offsets while removing generated values. */
export function semanticHash(row, index = row.index) {
    const root = index && path.dirname(index);
    const handles = new Map();
    const semantic = {
        status: row.status,
        answers: row.calls.map(({ tool, args, envelope }) => ({
            tool,
            args,
            envelope,
        })),
    };
    const normalized = JSON.parse(
        JSON.stringify(JSON.parse(canonicalJson(semantic)), (key, value) => {
            if (
                [
                    "result_bytes",
                    "age_seconds",
                    "scanned_at",
                    "generation",
                    "cutoff",
                    "elapsed_ms",
                    "duration_ms",
                ].includes(key)
            )
                return;
            // CLI read commands implicitly disable auto-refresh.
            if (key === "refresh_if_stale" && value === false) return;
            if (key === "cursor") return "<cursor>";
            if (typeof value !== "string") return value;
            const text = root
                ? value
                      .replaceAll(index, "<data>")
                      .replaceAll(root, "<checkout>")
                : value;
            return text.replace(
                /(?:symbol|project|scan|edge|node|file)_[a-f0-9]{24}(?:[a-f0-9]{40})?/g,
                (id) => {
                    if (!handles.has(id))
                        handles.set(id, id.split("_")[0] + "_" + handles.size);
                    return handles.get(id);
                },
            );
        }),
    );
    return createHash("sha256").update(canonicalJson(normalized)).digest("hex");
}

/** Record all attempted reads, including failed lookups, against a single published scan. */
export async function replayCase(ctx, query, send) {
    const { project_id, snapshot, tools, transport } = ctx;
    const { tool, resolve, args } = query;
    const start = performance.now();
    const row = {
        tool,
        calls: [],
        bytes: 0,
        ...emptyObservation(),
    };
    const call = async (name, input) => {
        const schema = tools.get(name);
        const args = { project_id, ...input };
        if (schema.response_profile) args.response_profile = "full";
        else if (schema.verbosity && transport === "mcp")
            args.verbosity = "full";
        if (schema.refresh_if_stale && transport === "mcp")
            args.refresh_if_stale = false;
        // The keys name single dependants, so ask for the rows behind the grouped answer.
        if (schema.by_file) args.by_file = false;
        const step = { tool: name, args };
        row.calls.push(step);
        const before = performance.now();
        try {
            const result = await send(name, args);
            Object.assign(step, result);
            row.bytes += result.bytes;
            const { envelope } = result;
            assert.equal(envelope.project_id, project_id);
            assert.equal(envelope.snapshot_id, snapshot, "wrong snapshot");
            assert.ok(envelope.data && !envelope.error, "invalid answer");
            return envelope;
        } finally {
            step.elapsedMs = performance.now() - before;
        }
    };
    try {
        check(query);
        if (!tools.has(tool) || (resolve && !tools.has("find_component")))
            row.status = "unsupported";
        else {
            const resolution = resolve
                ? await resolveSymbol(resolve, call)
                : {};
            if (resolution.status) row.status = resolution.status;
            else {
                const envelope = await call(tool, { ...args, ...resolution });
                const pending = continuations(envelope, project_id);
                let next = pending.next();
                while (!next.done)
                    next = pending.next(
                        await call("continue_result", next.value),
                    );
                observe(row, envelope, next.value);
                row.status = "ok";
            }
        }
    } catch (error) {
        row.status = "error";
        row.error = error.message;
    }
    row.elapsedMs = performance.now() - start;
    row.semanticHash = semanticHash(row, ctx.dataDir);
    return row;
}
