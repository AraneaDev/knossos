import {
    mkdir,
    readFile,
    readdir,
    rename,
    symlink,
    writeFile,
} from "node:fs/promises";
import path from "node:path";
import { afterAll, it, expect } from "vitest";
import { privateFixture } from "./fixtures/private.mjs";
import { removeTemp } from "./fixtures/tmp.mjs";
import * as corpus from "./corpus.mjs";

afterAll(removeTemp);

it("compares CLI and stdio on full, reopened and parent-advanced scans", async () => {
    const { scratch, git, target } = await privateFixture();
    const source = path.join(target.path, "App.php");
    await writeFile(
        source,
        "<?php function greet(){}\nfunction hello(){greet(); greet();}\n",
    );
    git("add", ".");
    git("commit", "-qm", "add functions");
    target.parent = git("rev-parse", "HEAD");
    await writeFile(
        source,
        "<?php function greet(){}\nfunction hello(){greet(); greet();}\nfunction run(){ greet(); }\n",
    );
    git("commit", "-qam", "add caller");
    target.commit = git("rev-parse", "HEAD");
    const resolve = { path: "App.php", name: "greet", line: 1 };
    const cases = [
        {
            tool: "list_usages",
            args: { edge_kinds: ["calls"], limit: 100 },
            resolve,
        },
        {
            tool: "impact_analysis",
            args: { max_depth: 2, limit: 100 },
            resolve,
        },
        { tool: "test_impact", args: { files: ["one.php"] } },
        { tool: "file_history", args: { path: "App.php", days: 365 } },
        {
            tool: "list_usages",
            args: {},
            resolve: { ...resolve, name: "ghost" },
        },
    ].map((query, i) => ({
        target: target.id,
        commit: target.commit,
        id: "case-" + i,
        query,
    }));
    const { replayTarget, compareReplay } = await import("./corpus-replay.mjs");
    const analyzer = "a".repeat(40);
    const report = await replayTarget({
        target,
        cases,
        scratch,
        analyzer,
        checkout: process.cwd(),
    });
    const { rows, scans } = report;
    expect(rows).toHaveLength(30);
    expect(scans).toHaveLength(3);
    expect(new Set(scans.map((scan) => scan.project_id)).size).toBe(1);
    expect(new Set(rows.map((row) => row.project_id))).toEqual(
        new Set([scans[0].project_id]),
    );
    expect(new Set(scans.map((scan) => scan.index)).size).toBe(2);
    for (const transport of ["cli", "mcp"]) {
        for (const mode of ["cold", "warm", "incremental"]) {
            const [sites, impact, missing, history, ghost] = rows.filter(
                (r) => r.transport === transport && r.mode === mode,
            );
            expect(sites.facts).toEqual([
                "site:App.php:2",
                "site:App.php:2",
                "site:App.php:3",
            ]);
            expect(sites.calls[1].args.symbol).toMatch(/^symbol_/);
            expect(sites.calls[1].envelope.answer.state).toBe("complete");
            expect(impact.facts.toSorted()).toEqual([
                "dependant:hello",
                "dependant:run",
            ]);
            expect(missing.facts).toEqual(["unresolved:one.php"]);
            expect(history.facts).toContain("commits:2");
            expect(ghost.status).toBe("unresolved");
            expect(ghost.calls.map((c) => c.args.name)).toEqual([
                "ghost",
                "App.php",
            ]);
            expect(sites.elapsedMs).toBeGreaterThan(0);
            expect(sites.bytes).toBeGreaterThan(0);
        }
    }
    const compare = () => compareReplay({ cases, rows, analyzer });
    expect(
        compare()
            .filter((c) => c.mode === "warm" && c.caseId === "case-0")
            .every((c) => c.matching),
    ).toBe(true);
    // A duplicated first-file transcript cannot count as running a second case.
    const other = {
        ...cases[2],
        id: "second",
        query: { tool: "test_impact", args: { files: ["two.php"] } },
    };
    const duplicated = rows
        .filter((r) => r.caseId === cases[2].id)
        .map((r) => ({ ...r, caseId: other.id }));
    expect(() =>
        compareReplay({
            cases: [...cases, other],
            rows: [...rows, ...duplicated],
            analyzer,
        }),
    ).toThrow(/dispatch/);

    const { semanticHash } = await import("./corpus-query.mjs");
    for (const tamper of [
        (calls) => (calls[0].args.name = "elsewhere"),
        (calls) => (calls[0].envelope.evidence[0].start_line = 2),
        (calls) => (calls[1].args.symbol = "symbol_" + "f".repeat(64)),
        (calls) => (calls[1].args.limit = 1),
        (calls) => calls.shift(),
    ]) {
        const copy = globalThis.structuredClone(rows[0]);
        tamper(copy.calls);
        copy.semanticHash = semanticHash(copy);
        expect(() =>
            compareReplay({ cases, rows: [copy, ...rows.slice(1)], analyzer }),
        ).toThrow(/dispatch/);
    }
    const first = rows[0];
    const recorded = first.calls;
    first.calls = [];
    expect(compare).toThrow(/dispatch/);
    first.calls = recorded;
    expect(
        compare()
            .filter(
                (c) =>
                    c.baselineTransport !== c.transport &&
                    c.caseId === "case-2",
            )
            .map((c) => c.matching),
    ).toEqual([true, true, true]);
    rows.shift();
    expect(compare).toThrow(/schedule/);
    rows.unshift(first);
    first.status = "skipped";
    expect(compare).toThrow(/status/);
    first.status = "ok";
    first.commit = target.parent;
    expect(compare).toThrow(/schedule/);
    first.commit = target.commit;
    for (const row of rows.filter((r) => r.mode === "incremental"))
        row.index = first.index;
    expect(compare).toThrow(/index/);
}, 30000);

it("rejects scratch directories at and below a Git checkout", async () => {
    const { target } = await privateFixture();
    const nested = path.join(target.path, "scratch");
    await mkdir(nested);
    await expect(corpus.outsideGit(target.path)).rejects.toThrow(/outside Git/);
    await expect(corpus.outsideGit(nested)).rejects.toThrow(/outside Git/);
});

it("retains pages, multiplicity and ambiguity without executing arbitrary suggestions", async () => {
    const { replayCase, verifyDispatch } = await import("./corpus-query.mjs");
    const lookup = {
        tool: "list_usages",
        resolve: { path: "app", line: 2, name: "greet" },
        args: {},
    };
    const components = ["a", "b"].map((id) => ({ id, display_name: "greet" }));
    const evidence = components.map((c) => ({
        component_id: c.id,
        path: "app",
        start_line: 2,
        end_line: 3,
    }));
    const input = {
        project_id: "x",
        snapshot: "y",
        tools: new Map([
            ["find_component", {}],
            ["list_usages", {}],
            ["continue_result", {}],
        ]),
    };
    const site = { path: "app", start_line: 5 };
    const envelopes = {
        find_component: { data: { components }, evidence },
        list_usages: {
            data: { usages: [site] },
            actions: [
                {
                    kind: "query",
                    tool: "continue_result",
                    section: "usages",
                    args: { project_id: "x", cursor: "a".repeat(64) },
                },
            ],
        },
        continue_result: {
            data: { section: "usages", offset: 1, total: 2, rows: [site] },
        },
    };
    const run = () =>
        replayCase(input, lookup, async (name) => ({
            bytes: 1,
            envelope: { project_id: "x", snapshot_id: "y", ...envelopes[name] },
        }));
    expect((await run()).status).toBe("ambiguous");
    evidence.pop();
    const recorded = await run();
    expect(recorded.facts).toEqual(["site:app:5", "site:app:5"]);
    const verify = () =>
        verifyDispatch(
            { ...recorded, project_id: "x", snapshot: "y", transport: "cli" },
            lookup,
        );
    expect(verify).not.toThrow();
    recorded.calls[2].args.cursor = "b".repeat(64);
    expect(verify).toThrow(/dispatch/);
    envelopes.list_usages.actions[0].args.project_id = "z";
    expect((await run()).status).toBe("error");
});

it("normalizes implicit CLI read scope, retaining order, completeness, evidence and historical time", async () => {
    const { semanticHash } = await import("./corpus-query.mjs");
    const hash = (changes) =>
        semanticHash({
            calls: [{ tool: "test_impact", envelope: { ...changes } }],
        });
    const request = (file) =>
        semanticHash({
            calls: [
                { tool: "test_impact", args: { files: [file] }, envelope: {} },
            ],
        });
    expect(request("one.php")).not.toBe(request("two.php"));
    expect(hash({ refresh_if_stale: false, result_bytes: 99 })).toBe(hash({}));
    expect(hash({ refresh_if_stale: true })).not.toBe(hash({}));
    for (const [field, a, b] of [
        ["evidence", [{ start_line: 2 }], [{ start_line: 3 }]],
        ["last_changed_at", "2020-12-01", "2020-12-02"],
        ["test_files", ["a", "b"], ["b", "a"]],
        ["answer", { state: "complete" }, { state: "inconclusive" }],
        ["presentation", { more: true }, { more: false }],
    ]) {
        expect(hash({ [field]: a })).not.toBe(hash({ [field]: b }));
    }
});

it("distinguishes unsupported legacy history and explicit clean claims from unknown results", async () => {
    const { replayCase } = await import("./corpus-query.mjs");
    const ctx = {
        transport: "mcp",
        tools: new Map([["test_impact", { verbosity: {} }]]),
        project_id: "x",
        snapshot: "y",
    };
    const run = (tool, data) =>
        replayCase(ctx, { tool, args: {} }, async () => ({
            bytes: 5,
            envelope: {
                project_id: "x",
                snapshot_id: "y",
                data,
                truncated: false,
            },
        }));
    expect(await run("file_history")).toMatchObject({
        status: "unsupported",
        calls: [],
    });
    const row = await run("test_impact", { test_files: [] });
    expect(row.facts).toEqual(["clean"]);
    expect(row.calls[0].args.verbosity).toBe("full");
    ctx.tools.set("file_history", {});
    expect(
        (await run("file_history", { activity: { commit_count: null } })).facts,
    ).toEqual([]);
    expect(
        await run("test_impact", {
            test_files: [{ path: "two" }, { path: "one" }],
            test_files_via_wiring: [{ path: "three" }],
        }),
    ).toMatchObject({
        tests: ["two", "one"],
        wiring: ["three"],
        facts: ["test:two", "test:one"],
    });
});

it("refuses to execute the target checkout as the analyzer", async () => {
    const { execFile } = await import("node:child_process");
    const { promisify } = await import("node:util");
    const { scratch, load, target } = await privateFixture();
    await load(target);
    await expect(
        promisify(execFile)(process.execPath, [
            "tools/eval/corpus.mjs",
            "--manifest",
            path.join(scratch, "local.json"),
            "--checkout",
            target.path,
            "--out",
            path.join(scratch, "results"),
        ]),
    ).rejects.toThrow(/separate analyzer/);
});

it("recreates one checkout location across builds and fails closed on concurrent use", async () => {
    const { scratch, target } = await privateFixture();
    const seen = [];
    for (const incremental of [false, true, false, true]) {
        await corpus.withSnapshot(
            target,
            scratch,
            async ({ checkout, dataRoot }) => {
                seen.push({ checkout, dataRoot });
                await expect(
                    corpus.withSnapshot(target, scratch, async () => {}),
                ).rejects.toMatchObject({ code: "EEXIST" });
                expect(await readdir(dataRoot)).toEqual([]);
                await writeFile(path.join(dataRoot, "marker"), "private");
            },
            { incremental },
        );
    }
    expect(new Set(seen.map((s) => s.checkout)).size).toBe(1);
    expect(new Set(seen.map((s) => s.dataRoot)).size).toBe(4);
    expect(await readdir(scratch)).toEqual(["source"]);
});

it("leaves preexisting directories and symlinks untouched", async () => {
    const { scratch, target } = await privateFixture();
    const root = await corpus.withSnapshot(
        target,
        scratch,
        async ({ checkout }) => path.dirname(checkout),
    );
    await mkdir(root);
    const marker = path.join(root, "existing");
    await writeFile(marker, "keep");
    const run = () => corpus.withSnapshot(target, scratch, async () => {});
    await expect(run()).rejects.toMatchObject({ code: "EEXIST" });
    expect(await readFile(marker, "utf8")).toBe("keep");
    const moved = root + "-saved";
    await rename(root, moved);
    await symlink(moved, root);
    await expect(run()).rejects.toMatchObject({ code: "EEXIST" });
    expect(await readFile(marker, "utf8")).toBe("keep");
});

it("does not clean up a replacement directory at the original location", async () => {
    const { scratch, target } = await privateFixture();
    let marker;
    await expect(
        corpus.withSnapshot(target, scratch, async ({ checkout }) => {
            const root = path.dirname(checkout);
            await rename(root, root + "-moved");
            await mkdir(root);
            marker = path.join(root, "existing");
            await writeFile(marker, "keep");
        }),
    ).rejects.toThrow(/ownership/);
    expect(await readFile(marker, "utf8")).toBe("keep");
});

it("excludes unique index directory names from the semantic hash", async () => {
    const { semanticHash } = await import("./corpus-query.mjs");
    const hash = (index) =>
        semanticHash({
            index,
            calls: [{ tool: "test_impact", envelope: { path: index + "/db" } }],
        });
    expect(hash("/private/data-first")).toBe(hash("/private/data-second"));
});

it("replays and verifies evidence pages independently from test ranks and declarations", async () => {
    const { replayCase, verifyDispatch, semanticHash } =
        await import("./corpus-query.mjs");
    const ctx = {
        project_id: "demo",
        snapshot: "tip",
        transport: "cli",
        tools: new Map([
            ["test_impact", { response_profile: true }],
            ["continue_result", { response_profile: true }],
        ]),
    };
    const query = {
        tool: "test_impact",
        args: { files: ["source.php"], limit: 100 },
    };
    const files = Array.from({ length: 122 }, (_, i) => ({
        path: "test-" + i + ".php",
    }));
    const evidence = files.map(({ path }, i) => ({ path, start_line: i + 1 }));
    const declarations = Array.from({ length: 277 }, (_, i) => ({
        path: files[i % files.length].path,
        test: "case" + i,
    }));
    const pages = [
        {
            section: "test_files",
            offset: 100,
            total: 122,
            rows: files.slice(100),
        },
        {
            section: "test_declarations",
            offset: 0,
            total: 277,
            rows: declarations,
        },
        {
            section: "evidence",
            offset: 100,
            total: 122,
            rows: evidence.slice(100),
        },
    ];
    const first = {
        data: { test_files: files.slice(0, 100), test_declarations: [] },
        evidence: evidence.slice(0, 100),
        presentation: { evidence: { found: 122, shown: 100, more: true } },
        actions: pages.map(({ section }, i) => ({
            kind: "query",
            tool: "continue_result",
            section,
            args: { project_id: "demo", cursor: String(i).repeat(64) },
        })),
    };
    const run = () =>
        replayCase(ctx, query, async (name, args) => ({
            bytes: 1,
            envelope: {
                project_id: "demo",
                snapshot_id: "tip",
                schema_version: 2,
                ...(name === "test_impact"
                    ? first
                    : { data: pages[Number(args.cursor[0])] }),
            },
        }));
    const result = await run();
    expect(result.status, result.error).toBe("ok");
    expect(result.tests).toEqual(files.map((f) => f.path));
    expect(result.facts).toHaveLength(122);
    expect(result.calls).toHaveLength(4);
    expect(first.evidence).toHaveLength(100);
    expect(first.data.test_files).toHaveLength(100);
    expect(first.data.test_declarations).toEqual([]);
    const recorded = { ...ctx, ...result };
    const verify = () => verifyDispatch(recorded, query);
    expect(verify).not.toThrow();
    pages[2].rows[0].start_line++;
    expect(semanticHash(recorded)).not.toBe(result.semanticHash);
    pages[2].offset = 0;
    expect(verify).toThrow(/wrong offset for evidence/);
    expect((await run()).status).toBe("error");
});

it("loads replay and its dependencies without loading the corpus CLI", async () => {
    const { execFileSync } = await import("node:child_process");
    execFileSync(process.execPath, [
        "--input-type=module",
        "--eval",
        `
        import { registerHooks } from "node:module";
        const entry = import.meta.resolve("./tools/eval/corpus.mjs");
        registerHooks({
            load(url, context, next) {
                if (url === entry) throw Error("replay loaded its own entry point");
                return next(url, context);
            },
        });
        await import("./tools/eval/corpus-replay.mjs");
        `,
    ]);
});
