import { writeFile } from "node:fs/promises";
import path from "node:path";
import { afterAll, expect, it } from "vitest";
import { privateFixture } from "./fixtures/private.mjs";
import { removeTemp } from "./fixtures/tmp.mjs";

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
        "<?php function greet(){} function bye(){ greet();greet();greet();}\n",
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
    expect((await pagination(options)).rounds).toHaveLength(5);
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
        }));
        return samplesFor({
            arm,
            iteration,
            environment,
            analyzer: builds[arm],
            workload: { targets: [] },
            seeded: { passed: true, violations: [] },
            pages: { rounds },
            limits: { structural: { sizes: {}, scenarios: {} } },
        });
    });
    const report = compareSamples(samples, builds, environment);
    expect(report[0]).toMatchObject({
        flag: "regression",
        differences: [100, 100, 100],
        baseline: { median: 102 },
    });
    expect(report[1]).toMatchObject({ flag: null, unit: "bytes" });
});
