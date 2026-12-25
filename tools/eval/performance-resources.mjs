/** Linux process and SQLite measurements for the fixed performance driver. */
import assert from "node:assert/strict";
import { mkdir, writeFile } from "node:fs/promises";
import path from "node:path";
import { setTimeout as delay } from "node:timers/promises";
import { cli } from "./probe-client.mjs";
import { corpusSession } from "./probe.mjs";
import { storageBytes } from "./corpus.mjs";

const fields = [
    "cpuMs",
    "peakRssBytes",
    "logicalReadBytes",
    "logicalWriteBytes",
    "readBytes",
    "writeBytes",
];

/** Sequential subprocesses contribute additive CPU and I/O but never additive peaks. */
export function aggregate(commands) {
    assert.ok(commands.length);
    return Object.fromEntries(
        fields.map((key) => {
            const values = commands.map((c) => c[key]);
            const total = values.every(Number.isFinite)
                ? key === "peakRssBytes"
                    ? Math.max(...values)
                    : values.reduce((a, b) => a + b)
                : null;
            return [key, total];
        }),
    );
}

/** Capture every process, even when a query resolves a symbol and follows several pages. */
export async function collect(run) {
    const commands = [];
    const result = await run({ record: (row) => commands.push(row) });
    return { result, costs: { ...aggregate(commands), commands } };
}

/** Block the next request until the collector confirms this specific RSS sweep. */
export async function idle(profile, timeoutMs = 5000) {
    await delay(100);
    const { child } = profile;
    const sequence = (profile.acknowledged ?? 0) + 1;
    const marker = "\nknossos-idle " + sequence + "\n";
    const { promise, resolve, reject } = Promise.withResolvers();
    let pending = "";
    const receive = (chunk) => {
        pending += chunk;
        if (pending.includes(marker)) resolve();
        pending = pending.slice(-marker.length);
    };
    const timer = setTimeout(
        () => reject(new Error("idle RSS acknowledgement timed out")),
        timeoutMs,
    );
    child.stderr.on("data", receive);
    try {
        assert.ok(child.kill("SIGUSR1"));
        await promise;
        profile.acknowledged = sequence;
    } finally {
        clearTimeout(timer);
        child.stderr.off("data", receive);
    }
}

/** Check that every requested idle observation reached the same live server. */
export async function session(ctx, count, run) {
    const { costs } = await collect((profile) =>
        corpusSession({ ...ctx, profile }, async (tools, send) => {
            await idle(profile);
            await run(tools, send, () => idle(profile));
        }),
    );
    const [server] = costs.commands;
    assert.equal(server.idle.length, count);
    assert.ok(
        server.idle.every((n) => Number.isFinite(n) && n > 0),
        "missing idle RSS",
    );
    return server;
}

/** Alternate small, independently indexed roots within one stdio session. */
export async function switches(ctx, first, workers) {
    const other = path.join(path.dirname(ctx.project), "other");
    await mkdir(other);
    await writeFile(
        path.join(other, "Other.php"),
        "<?php function other(){}\n",
    );
    const { envelope: second } = await cli(ctx, [
        "scan",
        other,
        "--no-enrichers",
        "--language-concurrency=" + workers,
    ]);
    assert.ok(second.project_id && first.project_id !== second.project_id);
    return session({ ...ctx, secondRoot: other }, 4, async (_, send, rest) => {
        for (const scan of [first, second, first]) {
            const { envelope } = await send("list_snapshots", {
                project_id: scan.project_id,
                response_profile: "full",
            });
            assert.ok(envelope.data && !envelope.error);
            assert.equal(envelope.project_id, scan.project_id);
            assert.equal(envelope.snapshot_id, scan.snapshot_id);
            await rest();
        }
    });
}

/** Observe scans and history together, and inspect cache pages only after timed reads. */
export function scanResources(resources) {
    return {
        begin(mode) {
            const commands = [];
            resources[mode] = { commands };
            return { record: (row) => commands.push(row) };
        },
        end(mode) {
            const costs = resources[mode];
            const [scan, ...history] = costs.commands;
            costs.scan = scan;
            costs.history = aggregate(history);
        },
        async storage(mode, dir) {
            resources[mode].storage = {
                ...(await storageBytes(dir)),
                cacheBytes: await cacheBytes(dir),
            };
        },
    };
}

/** Normalize complete resource measurements into the same schedule as elapsed time. */
export function resourceSamples(resources, emit) {
    const group = (name, mode, costs) => {
        for (const key of fields)
            emit(
                name + "/" + key,
                mode,
                costs[key],
                key === "cpuMs" ? "ms" : "bytes",
            );
    };
    for (const mode of ["cold", "parent", "incremental"]) {
        for (const phase of ["scan", "history"])
            group(mode + "/" + phase, mode, resources[mode][phase]);
        if (mode !== "parent") {
            for (const key of [
                "sqliteBytes",
                "cacheBytes",
                "pageStoreBytes",
                "totalBytes",
            ])
                emit(
                    mode + "/" + key,
                    mode,
                    resources[mode].storage[key],
                    "bytes",
                );
        }
    }
    group("session", "warm", resources.mcp);
    for (const [i, name] of ["start", "afterReads"].entries())
        emit("session/" + name, "warm", resources.mcp.idle[i], "bytes");
}

/** Median over complete reads, excluding the warmup. */
export function loopCosts(rounds) {
    assert.equal(rounds.length, 6);
    return fields.map((key) => {
        const values = rounds.slice(1).map((r) => r[key]);
        assert.ok(values.every(Number.isFinite), "missing " + key);
        return [
            key,
            values.sort((a, b) => a - b)[2],
            key === "cpuMs" ? "ms" : "bytes",
        ];
    });
}

/** Count both data and index pages for contribution and metrics caches. */
async function cacheBytes(dir) {
    const { DatabaseSync } = await import("node:sqlite");
    const graph = new DatabaseSync(path.join(dir, "knossos.sqlite"), {
        readOnly: true,
    });
    try {
        const { bytes } = graph
            .prepare(
                `SELECT sum(pgsize) AS bytes FROM dbstat
            WHERE aggregate = TRUE AND name IN (SELECT name FROM sqlite_schema WHERE tbl_name IN
            ('contribution_cache','contribution_reads','contribution_read_groups','live_snapshot_metrics','snapshot_metrics'))`,
            )
            .get();
        return bytes;
    } finally {
        graph.close();
    }
}
