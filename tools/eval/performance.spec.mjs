import { mkdir, writeFile } from "node:fs/promises";
import path from "node:path";
import { afterAll, expect, it } from "vitest";
import { privateFixture } from "./fixtures/private.mjs";
import { removeTemp, tmp } from "./fixtures/tmp.mjs";

afterAll(removeTemp);

it("repeats only verified warm reads and measures a retained page", async () => {
    const { measureTarget, pagination } =
        await import("./performance-workload.mjs");
    const { scratch, git, target } = await privateFixture();
    const source = path.join(target.path, "App.php");
    await writeFile(source, "<?php function greet(){}\n");
    git("add", ".");
    git("commit", "-qm", "add");
    target.parent = git("rev-parse", "HEAD");
    await writeFile(
        source,
        "<?php function greet(){} function bye(){ greet();greet();greet();}\n" +
            Array.from(
                { length: 75 },
                (_, i) => "function caller" + i + "(){ bye(); }",
            ).join("\n"),
    );
    git("commit", "-qam", "caller");
    target.commit = git("rev-parse", "HEAD");
    const cases = [
        {
            id: "calls",
            target: target.id,
            commit: target.commit,
            query: {
                tool: "list_usages",
                args: { limit: 1 },
                resolve: { path: "App.php", name: "greet", line: 1 },
            },
        },
    ];
    const options = {
        cases,
        target,
        checkout: process.cwd(),
        scratch,
        analyzer: "a".repeat(40),
    };
    const { replayTarget } = await import("./corpus-replay.mjs");
    const frozen = await replayTarget(options);
    const result = await measureTarget(options, frozen);
    expect(result.rows).toHaveLength(6);
    expect(result.repeated.map((r) => r.rounds.length)).toEqual([5, 5, 5]);
    expect(result.firstUsefulMs).toBeGreaterThan(result.scans[0].elapsedMs);
    expect(result.reopenedMs).toBeGreaterThan(0);
    expect(result.repeated[0].rounds[0].pages).toHaveLength(1);
    const first = await pagination(options);
    const second = await pagination(options);
    expect(first.rounds).toHaveLength(5);
    expect(first.warmup.semanticHash).toMatch(/^[a-f0-9]{64}$/);
    expect(second.rounds[4].semanticHash).toBe(first.warmup.semanticHash);
    const clone = { ...options, scratch: await tmp("eval-other-root-") };
    const independent = await measureTarget(clone, await replayTarget(clone));
    expect(independent.scans[0].project_id).not.toEqual(
        result.scans[0].project_id,
    );
    expect(independent.scans[0].index).not.toEqual(result.scans[0].index);
    const dashboard = result.repeated.at(-1).warmup.semanticHash;
    expect(result.repeated.at(-1).warmup.envelope.project_id).toBe(
        result.scans[0].project_id,
    );
    expect(result.repeated.at(-1).rounds[0]).not.toHaveProperty("envelope");
    expect(dashboard).toMatch(/^[a-f0-9]{64}$/);
    expect(independent.repeated.at(-1).rounds[4].semanticHash).toEqual(
        dashboard,
    );
    frozen.rows[0].semanticHash = "bad";
    await expect(measureTarget(options, frozen)).rejects.toThrow(/answer/);
}, 60000);

it("alternates arms and rejects stale evidence", async () => {
    const { order, readWorkload } = await import("./performance.mjs");
    expect(order(true).map((r) => r.arm[0] + r.iteration)).toEqual([
        "b1",
        "c1",
        "c2",
        "b2",
        "b3",
        "c3",
    ]);
    expect(order(false)).toHaveLength(3);
    const { scratch } = await privateFixture();
    const file = path.join(scratch, "workload.json");
    await writeFile(file, JSON.stringify({ validated: false }));
    await expect(readWorkload(file)).rejects.toThrow(/validated/);
});

it("reports paired differences in normalized units without pooling targets", async () => {
    const { compareSamples, samplesFor, order } =
        await import("./performance.mjs");
    const builds = { baseline: "a".repeat(40), candidate: "b".repeat(40) };
    const environment = "c".repeat(64);
    const samples = order(true).flatMap(({ arm, iteration }) => {
        const rounds = Array.from({ length: 5 }, (_, i) => ({
            elapsedMs: (arm === "baseline" ? 100 : 200) + i,
            bytes: 1024,
            semanticHash: "d".repeat(64),
        }));
        return samplesFor({
            arm,
            iteration,
            environment,
            analyzer: builds[arm],
            workload: { targets: [] },
            seeded: { passed: true, violations: [] },
            pages: { warmup: rounds[0], rounds },
            limits: { structural: { sizes: {}, scenarios: {} } },
        });
    });
    const report = compareSamples(samples, builds, environment);
    expect(report[0]).toMatchObject({
        flag: "regression",
        differences: [100, 100, 100],
        baseline: { median: 102 },
    });
    expect(report[1]).toMatchObject({
        flag: null,
        unit: "bytes",
        semanticHash: "d".repeat(64),
    });
    samples[2].semanticHash = "e".repeat(64);
    expect(() => compareSamples(samples, builds, environment)).toThrow();
});

it("rejects reordered pane and page contents at identical IDs and counts", async () => {
    const { responseHash, repeat } = await import("./performance-workload.mjs");
    const shared = { status: "ok", snapshot_id: "s", project_id: "p" };
    const panes = (handle) =>
        responseHash(
            "dashboard",
            { ...shared, pages: { hubs: handle } },
            "/root/index",
        );
    expect(panes("a".repeat(64))).toBe(panes("b".repeat(64)));
    expect(panes(null)).not.toBe(panes("b".repeat(64)));
    const items = [{ path: "a.php" }, { path: "b.php" }];
    for (const [name, make] of [
        ["dashboard", (rows) => ({ ...shared, hubs: rows })],
        [
            "continue_result",
            (rows) => ({
                ...shared,
                data: { offset: 1, section: "usages", rows },
            }),
        ],
    ]) {
        let round = 0;
        const read = async () => ({
            semanticHash: responseHash(
                name,
                make(round++ === 2 ? items.toReversed() : items),
                "/root/index",
            ),
        });
        await expect(repeat(name, read)).rejects.toThrow(/changed/);
    }
});

it("tracks nested cgroup limits even when the visible parent stays fixed", async () => {
    const { cgroupLimits } = await import("./performance.mjs");
    const dir = await tmp("eval-cgroups-");
    await mkdir(path.join(dir, "service", "child"), { recursive: true });
    const mount = "12 1 0:25 /host " + dir + " rw - cgroup2 cgroup rw";
    const read = () => cgroupLimits("0::/host/service/child", mount);
    for (const current of [
        dir,
        path.join(dir, "service"),
        path.join(dir, "service", "child"),
    ]) {
        await writeFile(path.join(current, "cpu.max"), "max 100000");
        await writeFile(path.join(current, "memory.max"), "max");
    }
    const before = await read();
    expect(before).toHaveLength(3);
    await writeFile(
        path.join(dir, "service", "child", "cpu.max"),
        "200000 100000",
    );
    expect(await read()).not.toEqual(before);
    await writeFile(
        path.join(dir, "service", "child", "cpu.max"),
        "max 100000",
    );
    await writeFile(path.join(dir, "service", "memory.max"), "1048576");
    expect(await read()).not.toEqual(before);
});

it("canonicalizes only contiguous diagnostic ties from the frozen baseline", async () => {
    const { responseHash } = await import("./performance-workload.mjs");
    const frozen = "a".repeat(40);
    const legacy = {
        arm: "baseline",
        analyzer: frozen,
        preOptimization: frozen,
    };
    const hash = (items, build = undefined, hubs = ["a", "b"]) =>
        responseHash(
            "dashboard",
            { diagnostics: { items }, hubs },
            "/root/index",
            build,
        );
    const a = {
        severity: "warning",
        path: "p",
        line: 3,
        code: "x",
        message: "a",
        source: "worker",
        cut: false,
    };
    const b = { ...a, source: "worker.sub" };
    const c = { ...a, message: "c" };
    const d = { ...a, line: 4 };
    const original = [c, b, a, d];
    const canonical = hash([a, b, c, d]);
    expect(hash(original, legacy)).toBe(canonical);
    expect(original).toEqual([c, b, a, d]);
    expect(hash(original, { ...legacy, arm: "candidate" })).not.toBe(canonical);
    expect(hash(original, { ...legacy, analyzer: "b".repeat(40) })).not.toBe(
        canonical,
    );
    expect(hash([b, d, c, a], legacy)).not.toBe(canonical);
    expect(hash([c, b, b, d], legacy)).not.toBe(canonical);
    expect(hash([c, b, { ...a, message: "changed" }, d], legacy)).not.toBe(
        canonical,
    );
    expect(hash(original, legacy, ["b", "a"])).not.toBe(canonical);
    for (const field of ["severity", "path", "line", "code"]) {
        const other = { ...a, [field]: field === "line" ? 5 : "other" };
        expect(hash([c, other], legacy)).toBe(hash([c, other]));
    }
});
