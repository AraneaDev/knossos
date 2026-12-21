import { execFileSync } from "node:child_process";
import { mkdir, mkdtemp, rm, writeFile, readFile } from "node:fs/promises";
import os from "node:os";
import path from "node:path";
import { afterEach, beforeEach, it, expect } from "vitest";
import { verdict } from "./workflow-run.mjs";
import { prepareWorkflow } from "./workflows.mjs";
let root;
beforeEach(async () => {
    root = await mkdtemp(path.join(os.tmpdir(), "knossos-probe-"));
});
afterEach(async () => {
    await rm(root, { recursive: true, force: true });
});

it("replays actions verbatim", async () => {
    const fixture = await prepareWorkflow("trace", root, 1);
    const { probe } = await import("./probe.mjs");
    let snapshot;
    for (const transport of ["cli", "2025-11-25", "2026-07-28"]) {
        const rows = await probe({
            checkout: process.cwd(),
            fixture,
            transport,
            limits: { dataDir: path.join(root, "data"), warm: !!snapshot },
        });
        snapshot ??= rows[0].snapshot;
        for (const row of rows)
            expect(verdict("candidate", "trace", row, rows), row.caseId).toBe(
                "pass",
            );
        expect(snapshot).toMatch(/^scan_/);
        for (const caseId of [
            "default",
            "limit-five",
            "deadline",
            "unresolved",
        ]) {
            const row = rows.find((r) => r.caseId === caseId);
            expect(row).toMatchObject({
                status: "ok",
                snapshot: row.beforeDispatch ? null : snapshot,
                operation: "test_impact",
            });
            expect(row.bytes).toBeGreaterThan(0);
        }
        expect(
            rows.find((r) => r.caseId === "unresolved").observations.unresolved,
        ).toHaveLength(1);
        expect(
            rows.find((r) => r.caseId === "default").observations.wiring,
        ).toEqual(["tests/WiringTest.php"]);
        expect(
            rows.find((r) => r.caseId === "limit-five").observations.topFive,
        ).toEqual({ status: "scored", hits: 3, labeled: 3, recall: 1 });
        expect(
            rows.find((r) => r.caseId === "unresolved").observations.topFive
                .status,
        ).toBe("unlabeled");
        if (transport === "cli") continue;
        const [impact, suggested, swapped] = rows.slice(-3);
        expect(impact.observations.action.kind).toBe("query");
        expect(suggested.args.to).toBe(impact.args.symbol);
        expect(suggested.args.from).toMatch(/^symbol_[a-f0-9]{64}$/);
        expect(suggested.observations.paths).toBeGreaterThan(0);
        expect(suggested.args).toEqual(impact.observations.action.args);
        expect(suggested.operation).toEqual(impact.observations.action.tool);
        expect(suggested.snapshot).toBe(snapshot);
        expect(swapped.snapshot).toBe(snapshot);
        expect(swapped.args).toEqual({
            ...suggested.args,
            from: suggested.args.to,
            to: suggested.args.from,
        });
        const target = new Set(["App\\Price::cost", impact.args.symbol]);
        const towardPrice = [suggested, swapped].filter((row) =>
            target.has(row.args.to),
        );
        expect(towardPrice).toHaveLength(1);
        expect(towardPrice[0].observations.paths).toBeGreaterThan(0);
    }
}, 20000);

it("times out a hung child and releases its database", async () => {
    const { probe } = await import("./probe.mjs");
    await mkdir(path.join(root, "bin"));
    const db = path.join(root, "lock.sqlite");
    await writeFile(
        path.join(root, "bin/knossos"),
        `#!/bin/sh
php -r '$db=new PDO("sqlite:lock.sqlite"); $db->exec("BEGIN EXCLUSIVE"); file_put_contents("locked", getenv("KNOSSOS_NO_WARM")); sleep(30);'
`,
        { mode: 0o755 },
    );
    await expect(
        probe({
            checkout: root,
            fixture: { project: root },
            transport: "cli",
            limits: { timeoutMs: 800 },
        }),
    ).rejects.toThrow(/timed out/);
    expect(await readFile(path.join(root, "locked"), "utf8")).toBe("1");
    execFileSync("php", [
        "-r",
        '$db=new PDO("sqlite:".$argv[1]); $db->exec("PRAGMA busy_timeout=100; BEGIN EXCLUSIVE");',
        db,
    ]);
});

it("accepts only a qualified deadline before a snapshot was read", async () => {
    const { beforeDispatch } = await import("./probe.mjs");
    const envelope = {
        schema_version: 2,
        snapshot_id: "",
        answer: { state: "inconclusive", reasons: ["time_limit"] },
        freshness: { state: "unverified" },
        bounds: { timeout_ms: 1 },
        data: {},
        evidence: [],
    };
    expect(beforeDispatch("deadline", envelope)).toBe(true);
    expect(beforeDispatch("default", envelope)).toBe(false);
    expect(
        beforeDispatch("deadline", { ...envelope, snapshot_id: "other" }),
    ).toBe(false);
    expect(
        beforeDispatch("deadline", { ...envelope, data: { test_files: [] } }),
    ).toBe(false);
    expect(
        beforeDispatch("deadline", {
            ...envelope,
            answer: { state: "complete", reasons: [] },
        }),
    ).toBe(false);
});
